<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_presences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('livekit_identity');
            $table->dateTime('joined_at');
            $table->dateTime('left_at')->nullable();
            $table->boolean('observer')->default(false);
            $table->timestamps();
            $table->index(['room_id', 'left_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_presences');
    }
};
