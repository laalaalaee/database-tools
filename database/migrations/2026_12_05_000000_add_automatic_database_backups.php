<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('database_backups', function (Blueprint $table) {
            $table->boolean('automatic')->default(false)->after('created_by');
        });

        Schema::create('database_backup_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('database_id')->unique();
            $table->foreign('database_id')->references('id')->on('databases')->cascadeOnDelete();
            $table->string('frequency');
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->string('last_status')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_backup_schedules');

        Schema::table('database_backups', function (Blueprint $table) {
            $table->dropColumn('automatic');
        });
    }
};
