<?php

use App\Actions\CoolifyTask\RunRemoteProcess;
use App\Actions\Database\StartDatabaseImport;
use App\Livewire\Project\Database\ImportForm;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\StandalonePostgresql;
use App\Models\Team;
use App\Models\User;
use App\Support\DatabaseImport\DatabaseImportException;
use App\Support\DatabaseImport\DatabaseImportSource;
use App\Support\RemoteProcessCommand;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('cache.default', 'array');
    config()->set('constants.ssh.mux_enabled', false);
    InstanceSettings::forceCreate(['id' => 0, 'is_api_enabled' => true, 'disable_two_step_confirmation' => true]);

    $this->team = Team::factory()->create();
    $this->user = User::factory()->create();
    $this->team->members()->attach($this->user, ['role' => 'owner']);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $privateKey = PrivateKey::factory()->create(['team_id' => $this->team->id]);
    $this->server = Server::factory()->create(['team_id' => $this->team->id, 'private_key_id' => $privateKey->id, 'user' => 'root']);
    $this->destination = StandaloneDocker::firstOrCreate(
        ['server_id' => $this->server->id, 'network' => 'coolify'],
        ['uuid' => (string) Str::uuid(), 'name' => 'docker']
    );
    $project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->environment = Environment::factory()->create(['project_id' => $project->id]);

    $this->sqlite = create_standalone_sqlite($this->environment->id, $this->destination, ['sqlite_databases' => 'app.db,cache.db']);
    $this->sqlite->update(['status' => 'running:healthy']);
    $this->postgres = StandalonePostgresql::create([
        'uuid' => (string) Str::uuid(),
        'name' => 'db',
        'postgres_user' => 'postgres',
        'postgres_password' => 'password',
        'postgres_db' => 'db',
        'image' => 'postgres:17',
        'status' => 'running',
        'environment_id' => $this->environment->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
    ]);
    $this->mariadb = create_standalone_mariadb($this->environment->id, $this->destination);
    $this->mariadb->update(['status' => 'running:healthy']);

    Queue::fake();
});

/**
 * Starts an import from a server path and returns the restore script that runs in the container.
 */
function importRestoreScript(Model $database, DatabaseImportSource $source): string
{
    fakeRemoteProcesses([
        '*stat -c %s*' => Process::result('2048'),
        '*od -An -tx1*' => Process::result(' 1f 8b 08 00 00 00'),
        '*' => Process::result(''),
    ]);

    $activity = app(StartDatabaseImport::class)->handle($database, $source, test()->team->id);
    preg_match("/echo '([^']+)' \\| base64 -d/", (string) RemoteProcessCommand::read($activity), $matches);

    return base64_decode($matches[1]);
}

class ImportFormRestoreOptionsTestComponent extends ImportForm
{
    public function mount($database = null, $server = null): void
    {
        $this->resourceId = $database->id;
        $this->resourceType = $database::class;
        $this->serverId = $server->id;
        $this->container = $database->uuid;
        $this->resourceUuid = $database->uuid;
        $this->resourceStatus = $database->status ?? '';
        $this->resourceDbType = $database->type();
        $this->loadAvailableS3Storages();
        $this->initializeRestoreOptions();
    }

    protected function serverFileExists(string $path): bool
    {
        return true;
    }

    public function render()
    {
        return view('livewire.project.database.import-form');
    }
}

function restoreOptionsForm(Model $database): Testable
{
    return Livewire::test(ImportFormRestoreOptionsTestComponent::class, ['database' => $database, 'server' => test()->server]);
}

test('restores a SQLite server backup into the file named in the backup', function () {
    $script = importRestoreScript($this->sqlite, new DatabaseImportSource('server', path: '/backups/sqlite-backup-cache.db-1700000000.gz'));

    expect($script)->toContain("sqlite3 -bail '/var/lib/sqlite/cache.db'")
        ->not->toContain('/var/lib/sqlite/app.db');
});

test('restores a SQLite backup into the selected database file', function () {
    $script = importRestoreScript($this->sqlite, new DatabaseImportSource('server', path: '/backups/sqlite-backup-app.db-1.gz', sqliteDatabase: 'cache.db'));

    expect($script)->toContain("sqlite3 -bail '/var/lib/sqlite/cache.db'");
});

test('rejects a SQLite restore target that is not one of the database files', function (string $target) {
    Process::fake();

    expect(fn () => app(StartDatabaseImport::class)->handle(
        $this->sqlite,
        new DatabaseImportSource('server', path: '/backups/backup.gz', sqliteDatabase: $target),
        $this->team->id,
    ))->toThrow(DatabaseImportException::class, 'not one of the files of this database');

    Queue::assertNothingPushed();
})->with(['unknown file' => ['other.db'], 'path traversal' => ['../app.db'], 'absolute path' => ['/etc/passwd']]);

test('passes the keep owners option to the PostgreSQL restore script', function (bool $keepOwners) {
    $script = importRestoreScript($this->postgres, new DatabaseImportSource('server', path: '/backups/app.dump', keepOwners: $keepOwners));

    expect(str_contains($script, '--no-owner --no-acl'))->toBe(! $keepOwners);
})->with(['default' => [false], 'keep owners' => [true]]);

test('the import form strips owners by default and keeps them when the option is checked', function () {
    $activity = Activity::create(['log_name' => 'default', 'description' => 'queued', 'properties' => ['status' => 'queued']]);
    StartDatabaseImport::shouldRun()->once()->withArgs(fn ($resource, DatabaseImportSource $source) => $source->keepOwners === true)->andReturn($activity);

    $form = restoreOptionsForm($this->postgres)
        ->assertSet('keepOwners', false);
    expect($form->get('restoreCommandText'))->toContain('--no-owner --no-acl');

    $form->set('keepOwners', true);
    expect($form->get('restoreCommandText'))->not->toContain('--no-owner');

    $form->set('customLocation', '/backups/backup.dump')->call('checkFile')->call('runImport');
});

function postgresRestoreScriptSent(Activity $activity): string
{
    $restore = null;
    fakeRemoteProcesses([
        '*base64 -d*' => function (PendingProcess $process) use (&$restore): ProcessResult {
            preg_match("/^echo '([A-Za-z0-9+\\/=]+)' \\| (?:sudo )?base64 -d > '[^']+'$/m", remoteProcessScript($process), $matches);
            $restore = isset($matches[1]) ? base64_decode($matches[1], true) : null;

            return Process::result();
        },
    ]);
    (new RunRemoteProcess(activity: $activity, ignore_errors: false))();

    expect($restore)->toBeString();

    return $restore;
}

test('the import form previews and sends the chosen PostgreSQL database on a non-root server', function (): void {
    $this->server->update(['user' => 'deployer']);
    fakeRemoteProcesses([
        '*stat -c %s*' => Process::result('2048'),
        '*od -An -tx1*' => Process::result(' 1f 8b 08 00 00 00'),
    ]);
    $name = '_Shop-2026$live';
    $form = restoreOptionsForm($this->postgres)
        ->set('postgresqlDatabase', $name)
        ->set('customLocation', '/backups/backup.dump')
        ->call('checkFile')
        ->call('runImport')
        ->assertHasNoErrors()
        ->assertDispatched('activityMonitor');
    $target = "db='{$name}'";

    expect(explode("\n", $form->get('restoreCommandText')))->toContain($target)
        ->and(explode("\n", postgresRestoreScriptSent(Activity::findOrFail($form->get('activityId')))))->toContain($target);
});

test('the import form rejects an invalid PostgreSQL target without sending a remote command', function (string $target): void {
    fakeRemoteProcesses([]);
    restoreOptionsForm($this->postgres)
        ->set('customLocation', '/backups/backup.dump')
        ->call('checkFile')
        ->set('postgresqlDatabase', $target)
        ->call('runImport')
        ->assertHasErrors(['postgresqlDatabase']);

    Process::assertNothingRan();
    Queue::assertNothingPushed();
})->with([
    'shell separator' => ['app1; rm -rf /'],
    'double quote' => ['a"b'],
    'single quote' => ["a'b"],
    'command substitution' => ['$(id)'],
    'space inside the name' => ['my db'],
    '64 characters' => [str_repeat('a', 64)],
]);

test('the import action rejects an invalid PostgreSQL target without sending a remote command', function (): void {
    fakeRemoteProcesses([]);

    expect(fn () => app(StartDatabaseImport::class)->handle(
        $this->postgres,
        new DatabaseImportSource('server', path: '/backups/backup.dump', postgresqlDatabase: 'my db'),
        $this->team->id,
    ))->toThrow(ValidationException::class);

    Process::assertNothingRan();
    Queue::assertNothingPushed();
});

test('passes the restore users option to the MariaDB all-databases restore script', function (bool $restoreMysqlUsers) {
    $script = importRestoreScript($this->mariadb, new DatabaseImportSource('server', path: '/backups/all.sql.gz', dumpAll: true, restoreMysqlUsers: $restoreMysqlUsers));

    expect(str_contains($script, 'awk'))->toBe(! $restoreMysqlUsers);
})->with(['default' => [false], 'restore users' => [true]]);

test('the import form skips MySQL users by default and restores them when the option is checked', function () {
    $activity = Activity::create(['log_name' => 'default', 'description' => 'queued', 'properties' => ['status' => 'queued']]);
    StartDatabaseImport::shouldRun()->once()->withArgs(fn ($resource, DatabaseImportSource $source) => $source->dumpAll && $source->restoreMysqlUsers === true)->andReturn($activity);

    $form = restoreOptionsForm($this->mariadb)
        ->assertSet('restoreMysqlUsers', false)
        ->assertDontSee('Restore users and privileges');

    $form->set('dumpAll', true)->assertSee('Restore users and privileges');
    expect($form->get('restoreCommandText'))->toContain('awk');

    $form->set('restoreMysqlUsers', true)->assertSee('passwords');
    expect($form->get('restoreCommandText'))->not->toContain('awk');

    $form->set('customLocation', '/backups/all.sql.gz')->call('checkFile')->call('runImport');
});

test('the import form does not offer the restore users option for PostgreSQL', function () {
    restoreOptionsForm($this->postgres)->set('dumpAll', true)->assertDontSee('Restore users and privileges');
});

test('the import form lets the user pick the SQLite database file to restore into', function () {
    $activity = Activity::create(['log_name' => 'default', 'description' => 'queued', 'properties' => ['status' => 'queued']]);
    StartDatabaseImport::shouldRun()->once()->withArgs(fn ($resource, DatabaseImportSource $source) => $source->sqliteDatabase === 'cache.db')->andReturn($activity);

    $form = restoreOptionsForm($this->sqlite)
        ->assertSet('sqliteDatabase', 'app.db');
    expect($form->get('restoreCommandText'))->toContain("'/var/lib/sqlite/app.db'");

    $form->call('selectSqliteDatabaseFor', 'sqlite-backup-cache.db-1700000000.gz')
        ->assertSet('sqliteDatabase', 'cache.db');
    expect($form->get('restoreCommandText'))->toContain("'/var/lib/sqlite/cache.db'");

    $form->set('customLocation', '/backups/sqlite-backup-cache.db-1700000000.gz')->call('checkFile')->assertSet('sqliteDatabase', 'cache.db')->call('runImport');
});

test('the import form does not accept a SQLite target from the client that is not a database file', function () {
    $form = restoreOptionsForm($this->sqlite)
        ->set('sqliteDatabase', '../../etc/passwd')
        ->assertSet('sqliteDatabase', 'app.db');

    expect($form->get('restoreCommandText'))->not->toContain('passwd');
});

test('the API passes keep owners and the SQLite target to the import', function () {
    // API requests authenticate with the token, not with the session user from beforeEach.
    app('auth')->forgetGuards();
    $headers = ['Authorization' => 'Bearer '.$this->user->createToken('imports', ['*'])->plainTextToken];
    $activity = Activity::create(['log_name' => 'default', 'description' => 'queued', 'properties' => ['status' => 'queued']]);
    $action = Mockery::mock(StartDatabaseImport::class);
    $action->shouldReceive('handle')->once()->withArgs(fn ($resource, DatabaseImportSource $source) => $resource->is($this->postgres) && $source->keepOwners === true)->andReturn($activity);
    $action->shouldReceive('handle')->once()->withArgs(fn ($resource, DatabaseImportSource $source) => $resource->is($this->sqlite) && $source->sqliteDatabase === 'cache.db')->andReturn($activity);
    app()->instance(StartDatabaseImport::class, $action);

    $this->withHeaders($headers)
        ->postJson("/api/v1/databases/{$this->postgres->uuid}/imports", ['source' => 'server', 'path' => '/tmp/backup.dump', 'keep_owners' => true])
        ->assertAccepted();
    $this->withHeaders($headers)
        ->postJson("/api/v1/databases/{$this->sqlite->uuid}/imports", ['source' => 'server', 'path' => '/tmp/backup.gz', 'sqlite_database' => 'cache.db'])
        ->assertAccepted();
    $this->withHeaders($headers)
        ->postJson("/api/v1/databases/{$this->postgres->uuid}/imports", ['source' => 'server', 'path' => '/tmp/backup.dump', 'keep_owners' => 'yes'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('keep_owners');
});

test('the API sends the chosen PostgreSQL target for a single-database import', function (): void {
    app('auth')->forgetGuards();
    fakeRemoteProcesses([
        '*stat -c %s*' => Process::result('2048'),
        '*od -An -tx1*' => Process::result(' 1f 8b 08 00 00 00'),
    ]);
    $name = '_'.str_repeat('a', 62);
    $response = $this->withToken($this->user->createToken('imports', ['*'])->plainTextToken)
        ->postJson("/api/v1/databases/{$this->postgres->uuid}/imports", [
            'source' => 'server',
            'path' => '/backups/backup.dump',
            'postgresql_database' => $name,
        ])
        ->assertAccepted()
        ->assertJsonPath('status', 'queued');

    expect(explode("\n", postgresRestoreScriptSent(Activity::findOrFail($response->json('id')))))->toContain("db='{$name}'");
});

test('the API rejects an invalid PostgreSQL target with a validation error and no remote command', function (): void {
    app('auth')->forgetGuards();
    fakeRemoteProcesses([]);

    $this->withToken($this->user->createToken('imports', ['*'])->plainTextToken)
        ->postJson("/api/v1/databases/{$this->postgres->uuid}/imports", [
            'source' => 'server',
            'path' => '/backups/backup.dump',
            'postgresql_database' => 'my db',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('postgresql_database');

    Process::assertNothingRan();
    Queue::assertNothingPushed();
});

test('the API passes the restore users option to the import', function () {
    app('auth')->forgetGuards();
    $headers = ['Authorization' => 'Bearer '.$this->user->createToken('imports', ['*'])->plainTextToken];
    $activity = Activity::create(['log_name' => 'default', 'description' => 'queued', 'properties' => ['status' => 'queued']]);
    $action = Mockery::mock(StartDatabaseImport::class);
    $action->shouldReceive('handle')->once()->withArgs(fn ($resource, DatabaseImportSource $source) => $resource->is($this->mariadb) && $source->restoreMysqlUsers === true)->andReturn($activity);
    $action->shouldReceive('handle')->once()->withArgs(fn ($resource, DatabaseImportSource $source) => $resource->is($this->mariadb) && $source->restoreMysqlUsers === false)->andReturn($activity);
    app()->instance(StartDatabaseImport::class, $action);

    $this->withHeaders($headers)
        ->postJson("/api/v1/databases/{$this->mariadb->uuid}/imports", ['source' => 'server', 'path' => '/tmp/all.sql.gz', 'dump_all' => true, 'restore_mysql_users' => true])
        ->assertAccepted();
    $this->withHeaders($headers)
        ->postJson("/api/v1/databases/{$this->mariadb->uuid}/imports", ['source' => 'server', 'path' => '/tmp/all.sql.gz', 'dump_all' => true])
        ->assertAccepted();
    $this->withHeaders($headers)
        ->postJson("/api/v1/databases/{$this->mariadb->uuid}/imports", ['source' => 'server', 'path' => '/tmp/all.sql.gz', 'restore_mysql_users' => 'yes'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('restore_mysql_users');
});

test('the API rejects a SQLite target that is not a database file', function () {
    Process::fake();
    // API requests authenticate with the token, not with the session user from beforeEach.
    app('auth')->forgetGuards();
    $headers = ['Authorization' => 'Bearer '.$this->user->createToken('imports', ['*'])->plainTextToken];

    $this->withHeaders($headers)
        ->postJson("/api/v1/databases/{$this->sqlite->uuid}/imports", ['source' => 'server', 'path' => '/tmp/backup.gz', 'sqlite_database' => '../app.db'])
        ->assertUnprocessable();

    Queue::assertNothingPushed();
});
