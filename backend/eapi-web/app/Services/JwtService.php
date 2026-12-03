<?php

namespace App\Services;

use App\Exceptions\ProblemException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use RuntimeException;
use Throwable;

/**
 * Issues and validates the access tokens (HS256) of POST /auth/tokens.
 * Claims: sub = user id, role = USER or ADMIN, iat = issued at, exp = expiry.
 *
 * The role is a copy of users.role taken when the token is issued, so a change of role only reaches
 * a session when its token expires (JWT_TTL_SECONDS). Tokens issued before the "role" claim existed,
 * or with any value other than ADMIN, are treated as USER.
 */
class JwtService
{
    public const ROLE_USER = 'USER';

    public const ROLE_ADMIN = 'ADMIN';

    private const ALGORITHM = 'HS256';

    /**
     * @return array{token: string, expiresIn: int}
     */
    public function issue(string $userId, string $role = self::ROLE_USER): array
    {
        $ttl = (int) config('jwt.ttl');
        $now = time();

        $token = JWT::encode([
            'sub' => $userId,
            'role' => $role === self::ROLE_ADMIN ? self::ROLE_ADMIN : self::ROLE_USER,
            'iat' => $now,
            'exp' => $now + $ttl,
        ], $this->secret(), self::ALGORITHM);

        return ['token' => $token, 'expiresIn' => $ttl];
    }

    /**
     * Validates the signature and expiry and returns the user id (claim "sub").
     *
     * @throws ProblemException 401 if the token is invalid or expired
     */
    public function userIdFrom(string $token): string
    {
        return $this->claimsFrom($token)['userId'];
    }

    /**
     * Validates the signature and expiry and returns the user id (claim "sub") and the role (claim "role").
     * The algorithm is fixed to HS256, so tokens with another algorithm (e.g. "none") are refused.
     *
     * @return array{userId: string, role: string}
     *
     * @throws ProblemException 401 if the token is invalid or expired
     */
    public function claimsFrom(string $token): array
    {
        $secret = $this->secret();

        try {
            $claims = JWT::decode($token, new Key($secret, self::ALGORITHM));
        } catch (Throwable) {
            // Malformed, wrong signature, expired... the browser gets the same answer for all of them.
            throw $this->invalidToken();
        }

        if (! isset($claims->sub) || ! is_string($claims->sub) || $claims->sub === '') {
            throw $this->invalidToken();
        }

        return [
            'userId' => $claims->sub,
            'role' => ($claims->role ?? null) === self::ROLE_ADMIN ? self::ROLE_ADMIN : self::ROLE_USER,
        ];
    }

    private function secret(): string
    {
        $secret = config('jwt.secret');

        if (! is_string($secret) || $secret === '') {
            // A configuration error, not caused by the user: it becomes a generic 500 and is logged.
            throw new RuntimeException('JWT_SECRET is not set.');
        }

        return $secret;
    }

    private function invalidToken(): ProblemException
    {
        return new ProblemException(401, 'Não autenticado', 'Token ausente ou inválido.');
    }
}
