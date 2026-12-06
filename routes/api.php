<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\UserController;
use App\Models\Activity; // Return activity history across every project.
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request): JsonResponse {
    return response()->json($request->user());
})->middleware('auth.token');

Route::apiResource('products', ProductController::class);
Route::get('positions', function (): JsonResponse {
    return response()->json([
        'Frontend Developer',
        'Backend Developer',
        'UI/UX Designer',
        'QA Engineer',
        'Product Manager',
    ]);
});
Route::post('notifications/mark-read', [TaskController::class, 'markNotificationsRead'])->middleware('auth.token');
Route::get('tasks/stats', [TaskController::class, 'stats'])->middleware('auth.token');
Route::apiResource('tasks', TaskController::class)->except(['destroy'])->middleware('auth.token'); // Keep task routes except protected deletion.
Route::delete('tasks/{task}', [TaskController::class, 'destroy'])->middleware(['auth.token', 'team.lead']); // Allow only authenticated Team Leads to delete tasks.
Route::apiResource('projects', ProjectController::class)->only(['index', 'store', 'show'])->middleware('auth.token'); // Register authenticated project routes except protected deletion.
Route::delete('projects/{project}', [ProjectController::class, 'destroy'])->middleware(['auth.token', 'team.lead']); // Allow only authenticated Team Leads to delete projects.
Route::get('activities', function (): JsonResponse { // Provide a project-independent activity feed.
    return response()->json(Activity::latest()->get()); // Return activity records from all projects, newest first.
});
Route::get('projects/{project}/activities', function (Request $request, int $project): JsonResponse { // Keep the existing URL while returning the activity feed.
    $user = $request->user(); // Read the authenticated user's role and identity.
    $activities = Activity::query()->latest(); // Keep activity records newest first.

    if ($user->role !== 'team_lead') { // Limit regular workers to their assigned tasks' activity.
        $activities->where('user_id', $user->id); // Activity user_id stores the task's assignee.
    }

    return response()->json($activities->get()); // Return all activities for leads, or the worker's own.
})->middleware('auth.token');
Route::apiResource('users', UserController::class)->except(['destroy', 'store']); // Keep user routes except protected creation and deletion.
Route::post('users', [UserController::class, 'store'])->middleware('auth.token');
Route::delete('users/{user}', [UserController::class, 'destroy'])->middleware(['auth.token', 'team.lead']); // Allow only authenticated Team Leads to delete users.
Route::middleware('throttle:6,1')->group(function (): void {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login']);
    Route::post('set-password', [AuthController::class, 'setPassword']);
    Route::post('verify-otp', [AuthController::class, 'verifyOtp']);
    Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('reset-password', [AuthController::class, 'resetPassword']);
});
