<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('first_name')->default('')->after('id');
            $table->string('last_name')->default('')->after('first_name');
            $table->string('role')->default('student')->after('password');
            $table->string('status')->default('active')->after('role');
            $table->string('student_id')->nullable()->unique()->after('status');
            $table->foreignId('head_teacher_id')->nullable()->after('student_id')
                ->constrained('users')->nullOnDelete();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('name');
            $table->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('head_teacher_id');
            $table->dropUnique(['student_id']);
            $table->dropColumn(['first_name', 'last_name', 'role', 'status', 'student_id']);
            $table->string('name')->default('');
        });
    }
};
