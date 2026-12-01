<?php

namespace Tests\Feature;

use App\Services\JwtService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Alertas na EAPI (docs/api/eapi-web.yaml): GET /alerts, de todos os veículos do utilizador, sem filtros no
 * servidor. A sapi-vehicles é simulada.
 */
class AlertsTest extends TestCase
{
    private const URL = 'http://sapi-vehicles.test';

    private const USER_ID = '0b6f3a3e-6a3c-4d57-9c1b-2f1f0d6f7a11';

    /** Um alerta aberto de uma peça, com os campos do contrato da EAPI. */
    private const PART_ALERT = [
        'id' => 'c1e8b3f0-5d2a-4e7b-9a14-2f6d8c0b7e95',
        'vehicleId' => '5d1d7b0e-3f4a-4a52-9a07-0a4c9b7d1c22',
        'type' => 'MANUTENCAO',
        'trigger' => 'KM',
        'status' => 'ABERTO',
        'title' => 'Óleo e filtro de óleo',
        'partId' => '5a0d9c3e-7b21-4f68-8e4a-1c9b6d2f0a77',
        'deadlineId' => null,
        'dueDate' => null,
        'targetKm' => 65000,
        'kmRemaining' => 900,
        'createdAt' => '2026-11-25T10:00:00Z',
        'closedAt' => null,
    ];

    /** Um alerta fechado de um prazo. */
    private const DEADLINE_ALERT = [
        'id' => '9f2b1c4d-6e8a-4b3c-a1d5-7c0e9f8a2b64',
        'vehicleId' => '5d1d7b0e-3f4a-4a52-9a07-0a4c9b7d1c22',
        'type' => 'IUC',
        'trigger' => 'DATA',
        'status' => 'FECHADO',
        'title' => 'IUC',
        'partId' => null,
        'deadlineId' => '3e7a9c1b-2d4f-4a6e-8b0c-5f1d3a7e9c20',
        'dueDate' => '2026-11-01',
        'targetKm' => null,
        'kmRemaining' => null,
        'createdAt' => '2026-10-01T08:00:00Z',
        'closedAt' => '2026-10-20T15:30:00Z',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.sapi_vehicles.url' => self::URL,
            'jwt.secret' => 'test-secret-with-more-than-32-characters!',
            'jwt.ttl' => 3600,
        ]);
    }

    private function bearer(): array
    {
        return ['Authorization' => 'Bearer '.app(JwtService::class)->issue(self::USER_ID)['token']];
    }

    private function fakeSapi(mixed $body, int $status = 200): void
    {
        Http::fake([self::URL.'/alerts*' => Http::response($body, $status)]);
    }

    public function test_requires_a_valid_token(): void
    {
        Http::fake();

        $this->getJson('/alerts')->assertUnauthorized();
        $this->getJson('/alerts', ['Authorization' => 'Bearer not-a-token'])->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_returns_the_alerts_of_the_sapi_in_order_with_only_the_contract_fields(): void
    {
        $extra = ['userId' => self::USER_ID, 'secret' => 'x'];
        $this->fakeSapi([self::PART_ALERT + $extra, self::DEADLINE_ALERT + $extra]);

        // O X-User-Id e os filtros do browser são ignorados: o utilizador vem do token e não há filtros.
        $this->getJson(
            '/alerts?vehicleId=11111111-1111-4111-8111-111111111111&status=ABERTO',
            $this->bearer() + ['X-User-Id' => '11111111-1111-4111-8111-111111111111'],
        )
            ->assertOk()
            ->assertExactJson([self::PART_ALERT, self::DEADLINE_ALERT]);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && $r->url() === self::URL.'/alerts'
            && $r->header('X-User-Id') === [self::USER_ID]);
    }

    public function test_is_an_empty_list_without_alerts(): void
    {
        $this->fakeSapi([]);

        $this->getJson('/alerts', $this->bearer())->assertOk()->assertExactJson([]);
    }

    public function test_a_sapi_error_returns_502_and_hides_the_details(): void
    {
        $this->fakeSapi('SQLSTATE secret', 500);

        $response = $this->getJson('/alerts', $this->bearer())
            ->assertStatus(502)
            ->assertHeader('Content-Type', 'application/problem+json');

        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
    }

    public function test_sapi_unreachable_returns_502(): void
    {
        Http::fake([self::URL.'/alerts*' => Http::failedConnection()]);

        $this->getJson('/alerts', $this->bearer())->assertStatus(502);
    }
}
