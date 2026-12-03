<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->string('status', 50)->nullable()->default('To Do')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('tasks')
            ->whereNull('status')
            ->update(['status' => 'To Do']);

        Schema::table('tasks', function (Blueprint $table): void {
            $table->string('status', 50)->default('To Do')->change();
        });
    }
};
