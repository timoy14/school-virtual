<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_presences', function (Blueprint $table) {
            $table->string('livekit_sid')->nullable()->after('livekit_identity')->index();
        });
    }

    public function down(): void
    {
        Schema::table('room_presences', function (Blueprint $table) {
            $table->dropIndex(['livekit_sid']);
            $table->dropColumn('livekit_sid');
        });
    }
};
