<?php

namespace Tests\Feature; // Place this test in the feature test namespace.

use App\Models\Activity; // Import activity records for persistence checks.
use App\Models\Project; // Import projects for activity route setup.
use App\Models\Task; // Import tasks for status update setup.
use App\Models\User; // Import task owners and activity authors.
use Illuminate\Foundation\Testing\LazilyRefreshDatabase; // Isolate database changes between feature tests.
use Illuminate\Support\Carbon; // Freeze the expected activity timestamp.
use Tests\TestCase; // Use Laravel's HTTP testing helpers.

class ActivityApiTest extends TestCase // Group activity API regression checks.
{
    use LazilyRefreshDatabase; // Refresh the test database only when needed.

    public function test_status_update_creates_activity_and_project_route_returns_it(): void // Cover status history persistence and project activity retrieval.
    {
        $this->travelTo(Carbon::parse('2025-01-01 12:34:00', 'Asia/Baku')); // Fix the activity timestamp in Bakı time.
        $user = User::factory()->create(); // Create the task owner.
        $actor = User::factory()->create(['position' => 'Team Lead']); // Create the separate user making the change.
        $project = Project::factory()->create(); // Create the project queried by the activity route.
        $task = Task::factory()->create(['user_id' => $user->id, 'project_id' => $project->id, 'status' => 'In Progress']); // Create a task with a known prior status.

        $this->putJson("/api/tasks/{$task->id}", ['status' => 'Done'], ['X-User-Id' => (string) $actor->id]) // Send a status update as the separate Team Lead.
            ->assertOk() // Confirm the TaskController update returns HTTP 200.
            ->assertJsonPath('status', 'Done'); // Confirm the requested status was saved.

        $activity = Activity::query()->where('task_id', $task->id)->firstOrFail(); // Load the activity created by the status update.
        $this->assertDatabaseCount('activities', 1); // Confirm one status change creates only one activity.
        $this->assertSame($project->id, $activity->project_id); // Confirm history belongs to the task's project.
        $this->assertSame($user->id, $activity->user_id); // Confirm the activity user ID remains the task owner.
        $this->assertSame($actor->name, $activity->user_name); // Confirm the changer comes from the X-User-Id header.
        $this->assertSame($user->id, $task->fresh()->user_id); // Confirm recording the changer does not reassign the task.
        $this->assertSame('in progress', $activity->old_status); // Confirm the normalized previous status was recorded.
        $this->assertSame('done', $activity->new_status); // Confirm the normalized new status was recorded.
        $this->assertSame('2025-01-01 12:34:00', $activity->created_at->format('Y-m-d H:i:s')); // Confirm the timestamp uses the frozen Bakı time.

        $this->getJson("/api/projects/{$project->id}/activities") // Request all activity records for the project.
            ->assertOk() // Confirm the project activity route returns HTTP 200.
            ->assertJsonPath('0.id', $activity->id) // Confirm the new activity is included in the response.
            ->assertJsonPath('0.user_id', $user->id); // Confirm the response retains the task owner's activity ID.
    } // Finish the status and activities endpoint feature test.

    public function test_status_update_uses_first_project_when_task_has_no_project(): void // Cover the fallback project for activity history.
    {
        $user = User::factory()->create(); // Create the task owner and activity author.
        $project = Project::factory()->create(); // Create the fallback project.
        $task = Task::factory()->create(['user_id' => $user->id, 'project_id' => null, 'status' => 'To Do']); // Create a task without an assigned project.

        $this->putJson("/api/tasks/{$task->id}", ['status' => 'Done'], ['X-User-Id' => (string) $user->id]) // Change status as the task owner.
            ->assertOk(); // Confirm the task update succeeds.

        $this->assertDatabaseHas('activities', [ // Verify the history uses the first available project.
            'task_id' => $task->id, // Match the updated task.
            'project_id' => $project->id, // Match the fallback project.
            'old_status' => 'to do', // Confirm the normalized previous status was recorded.
            'new_status' => 'done', // Confirm the normalized new status was recorded.
        ]); // Finish checking fallback activity data.
    } // Finish the fallback project feature test.

    public function test_status_case_and_whitespace_only_changes_do_not_create_activity(): void // Ignore cosmetic status differences.
    {
        $user = User::factory()->create(); // Create the task owner.
        $project = Project::factory()->create(); // Create a project so an activity could be recorded.
        $task = Task::factory()->create(['user_id' => $user->id, 'project_id' => $project->id, 'status' => 'In Progress']); // Create a task with the initial status.

        $this->putJson("/api/tasks/{$task->id}", ['status' => ' in progress '], ['X-User-Id' => (string) $user->id]) // Submit only case and whitespace changes.
            ->assertOk(); // Confirm the task update succeeds.

        $this->assertDatabaseCount('activities', 0); // Confirm normalized-equal statuses create no activity.
    } // Finish the cosmetic status update feature test.

    public function test_activity_endpoints_return_status_changes_from_all_projects(): void // Cover global activity visibility across projects.
    {
        $firstUser = User::factory()->create(); // Create the first task owner.
        $secondUser = User::factory()->create(); // Create the second task owner.
        $firstProject = Project::factory()->create(); // Create the first project.
        $secondProject = Project::factory()->create(); // Create a different project.
        $firstTask = Task::factory()->create(['user_id' => $firstUser->id, 'project_id' => $firstProject->id, 'status' => 'To Do']); // Create the first project's task.
        $secondTask = Task::factory()->create(['user_id' => $secondUser->id, 'project_id' => $secondProject->id, 'status' => 'To Do']); // Create the second project's task.

        $this->putJson("/api/tasks/{$firstTask->id}", ['status' => 'Done'], ['X-User-Id' => (string) $firstUser->id])->assertOk(); // Record the first project's status change.
        $this->putJson("/api/tasks/{$secondTask->id}", ['status' => 'Done'], ['X-User-Id' => (string) $secondUser->id])->assertOk(); // Record the other project's status change.

        $this->getJson('/api/activities') // Request the project-independent activity feed.
            ->assertOk() // Confirm the global feed responds successfully.
            ->assertJsonCount(2) // Confirm activities from both projects are returned.
            ->assertJsonFragment(['project_id' => $firstProject->id]) // Confirm the first project's event is included.
            ->assertJsonFragment(['project_id' => $secondProject->id]); // Confirm the second project's event is included.

        $this->getJson("/api/projects/{$firstProject->id}/activities") // Request the legacy project activities URL.
            ->assertOk() // Confirm the legacy endpoint remains available.
            ->assertJsonCount(2) // Confirm the legacy URL now returns the global feed too.
            ->assertJsonFragment(['project_id' => $secondProject->id]); // Confirm it no longer filters out other projects.
    } // Finish the global activity visibility feature test.

    public function test_status_update_without_any_project_still_creates_activity(): void // Cover activity creation when no project exists.
    {
        $user = User::factory()->create(); // Create the task owner.
        $task = Task::factory()->create(['user_id' => $user->id, 'project_id' => null, 'status' => 'To Do']); // Create an unassigned task without creating projects.

        $this->putJson("/api/tasks/{$task->id}", ['status' => 'Done'], ['X-User-Id' => (string) $user->id]) // Submit a changed status.
            ->assertOk(); // Confirm the task update does not fail without a project.

        $this->assertDatabaseHas('activities', [ // Verify the history entry is still persisted.
            'task_id' => $task->id, // Match the updated task.
            'project_id' => null, // Allow a null project when no fallback project exists.
            'old_status' => 'to do', // Confirm the normalized old status was recorded.
            'new_status' => 'done', // Confirm the normalized new status was recorded.
        ]); // Finish checking the projectless activity.
    } // Finish the no-project activity feature test.
} // Finish the activity API test class.
