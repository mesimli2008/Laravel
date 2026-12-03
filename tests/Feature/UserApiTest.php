<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_index_searches_existing_team_members(): void
    {
        $member = User::factory()->create(['name' => 'Aylin Mammadova']);
        User::query()->whereKey($member->id)->update(['all_time_tasks' => 7]); // Store a value distinct from a task count.
        User::factory()->create(['name' => 'Other Member']);

        $this->getJson('/api/users?search=Aylin')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $member->id)
            ->assertJsonPath('data.0.all_time_tasks', 7) // Return the persisted lifetime task count.
            ->assertJsonMissingPath('data.0.password');
    }

    public function test_store_adds_a_team_member_without_removing_existing_users(): void
    {
        $existingUser = User::factory()->create();

        $this->postJson('/api/users', [
            'name' => 'New Member',
            'email' => 'new-member@example.com',
            'password' => 'secret-password',
        ])
            ->assertCreated()
            ->assertJsonPath('name', 'New Member')
            ->assertJsonMissingPath('password');

        $this->assertDatabaseHas('users', [
            'id' => $existingUser->id,
            'email' => $existingUser->email,
        ]);
        $this->assertDatabaseHas('users', [
            'email' => 'new-member@example.com',
        ]);
    }

    public function test_store_accepts_first_and_last_name_without_email_or_password(): void
    {
        $response = $this->postJson('/api/users', [
            'first_name' => 'Nigar',
            'last_name' => 'Aliyeva',
            'position' => 'Designer',
        ])
            ->assertCreated()
            ->assertJsonPath('name', 'Nigar Aliyeva')
            ->assertJsonPath('position', 'Designer')
            ->assertJsonMissingPath('password');

        $user = User::query()->findOrFail($response->json('id'));

        $this->assertNotEmpty($user->email);
        $this->assertTrue(Hash::check('password123', $user->password));
    }

    public function test_store_accepts_camel_case_names_and_generates_unique_emails(): void
    {
        $first = $this->postJson('/api/users', [
            'firstName' => 'Murad',
            'lastName' => 'Hasanov',
        ])
            ->assertCreated()
            ->assertJsonPath('name', 'Murad Hasanov');

        $second = $this->postJson('/api/users', [
            'firstName' => 'Leyla',
            'lastName' => 'Hasanova',
        ])
            ->assertCreated()
            ->assertJsonPath('name', 'Leyla Hasanova');

        $this->assertNotSame($first->json('email'), $second->json('email'));
    }

    public function test_store_keeps_provided_name_email_and_password(): void
    {
        $response = $this->postJson('/api/users', [
            'name' => 'Existing Format Member',
            'email' => 'existing-format@example.com',
            'password' => 'my-secure-password',
            'position' => 'Engineer',
        ])
            ->assertCreated()
            ->assertJsonPath('name', 'Existing Format Member')
            ->assertJsonPath('email', 'existing-format@example.com')
            ->assertJsonPath('position', 'Engineer');

        $user = User::query()->findOrFail($response->json('id'));

        $this->assertTrue(Hash::check('my-secure-password', $user->password));
    }
}
