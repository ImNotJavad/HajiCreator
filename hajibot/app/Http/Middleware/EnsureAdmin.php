<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->isAdmin() || $user->is_banned || $user->isTempBanned()) {
            abort(403, 'دسترسی فقط برای ادمین مجاز است.');
        }

        return $next($request);
    }
}
