<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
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
        $user = $request->user();

        if ($user === null || $user->role !== 'team_lead') {
            return response()->json(['message' => 'Yalnız Team Lead bu əməliyyatı edə bilər'], 403);
        }

        $project->delete();

        return response()->noContent();
    }
}
