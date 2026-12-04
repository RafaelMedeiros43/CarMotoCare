<?php

namespace Tests\Feature;

use App\Services\JwtService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pagar IUC ou seguro na EAPI (docs/api/eapi-web.yaml): POST /vehicles/{vehicleId}/expenses.
 * Na SAPI: GET dos prazos, POST do prazo se não houver pendente, PATCH para o pagar.
 */
class ExpensesTest extends TestCase
{
    private const URL = 'http://sapi-vehicles.test';

    private const USER_ID = '0b6f3a3e-6a3c-4d57-9c1b-2f1f0d6f7a11';

    private const VEHICLE_ID = '5d1d7b0e-3f4a-4a52-9a07-0a4c9b7d1c22';

    private const IUC = [
        'id' => '9a1f5c2e-7d3b-4e8a-b6c4-1d2e3f4a5b6c',
        'vehicleId' => self::VEHICLE_ID,
        'type' => 'IUC',
        'status' => 'PENDENTE',
        'dueDate' => '2026-11-30',
        'paidAt' => null,
        'amount' => null,
        'description' => null,
        'createdAt' => '2026-11-06T10:48:00Z',
    ];

    private const BODY = ['category' => 'IUC', 'date' => '2026-11-20', 'amount' => 146.5, 'description' => 'IUC 2026', 'validUntil' => '2027-11-30'];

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

    private function path(): string
    {
        return '/vehicles/'.self::VEHICLE_ID;
    }

    /** Resposta da SAPI ao PATCH: o prazo pago e o seguinte. */
    private function paymentResult(array $pending, array $body): array
    {
        return [
            'deadline' => ['status' => 'CONCLUIDO', 'paidAt' => $body['date'], 'amount' => $body['amount'], 'description' => $body['description'] ?? null] + $pending,
            'nextDeadline' => ['id' => 'c3d4e5f6-0000-4000-8000-000000000001', 'dueDate' => $body['validUntil']] + $pending,
            'closedAlertIds' => [],
        ];
    }

    public function test_pays_the_pending_deadline_of_the_category_and_returns_it_as_an_expense(): void
    {
        $seguro = ['id' => 'aaaaaaaa-0000-4000-8000-000000000001', 'type' => 'SEGURO'] + self::IUC;
        $paidIuc = ['id' => 'bbbbbbbb-0000-4000-8000-000000000002', 'status' => 'CONCLUIDO'] + self::IUC;
        Http::fake(fn (Request $r) => $r->method() === 'GET'
            ? Http::response([$seguro, $paidIuc, self::IUC], 200)
            : Http::response($this->paymentResult(self::IUC, self::BODY), 200));

        $this->postJson($this->path().'/expenses', self::BODY, $this->bearer())
            ->assertCreated()
            ->assertExactJson([
                'id' => self::IUC['id'],
                'category' => 'IUC',
                'date' => '2026-11-20',
                'amount' => 146.5,
                'description' => 'IUC 2026',
                'km' => null,
            ]);

        // Pagou o IUC pendente, com os nomes da SAPI; não criou nenhum prazo.
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->url() === self::URL.$this->path().'/deadlines/'.self::IUC['id']
            && $r->header('X-User-Id') === [self::USER_ID]
            && $r->data() === ['amount' => 146.5, 'paidAt' => '2026-11-20', 'validUntil' => '2027-11-30', 'description' => 'IUC 2026']);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_creates_the_pending_deadline_first_when_there_is_none(): void
    {
        $body = array_diff_key(self::BODY, ['description' => true]);
        Http::fake(fn (Request $r) => match ($r->method()) {
            'GET' => Http::response([], 200),
            'POST' => Http::response(['dueDate' => '2026-11-20'] + self::IUC, 201),
            'PATCH' => Http::response($this->paymentResult(self::IUC, $body), 200),
        });

        $this->postJson($this->path().'/expenses', $body, $this->bearer())
            ->assertCreated()
            ->assertJsonPath('id', self::IUC['id'])
            ->assertJsonPath('description', null);

        // dueDate = data do pagamento; depois paga o prazo acabado de criar.
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === self::URL.$this->path().'/deadlines'
            && $r->data() === ['type' => 'IUC', 'dueDate' => '2026-11-20']);
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_ends_with($r->url(), '/deadlines/'.self::IUC['id'])
            && ! array_key_exists('description', $r->data()));
    }

    public function test_errors_of_the_sapi_reach_the_browser(): void
    {
        $otherUsersVehicle = 'e7f8a9b0-0000-4000-8000-000000000003';
        Http::fake(fn (Request $r) => match (true) {
            // Veículo de outro utilizador: a SAPI responde 404 logo na lista.
            str_contains($r->url(), $otherUsersVehicle) => Http::response(['type' => 'about:blank', 'title' => 'Não encontrado', 'status' => 404], 404),
            $r->method() === 'GET' => Http::response([self::IUC], 200),
            default => Http::response(['type' => 'about:blank', 'title' => 'Conflito', 'status' => 409, 'detail' => 'Este prazo já está pago.'], 409),
        });

        $this->postJson($this->path().'/expenses', self::BODY, $this->bearer())
            ->assertStatus(409)
            ->assertJsonPath('detail', 'Este prazo já está pago.');
        $this->postJson("/vehicles/{$otherUsersVehicle}/expenses", self::BODY, $this->bearer())->assertNotFound();
    }

    public function test_reports_invalid_fields_by_name_without_calling_the_sapi(): void
    {
        Http::fake();
        $tomorrow = now()->addDay()->toDateString();

        foreach ([
            [['category' => 'INSPECAO'], 'category'],
            [['date' => null], 'date'],
            [['date' => '20-11-2026'], 'date'],
            [['date' => $tomorrow, 'validUntil' => '2099-01-01'], 'date'],
            [['amount' => 0], 'amount'],
            [['amount' => 10.555], 'amount'],
            [['amount' => 100000000], 'amount'],
            [['validUntil' => '2026-11-20'], 'validUntil'],
            [['description' => str_repeat('a', 256)], 'description'],
        ] as [$override, $field]) {
            // null = campo em falta.
            $body = array_filter(array_merge(self::BODY, $override), fn ($value) => $value !== null);

            $this->postJson($this->path().'/expenses', $body, $this->bearer())
                ->assertStatus(400)
                ->assertJsonPath('errors.0.field', $field);
        }

        Http::assertNothingSent();
    }

    public function test_requires_a_token(): void
    {
        Http::fake();

        $this->postJson($this->path().'/expenses', self::BODY)->assertUnauthorized();

        Http::assertNothingSent();
    }
}
