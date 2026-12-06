<?php

namespace App\Http\Middleware;

use App\Exceptions\ProblemException;
use App\Services\JwtService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only lets administrators through (alias "admin"). It must run after "auth.jwt", which sets the user of the
 * request with the role claim of the token; without that user the answer is 403.
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->role !== JwtService::ROLE_ADMIN) {
            throw new ProblemException(403, 'Acesso negado', 'Esta operação requer permissões de administrador.');
        }

        return $next($request);
    }
}
