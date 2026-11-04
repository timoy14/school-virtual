<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('session_key');
            $table->timestamp('logged_in_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('logged_out_at')->nullable();
            $table->enum('ended_by', ['logout', 'expired'])->nullable();
            $table->timestamps();
            $table->index(['user_id', 'logged_in_at']);
            $table->index('logged_out_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_sessions');
    }
};
