<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** For things every staff member may do for their own account, whatever their role. */
class EnsureStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) $request->user()?->isStaff(), 403, 'You do not have permission to perform this action.');

        return $next($request);
    }
}
