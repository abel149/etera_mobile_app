<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DenyEmployee
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->role === 'employee') {
            return response()->json([
                'success' => false,
                'message' => 'Only the main account can access this.',
            ], 403);
        }

        return $next($request);
    }
}
