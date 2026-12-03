<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void { // Add soft-delete support to existing tasks.
            $table->softDeletes(); // Store deletion timestamps instead of removing task rows.
        }); // Finish adding the soft-delete column.
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void { // Reverse the soft-delete schema change.
            $table->dropSoftDeletes(); // Remove the deletion timestamp column.
        }); // Finish removing the soft-delete column.
    }
};
