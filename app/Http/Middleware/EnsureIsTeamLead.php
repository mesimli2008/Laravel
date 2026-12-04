<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureIsTeamLead
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $user->role !== 'team_lead') {
            return response()->json(['message' => 'Yalnız Team Lead bu əməliyyatı edə bilər'], 403);
        }

        return $next($request);
    }
}
