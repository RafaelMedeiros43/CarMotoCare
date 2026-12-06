<?php

namespace App\Http\Middleware;

use App\Exceptions\ProblemException;
use App\Services\JwtService;
use Closure;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires "Authorization: Bearer <jwt>". On success the user id from the token is available as
 * $request->user()->id; it is the only source of the user id (never the body or URL), and it is what the EAPI
 * sends to the SAPIs as X-User-Id (also used by the broadcast channel authorization). The role claim is available
 * as $request->attributes->get('role') (USER or ADMIN) and is checked by the "admin" middleware.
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

        $request->attributes->set('role', $claims['role']);

        // The user of the request. There is no user table in the EAPI, so it is just the id from the token.
        // Controllers and the channel authorization (POST /broadcasting/auth) read it with $request->user()->id.
        $request->setUserResolver(fn () => new GenericUser(['id' => $claims['userId']]));

        return $next($request);
    }
}
