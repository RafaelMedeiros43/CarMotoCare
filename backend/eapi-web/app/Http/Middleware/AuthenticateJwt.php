<?php

namespace App\Http\Middleware;

use App\Exceptions\ProblemException;
use App\Services\JwtService;
use Closure;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires "Authorization: Bearer <jwt>". On success the user of the token is $request->user(): its id is the
 * only source of the user id (never the body or URL), and it is what the EAPI sends to the SAPIs as X-User-Id (also
 * used by the broadcast channel authorization). Its role (USER or ADMIN) is checked by the "admin" middleware.
 */
class AuthenticateJwt
{
    public function __construct(private readonly JwtService $jwt) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            throw new ProblemException(401, 'Não autenticado', 'Token ausente ou inválido.');
        }

        $claims = $this->jwt->claimsFrom($token);

        // The user of the request. There is no user table in the EAPI, so it is just the id and the role from the
        // token. Controllers and the channel authorization (POST /broadcasting/auth) read $request->user()->id.
        $request->setUserResolver(fn () => new GenericUser(['id' => $claims['userId'], 'role' => $claims['role']]));

        return $next($request);
    }
}
