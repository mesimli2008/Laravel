<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ProjectApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_project_can_be_created_listed_shown_and_deleted_with_its_tasks(): void
    {
        $created = $this->postJson('/api/projects', [
            'name' => 'Product launch',
            'description' => 'Tasks for the upcoming release.',
        ])
            ->assertCreated()
            ->assertJsonPath('name', 'Product launch');
        $project = Project::query()->findOrFail($created->json('id'));

        $this->getJson('/api/projects')
            ->assertOk()
            ->assertJsonPath('data.0.id', $project->id);

        $this->getJson("/api/projects/{$project->id}")
            ->assertOk()
            ->assertJsonPath('name', 'Product launch')
            ->assertJsonPath('tasks', []);

        $user = User::factory()->create();
        $task = Task::factory()->create([
            'user_id' => $user->id,
            'project_id' => $project->id,
        ]);

        $this->deleteJson("/api/projects/{$project->id}")->assertNoContent();

        $this->assertModelMissing($project);
        $this->assertModelMissing($task);
    }

    public function test_project_creation_requires_a_name(): void
    {
        $this->postJson('/api/projects', ['description' => 'A description'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->assertDatabaseCount('projects', 0);
    }

    public function test_api_cors_allows_the_local_frontend_origin(): void
    {
        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Access-Control-Request-Method' => 'GET',
        ])
            ->options('/api/tasks')
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:3000');
    }
}
