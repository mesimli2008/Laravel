<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB; // Backfill the lifetime task total for existing users.
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->integer('all_time_tasks')->default(0); // Track each user's cumulative task creations.
        }); // Add the counter before initializing existing accounts.

        DB::statement('UPDATE users SET all_time_tasks = (SELECT COUNT(*) FROM tasks WHERE tasks.user_id = users.id)'); // Seed the counter from current task ownership.
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('all_time_tasks'); // Remove the counter when rolling back.
        }); // Finish reverting the users schema.
    }
};
