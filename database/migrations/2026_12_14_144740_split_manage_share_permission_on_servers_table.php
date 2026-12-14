<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const HOST_PERMISSIONS = ['proxy', 'sentinel', 'docker', 'patches', 'log_drains', 'ca_certificate'];

    /**
     * The manage permission of a shared copy becomes one permission for each host-level function
     * (App\Enums\ServerSharePermission). A copy that had it keeps all of them.
     */
    public function up(): void
    {
        $this->rewrite(fn (array $permissions): array => in_array('manage', $permissions, true)
            ? [...array_diff($permissions, ['manage']), ...self::HOST_PERMISSIONS]
            : $permissions);
    }

    public function down(): void
    {
        $this->rewrite(fn (array $permissions): array => array_intersect($permissions, self::HOST_PERMISSIONS) !== []
            ? [...array_diff($permissions, self::HOST_PERMISSIONS), 'manage']
            : $permissions);
    }

    /**
     * @param  Closure(list<string>): array<int, string>  $change
     */
    private function rewrite(Closure $change): void
    {
        foreach (DB::table('servers')->whereNotNull('share_permissions')->get(['id', 'share_permissions']) as $server) {
            $permissions = json_decode($server->share_permissions, true) ?? [];
            $changed = array_values(array_unique($change($permissions)));
            if ($changed !== $permissions) {
                DB::table('servers')->where('id', $server->id)->update(['share_permissions' => json_encode($changed)]);
            }
        }
    }
};
