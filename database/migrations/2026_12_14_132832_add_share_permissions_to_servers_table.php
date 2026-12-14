<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the team of a shared copy may do on the host: a list of App\Enums\ServerSharePermission values.
     * Copies that exist already keep what they could do before: place resources and use the terminal.
     */
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->json('share_permissions')->nullable();
        });

        DB::table('servers')
            ->whereNotNull('shared_from_server_id')
            ->update(['share_permissions' => json_encode(['deploy', 'terminal'])]);
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('share_permissions');
        });
    }
};
