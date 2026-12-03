<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon; // Freeze time in the Bakı timezone.
use Tests\TestCase;

class TaskApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_index_filters_tasks_and_includes_user_and_project(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->create();
        $task = Task::factory()->create([
            'title' => 'Prepare Launch Plan',
            'status' => 'To Do',
            'priority' => 'High',
            'user_id' => $user->id,
            'project_id' => $project->id,
        ]);
        Task::factory()->create([
            'title' => 'Review documentation',
            'status' => 'In Progress',
            'priority' => 'Low',
            'user_id' => $user->id,
            'project_id' => $project->id,
        ]);

        $this->getJson('/api/tasks?search=Launch%20Plan&status=To%20Do&priority=High')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $task->id)
            ->assertJsonPath('data.0.user.id', $user->id)
            ->assertJsonPath('data.0.project.id', $project->id);
    }

    public function test_task_can_be_created_updated_shown_and_deleted(): void
    {
        $user = User::factory()->create(['position' => 'Team Lead']); // Create the authorized task owner and deleter.
        $project = Project::factory()->create();
        $payload = [
            'title' => 'Prepare release',
            'priority' => 'Medium',
            'status' => 'To Do',
            'due_date' => now()->addDay()->toDateTimeString(),
            'user_id' => $user->id,
            'project_id' => $project->id,
        ];

        $created = $this->postJson('/api/tasks', $payload)
            ->assertCreated()
            ->assertJsonPath('title', 'Prepare release')
            ->assertJsonPath('user.id', $user->id);
        $taskId = $created->json('id');
        $task = Task::query()->findOrFail($taskId);

        $this->assertDatabaseHas('tasks', ['id' => $taskId, 'title' => 'Prepare release']);

        $this->putJson("/api/tasks/{$taskId}", ['status' => 'Done'])
            ->assertOk()
            ->assertJsonPath('status', 'Done');

        $this->getJson("/api/tasks/{$taskId}")
            ->assertOk()
            ->assertJsonPath('project.id', $project->id);

        $this->deleteJson("/api/tasks/{$taskId}", [], ['X-User-Id' => (string) $user->id]) // Delete as the Team Lead task owner.
            ->assertOk() // Confirm the permanent-delete endpoint succeeds.
            ->assertExactJson(['message' => 'Deleted']); // Confirm the deletion response payload.

        $this->assertDatabaseMissing('tasks', ['id' => $taskId]); // Confirm deletion physically removes the task row.
    }

    public function test_task_creation_increments_lifetime_count_that_survives_deletion(): void
    {
        $user = User::factory()->create(['position' => 'Team Lead']); // Create the authorized task owner.
        User::query()->whereKey($user->id)->update(['all_time_tasks' => 3]); // Set a nonzero lifetime baseline.

        $created = $this->postJson('/api/tasks', [ // Create a task for the counted user.
            'title' => 'Lifetime counter task', // Provide the required task title.
            'priority' => 'Medium', // Provide a valid priority.
            'due_date' => now()->addDay()->toDateTimeString(), // Provide a future deadline.
            'user_id' => $user->id, // Assign the task to the counted user.
        ])->assertCreated() // Require a successful task creation response.
            ->assertJsonPath('user.all_time_tasks', 4); // Confirm the API returns the incremented owner count.
        $taskId = $created->json('id'); // Keep the created task ID for deletion.

        $this->assertDatabaseHas('users', ['id' => $user->id, 'all_time_tasks' => 4]); // Confirm the count persisted.

        $this->deleteJson("/api/tasks/{$taskId}", [], ['X-User-Id' => (string) $user->id])
            ->assertNoContent(); // Delete as the Team Lead without changing the counter.

        $this->assertDatabaseHas('users', ['id' => $user->id, 'all_time_tasks' => 4]); // Confirm deletion preserves the count.
    }

    public function test_task_creation_rejects_a_status_longer_than_50_characters(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->create();

        $this->postJson('/api/tasks', [
            'title' => 'Invalid task',
            'priority' => 'High',
            'status' => str_repeat('x', 51),
            'due_date' => now()->addDay()->toDateTimeString(),
            'user_id' => $user->id,
            'project_id' => $project->id,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_store_accepts_custom_status_and_defaults_for_null_or_missing_status(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->create();
        $payload = [
            'title' => 'Custom status task',
            'priority' => 'High',
            'due_date' => now()->addDay()->toDateTimeString(),
            'user_id' => $user->id,
            'project_id' => $project->id,
        ];

        $this->postJson('/api/tasks', [...$payload, 'status' => 'Blocked'])
            ->assertCreated()
            ->assertJsonPath('status', 'Blocked');

        $this->postJson('/api/tasks', [...$payload, 'status' => null])
            ->assertCreated()
            ->assertJsonPath('status', 'To Do');

        $this->postJson('/api/tasks', $payload)
            ->assertCreated()
            ->assertJsonPath('status', 'To Do');
    }

    public function test_update_accepts_custom_and_null_status(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->create();
        $task = Task::factory()->create([
            'user_id' => $user->id,
            'project_id' => $project->id,
        ]);

        $this->putJson("/api/tasks/{$task->id}", ['status' => 'Blocked'])
            ->assertOk()
            ->assertJsonPath('status', 'Blocked');

        $this->putJson("/api/tasks/{$task->id}", ['status' => null])
            ->assertOk()
            ->assertJsonPath('status', 'To Do');
    }

    public function test_store_normalizes_frontend_status_and_priority_values(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->create();
        $payload = [
            'title' => 'Normalize frontend values',
            'due_date' => now()->addDay()->toDateTimeString(),
            'user_id' => $user->id,
            'project_id' => $project->id,
        ];

        foreach ([
            ['todo', 'low', 'To Do', 'Low'],
            ['in_progress', 'medium', 'In Progress', 'Medium'],
            ['in progress', 'high', 'In Progress', 'High'],
            ['done', 'low', 'Done', 'Low'],
        ] as [$incomingStatus, $incomingPriority, $expectedStatus, $expectedPriority]) {
            $this->postJson('/api/tasks', [
                ...$payload,
                'status' => $incomingStatus,
                'priority' => $incomingPriority,
            ])
                ->assertCreated()
                ->assertJsonPath('status', $expectedStatus)
                ->assertJsonPath('priority', $expectedPriority);
        }
    }

    public function test_update_normalizes_frontend_status_and_priority_values(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->create();
        $task = Task::factory()->create([
            'user_id' => $user->id,
            'project_id' => $project->id,
        ]);

        $this->putJson("/api/tasks/{$task->id}", [
            'status' => 'in_progress',
            'priority' => 'high',
        ])
            ->assertOk()
            ->assertJsonPath('status', 'In Progress')
            ->assertJsonPath('priority', 'High');

        $this->putJson("/api/tasks/{$task->id}", ['status' => ''])
            ->assertOk()
            ->assertJsonPath('status', 'To Do');
    }

    public function test_update_saves_note_and_attachments_as_one_baku_timestamped_post(): void // Verify a combined post stays together.
    {
        $this->travelTo(Carbon::parse('2025-01-01 12:34:00', 'Asia/Baku')); // Fix the expected Bakı timestamp.
        $user = User::factory()->create(); // Create the post author.
        $task = Task::factory()->create([ // Seed existing task history and files.
            'user_id' => $user->id, // Let the author update their own task.
            'notes' => [['text' => 'Əvvəlki qeyd']], // Preserve an existing post.
            'attachments' => [['file' => 'old.jpg']], // Preserve an existing attachment.
        ]); // Finish creating the task.

        $this->putJson("/api/tasks/{$task->id}", [ // Submit note and image in one request.
            'note' => 'Yeni qeyd', // Send the note text.
            'attachments' => [['file' => 'new.jpg']], // Send the associated image.
        ], ['X-User-Id' => (string) $user->id])->assertOk(); // Identify the author and verify success.

        $task->refresh(); // Reload the persisted post and unchanged attachment column.
        $this->assertSame([ // Assert the note and image share one post.
            [ // Verify the single new combined post.
                'text' => 'Yeni qeyd', // Persist the submitted note.
                'attachments' => [['file' => 'new.jpg']], // Attach the image to the same post.
                'author' => $user->name, // Store the resolved user name.
                'created_at' => '01.01.2025 12:34:00', // Store the shared Bakı time.
            ], // Finish the expected post.
            ['text' => 'Əvvəlki qeyd'], // Keep the existing note after the newest post.
        ], $task->notes); // Compare with notes read back from the database.
        $this->assertSame([['file' => 'old.jpg']], $task->attachments); // Confirm new images are not duplicated in attachments.
    } // Finish the combined-post feature test.

    public function test_update_saves_attachments_without_a_note_as_a_post(): void // Verify image-only updates create a post.
    {
        $this->travelTo(Carbon::parse('2025-01-01 12:34:00', 'Asia/Baku')); // Fix the expected Bakı timestamp.
        $user = User::factory()->create(); // Create the image author.
        $task = Task::factory()->create(['user_id' => $user->id]); // Let the author update their own task.

        $this->putJson("/api/tasks/{$task->id}", [ // Submit an image without note text.
            'attachments' => [['file' => 'image-only.jpg']], // Send the image reference.
        ], ['X-User-Id' => (string) $user->id])->assertOk(); // Identify the author and verify success.

        $task->refresh(); // Reload the persisted post.
        $this->assertSame([ // Assert the image-only post has empty text.
            [ // Verify the single new post.
                'text' => '', // Use empty text when no note was submitted.
                'attachments' => [['file' => 'image-only.jpg']], // Keep the image on the post.
                'author' => $user->name, // Store the resolved user name.
                'created_at' => '01.01.2025 12:34:00', // Store the Bakı timestamp.
            ], // Finish the expected post.
        ], $task->notes); // Compare with notes read back from the database.
        $this->assertSame(null, $task->attachments); // Confirm the image is not separately stored in attachments.
    } // Finish the image-only feature test.

    public function test_update_does_not_save_a_post_for_empty_note_and_attachments(): void // Ignore empty posts.
    {
        $user = User::factory()->create(); // Create the requester.
        $task = Task::factory()->create(['user_id' => $user->id]); // Let the requester update their own task.

        $this->putJson("/api/tasks/{$task->id}", [ // Submit empty note and file values.
            'note' => '', // Provide no note content.
            'attachments' => [], // Provide no images.
        ], ['X-User-Id' => (string) $user->id])->assertOk(); // Identify the requester and verify success.

        $this->assertSame(null, $task->fresh()->notes); // Confirm no empty post was added.
        $this->assertSame(null, $task->fresh()->attachments); // Confirm no attachment column write occurred.
    } // Finish the empty-post feature test.

    public function test_task_store_accepts_each_assignee_name_alias_and_defaults_status(): void
    {
        foreach (['user_name', 'person_name', 'assignee_name'] as $nameField) {
            $name = "New Assignee {$nameField}";

            $response = $this->postJson('/api/tasks', [
                'title' => 'Assign by name',
                'priority' => 'Medium',
                'due_date' => now()->addDay()->toDateTimeString(),
                $nameField => $name,
            ])->assertCreated()
                ->assertJsonPath('status', 'To Do')
                ->assertJsonPath('user.name', $name);

            $this->assertDatabaseHas('tasks', [
                'id' => $response->json('id'),
                'user_id' => $response->json('user.id'),
                'status' => 'To Do',
            ]);
        }

        $this->assertDatabaseCount('users', 3);
    }

    public function test_task_update_resolves_an_existing_assignee_name_without_changing_status(): void
    {
        $currentUser = User::factory()->create();
        $assignee = User::factory()->create(['name' => 'Existing Assignee']);
        $project = Project::factory()->create();
        $task = Task::factory()->create([
            'user_id' => $currentUser->id,
            'project_id' => $project->id,
            'status' => 'In Progress',
        ]);

        $this->putJson("/api/tasks/{$task->id}", ['person_name' => 'Existing Assignee'])
            ->assertOk()
            ->assertJsonPath('user.id', $assignee->id)
            ->assertJsonPath('status', 'In Progress');

        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'user_id' => $assignee->id,
            'status' => 'In Progress',
        ]);
    }

    public function test_stats_report_total_completed_and_overdue_tasks(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->create();
        Task::factory()->create([
            'status' => 'To Do',
            'due_date' => now()->subDay(),
            'user_id' => $user->id,
            'project_id' => $project->id,
        ]);
        Task::factory()->create([
            'status' => 'Done',
            'due_date' => now()->subDay(),
            'user_id' => $user->id,
            'project_id' => $project->id,
        ]);
        Task::factory()->create([
            'status' => 'In Progress',
            'due_date' => now()->addDay(),
            'user_id' => $user->id,
            'project_id' => $project->id,
        ]);

        $this->getJson('/api/tasks/stats')
            ->assertOk()
            ->assertExactJson([
                'total' => 3,
                'completed' => 1,
                'overdue' => 1,
            ]);
    }

    public function test_task_deletion_removes_the_task_and_updates_current_stats(): void // Verify deletion removes task rows and updates totals.
    {
        $teamLead = User::factory()->create(['position' => 'Team Lead']); // Create an authorized task deleter.
        $assignee = User::factory()->create(); // Create the task owner.
        $project = Project::factory()->create(); // Create the task's project.
        $task = Task::factory()->create(['user_id' => $assignee->id, 'project_id' => $project->id]); // Persist a task to delete.

        $this->deleteJson("/api/tasks/{$task->id}", [], ['X-User-Id' => (string) $teamLead->id]) // Delete the task as a Team Lead.
            ->assertOk() // Confirm the API reports successful deletion.
            ->assertExactJson(['message' => 'Deleted']); // Confirm the success response body.

        $this->assertDatabaseMissing('tasks', ['id' => $task->id]); // Confirm the task row is physically removed.
        $this->getJson('/api/tasks')->assertOk()->assertJsonMissingPath('data.0.id'); // Confirm deleted tasks are absent from the task list.
        $this->getJson('/api/tasks/stats')->assertOk()->assertJsonPath('total', 0); // Confirm total reflects remaining task rows.
    } // Finish verifying permanent deletion and updated task totals.

    public function test_seeder_preserves_existing_users_and_creates_projects_and_tasks(): void
    {
        $user = User::factory()->create();

        $this->seed(DatabaseSeeder::class);

        $this->assertModelExists($user);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('projects', 3);
        $this->assertDatabaseCount('tasks', 20);
    }
}
