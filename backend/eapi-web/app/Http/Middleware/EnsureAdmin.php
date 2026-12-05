<?php

namespace App\Http\Middleware;

use App\Exceptions\ProblemException;
use App\Services\JwtService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only lets administrators through (alias "admin"). It must run after "auth.jwt", which puts the
 * role claim of the token in $request->attributes->get('role'); without that attribute the answer is 403.
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->attributes->get('role') !== JwtService::ROLE_ADMIN) {
            throw new ProblemException(403, 'Acesso negado', 'Esta operação requer permissões de administrador.');
        }

        return $next($request);
    }
}
