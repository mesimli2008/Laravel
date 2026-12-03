<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\User; // Import User for the deletion permission check.
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProjectController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Project::query()->withCount('tasks')->paginate(20));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);

        return response()->json(Project::query()->create($validated), 201);
    }

    public function show(Project $project): JsonResponse
    {
        return response()->json($project->load('tasks.user'));
    }

    public function destroy(Request $request, Project $project): Response // Enforce Team Lead permission again before deleting.
    {
        $user = $request->user() ?? User::query()->find($request->header('X-User-Id') ?? $request->input('user_id')); // Resolve the signed-in or supplied user.

        if ($user === null || strtolower(trim($user->position ?? '')) !== 'team lead') { // Deny users without the Team Lead role.
            return response()->json(['message' => 'Silmə əməliyyatı yalnız Team Lead üçün icazəlidir'], 403); // Return the Team Lead-only error.
        }

        $project->delete();

        return response()->noContent();
    }
}
