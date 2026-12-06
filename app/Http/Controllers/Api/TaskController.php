<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity; // Create status history through the Activity model.
use App\Models\Project; // Find a fallback project for activity history.
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TaskController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', 'nullable', 'string', 'max:255'],
            'priority' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sort_deadline' => ['sometimes', 'nullable', 'string'],
            'deadline_sort' => ['sometimes', 'nullable', 'string'], // Validate the alternate deadline sort name.
            'sort' => ['sometimes', 'nullable', 'string'], // Validate the generic sort name.
            'user_id' => ['sometimes', 'integer', 'exists:users,id'], // Accept only an existing worker ID.
        ]);

        $user = $request->user();
        $query = Task::with(['user', 'assignee', 'project', 'creator']); // Load task relations with the query.

        if ($user->role !== 'team_lead') {
            $query->where('user_id', $user->id);
        }

        if (isset($validated['user_id'])) { // Apply the worker filter when provided.
            $query->where('user_id', $request->input('user_id')); // Restrict tasks to the selected worker in MySQL.
        }

        $search = trim($request->input('search', '')); // Trim spaces from the task title search.
        if ($search !== '') { // Search only when the trimmed value is not empty.
            $query->where('title', 'LIKE', '%'.$search.'%'); // Filter task titles in MySQL.
        }

        if (! empty($validated['status'])) { // Apply status filters when provided.
            $statuses = array_filter(array_map('trim', explode(',', $validated['status']))); // Split statuses and trim spaces.
            $normalizedStatuses = []; // Prepare database spellings for each status.
            foreach ($statuses as $status) { // Normalize each requested status.
                $normalizedStatus = strtolower(str_replace([' ', '-'], '', $status)); // Lowercase and ignore spaces or hyphens.
                $normalizedStatuses = array_merge($normalizedStatuses, match ($normalizedStatus) { // Add every stored spelling.
                    'todo' => ['To Do', 'todo', 'To do'], // Match common To Do spellings.
                    'inprogress' => ['In Progress', 'In progress', 'in-progress'], // Match common In Progress spellings.
                    'done' => ['Done', 'done'], // Match common Done spellings.
                    default => [$status], // Keep other statuses as supplied.
                });
            }
            $query->whereIn('status', array_unique($normalizedStatuses)); // Filter all matching status spellings in MySQL.
        }

        if (! empty($validated['priority'])) { // Apply priority filters when provided.
            $priorities = array_filter(array_map('trim', explode(',', $validated['priority']))); // Split priorities and trim spaces.
            $normalizedPriorities = []; // Prepare database spellings for each priority.
            foreach ($priorities as $priority) { // Normalize each requested priority.
                $normalizedPriority = strtolower($priority); // Compare priority names in lowercase.
                $normalizedPriorities = array_merge($normalizedPriorities, match ($normalizedPriority) { // Add canonical and lowercase spellings.
                    'high' => ['High', 'high'], // Match both High spellings.
                    'medium' => ['Medium', 'medium'], // Match both Medium spellings.
                    'low' => ['Low', 'low'], // Match both Low spellings.
                    default => [$priority], // Keep other priorities as supplied.
                });
            }
            $query->whereIn('priority', array_unique($normalizedPriorities)); // Filter all matching priority spellings in MySQL.
        }

        $sort = $request->input('sort_deadline') ?? $request->input('deadline_sort') ?? $request->input('sort'); // Read the first available sort parameter.
        $sort = is_string($sort) ? strtolower(trim($sort)) : null; // Normalize the sort direction.

        if (in_array($sort, ['asc', 'nearest', 'closest'], true)) { // Handle nearest-date aliases.
            $query->orderByRaw('due_date IS NULL, due_date ASC'); // Sort nearest dates first and null dates last.
        } elseif (in_array($sort, ['desc', 'farthest', 'latest'], true)) { // Handle farthest-date aliases.
            $query->orderByRaw('due_date IS NULL, due_date DESC'); // Sort farthest dates first and null dates last.
        } else { // Use the default when no recognized direction is provided.
            $query->latest(); // Show newest tasks first.
        }

        $tasks = $query->get(); // Fetch filtered results from the database.

        return response()->json($tasks); // Return the tasks as JSON.
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->normalizeTaskValues($request);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'priority' => ['required', 'string', Rule::in(['Low', 'Medium', 'High'])],
            'status' => 'nullable|string|max:50',
            'due_date' => ['required', 'date'],
            'user_id' => $user->role === 'team_lead'
                ? ['required_without_all:user_name,person_name,assignee_name', 'integer', 'exists:users,id']
                : ['sometimes', 'integer', 'exists:users,id'],
            'user_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'person_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'assignee_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
        ]);

        if (! array_key_exists('status', $validated)) {
            $validated['status'] = 'To Do';
        }

        if ($user->role === 'team_lead') {
            $this->assignUserFromName($validated);
        } else {
            unset($validated['user_name'], $validated['person_name'], $validated['assignee_name']);
            $validated['user_id'] = $validated['user_id'] ?? $user->id;
        }

        $validated['created_by'] = $user->id;
        $validated['created_by_name'] = $user->name;
        $task = Task::query()->create($validated); // Persist the new task before updating its owner's lifetime count.
        User::where('id', $task->user_id)->increment('all_time_tasks'); // Count this creation without tying the value to deletion.
        $task->load(['user', 'assignee', 'project', 'creator']); // Load related users after incrementing the owner's task count.

        return response()->json($task, 201);
    }

    public function show(Request $request, Task $task): JsonResponse
    {
        $user = $request->user();

        if ($user->role !== 'team_lead' && (int) $task->user_id !== (int) $user->id) {
            abort(404);
        }

        return response()->json($task->load(['user', 'assignee', 'project', 'creator']));
    }

    public function update(Request $request, int|string $id): JsonResponse // Accept the task ID from the API route.
    { // Begin processing the task update.
        $task = Task::findOrFail($id); // Load the requested task or return a not found response.
        $oldStatus = strtolower(trim((string) $task->status)); // Normalize the stored status for comparison.
        $newStatus = strtolower(trim((string) $request->input('status'))); // Normalize the submitted status for comparison.
        $actingUser = $request->user();
        $activityActor = $actingUser;
        $authorName = $actingUser ? $actingUser->name : ($request->input('author') ?? 'İstifadəçi'); // Use the supplied author name when no user record is found.
        $isTeamLead = $actingUser !== null && $actingUser->role === 'team_lead';
        $isOwner = $actingUser !== null && (int) $task->user_id === (int) $actingUser->id;
        $rules = [ // Define all fields that a Team Lead may update.
            'title' => ['sometimes', 'required', 'string', 'max:255'], // Validate an optional title.
            'priority' => ['sometimes', 'required', 'string', Rule::in(['Low', 'Medium', 'High'])], // Validate an optional priority.
            'status' => ['sometimes', 'nullable', 'string', 'max:50'], // Validate an optional status.
            'due_date' => ['sometimes', 'required', 'date'], // Validate an optional due date.
            'user_id' => ['sometimes', 'required', 'integer', 'exists:users,id'], // Validate an optional task owner.
            'project_id' => ['sometimes', 'nullable', 'integer', 'exists:projects,id'], // Validate a project supplied for an unassigned task.
            'note' => ['sometimes', 'nullable', 'string'], // Accept an optional note string.
            'attachments' => ['sometimes', 'nullable', 'array'], // Accept an optional attachments array.
            'is_notification_read' => ['sometimes', 'boolean'], // Validate an optional notification flag.
        ]; // Finish defining update validation rules.

        if (! $isTeamLead && $isOwner) { // Allow owners to update their permitted task fields.
            $rules = array_intersect_key($rules, array_flip(['status', 'note', 'attachments', 'is_notification_read'])); // Keep owner-editable fields only.
        } elseif (! $isTeamLead) { // Restrict users who do not own the task.
            $rules = array_intersect_key($rules, array_flip(['note', 'attachments'])); // Allow notes and files only.
        } // Finish applying role-based field rules.

        $validated = $request->validate($rules); // Validate only fields this user may update.
        $this->assignUserFromName($validated); // Resolve any accepted owner name alias.
        $statusWasAllowed = array_key_exists('status', $validated); // Track whether role rules permit status changes.
        $taskFields = $validated; // Prepare validated scalar fields for the model save.
        unset($taskFields['note'], $taskFields['attachments']); // Keep JSON fields out of Eloquent cast writes.

        $task->fill($taskFields); // Apply validated task fields before saving.
        if ($request->has('status') && $statusWasAllowed) { // Update status only when this user may change it.
            $task->status = trim((string) $request->input('status')); // Store the trimmed requested status.
        } // Finish applying the status field.
        $task->save(); // Save task fields before writing optional JSON and activity data.

        if ($request->has('note') || $request->has('attachments')) { // Save when note or attachments are present.
            $notes = is_array($task->notes) ? $task->notes : (json_decode((string) $task->notes, true) ?? []); // Read existing notes from the model.
            array_unshift($notes, [ // Place the newest post first.
                'text' => (string) ($request->input('note') ?? ''), // Keep the note as text.
                'attachments' => is_array($request->input('attachments')) ? $request->input('attachments') : [], // Keep valid images in the post.
                'author' => $authorName ?? 'İstifadəçi', // Store the author or default name.
                'created_at' => now('Asia/Baku')->format('d.m.Y H:i:s'), // Record the exact Bakı timestamp.
            ]); // Finish prepending the unified post.
            $task->notes = $notes; // Update notes through the model's array cast.
            $task->save(); // Persist the unified post.
        } // Finish saving the non-empty post.

        // Keep uploaded images only in the unified notes post; do not duplicate them in attachments.

        $task->refresh(); // Reload the saved status and project values.
        if ($request->has('status') && $oldStatus !== $newStatus) { // Log submitted statuses that differ after normalization.
            $activityTime = now('Asia/Baku'); // Use Bakı local time for the activity timestamps.
            Activity::create([ // Persist the status transition through the Activity model.
                'project_id' => $task->project_id ?? Project::first()?->id, // Use the task project or the first available project.
                'task_id' => $task->id, // Associate history with the updated task.
                'user_id' => $task->user_id, // Keep the task owner as the activity user ID.
                'user_name' => $activityActor?->name ?? 'İstifadəçi', // Record the header-identified changer without trusting body identity.
                'old_status' => $oldStatus, // Save the status before this update.
                'new_status' => $newStatus, // Save the status after this update.
                'description' => ($activityActor?->name ?? 'İstifadəçi')." '{$task->title}' tapşırığının statusunu '{$oldStatus}' -> '{$newStatus}' dəyişdirdi", // Describe the header-identified changer and transition.
                'created_at' => $activityTime, // Store when the transition was recorded in Bakı time.
                'updated_at' => $activityTime, // Keep both activity timestamps in Bakı time.
            ]); // Finish creating the activity record.
        } // Finish handling status changes.

        return response()->json($task->fresh(['user', 'assignee', 'project', 'creator']), 200); // Return the refreshed task with relations.
    } // Finish processing the task update.

    // Finish updating the task.
    public function destroy(Request $request, int|string $id): JsonResponse // Enforce Team Lead permission before permanently deleting.
    {
        $user = $request->user();

        if ($user === null || $user->role !== 'team_lead') {
            return response()->json(['message' => 'Yalnız Team Lead bu əməliyyatı edə bilər'], 403);
        }

        $task = Task::findOrFail($id); // Load the task or return a not-found response.
        $task->delete(); // Permanently remove the task because the model does not use SoftDeletes.

        return response()->json(['message' => 'Deleted'], 200); // Confirm the task was deleted successfully.
    }

    public function stats(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Task::query();

        if ($user->role !== 'team_lead') {
            $query->where('user_id', $user->id);
        }

        $total = (clone $query)->count();
        $completed = (clone $query)->whereIn('status', ['Done', 'done'])->count();
        $inProgress = (clone $query)->whereIn('status', ['In Progress', 'In progress', 'in-progress'])->count();
        $pending = (clone $query)->whereIn('status', ['To Do', 'To do', 'todo'])->count();
        $overdue = (clone $query)
            ->where('due_date', '<', now())
            ->whereNotIn('status', ['Done', 'done'])
            ->count();

        return response()->json([
            'total' => $total,
            'completed' => $completed,
            'in_progress' => $inProgress,
            'pending' => $pending,
            'overdue' => $overdue,
            'total_tasks' => $total,
            'completed_tasks' => $completed,
            'in_progress_tasks' => $inProgress,
            'pending_tasks' => $pending,
            'overdue_tasks' => $overdue,
        ]);
    }

    public function markNotificationsRead(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $user = $request->user();
        $userId = $user->role === 'team_lead' ? $validated['user_id'] : $user->id;

        $updatedCount = Task::query()
            ->where('user_id', $userId)
            ->update(['is_notification_read' => true]);

        return response()->json(['updated_count' => $updatedCount]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assignUserFromName(array &$validated): void
    {
        foreach (['user_name', 'person_name', 'assignee_name'] as $nameField) {
            $name = $validated[$nameField] ?? null;

            if (is_string($name) && $name !== '') {
                $user = User::where('name', $name)->first();
                $validated['user_id'] = $user?->getKey()
                    ?? User::factory()->create([
                        'name' => $name,
                        'password' => Str::random(40),
                    ])->getKey();

                break;
            }
        }

        unset($validated['user_name'], $validated['person_name'], $validated['assignee_name']);
    }

    private function normalizeTaskValues(Request $request): void
    {
        if ($request->exists('status')) {
            $status = $request->input('status');

            if ($status === null || (is_string($status) && trim($status) === '')) {
                $request->merge(['status' => 'To Do']);
            } elseif (is_string($status)) {
                $normalizedStatus = strtolower(trim($status));

                $request->merge([
                    'status' => match ($normalizedStatus) {
                        'todo', 'to do', 'to_do' => 'To Do',
                        'in_progress', 'in progress', 'in-progress' => 'In Progress',
                        'done' => 'Done',
                        default => $status,
                    },
                ]);
            }
        }

        if ($request->exists('priority') && is_string($request->input('priority'))) {
            $priority = strtolower(trim($request->input('priority')));

            $request->merge([
                'priority' => match ($priority) {
                    'low' => 'Low',
                    'medium' => 'Medium',
                    'high' => 'High',
                    default => $request->input('priority'),
                },
            ]);
        }
    }

    /**
     * @return array<int|string, mixed>
     */
    private function decodeList(mixed $value): array // Convert stored or submitted JSON into list entries.
    {
        if (is_array($value)) { // Keep arrays supplied directly by JSON requests.
            return array_is_list($value) ? $value : [$value]; // Keep objects intact and normalize list inputs.
        }

        if (! is_string($value) || trim($value) === '') { // Treat null and empty values as no entries.
            return []; // Return an empty list when there is no data.
        }

        $decodedValue = json_decode($value, true); // Decode JSON stored in text columns or sent as a string.

        if (is_array($decodedValue)) { // Use decoded JSON arrays as entries.
            return array_is_list($decodedValue) ? $decodedValue : [$decodedValue]; // Keep decoded objects intact.
        }

        return [$value]; // Preserve plain non-JSON text as one entry.
    }
}
