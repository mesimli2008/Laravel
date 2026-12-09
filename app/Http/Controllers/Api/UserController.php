<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\UserInvitation;
use App\Models\Invitation;
use App\Models\Task;
use App\Models\User;
use App\Services\BrevoEmailService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'string', 'max:255'],
            'position' => ['sometimes', 'string', 'max:255'], // Validate the worker position filter.
        ]);

        $users = User::query()
            ->where(function (Builder $query): void {
                $query->whereNotNull('email_verified_at')
                    ->orWhereRaw('LOWER(role) IN (?, ?)', ['team_lead', 'team lead'])
                    ->orWhereRaw('LOWER(position) = ?', ['team lead']);
            })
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
        if (! $request->user()?->isTeamLead()) {
            return response()->json([
                'message' => 'Yalnız Team Lead yeni işçi əlavə edə bilər',
            ], 403);
        }

        if (! Schema::hasTable('invitations')) {
            try {
                $migrationExitCode = Artisan::call('migrate', ['--force' => true]);
            } catch (Throwable $exception) {
                report($exception);

                return response()->json([
                    'message' => 'Invitation storage is unavailable. Please try again later.',
                ], 503);
            }

            if ($migrationExitCode !== 0 || ! Schema::hasTable('invitations')) {
                return response()->json([
                    'message' => 'Invitation storage is unavailable. Please try again later.',
                ], 503);
            }
        }

        $email = strtolower(trim((string) $request->input('email')));
        $request->merge(['email' => $email]);

        $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            return response()->json(['message' => 'This email is already registered.'], 422);
        }

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:127'],
            'last_name' => ['required', 'string', 'max:127'],
            'email' => ['required', 'email', 'max:255'],
            'position' => ['sometimes', 'nullable', 'string', 'max:255'],
            'role' => ['sometimes', Rule::in(['team_lead', 'employee'])],
            'password' => ['prohibited'],
            'password_confirmation' => ['prohibited'],
        ], [
            'email.unique' => 'This email is already registered.',
        ]);

        $role = $validated['role'] ?? 'employee';

        $name = trim($validated['first_name'].' '.$validated['last_name']);
        $plainTextToken = Str::random(64);
        $invitation = Invitation::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'position' => $validated['position'] ?? null,
                'role' => $role,
                'token' => hash('sha256', $plainTextToken),
                'expires_at' => now('UTC')->addHours(24),
            ],
        );

        $setPasswordUrl = rtrim(config('app.frontend_url'), '/').'/set-password?'.http_build_query([
            'token' => $plainTextToken,
            'email' => $email,
        ]);

        try {
            $mailError = $brevoEmailService->sendMailable(
                $email,
                new UserInvitation($name, $setPasswordUrl),
            );

            if ($mailError !== null) {
                $invitation->delete();

                return response()->json(['message' => $mailError], 502);
            }
        } catch (Throwable $exception) {
            report($exception);

            $invitation->delete();

            return response()->json(['message' => $exception->getMessage()], 502);
        }

        return response()->json([
            'message' => 'Invitation sent successfully.',
            'email' => $email,
        ], 201);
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

        if ($requestUser === null || ! $requestUser->isTeamLead()) {
            return response()->json(['message' => 'Öz hesabınızı silə bilməzsiniz'], 403);
        }

        if ($user->isTeamLead()) {
            return response()->json(['message' => 'Öz hesabınızı silə bilməzsiniz'], 403);
        }

        if ((int) auth()->id() === (int) $user->id) {
            return response()->json(['message' => 'Öz hesabınızı silə bilməzsiniz'], 403);
        }

        $activeTaskIds = Task::query()
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->pluck('id');

        $validated = $request->validate([
            'task_assignments' => [$activeTaskIds->isEmpty() ? 'sometimes' : 'required', 'array'],
            'task_assignments.*.task_id' => ['required', 'integer', 'distinct'],
            'task_assignments.*.new_user_id' => ['required', 'integer', 'exists:users,id', Rule::notIn([$user->id])],
        ], [
            'task_assignments.required' => 'Bütün tapşırıqlar aktiv işçilərə təyin edilməlidir',
            'task_assignments.*.new_user_id.required' => 'Bütün tapşırıqlar aktiv işçilərə təyin edilməlidir',
            'task_assignments.*.new_user_id.exists' => 'Bütün tapşırıqlar aktiv işçilərə təyin edilməlidir',
            'task_assignments.*.new_user_id.not_in' => 'Bütün tapşırıqlar aktiv işçilərə təyin edilməlidir',
        ]);

        $taskAssignments = collect($validated['task_assignments'] ?? []);
        $taskIds = $taskAssignments->pluck('task_id')->map(fn (mixed $taskId): int => (int) $taskId);

        if ($activeTaskIds->sort()->values()->all() !== $taskIds->sort()->values()->all()) {
            return response()->json([
                'message' => 'Bütün tapşırıqlar aktiv işçilərə təyin edilməlidir',
                'errors' => ['task_assignments' => ['Bütün tapşırıqlar aktiv işçilərə təyin edilməlidir']],
            ], 422);
        }

        $newUserIds = $taskAssignments->pluck('new_user_id')->unique();

        if (User::query()->whereIn('id', $newUserIds)->whereNull('email_verified_at')->exists()) {
            return response()->json([
                'message' => 'Bütün tapşırıqlar aktiv işçilərə təyin edilməlidir',
                'errors' => ['task_assignments' => ['Bütün tapşırıqlar aktiv işçilərə təyin edilməlidir']],
            ], 422);
        }

        DB::transaction(function () use ($taskAssignments, $user): void {
            foreach ($taskAssignments as $assignment) {
                Task::query()
                    ->where('user_id', $user->id)
                    ->where('id', $assignment['task_id'])
                    ->whereNull('deleted_at')
                    ->update(['user_id' => $assignment['new_user_id']]);
            }

            $user->delete();
        });

        return response()->json(['message' => 'Team member deleted successfully.']);
    }
}
