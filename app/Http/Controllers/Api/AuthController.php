<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:4'],
            'position' => ['nullable', 'string', 'max:255'],
        ]);

        $position = match (true) {
            $validated['email'] === 'mesimlitunar2008@gmail.com' => 'Team Lead',
            ($validated['position'] ?? null) === 'Team Lead' => 'Team Member',
            default => $validated['position'] ?: 'Team Member',
        };

        $user = User::query()->create([
            ...$validated,
            'position' => $position,
            'password' => Hash::make($validated['password']),
        ]);

        return response()->json($user, 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->where('email', $validated['email'])->first();

        if ($user === null || ! Hash::check($validated['password'], $user->password)) {
            return response()->json(['message' => 'E-poçt və ya şifrə yanlışdır'], 401);
        }

        if ($validated['email'] === 'mesimlitunar2008@gmail.com' && $user->position !== 'Team Lead') {
            $user->position = 'Team Lead';
            $user->save();
        }

        return response()->json($user);
    }
}
