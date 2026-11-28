<?php

namespace Tests\Feature;

use App\Services\JwtService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Estado do OBD na EAPI (docs/api/eapi-web.yaml): GET /vehicles/{vehicleId}/obd-state, que lê
 * GET /vehicles/{vehicleId}/readings/latest da sapi-vehicles. A sapi-vehicles é simulada.
 */
class ObdStateTest extends TestCase
{
    private const URL = 'http://sapi-vehicles.test';

    private const USER_ID = '0b6f3a3e-6a3c-4d57-9c1b-2f1f0d6f7a11';

    private const VEHICLE_ID = '5d1d7b0e-3f4a-4a52-9a07-0a4c9b7d1c22';

    private const STATE = [
        'vehicleId' => self::VEHICLE_ID,
        'deviceId' => 'OBD-7F3A-0001',
        'readAt' => '2026-11-25T09:59:55Z',
        'km' => 60010,
        'oilTemp' => 89.5,
        'gps' => ['latitude' => 37.7417, 'longitude' => -25.671],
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

    private function path(string $vehicleId = self::VEHICLE_ID): string
    {
        return "/vehicles/{$vehicleId}/obd-state";
    }

    private function fakeSapi(mixed $body, int $status): void
    {
        Http::fake([self::URL.'/vehicles/'.self::VEHICLE_ID.'/readings/latest' => Http::response($body, $status)]);
    }

    public function test_requires_a_valid_token(): void
    {
        Http::fake();

        $this->getJson($this->path())->assertUnauthorized();
        $this->getJson($this->path(), ['Authorization' => 'Bearer not-a-token'])->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_an_id_that_is_not_a_uuid_is_404_without_calling_the_sapi(): void
    {
        $this->fakeSapi(self::STATE, 200);

        // Um id válido funciona: assim o 404 seguinte não vem de a rota não existir.
        $this->getJson($this->path(), $this->bearer())->assertOk();
        $this->getJson($this->path('not-a-uuid'), $this->bearer())->assertNotFound();

        Http::assertSentCount(1);
    }

    public function test_returns_the_state_of_the_sapi_with_only_the_contract_fields(): void
    {
        $sapi = ['secret' => 'x', 'gps' => self::STATE['gps'] + ['altitude' => 30]] + self::STATE;
        $this->fakeSapi($sapi, 200);

        // O X-User-Id do browser é ignorado: o utilizador vem sempre do token.
        $this->getJson($this->path(), $this->bearer() + ['X-User-Id' => '11111111-1111-4111-8111-111111111111'])
            ->assertOk()
            ->assertExactJson(self::STATE);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && $r->url() === self::URL.'/vehicles/'.self::VEHICLE_ID.'/readings/latest'
            && $r->header('X-User-Id') === [self::USER_ID]);
    }

    public function test_keeps_the_nulls_of_a_vehicle_without_readings(): void
    {
        // Emparelhado e sem leituras: o frontend mostra "à espera de leituras" porque o deviceId vem preenchido.
        $empty = ['vehicleId' => self::VEHICLE_ID, 'deviceId' => 'OBD-7F3A-0001', 'readAt' => null, 'km' => null, 'oilTemp' => null, 'gps' => null];
        $this->fakeSapi($empty, 200);

        $this->getJson($this->path(), $this->bearer())->assertOk()->assertExactJson($empty);
    }

    public function test_passes_the_404_of_the_sapi(): void
    {
        // Veículo inexistente ou de outro utilizador: a SAPI responde 404.
        $this->fakeSapi(['type' => 'about:blank', 'title' => 'Não encontrado', 'status' => 404, 'detail' => 'Resposta da sapi-vehicles.'], 404);

        $this->getJson($this->path(), $this->bearer())
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('detail', 'Resposta da sapi-vehicles.');
    }

    public function test_a_sapi_error_returns_502_and_hides_the_details(): void
    {
        $this->fakeSapi('SQLSTATE secret', 500);

        $response = $this->getJson($this->path(), $this->bearer())
            ->assertStatus(502)
            ->assertHeader('Content-Type', 'application/problem+json');

        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
    }

    public function test_sapi_unreachable_returns_502(): void
    {
        Http::fake([self::URL.'/vehicles/'.self::VEHICLE_ID.'/readings/latest' => Http::failedConnection()]);

        $this->getJson($this->path(), $this->bearer())->assertStatus(502);
    }
}
