<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Roster rows become membership periods: removal sets removed_on instead of deleting, and a
 * re-add starts a new row, so attendance for earlier periods is never lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_user', function (Blueprint $table) {
            $table->date('removed_on')->nullable()->after('added_on');
            $table->index(['room_id', 'user_id']);
        });
        Schema::table('room_user', function (Blueprint $table) {
            $table->dropUnique(['room_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('room_user', function (Blueprint $table) {
            $table->unique(['room_id', 'user_id']);
        });
        Schema::table('room_user', function (Blueprint $table) {
            $table->dropIndex(['room_id', 'user_id']);
            $table->dropColumn('removed_on');
        });
    }
};
