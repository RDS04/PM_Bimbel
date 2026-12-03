<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsAdmin
{
    /**
     * Handle an incoming request. Only allow authenticated Admin/Master users.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if (!$user || !$user->isAdmin()) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'Akses ditolak. Khusus Admin.'], 403);
            }

            return redirect()->route('login')->with('error', 'Akses ditolak. Halaman khusus Admin.');
        }

        return $next($request);
    }
}
