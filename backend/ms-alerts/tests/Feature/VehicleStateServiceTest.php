<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\MqttPublisherInterface;
use App\Services\VehicleStateService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMqttPublisher;
use Tests\TestCase;

/**
 * Regra do app/vehicle/state (docs/mqtt/mqtt-contract.md, secção 4) e payload do app/alert/created (secção 5).
 */
final class VehicleStateServiceTest extends TestCase
{
    private const BASE_URL = 'http://sapi-vehicles.test';

    private const VEHICLE_ID = '3f6c1a52-8a7e-4c2b-9d61-0b8f2e7a4c11';

    private const USER_ID = '9b2d7e14-1c3a-4f5e-8a90-6d4c2b1e7f03';

    private const PART_OIL = '5a0d9c3e-7b21-4f68-8e4a-1c9b6d2f0a77';

    private const PART_BRAKES = '7c1e4b92-0d35-4a86-b2f7-3e9a5c8d1b04';

    private FakeMqttPublisher $publisher;

    private VehicleStateService $service;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.sapi_vehicles.url' => self::BASE_URL,
            'alerts.km_threshold' => 1000,
        ]);

        $this->publisher = new FakeMqttPublisher;
        $this->app->instance(MqttPublisherInterface::class, $this->publisher);

        Log::spy();

        $this->service = $this->app->make(VehicleStateService::class);
    }

    // ---------------------------------------------------------------------------------------------
    // Quando pede as peças
    // ---------------------------------------------------------------------------------------------

    public function test_without_next_alert_km_nothing_is_requested(): void
    {
        Http::fake();

        $this->service->handle(self::state(['nextAlertKm' => null]));

        Http::assertNothingSent();
    }

    public function test_more_than_1000_km_to_go_requests_nothing(): void
    {
        Http::fake();

        $this->service->handle(self::state(['km' => 9000, 'nextAlertKm' => 10001]));

        Http::assertNothingSent();
    }

    public function test_exactly_1000_km_to_go_requests_the_parts_of_that_vehicle_without_open_alert(): void
    {
        Http::fake([self::BASE_URL.'/parts*' => Http::response([])]);

        $this->service->handle(self::state(['km' => 9000, 'nextAlertKm' => 10000]));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET'
                && str_starts_with($request->url(), self::BASE_URL.'/parts?')
                && $query === [
                    'vehicleId' => self::VEHICLE_ID,
                    'kmRemainingLte' => '1000',
                    'openAlert' => 'false',
                ];
        });
    }

    // ---------------------------------------------------------------------------------------------
    // Criar os alertas e publicar
    // ---------------------------------------------------------------------------------------------

    public function test_creates_one_alert_per_part_and_publishes_each_one(): void
    {
        $this->fakeSapi(
            parts: [self::part(self::PART_OIL, 'Óleo e filtro de óleo', 10000), self::part(self::PART_BRAKES, 'Travões', 9800)],
            alerts: [
                [201, self::alert('c1e8b3f0-5d2a-4e7b-9a14-2f6d8c0b7e95', self::PART_OIL, 'Óleo e filtro de óleo', 10000, 900)],
                [201, self::alert('d2f9c4a1-6e3b-4f8c-8b25-3a7e9d1c8f06', self::PART_BRAKES, 'Travões', 9800, 700)],
            ],
        );

        $this->service->handle(self::state());

        $this->assertSame([
            ['vehicleId' => self::VEHICLE_ID, 'type' => 'MANUTENCAO', 'trigger' => 'KM', 'title' => 'Óleo e filtro de óleo', 'partId' => self::PART_OIL, 'targetKm' => 10000],
            ['vehicleId' => self::VEHICLE_ID, 'type' => 'MANUTENCAO', 'trigger' => 'KM', 'title' => 'Travões', 'partId' => self::PART_BRAKES, 'targetKm' => 9800],
        ], $this->postedAlerts());

        $this->assertCount(2, $this->publisher->published);

        foreach ($this->publisher->published as $message) {
            $this->assertSame('app/alert/created', $message['topic']);
            $this->assertSame(1, $message['qos']);
            $this->assertFalse($message['retain']);
        }

        // O payload é o Alert da SAPI com id -> alertId e sem status nem closedAt.
        $this->assertEquals([
            'alertId' => 'c1e8b3f0-5d2a-4e7b-9a14-2f6d8c0b7e95',
            'userId' => self::USER_ID,
            'vehicleId' => self::VEHICLE_ID,
            'type' => 'MANUTENCAO',
            'trigger' => 'KM',
            'title' => 'Óleo e filtro de óleo',
            'partId' => self::PART_OIL,
            'deadlineId' => null,
            'dueDate' => null,
            'targetKm' => 10000,
            'kmRemaining' => 900,
            'createdAt' => '2026-11-22T21:51:01Z',
        ], $this->publisher->published[0]['payload']);
        $this->assertSame('d2f9c4a1-6e3b-4f8c-8b25-3a7e9d1c8f06', $this->publisher->published[1]['payload']['alertId']);
    }

    public function test_conflict_means_the_alert_already_exists_and_publishes_nothing_for_that_part(): void
    {
        $this->fakeSapi(
            parts: [self::part(self::PART_OIL, 'Óleo e filtro de óleo', 10000), self::part(self::PART_BRAKES, 'Travões', 9800)],
            alerts: [
                [409, ['message' => 'Já existe um alerta aberto.']],
                [201, self::alert('d2f9c4a1-6e3b-4f8c-8b25-3a7e9d1c8f06', self::PART_BRAKES, 'Travões', 9800, 700)],
            ],
        );

        $this->service->handle(self::state());

        $this->assertCount(2, $this->postedAlerts());
        $this->assertCount(1, $this->publisher->published);
        $this->assertSame(self::PART_BRAKES, $this->publisher->published[0]['payload']['partId']);
        // O 409 é o caso normal de um alerta que já existe: não é um erro.
        Log::shouldNotHaveReceived('error');
    }

    public function test_a_part_that_fails_does_not_stop_the_next_ones(): void
    {
        $this->fakeSapi(
            parts: [self::part(self::PART_OIL, 'Óleo e filtro de óleo', 10000), self::part(self::PART_BRAKES, 'Travões', 9800)],
            alerts: [
                [500, ['message' => 'Erro interno.']],
                [201, self::alert('d2f9c4a1-6e3b-4f8c-8b25-3a7e9d1c8f06', self::PART_BRAKES, 'Travões', 9800, 700)],
            ],
        );

        $this->service->handle(self::state());

        $this->assertCount(1, $this->publisher->published);
        $this->assertSame(self::PART_BRAKES, $this->publisher->published[0]['payload']['partId']);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_failure_listing_the_parts_creates_nothing_and_does_not_throw(): void
    {
        Http::fake([self::BASE_URL.'/parts*' => Http::response(['message' => 'Erro interno.'], 500)]);

        $this->service->handle(self::state());

        Http::assertSentCount(1);
        $this->assertSame([], $this->publisher->published);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_broker_failure_after_the_alert_is_created_does_not_stop_the_next_parts(): void
    {
        $this->fakeSapi(
            parts: [self::part(self::PART_OIL, 'Óleo e filtro de óleo', 10000), self::part(self::PART_BRAKES, 'Travões', 9800)],
            alerts: [
                [201, self::alert('c1e8b3f0-5d2a-4e7b-9a14-2f6d8c0b7e95', self::PART_OIL, 'Óleo e filtro de óleo', 10000, 900)],
                [201, self::alert('d2f9c4a1-6e3b-4f8c-8b25-3a7e9d1c8f06', self::PART_BRAKES, 'Travões', 9800, 700)],
            ],
        );
        $this->publisher->failing = true;

        $this->service->handle(self::state());

        $this->assertCount(2, $this->postedAlerts());
        Log::shouldHaveReceived('error')->twice();
    }

    // ---------------------------------------------------------------------------------------------
    // Validação do estado (S1 a S3)
    // ---------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function invalidStates(): array
    {
        return [
            'S1 JSON partido' => ['{"vehicleId":'],
            'S1 não é um objeto' => ['[1, 2]'],
            'S2 vehicleId sem ser um UUID' => [self::state(['vehicleId' => 'abc'])],
            'S3 km decimal' => [self::state(['km' => 9100.5])],
            'S3 km negativo' => [self::state(['km' => -1])],
            'S3 nextAlertKm em texto' => [self::state(['nextAlertKm' => '10000'])],
            'S3 nextAlertKm negativo' => [self::state(['nextAlertKm' => -1])],
        ];
    }

    #[DataProvider('invalidStates')]
    public function test_invalid_state_is_discarded_without_calling_the_sapi(string $message): void
    {
        Http::fake();

        $this->service->handle($message);

        Http::assertNothingSent();
        $this->assertSame([], $this->publisher->published);
        Log::shouldHaveReceived('warning')->once();
    }

    // ---------------------------------------------------------------------------------------------
    // Auxiliares
    // ---------------------------------------------------------------------------------------------

    /**
     * Estado em JSON (secção 4). Por defeito faltam 900 km: dispara.
     *
     * @param  array<string, mixed>  $overrides
     */
    private static function state(array $overrides = []): string
    {
        return json_encode(array_merge([
            'vehicleId' => self::VEHICLE_ID,
            'userId' => self::USER_ID,
            'km' => 9100,
            'previousKm' => 9095,
            'nextAlertKm' => 10000,
            'readAt' => '2026-11-22T21:51:00Z',
        ], $overrides), JSON_THROW_ON_ERROR);
    }

    /**
     * Peça como a devolve o GET /parts (só os campos que interessam).
     *
     * @return array<string, mixed>
     */
    private static function part(string $id, string $name, int $nextKm): array
    {
        return [
            'id' => $id,
            'vehicleId' => self::VEHICLE_ID,
            'name' => $name,
            'nextKm' => $nextKm,
            'kmRemaining' => $nextKm - 9100,
        ];
    }

    /**
     * Alerta como o devolve o POST /alerts (schema Alert).
     *
     * @return array<string, mixed>
     */
    private static function alert(string $id, string $partId, string $title, int $targetKm, int $kmRemaining): array
    {
        return [
            'id' => $id,
            'vehicleId' => self::VEHICLE_ID,
            'userId' => self::USER_ID,
            'type' => 'MANUTENCAO',
            'trigger' => 'KM',
            'status' => 'ABERTO',
            'title' => $title,
            'partId' => $partId,
            'deadlineId' => null,
            'dueDate' => null,
            'targetKm' => $targetKm,
            'kmRemaining' => $kmRemaining,
            'closedAt' => null,
            'createdAt' => '2026-11-22T21:51:01Z',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $parts
     * @param  array<int, array{int, array<string, mixed>}>  $alerts  respostas sucessivas do POST /alerts: [estado, corpo]
     */
    private function fakeSapi(array $parts, array $alerts): void
    {
        $sequence = Http::sequence();

        foreach ($alerts as [$status, $body]) {
            $sequence->push($body, $status);
        }

        Http::fake([
            self::BASE_URL.'/parts*' => Http::response($parts),
            self::BASE_URL.'/alerts' => $sequence,
        ]);
    }

    /**
     * Corpos dos POST /alerts, pela ordem em que foram enviados.
     *
     * @return array<int, array<string, mixed>>
     */
    private function postedAlerts(): array
    {
        return Http::recorded()
            ->filter(fn (array $pair): bool => $pair[0]->method() === 'POST' && $pair[0]->url() === self::BASE_URL.'/alerts')
            ->map(fn (array $pair): array => $pair[0]->data())
            ->values()
            ->all();
    }
}
