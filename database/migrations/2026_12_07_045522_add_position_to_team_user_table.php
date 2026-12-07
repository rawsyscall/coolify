<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The place of the team in the team switcher of the user. Null: the user did not order the team yet.
     */
    public function up(): void
    {
        Schema::table('team_user', function (Blueprint $table) {
            $table->unsignedInteger('position')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('team_user', function (Blueprint $table) {
            $table->dropColumn('position');
        });
    }
};
