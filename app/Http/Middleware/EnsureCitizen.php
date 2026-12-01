<?php

namespace App\Http\Middleware;

use App\Models\Citizen;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureCitizen
{
    public function handle(Request $request, Closure $next): Response
    {
        $citizen = $request->user();

        if (
            !($citizen instanceof Citizen) ||
            !($citizen->currentAccessToken() instanceof PersonalAccessToken) ||
            !$citizen->tokenCan('citizen')
        ) {
            return response()->json([
                'success' => false,
                'message' => 'No tiene autorización para acceder a este recurso.',
            ], 403);
        }

        return $next($request);
    }
}