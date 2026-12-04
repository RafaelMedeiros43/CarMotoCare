<?php

namespace Tests\Feature;

use App\Services\JwtService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Inspeções na EAPI (docs/api/eapi-web.yaml): valida, põe o X-User-Id do JWT e reencaminha para a sapi-vehicles,
 * que aplica as regras (validade, prazo seguinte, alertas).
 */
class InspectionsTest extends TestCase
{
    private const URL = 'http://sapi-vehicles.test';

    private const USER_ID = '0b6f3a3e-6a3c-4d57-9c1b-2f1f0d6f7a11';

    private const VEHICLE_ID = '5d1d7b0e-3f4a-4a52-9a07-0a4c9b7d1c22';

    private const INSPECTION_ID = 'd4b8b4a1-3a6f-4c7b-8e22-7b2a4d1c9f55';

    private const INSPECTION = [
        'id' => self::INSPECTION_ID,
        'vehicleId' => self::VEHICLE_ID,
        'date' => '2026-11-20',
        'result' => 'APROVADA',
        'amount' => 35.5,
        'km' => 68420,
        'validUntil' => '2028-11-20',
        'deficiencies' => [['description' => 'Escovas gastas', 'severity' => 'LIGEIRA']],
        'createdAt' => '2026-11-20T10:48:00Z',
    ];

    private const NEXT_DEADLINE = [
        'id' => 'e5c9c5b2-4b7a-4d8c-9f33-8c3b5e2d0a66',
        'vehicleId' => self::VEHICLE_ID,
        'type' => 'INSPECAO',
        'status' => 'PENDENTE',
        'dueDate' => '2028-11-20',
        'paidAt' => null,
        'amount' => null,
        'description' => null,
        'createdAt' => '2026-11-20T10:48:00Z',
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

    private function path(string $suffix = ''): string
    {
        return '/vehicles/'.self::VEHICLE_ID.'/inspections'.$suffix;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'date' => '2026-11-20',
            'result' => 'APROVADA',
            'amount' => 35.5,
            'deficiencies' => [['description' => 'Escovas gastas', 'severity' => 'LIGEIRA']],
        ], $overrides);
    }

    public function test_routes_need_a_token_and_uuid_ids_without_calling_the_sapi(): void
    {
        Http::fake();

        $this->getJson($this->path())->assertUnauthorized();
        $this->postJson($this->path(), $this->payload())->assertUnauthorized();
        $this->getJson($this->path('/'.self::INSPECTION_ID))->assertUnauthorized();
        $this->getJson('/vehicles/not-a-uuid/inspections', $this->bearer())->assertNotFound();
        $this->postJson('/vehicles/not-a-uuid/inspections', $this->payload(), $this->bearer())->assertNotFound();
        $this->getJson($this->path('/not-a-uuid'), $this->bearer())->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_list_and_show_return_the_inspections_of_the_sapi_with_the_user_of_the_token(): void
    {
        $withExtras = ['secret' => 'x', 'deficiencies' => [self::INSPECTION['deficiencies'][0] + ['id' => 'x']]] + self::INSPECTION;
        Http::fake([
            self::URL.$this->path() => Http::response([$withExtras], 200),
            self::URL.$this->path('/'.self::INSPECTION_ID) => Http::response($withExtras, 200),
        ]);

        // Only the contract fields reach the browser; the X-User-Id of the browser is ignored.
        $this->getJson($this->path(), $this->bearer() + ['X-User-Id' => '11111111-1111-4111-8111-111111111111'])
            ->assertOk()
            ->assertExactJson([self::INSPECTION]);
        $this->getJson($this->path('/'.self::INSPECTION_ID), $this->bearer())
            ->assertOk()
            ->assertExactJson(self::INSPECTION);

        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $r) => $r->header('X-User-Id') !== [self::USER_ID]);
    }

    public function test_create_forwards_only_the_contract_fields_and_returns_201_with_the_next_deadline(): void
    {
        $created = self::INSPECTION + ['nextDeadline' => self::NEXT_DEADLINE, 'closedAlertIds' => ['a1d2c3b4-0000-4000-8000-000000000001']];
        Http::fake([self::URL.$this->path() => Http::response(
            ['secret' => 'x', 'nextDeadline' => self::NEXT_DEADLINE + ['secret' => 'x']] + $created,
            201,
        )]);

        $this->postJson($this->path(), $this->payload([
            'km' => 1,
            'vehicleId' => '22222222-2222-4222-8222-222222222222',
            'deficiencies' => [['description' => 'Escovas gastas', 'severity' => 'LIGEIRA', 'extra' => 'x']],
        ]), $this->bearer())
            ->assertCreated()
            ->assertExactJson($created);

        // The km comes from the vehicle in the SAPI: it is never sent.
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->data() == $this->payload()
            && $r->header('X-User-Id') === [self::USER_ID]);
    }

    public function test_a_failed_inspection_without_deficiencies_is_forwarded_as_it_is(): void
    {
        $failed = ['result' => 'REPROVADA', 'amount' => 0.0, 'validUntil' => null, 'deficiencies' => []] + self::INSPECTION;
        Http::fake([self::URL.$this->path() => Http::response($failed + ['nextDeadline' => null, 'closedAlertIds' => []], 201)]);

        $this->postJson($this->path(), ['date' => '2026-11-20', 'result' => 'REPROVADA', 'amount' => 0], $this->bearer())
            ->assertCreated()
            ->assertJsonPath('validUntil', null)
            ->assertJsonPath('nextDeadline', null)
            ->assertJsonPath('closedAlertIds', []);

        Http::assertSent(fn (Request $r) => $r->data() == ['date' => '2026-11-20', 'result' => 'REPROVADA', 'amount' => 0]);
    }

    public function test_create_reports_invalid_fields_without_calling_the_sapi(): void
    {
        Http::fake();
        $deficiency = ['description' => 'Escovas gastas', 'severity' => 'LIGEIRA'];

        foreach ([
            [[
                'date' => now()->addDay()->toDateString(),
                'result' => 'APROVADO',
                'amount' => 10.555,
                'deficiencies' => [['description' => str_repeat('a', 256), 'severity' => 'MEDIA']],
            ], ['amount', 'date', 'deficiencies.0.description', 'deficiencies.0.severity', 'result']],
            [[], ['amount', 'date', 'result']],
            [$this->payload(['date' => '20-11-2026', 'amount' => -1, 'deficiencies' => [['severity' => 'GRAVE']]]), ['amount', 'date', 'deficiencies.0.description']],
            [$this->payload(['deficiencies' => array_fill(0, 51, $deficiency)]), ['deficiencies']],
            [$this->payload(['deficiencies' => 'nenhuma']), ['deficiencies']],
        ] as [$body, $expected]) {
            $response = $this->postJson($this->path(), $body, $this->bearer())
                ->assertStatus(400)
                ->assertHeader('Content-Type', 'application/problem+json');

            $fields = array_values(array_unique(array_column($response->json('errors'), 'field')));
            sort($fields);
            $this->assertSame($expected, $fields);
        }

        Http::assertNothingSent();
    }

    public function test_sapi_errors_are_passed_on_and_failures_become_502(): void
    {
        Http::fake([
            self::URL.$this->path() => Http::response(['type' => 'about:blank', 'title' => 'Não encontrado', 'status' => 404, 'detail' => 'O recurso pedido não existe.'], 404),
            self::URL.$this->path('/*') => Http::response('SQLSTATE secret', 500),
        ]);

        $this->getJson($this->path(), $this->bearer())->assertNotFound()->assertHeader('Content-Type', 'application/problem+json');
        $this->postJson($this->path(), $this->payload(), $this->bearer())->assertNotFound();
        $this->getJson($this->path('/'.self::INSPECTION_ID), $this->bearer())
            ->assertStatus(502)
            ->assertJsonMissing(['detail' => 'SQLSTATE secret']);
    }
}
