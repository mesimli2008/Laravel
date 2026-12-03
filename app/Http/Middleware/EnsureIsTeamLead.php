<?php

namespace App\Http\Middleware;

use App\Models\User; // Import User for the supplied identity lookup.
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureIsTeamLead
{
    public function handle(Request $request, Closure $next): Response // Verify Team Lead permission before continuing.
    {
        $user = $request->user() ?? User::query()->find($request->header('X-User-Id') ?? $request->input('user_id')); // Resolve the signed-in or supplied user.

        if ($user === null || strtolower(trim($user->position ?? '')) !== 'team lead') { // Deny missing users and non-leads.
            return response()->json(['message' => 'Silmə əməliyyatı yalnız Team Lead üçün icazəlidir'], 403); // Return the Team Lead-only error.
        }

        return $next($request); // Continue to the controller for Team Leads.
    }
}
