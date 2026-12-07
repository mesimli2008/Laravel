<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProjectController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $projects = Project::query()->with('creator');
        $isTeamLead = $user->isTeamLead();

        if (! $isTeamLead) {
            $projects->withCount(['tasks' => function (Builder $query) use ($user): void {
                $query->where('user_id', $user->id);
            }]);
        } else {
            $projects->withCount('tasks');
        }

        return response()->json($projects->get());
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->isTeamLead()) {
            return response()->json(['message' => 'Yalnız Team Lead bu əməliyyatı edə bilər'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);

        $validated['created_by'] = $user->id;
        $validated['created_by_name'] = $user->name;

        $project = Project::query()->create($validated);

        return response()->json($project->load('creator'), 201);
    }

    public function show(Request $request, Project $project): JsonResponse
    {
        $user = $request->user();

        if (! $user->isTeamLead()) {
            $project->load(['creator', 'tasks' => function (Builder $query) use ($user): void {
                $query->where('user_id', $user->id);
            }, 'tasks.user']);

            if ($project->tasks->isEmpty()) {
                abort(404);
            }

            return response()->json($project);
        }

        return response()->json($project->load(['creator', 'tasks.user']));
    }

    public function destroy(Request $request, Project $project): Response // Enforce Team Lead permission again before deleting.
    {
        $user = $request->user();

        if ($user === null || ! $user->isTeamLead()) {
            return response()->json(['message' => 'Yalnız Team Lead bu əməliyyatı edə bilər'], 403);
        }

        $project->delete();

        return response()->noContent();
    }
}
