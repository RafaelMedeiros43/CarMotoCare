<?php

namespace Tests\Feature;

use App\Services\JwtService;
use Tests\TestCase;

/**
 * Autorização do canal WebSocket (docs/api/eapi-web.yaml): POST /broadcasting/auth, chamado pelo laravel-echo
 * antes de subscrever private-users.{userId}. Só o dono do canal (o utilizador do JWT) recebe a assinatura.
 */
class BroadcastAuthTest extends TestCase
{
    private const USER_ID = '0b6f3a3e-6a3c-4d57-9c1b-2f1f0d6f7a11';

    private const OTHER_USER_ID = '7d2c9e41-5b8a-4f3d-a6e0-1c4b8f2d9a35';

    private const SOCKET_ID = '123456.7890123';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'jwt.secret' => 'test-secret-with-more-than-32-characters!',
            'jwt.ttl' => 3600,
        ]);
    }

    private function bearer(): array
    {
        return ['Authorization' => 'Bearer '.app(JwtService::class)->issue(self::USER_ID)['token']];
    }

    /** Pedido como o do laravel-echo: formulário com socket_id e channel_name. */
    private function authorize(string $userId, array $headers = [])
    {
        return $this->post('/broadcasting/auth', [
            'socket_id' => self::SOCKET_ID,
            'channel_name' => "private-users.{$userId}",
        ], $headers + ['Accept' => 'application/json']);
    }

    public function test_requires_a_valid_token(): void
    {
        $this->authorize(self::USER_ID)
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/problem+json');

        $this->authorize(self::USER_ID, ['Authorization' => 'Bearer not-a-token'])->assertUnauthorized();
    }

    public function test_signs_the_channel_of_the_user_of_the_token(): void
    {
        // Assinatura do protocolo Pusher, que o Reverb confirma: HMAC-SHA256 de "socket_id:canal" com o segredo.
        $key = config('broadcasting.connections.reverb.key');
        $secret = config('broadcasting.connections.reverb.secret');
        $signature = hash_hmac('sha256', self::SOCKET_ID.':private-users.'.self::USER_ID, $secret);

        $this->authorize(self::USER_ID, $this->bearer())
            ->assertOk()
            ->assertExactJson(['auth' => "{$key}:{$signature}"]);
    }

    public function test_refuses_the_channel_of_another_user(): void
    {
        $this->authorize(self::OTHER_USER_ID, $this->bearer())
            ->assertForbidden()
            ->assertHeader('Content-Type', 'application/problem+json');
    }
}
