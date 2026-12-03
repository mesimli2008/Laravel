<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'string', 'max:255'],
            'position' => ['sometimes', 'string', 'max:255'], // Validate the worker position filter.
        ]);

        $users = User::query()
            ->select(['id', 'name', 'position', 'created_at', 'all_time_tasks']) // Include the persisted lifetime task counter.
            ->when($validated['search'] ?? null, function (Builder $query, string $search): void { // Search user names when provided.
                $query->where('name', 'LIKE', '%'.$search.'%'); // Match the name in the database.
            })
            ->when($validated['position'] ?? null, function (Builder $query, string $position): void { // Filter workers by position when provided.
                $query->where('position', $position); // Match the position in the database.
            })
            ->orderBy('name')
            ->paginate(20);

        return response()->json($users);
    }

    public function store(Request $request): JsonResponse
    {
        $firstName = $request->input('first_name', $request->input('firstName'));
        $lastName = $request->input('last_name', $request->input('lastName'));
        $name = $request->input('name');

        if (! is_string($name) || trim($name) === '') {
            $name = trim(implode(' ', array_filter(
                [$firstName, $lastName],
                fn (mixed $part): bool => is_string($part) && trim($part) !== '',
            )));
        }

        $request->merge(['name' => $name]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['sometimes', 'nullable', 'string', 'min:8'],
            'position' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $user = User::query()->create([
            'name' => $validated['name'],
            'email' => $validated['email'] ?? Str::uuid().'@example.com',
            'password' => $validated['password'] ?? 'password123',
            'position' => $validated['position'] ?? null,
        ]);

        return response()->json($user, 201);
    }

    public function show(User $user): JsonResponse
    {
        return response()->json($user);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $firstName = $request->input('first_name', $request->input('firstName'));
        $lastName = $request->input('last_name', $request->input('lastName'));
        $name = $request->input('name');

        if (! is_string($name) && ($request->exists('first_name') || $request->exists('firstName') || $request->exists('last_name') || $request->exists('lastName'))) {
            $name = trim(implode(' ', array_filter(
                [$firstName, $lastName],
                fn (mixed $part): bool => is_string($part) && trim($part) !== '',
            )));
        }

        if ($name !== null) {
            $request->merge(['name' => $name]);
        }

        $avatarRules = $request->hasFile('avatar')
            ? ['sometimes', 'nullable', 'image', 'max:10240']
            : ['sometimes', 'nullable', 'string'];

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'position' => ['sometimes', 'nullable', 'string', 'max:255'],
            'avatar' => $avatarRules,
        ]);

        if ($request->hasFile('avatar')) {
            $validated['avatar'] = $request->file('avatar')->store('avatars', 'public');
        }

        $user->update($validated);

        return response()->json($user->refresh());
    }

    public function destroy(Request $request, User $user): JsonResponse // Enforce Team Lead permission again before deleting.
    {
        $requestUser = $request->user() ?? User::query()->find($request->header('X-User-Id') ?? $request->input('user_id')); // Resolve the signed-in or supplied user.

        if ($requestUser === null || strtolower(trim($requestUser->position ?? '')) !== 'team lead') { // Deny users without the Team Lead role.
            return response()->json(['message' => 'Silmə əməliyyatı yalnız Team Lead üçün icazəlidir'], 403); // Return the Team Lead-only error.
        }

        $user->delete();

        return response()->json(['message' => 'Team member deleted successfully.']);
    }
}
