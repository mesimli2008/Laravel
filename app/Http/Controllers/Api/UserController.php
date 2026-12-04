<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\UserInvitation;
use App\Models\User;
use App\Services\BrevoEmailService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            ->select(['id', 'name', 'position', 'role', 'created_at', 'all_time_tasks']) // Include the user's role in API results.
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

    public function store(Request $request, BrevoEmailService $brevoEmailService): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:127'],
            'last_name' => ['required', 'string', 'max:127'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'position' => ['sometimes', 'nullable', 'string', 'max:255'],
            'role' => ['sometimes', Rule::in(['team_lead', 'employee'])],
            'password' => ['prohibited'],
            'password_confirmation' => ['prohibited'],
        ]);

        $role = $validated['role'] ?? 'employee';

        if ($role === 'team_lead' && $request->user()?->role !== 'team_lead') {
            return response()->json([
                'message' => 'Yalnız Team Lead yeni Team Lead əlavə edə bilər',
            ], 403);
        }

        $plainTextToken = Str::random(64);
        $now = now();

        $user = DB::transaction(function () use ($validated, $role, $plainTextToken, $now): User {
            $user = User::query()->create([
                'name' => trim($validated['first_name'].' '.$validated['last_name']),
                'email' => $validated['email'],
                'password' => Str::random(64),
                'position' => $validated['position'] ?? null,
                'role' => $role,
            ]);

            DB::table('invite_tokens')->insert([
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $plainTextToken),
                'expires_at' => $now->copy()->addMinutes(60),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $user;
        });

        $setPasswordUrl = rtrim(config('app.frontend_url'), '/').'/set-password?'.http_build_query([
            'token' => $plainTextToken,
            'email' => $user->email,
        ]);

        $mailError = $brevoEmailService->sendMailable(
            $user->email,
            new UserInvitation($user->name, $setPasswordUrl),
        );

        if ($mailError !== null) {
            return response()->json(['message' => $mailError], 502);
        }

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
        $requestUser = $request->user();

        if ($requestUser === null || $requestUser->role !== 'team_lead') {
            return response()->json(['message' => 'Yalnız Team Lead bu əməliyyatı edə bilər'], 403);
        }

        $user->delete();

        return response()->json(['message' => 'Team member deleted successfully.']);
    }
}
