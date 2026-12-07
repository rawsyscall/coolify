<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A server with a value here is the record of a team for a host that the referenced server manages.
     * The source server cannot be deleted while such records exist.
     */
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->foreignId('shared_from_server_id')->nullable()->constrained('servers')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shared_from_server_id');
        });
    }
};
