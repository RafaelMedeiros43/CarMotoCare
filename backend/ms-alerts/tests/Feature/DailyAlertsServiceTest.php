<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\MqttPublisherInterface;
use App\Services\DailyAlertsService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMqttPublisher;
use Tests\TestCase;

/**
 * Tarefa diária (docs/mqtt/mqtt-contract.md, secção 6): prazos, peças por data e verificação das peças por km.
 */
final class DailyAlertsServiceTest extends TestCase
{
    private const BASE_URL = 'http://sapi-vehicles.test';

    private const VEHICLE_ID = '3f6c1a52-8a7e-4c2b-9d61-0b8f2e7a4c11';

    private const OTHER_VEHICLE_ID = '8e2b5d71-4a9c-4f03-b6e8-1d7c3a9f5e22';

    private const USER_ID = '9b2d7e14-1c3a-4f5e-8a90-6d4c2b1e7f03';

    private const PART_OIL = '5a0d9c3e-7b21-4f68-8e4a-1c9b6d2f0a77';

    private const PART_BRAKES = '7c1e4b92-0d35-4a86-b2f7-3e9a5c8d1b04';

    /** Um prazo pendente por tipo, no mesmo veículo. */
    private const DEADLINE_IDS = [
        'IUC' => 'a4c7e2f1-3b58-4d96-8e01-5f2a9c6b7d33',
        'SEGURO' => 'b5d8f3a2-4c69-4ea7-9f12-6a3b0d7c8e44',
        'INSPECAO' => 'c6e9a4b3-5d7a-4fb8-a023-7b4c1e8d9f55',
    ];

    private FakeMqttPublisher $publisher;

    private DailyAlertsService $service;

    /** Estados das respostas sucessivas do POST /alerts; quando acaba, responde 201. */
    private array $alertStatuses = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-04 09:00:00');

        config([
            'services.sapi_vehicles.url' => self::BASE_URL,
            'alerts.km_threshold' => 1000,
            'alerts.days_ahead' => 30,
        ]);

        $this->publisher = new FakeMqttPublisher;
        $this->app->instance(MqttPublisherInterface::class, $this->publisher);

        Log::spy();

        $this->service = $this->app->make(DailyAlertsService::class);
    }

    public function test_asks_the_sapi_with_the_configured_windows(): void
    {
        // Valores diferentes de 30 e 1000, para apanhar números escritos no código.
        config(['alerts.days_ahead' => 20, 'alerts.km_threshold' => 800]);
        $this->fakeSapi();

        $this->service->run();

        $this->assertSame([
            ['/deadlines', ['dueBefore' => '2026-12-24']],
            ['/parts', ['dueWithinDays' => '20', 'openAlert' => 'false']],
            // Sem vehicleId: a verificação de segurança é para todos os veículos.
            ['/parts', ['kmRemainingLte' => '800', 'openAlert' => 'false']],
        ], $this->sentGets());
    }

    public function test_creates_one_alert_per_deadline_with_the_title_of_its_type(): void
    {
        $this->fakeSapi(deadlines: [
            self::deadline('IUC', '2026-12-20'),
            self::deadline('SEGURO', '2026-12-28'),
            self::deadline('INSPECAO', '2027-01-02'),
        ]);

        $this->service->run();

        $this->assertEquals([
            ['vehicleId' => self::VEHICLE_ID, 'type' => 'IUC', 'trigger' => 'DATA', 'title' => 'IUC', 'deadlineId' => self::DEADLINE_IDS['IUC'], 'dueDate' => '2026-12-20'],
            ['vehicleId' => self::VEHICLE_ID, 'type' => 'SEGURO', 'trigger' => 'DATA', 'title' => 'Seguro', 'deadlineId' => self::DEADLINE_IDS['SEGURO'], 'dueDate' => '2026-12-28'],
            ['vehicleId' => self::VEHICLE_ID, 'type' => 'INSPECAO', 'trigger' => 'DATA', 'title' => 'Inspeção', 'deadlineId' => self::DEADLINE_IDS['INSPECAO'], 'dueDate' => '2027-01-02'],
        ], $this->postedAlerts());

        $this->assertCount(3, $this->publisher->published);
        $this->assertSame('app/alert/created', $this->publisher->published[0]['topic']);
        // O payload é o Alert da SAPI com id -> alertId e sem status nem closedAt (secção 5).
        $this->assertEquals([
            'alertId' => '00000000-0000-4000-8000-000000000001',
            'userId' => self::USER_ID,
            'vehicleId' => self::VEHICLE_ID,
            'type' => 'IUC',
            'trigger' => 'DATA',
            'title' => 'IUC',
            'partId' => null,
            'deadlineId' => self::DEADLINE_IDS['IUC'],
            'dueDate' => '2026-12-20',
            'targetKm' => null,
            'kmRemaining' => null,
            'createdAt' => '2026-12-04T09:00:01Z',
        ], $this->publisher->published[0]['payload']);
    }

    public function test_date_alert_of_a_part_has_no_target_km(): void
    {
        // A peça também tem limite em km, mas o alerta por data não o leva (a página de Lembretes usa o targetKm).
        $this->fakeSapi(dueParts: [self::part(self::PART_OIL, 'Óleo e filtro de óleo', nextKm: 15000, nextDate: '2026-12-30')]);

        $this->service->run();

        $this->assertEquals([
            ['vehicleId' => self::VEHICLE_ID, 'type' => 'MANUTENCAO', 'trigger' => 'DATA', 'title' => 'Óleo e filtro de óleo', 'partId' => self::PART_OIL, 'dueDate' => '2026-12-30'],
        ], $this->postedAlerts());
        $this->assertCount(1, $this->publisher->published);
    }

    public function test_km_check_creates_km_alerts_of_every_vehicle(): void
    {
        $this->fakeSapi(kmParts: [
            self::part(self::PART_OIL, 'Óleo e filtro de óleo', nextKm: 10000),
            self::part(self::PART_BRAKES, 'Travões', nextKm: 9800, vehicleId: self::OTHER_VEHICLE_ID),
        ]);

        $this->service->run();

        // O mesmo POST da secção 4; o veículo vem de cada peça, porque o pedido não leva vehicleId.
        $this->assertEquals([
            ['vehicleId' => self::VEHICLE_ID, 'type' => 'MANUTENCAO', 'trigger' => 'KM', 'title' => 'Óleo e filtro de óleo', 'partId' => self::PART_OIL, 'targetKm' => 10000],
            ['vehicleId' => self::OTHER_VEHICLE_ID, 'type' => 'MANUTENCAO', 'trigger' => 'KM', 'title' => 'Travões', 'partId' => self::PART_BRAKES, 'targetKm' => 9800],
        ], $this->postedAlerts());
        $this->assertCount(2, $this->publisher->published);
    }

    public function test_conflicts_and_failed_alerts_are_counted_and_do_not_stop_the_next_ones(): void
    {
        // IUC: 409 (já alertado), SEGURO: 500, peça: 201.
        $this->alertStatuses = [409, 500];
        $this->fakeSapi(
            deadlines: [self::deadline('IUC', '2026-12-20'), self::deadline('SEGURO', '2026-12-28')],
            dueParts: [self::part(self::PART_OIL, 'Óleo e filtro de óleo', nextDate: '2026-12-30')],
        );

        $result = $this->service->run();

        $this->assertSame(['created' => 1, 'existing' => 1, 'failed' => 1], $result);
        $this->assertCount(1, $this->publisher->published);
        $this->assertSame(self::PART_OIL, $this->publisher->published[0]['payload']['partId']);
        // Só o 500 é um erro: o 409 é o caso de todos os dias (prazos já alertados).
        Log::shouldHaveReceived('error')->once();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blocks(): array
    {
        return [
            'prazos' => ['deadlines'],
            'peças por data' => ['dueParts'],
            'peças por km' => ['kmParts'],
        ];
    }

    #[DataProvider('blocks')]
    public function test_a_failing_list_does_not_stop_the_other_blocks(string $failing): void
    {
        $lists = [
            'deadlines' => [self::deadline('IUC', '2026-12-20')],
            'dueParts' => [self::part(self::PART_OIL, 'Óleo e filtro de óleo', nextDate: '2026-12-30')],
            'kmParts' => [self::part(self::PART_BRAKES, 'Travões', nextKm: 9800)],
        ];
        $lists[$failing] = 500;
        $this->fakeSapi(...$lists);

        $result = $this->service->run();

        $this->assertSame(['created' => 2, 'existing' => 0, 'failed' => 1], $result);
        $this->assertCount(2, $this->publisher->published);
        Log::shouldHaveReceived('error')->once();
    }

    /**
     * @return array<string, array{string, array<int|string, mixed>}>
     */
    public static function invalidLists(): array
    {
        return [
            'prazos que não são uma lista' => ['deadlines', ['message' => 'Erro.']],
            // Com um prazo válido antes: a resposta é descartada inteira.
            'prazo sem dueDate' => ['deadlines', [self::deadline('IUC', '2026-12-20'), ['dueDate' => null] + self::deadline('SEGURO', '2026-12-28')]],
            'peça sem nextDate' => ['dueParts', [self::part(self::PART_OIL, 'Óleo e filtro de óleo', nextDate: null)]],
            'peça sem nextKm' => ['kmParts', [self::part(self::PART_OIL, 'Óleo e filtro de óleo', nextKm: null)]],
        ];
    }

    /**
     * @param  array<int|string, mixed>  $body
     */
    #[DataProvider('invalidLists')]
    public function test_invalid_sapi_response_discards_that_block(string $block, array $body): void
    {
        $this->fakeSapi(...[$block => $body]);

        $result = $this->service->run();

        $this->assertSame([], $this->postedAlerts());
        $this->assertSame([], $this->publisher->published);
        $this->assertSame(1, $result['failed']);
        Log::shouldHaveReceived('error')->once();
    }

    // ---------------------------------------------------------------------------------------------
    // Auxiliares
    // ---------------------------------------------------------------------------------------------

    /** Prazo como o devolve o GET /deadlines (só os campos que interessam). */
    private static function deadline(string $type, string $dueDate): array
    {
        return ['id' => self::DEADLINE_IDS[$type], 'vehicleId' => self::VEHICLE_ID, 'type' => $type, 'status' => 'PENDENTE', 'dueDate' => $dueDate];
    }

    /** Peça como a devolve o GET /parts (só os campos que interessam). */
    private static function part(string $id, string $name, ?int $nextKm = null, ?string $nextDate = null, string $vehicleId = self::VEHICLE_ID): array
    {
        return ['id' => $id, 'vehicleId' => $vehicleId, 'name' => $name, 'nextKm' => $nextKm, 'nextDate' => $nextDate];
    }

    /**
     * SAPI falsa. Cada lista é o corpo 200 do GET, ou um estado HTTP de erro. O POST /alerts responde com
     * $alertStatuses e depois 201, com o Alert construído a partir do corpo enviado.
     *
     * @param  array<int|string, mixed>|int  $deadlines
     * @param  array<int|string, mixed>|int  $dueParts
     * @param  array<int|string, mixed>|int  $kmParts
     */
    private function fakeSapi(array|int $deadlines = [], array|int $dueParts = [], array|int $kmParts = []): void
    {
        $created = 0;

        Http::fake(function (Request $request) use ($deadlines, $dueParts, $kmParts, &$created) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            if ($request->method() === 'POST' && $path === '/alerts') {
                $status = array_shift($this->alertStatuses) ?? 201;

                return $status === 201
                    ? Http::response(self::alertFrom($request->data(), ++$created), 201)
                    : Http::response(['message' => 'Erro.'], $status);
            }

            $list = match (true) {
                $path === '/deadlines' => $deadlines,
                str_contains($request->url(), 'dueWithinDays') => $dueParts,
                default => $kmParts,
            };

            return is_int($list) ? Http::response(['message' => 'Erro interno.'], $list) : Http::response($list);
        });
    }

    /** Alert da resposta 201 (ids 00000000-...-000000000001, 002...), a partir do corpo do POST /alerts. */
    private static function alertFrom(array $body, int $n): array
    {
        $fixed = ['id' => sprintf('00000000-0000-4000-8000-%012d', $n), 'userId' => self::USER_ID, 'status' => 'ABERTO', 'kmRemaining' => null, 'closedAt' => null, 'createdAt' => '2026-12-04T09:00:01Z'];

        return $fixed + $body + ['partId' => null, 'deadlineId' => null, 'dueDate' => null, 'targetKm' => null];
    }

    /** Os GET enviados, pela ordem: [caminho, query com as chaves ordenadas]. */
    private function sentGets(): array
    {
        return Http::recorded()
            ->filter(fn (array $pair): bool => $pair[0]->method() === 'GET')
            ->map(function (array $pair): array {
                parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);
                ksort($query);

                return [parse_url($pair[0]->url(), PHP_URL_PATH), $query];
            })
            ->values()
            ->all();
    }

    /** Corpos dos POST /alerts, pela ordem em que foram enviados. */
    private function postedAlerts(): array
    {
        return Http::recorded()
            ->filter(fn (array $pair): bool => $pair[0]->method() === 'POST')
            ->map(fn (array $pair): array => $pair[0]->data())
            ->values()
            ->all();
    }
}
