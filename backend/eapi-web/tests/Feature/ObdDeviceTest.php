<?php

namespace Tests\Feature;

use App\Services\JwtService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Emparelhamento do OBD na EAPI (docs/api/eapi-web.yaml): PUT, GET e DELETE /vehicles/{vehicleId}/obd-device.
 * A sapi-vehicles é simulada.
 */
class ObdDeviceTest extends TestCase
{
    private const URL = 'http://sapi-vehicles.test';

    private const USER_ID = '0b6f3a3e-6a3c-4d57-9c1b-2f1f0d6f7a11';

    private const VEHICLE_ID = '5d1d7b0e-3f4a-4a52-9a07-0a4c9b7d1c22';

    private const OTHER_USER_ID = '11111111-1111-4111-8111-111111111111';

    private const DEVICE = [
        'deviceId' => 'OBD-7F3A-0001',
        'name' => 'OBD do Golf',
        'vehicleId' => self::VEHICLE_ID,
        'pairedAt' => '2026-11-06T10:48:00Z',
        'lastReadingAt' => null,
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
        return "/vehicles/{$vehicleId}/obd-device";
    }

    private function sapiProblem(int $status, string $title, string $detail): array
    {
        return ['type' => 'about:blank', 'title' => $title, 'status' => $status, 'detail' => $detail];
    }

    private function fakeSapi(mixed $body, int $status): void
    {
        Http::fake([self::URL.$this->path() => Http::response($body, $status)]);
    }

    /** Calls the endpoint with one of the three methods (PUT with a valid body). */
    private function callMethod(string $method, string $path, array $headers): TestResponse
    {
        return match ($method) {
            'PUT' => $this->putJson($path, ['deviceId' => self::DEVICE['deviceId']], $headers),
            'GET' => $this->getJson($path, $headers),
            'DELETE' => $this->deleteJson($path, [], $headers),
        };
    }

    public function test_requires_a_valid_token(): void
    {
        Http::fake();

        foreach (['PUT', 'GET', 'DELETE'] as $method) {
            $this->callMethod($method, $this->path(), [])->assertUnauthorized();
            $this->callMethod($method, $this->path(), ['Authorization' => 'Bearer not-a-token'])->assertUnauthorized();
        }

        Http::assertNothingSent();
    }

    public function test_an_id_that_is_not_a_uuid_is_404_without_calling_the_sapi(): void
    {
        foreach (['PUT' => 200, 'GET' => 200, 'DELETE' => 204] as $method => $status) {
            Http::fake([self::URL.$this->path() => Http::response($status === 204 ? '' : self::DEVICE, $status)]);

            // A valid id works: so the 404 below does not come from the route being missing.
            $this->callMethod($method, $this->path(), $this->bearer())->assertStatus($status);
            $this->callMethod($method, $this->path('not-a-uuid'), $this->bearer())->assertNotFound();

            Http::assertSentCount(1);
        }
    }

    public function test_a_sapi_error_returns_502_and_hides_the_details(): void
    {
        $this->fakeSapi('SQLSTATE secret', 500);

        foreach (['PUT', 'GET', 'DELETE'] as $method) {
            $response = $this->callMethod($method, $this->path(), $this->bearer())
                ->assertStatus(502)
                ->assertHeader('Content-Type', 'application/problem+json');

            $this->assertStringNotContainsString('SQLSTATE', $response->getContent(), $method);
        }
    }

    public function test_sapi_unreachable_returns_502(): void
    {
        Http::fake([self::URL.$this->path() => Http::failedConnection()]);

        foreach (['PUT', 'GET', 'DELETE'] as $method) {
            $this->callMethod($method, $this->path(), $this->bearer())->assertStatus(502);
        }
    }

    public function test_passes_the_404_of_the_sapi(): void
    {
        // Unknown vehicle, vehicle of another user or (GET and DELETE) no device: the SAPI answers 404.
        $this->fakeSapi($this->sapiProblem(404, 'Não encontrado', 'Resposta da sapi-vehicles.'), 404);

        foreach (['PUT', 'GET', 'DELETE'] as $method) {
            $this->callMethod($method, $this->path(), $this->bearer())
                ->assertNotFound()
                ->assertHeader('Content-Type', 'application/problem+json')
                ->assertJsonPath('detail', 'Resposta da sapi-vehicles.');
        }
    }

    // ---------- PUT /vehicles/{vehicleId}/obd-device ----------

    public function test_pair_forwards_the_device_with_the_user_of_the_token_and_returns_it(): void
    {
        $this->fakeSapi(self::DEVICE + ['secret' => 'x'], 200);
        $body = ['deviceId' => 'OBD-7F3A-0001', 'name' => 'OBD do Golf'];

        $this->putJson($this->path(), $body, $this->bearer() + ['X-User-Id' => self::OTHER_USER_ID])
            ->assertOk()
            ->assertExactJson(self::DEVICE);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
            && $r->url() === self::URL.$this->path()
            && $r->header('X-User-Id') === [self::USER_ID]
            && $r->data() === $body);
    }

    public function test_pair_without_a_name_or_with_null_forwards_it_as_sent(): void
    {
        $this->fakeSapi(['name' => null] + self::DEVICE, 200);

        $this->putJson($this->path(), ['deviceId' => 'OBD-7F3A-0001'], $this->bearer())
            ->assertOk()
            ->assertJsonPath('name', null);
        $this->putJson($this->path(), ['deviceId' => 'OBD-7F3A-0001', 'name' => null], $this->bearer())->assertOk();

        $sent = Http::recorded()->map(fn ($pair) => $pair[0]->data())->all();
        $this->assertSame([['deviceId' => 'OBD-7F3A-0001'], ['deviceId' => 'OBD-7F3A-0001', 'name' => null]], $sent);
    }

    public function test_pair_forwards_only_the_contract_fields(): void
    {
        $this->fakeSapi(self::DEVICE, 200);

        $this->putJson($this->path(), [
            'deviceId' => 'OBD-7F3A-0001',
            'vehicleId' => '7c2e1a4b-9d3f-4b6a-8c5e-2f1a0b9c8d7e',
            'pairedAt' => '2020-01-01T00:00:00Z',
            'lastReadingAt' => '2020-01-01T00:00:00Z',
        ], $this->bearer())->assertOk();

        Http::assertSent(fn (Request $r) => $r->data() === ['deviceId' => 'OBD-7F3A-0001']);
    }

    public function test_pair_accepts_the_longest_device_id_and_name(): void
    {
        $this->fakeSapi(self::DEVICE, 200);

        $this->putJson($this->path(), [
            'deviceId' => str_repeat('a', 46).'_Z-9',
            'name' => str_repeat('é', 60),
        ], $this->bearer())->assertOk();

        Http::assertSentCount(1);
    }

    public function test_pair_rejects_an_invalid_body_without_calling_the_sapi(): void
    {
        Http::fake();

        $cases = [
            ['deviceId', []],
            ['deviceId', ['deviceId' => null]],
            ['deviceId', ['deviceId' => '']],
            ['deviceId', ['deviceId' => 123]],
            ['deviceId', ['deviceId' => ['OBD-1']]],
            ['deviceId', ['deviceId' => str_repeat('a', 51)]],
            ['deviceId', ['deviceId' => 'OBD 1']],
            ['deviceId', ['deviceId' => 'OBD/1']],
            ['deviceId', ['deviceId' => 'OBD.1']],
            ['deviceId', ['deviceId' => 'OBD-ção']],
            ['name', ['deviceId' => 'OBD-1', 'name' => str_repeat('a', 61)]],
            ['name', ['deviceId' => 'OBD-1', 'name' => 123]],
        ];

        foreach ($cases as [$field, $body]) {
            $response = $this->putJson($this->path(), $body, $this->bearer());

            $this->assertSame(
                [400, $field, 'application/problem+json'],
                [$response->status(), $response->json('errors.0.field'), $response->headers->get('Content-Type')],
                json_encode($body),
            );
        }

        Http::assertNothingSent();
    }

    public function test_pair_passes_the_409_of_a_device_of_another_vehicle(): void
    {
        $detail = 'Este dispositivo já está emparelhado com outro veículo.';
        $this->fakeSapi($this->sapiProblem(409, 'Conflito', $detail), 409);

        $this->putJson($this->path(), ['deviceId' => 'OBD-7F3A-0001'], $this->bearer())
            ->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('detail', $detail);
    }

    // ---------- GET /vehicles/{vehicleId}/obd-device ----------

    public function test_show_returns_the_device_with_only_the_contract_fields(): void
    {
        $device = ['lastReadingAt' => '2026-11-20T08:00:00Z'] + self::DEVICE;
        $this->fakeSapi($device + ['secret' => 'x'], 200);

        $this->getJson($this->path(), $this->bearer() + ['X-User-Id' => self::OTHER_USER_ID])
            ->assertOk()
            ->assertExactJson($device);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && $r->url() === self::URL.$this->path()
            && $r->header('X-User-Id') === [self::USER_ID]);
    }

    // ---------- DELETE /vehicles/{vehicleId}/obd-device ----------

    public function test_unpair_returns_204_without_a_body(): void
    {
        $this->fakeSapi('', 204);

        $this->deleteJson($this->path(), [], $this->bearer() + ['X-User-Id' => self::OTHER_USER_ID])
            ->assertNoContent();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE'
            && $r->url() === self::URL.$this->path()
            && $r->header('X-User-Id') === [self::USER_ID]);
    }
}
