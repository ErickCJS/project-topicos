<?php

namespace App\\Http\\Middleware;

use Closure;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Str;
use Symfony\\Component\\HttpFoundation\\Response;

class AssignProgrammingRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = (string) Str::uuid();
        $request->attributes->set('programming_request_id', $requestId);

        try {
            $response = $next($request);
        } catch (\\Throwable $exception) {
            // The exception handler uses the same ID when creating the JSON error response.
            throw $exception;
        }

        $response->headers->set('X-Request-ID', $requestId);

        return $response;
    }
}