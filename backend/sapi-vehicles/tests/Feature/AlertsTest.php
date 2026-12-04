<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Deadline;
use App\Models\Part;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Alertas (docs/api/sapi-vehicles.yaml): POST /alerts é do Microserviço Manutenção e Alertas;
 * GET /alerts e GET /alerts/{alertId} também servem a eapi-web (com X-User-Id).
 */
class AlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Data fixa: createdAt e closedAt dependem do momento.
        $this->travelTo('2026-11-25 12:00:00');
    }

    private function user(): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id,
            'name' => 'Demo',
            'email' => "{$id}@example.com",
            'password_hash' => 'x',
        ]);

        return $id;
    }

    private function headers(string $userId): array
    {
        return ['X-User-Id' => $userId];
    }

    private function vehicle(?string $userId = null, string $plate = 'AB-24-CD'): Vehicle
    {
        return Vehicle::create([
            'user_id' => $userId ?? $this->user(),
            'type' => 'CARRO',
            'brand' => 'Volkswagen',
            'model' => 'Golf',
            'first_registration' => '2021-06',
            'plate' => $plate,
            'km' => 64100,
        ]);
    }

    private function part(Vehicle $vehicle, array $overrides = []): Part
    {
        return $vehicle->parts()->create(array_merge([
            'name' => 'Peça '.Str::random(8), // o nome é único em cada veículo
            'interval_km' => 10000,
            'interval_months' => 12,
            'interval_source' => 'CATALOGO',
            'last_service_km' => 55000,
            'last_service_date' => '2025-12-10',
        ], $overrides));
    }

    private function deadline(Vehicle $vehicle, string $type = 'IUC', bool $paid = false): Deadline
    {
        return Deadline::create([
            'vehicle_id' => $vehicle->id,
            'type' => $type,
            'status' => $paid ? 'CONCLUIDO' : 'PENDENTE',
            'due_date' => '2026-11-01',
            'paid_at' => $paid ? '2026-10-20' : null,
            'amount' => $paid ? 120 : null,
        ]);
    }

    /** Alerta já gravado, de uma peça (por km) ou de um prazo (por data). */
    private function alert(Part|Deadline $origin, bool $closed = false): Alert
    {
        $source = $origin instanceof Part
            ? ['type' => 'MANUTENCAO', 'trigger' => 'KM', 'part_id' => $origin->id, 'target_km' => 65000]
            : ['type' => $origin->type, 'trigger' => 'DATA', 'deadline_id' => $origin->id, 'due_date' => '2026-11-01'];

        return Alert::create($source + [
            'vehicle_id' => $origin->vehicle_id,
            'status' => $closed ? 'FECHADO' : 'ABERTO',
            'title' => 'Alerta',
            'closed_at' => $closed ? now() : null,
        ]);
    }

    /** Corpo do pedido do microserviço para uma peça (docs/mqtt/mqtt-contract.md, secção 4). */
    private function partBody(Part $part, array $overrides = []): array
    {
        return array_merge([
            'vehicleId' => $part->vehicle_id,
            'type' => 'MANUTENCAO',
            'trigger' => 'KM',
            'title' => 'Óleo e filtro de óleo',
            'partId' => $part->id,
            'targetKm' => 65000,
        ], $overrides);
    }

    private function deadlineBody(Deadline $deadline, array $overrides = []): array
    {
        return array_merge([
            'vehicleId' => $deadline->vehicle_id,
            'type' => $deadline->type,
            'trigger' => 'DATA',
            'title' => 'IUC',
            'deadlineId' => $deadline->id,
            'dueDate' => '2026-11-01',
        ], $overrides);
    }

    // ---------- POST /alerts ----------

    public function test_creates_a_km_alert_for_a_part_and_returns_201(): void
    {
        $userId = $this->user();
        $part = $this->part($this->vehicle($userId));

        $response = $this->postJson('/alerts', $this->partBody($part))->assertCreated();

        $response->assertExactJson([
            'id' => Alert::sole()->id,
            'vehicleId' => $part->vehicle_id,
            'userId' => $userId,
            'type' => 'MANUTENCAO',
            'trigger' => 'KM',
            'status' => 'ABERTO',
            'title' => 'Óleo e filtro de óleo',
            'partId' => $part->id,
            'deadlineId' => null,
            'dueDate' => null,
            'targetKm' => 65000,
            'kmRemaining' => 900,
            'createdAt' => '2026-11-25T12:00:00Z',
            'closedAt' => null,
        ]);
    }

    public function test_creates_a_date_alert_for_a_deadline_even_when_overdue(): void
    {
        $deadline = $this->deadline($this->vehicle());

        $this->postJson('/alerts', $this->deadlineBody($deadline))
            ->assertCreated()
            ->assertJsonPath('type', 'IUC')
            ->assertJsonPath('deadlineId', $deadline->id)
            ->assertJsonPath('dueDate', '2026-11-01')
            ->assertJsonPath('partId', null)
            ->assertJsonPath('targetKm', null)
            ->assertJsonPath('kmRemaining', null);
    }

    public function test_create_ignores_other_fields_and_keeps_the_value_of_the_other_trigger(): void
    {
        $userId = $this->user();
        $part = $this->part($this->vehicle($userId));

        $this->postJson('/alerts', $this->partBody($part, [
            'trigger' => 'DATA',
            'dueDate' => '2026-12-10',
            'status' => 'FECHADO',
            'closedAt' => '2026-11-25T12:00:00Z',
            'kmRemaining' => 1,
            'userId' => $this->user(),
        ]))
            ->assertCreated()
            ->assertJsonPath('status', 'ABERTO')
            ->assertJsonPath('closedAt', null)
            ->assertJsonPath('userId', $userId)
            ->assertJsonPath('dueDate', '2026-12-10')
            ->assertJsonPath('targetKm', 65000)
            ->assertJsonPath('kmRemaining', 900);
    }

    public function test_create_rejects_invalid_values_naming_the_field(): void
    {
        $vehicle = $this->vehicle();
        $part = $this->part($vehicle);
        $deadline = $this->deadline($vehicle);
        $ofPart = fn (array $changes) => $this->partBody($part, $changes);
        $ofDeadline = fn (array $changes) => $this->deadlineBody($deadline, $changes);

        $cases = [
            ['vehicleId', $ofPart(['vehicleId' => null])],
            ['vehicleId', $ofPart(['vehicleId' => 'abc'])],
            ['type', $ofPart(['type' => 'IPO'])],
            ['trigger', $ofPart(['trigger' => 'HORAS'])],
            ['title', $ofPart(['title' => null])],
            ['title', $ofPart(['title' => str_repeat('a', 101)])],
            // Alerta de peça
            ['partId', $ofPart(['partId' => null])],
            ['partId', $ofPart(['partId' => 'abc'])],
            ['deadlineId', $ofPart(['deadlineId' => $deadline->id])],
            ['targetKm', $ofPart(['targetKm' => null])],
            ['targetKm', $ofPart(['targetKm' => -1])],
            ['targetKm', $ofPart(['targetKm' => 1.5])],
            ['targetKm', $ofPart(['targetKm' => 2147483648])], // não cabe na coluna INTEGER
            ['dueDate', $ofPart(['trigger' => 'DATA'])],
            ['dueDate', $ofPart(['trigger' => 'DATA', 'dueDate' => '30-11-2026'])],
            // Alerta de prazo
            ['deadlineId', $ofDeadline(['deadlineId' => null])],
            ['deadlineId', $ofDeadline(['deadlineId' => 'abc'])],
            ['partId', $ofDeadline(['partId' => $part->id])],
            ['trigger', $ofDeadline(['trigger' => 'KM', 'targetKm' => 65000])],
        ];

        foreach ($cases as $number => [$field, $body]) {
            $response = $this->postJson('/alerts', $body);

            $this->assertSame(
                [400, $field],
                [$response->status(), $response->json('errors.0.field')],
                "caso {$number}: ".json_encode($body),
            );
        }
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_create_for_something_that_is_not_of_the_vehicle_is_404(): void
    {
        $vehicle = $this->vehicle();
        $part = $this->part($vehicle);
        $deadline = $this->deadline($vehicle);
        $other = $this->vehicle(plate: 'ZZ-99-ZZ');
        $otherPart = $this->part($other);
        $otherDeadline = $this->deadline($other);

        // Controlo: a rota existe e o pedido certo funciona.
        $this->postJson('/alerts', $this->partBody($part))->assertCreated();

        $cases = [
            $this->partBody($part, ['vehicleId' => (string) Str::uuid()]),
            $this->partBody($part, ['partId' => (string) Str::uuid()]),
            $this->partBody($part, ['partId' => $otherPart->id]),
            $this->deadlineBody($deadline, ['deadlineId' => $otherDeadline->id]),
            $this->deadlineBody($deadline, ['type' => 'SEGURO']), // o prazo é de IUC
        ];

        foreach ($cases as $body) {
            $this->postJson('/alerts', $body)->assertNotFound();
        }
        $this->assertDatabaseCount('alerts', 1);
    }

    public function test_a_second_open_alert_is_a_409_until_the_first_is_closed(): void
    {
        $vehicle = $this->vehicle();
        $part = $this->part($vehicle);
        $deadline = $this->deadline($vehicle);

        $first = $this->postJson('/alerts', $this->partBody($part))->assertCreated()->json('id');
        $this->postJson('/alerts', $this->deadlineBody($deadline))->assertCreated();

        // A mesma peça com outro gatilho também conta: um alerta aberto por peça (R1).
        $this->postJson('/alerts', $this->partBody($part, ['trigger' => 'DATA', 'dueDate' => '2026-12-10']))
            ->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json');
        $this->postJson('/alerts', $this->deadlineBody($deadline))->assertStatus(409);
        $this->assertDatabaseCount('alerts', 2);

        Alert::whereKey($first)->update(['status' => 'FECHADO', 'closed_at' => now()]);

        $this->postJson('/alerts', $this->partBody($part))->assertCreated();
    }

    public function test_create_for_a_paid_deadline_or_a_part_without_that_limit_is_409(): void
    {
        $vehicle = $this->vehicle();

        $cases = [
            $this->deadlineBody($this->deadline($vehicle, paid: true)),
            $this->partBody($this->part($vehicle, ['interval_km' => null])),
            $this->partBody(
                $this->part($vehicle, ['interval_months' => null]),
                ['trigger' => 'DATA', 'dueDate' => '2026-12-10'],
            ),
        ];

        foreach ($cases as $body) {
            $this->postJson('/alerts', $body)->assertStatus(409);
        }
        $this->assertDatabaseCount('alerts', 0);
    }

    // ---------- GET /alerts e GET /alerts/{alertId} ----------

    public function test_list_returns_the_alerts_of_the_user_newest_first(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $second = $this->vehicle($userId, 'CC-11-CC');

        // O mais recente é gravado primeiro: ordenar pelo id dava outra ordem.
        $this->travelTo('2026-11-25 11:00:00');
        $newest = $this->alert($this->part($vehicle));
        $this->travelTo('2026-11-25 10:00:00');
        $closed = $this->alert($this->part($second), closed: true);
        // Dois no mesmo segundo: desempata o id.
        $this->travelTo('2026-11-25 09:00:00');
        $tied = [$this->alert($this->part($vehicle))->id, $this->alert($this->deadline($vehicle))->id];
        rsort($tied);

        $this->alert($this->part($this->vehicle(plate: 'ZZ-99-ZZ')));

        $response = $this->getJson('/alerts', $this->headers($userId))
            ->assertOk()
            ->assertJsonPath('1.status', 'FECHADO')
            ->assertJsonPath('1.closedAt', '2026-11-25T10:00:00Z')
            ->assertJsonPath('1.userId', $userId);

        $this->assertSame([$newest->id, $closed->id, ...$tied], array_column($response->json(), 'id'));
    }

    public function test_list_without_a_user_returns_every_alert_and_the_filters_are_combined(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $other = $this->vehicle(plate: 'ZZ-99-ZZ');
        $wanted = $this->alert($this->part($vehicle));
        $this->alert($this->part($vehicle), closed: true);
        $this->alert($this->deadline($vehicle));
        $this->alert($this->part($other));

        $this->getJson('/alerts')->assertOk()->assertJsonCount(4);

        $this->getJson("/alerts?vehicleId={$vehicle->id}&status=ABERTO&type=MANUTENCAO")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $wanted->id);

        // O filtro não dá acesso ao veículo de outro utilizador.
        $this->getJson("/alerts?vehicleId={$other->id}", $this->headers($userId))->assertOk()->assertExactJson([]);
    }

    public function test_invalid_filters_and_user_header_are_400(): void
    {
        $alert = $this->alert($this->part($this->vehicle()));

        $cases = [
            ['vehicleId', '/alerts?vehicleId=abc', []],
            ['status', '/alerts?status=PENDENTE', []],
            ['type', '/alerts?type=IPO', []],
            ['X-User-Id', '/alerts', $this->headers('abc')],
            ['X-User-Id', "/alerts/{$alert->id}", $this->headers('abc')],
        ];

        foreach ($cases as [$field, $url, $headers]) {
            $response = $this->getJson($url, $headers);

            $this->assertSame([400, $field], [$response->status(), $response->json('errors.0.field')], $url);
        }
    }

    public function test_shows_an_alert_with_or_without_the_user_header(): void
    {
        $userId = $this->user();
        $deadline = $this->deadline($this->vehicle($userId));
        $alert = $this->alert($deadline);

        foreach ([$this->headers($userId), []] as $headers) {
            $this->getJson("/alerts/{$alert->id}", $headers)
                ->assertOk()
                ->assertExactJson([
                    'id' => $alert->id,
                    'vehicleId' => $deadline->vehicle_id,
                    'userId' => $userId,
                    'type' => 'IUC',
                    'trigger' => 'DATA',
                    'status' => 'ABERTO',
                    'title' => 'Alerta',
                    'partId' => null,
                    'deadlineId' => $deadline->id,
                    'dueDate' => '2026-11-01',
                    'targetKm' => null,
                    'kmRemaining' => null,
                    'createdAt' => '2026-11-25T12:00:00Z',
                    'closedAt' => null,
                ]);
        }
    }

    public function test_show_of_another_users_unknown_or_malformed_alert_is_404(): void
    {
        $userId = $this->user();
        $alert = $this->alert($this->part($this->vehicle($userId)));

        // Controlo: a rota existe e o dono vê o alerta.
        $this->getJson("/alerts/{$alert->id}", $this->headers($userId))->assertOk();

        $this->getJson("/alerts/{$alert->id}", $this->headers($this->user()))->assertNotFound();
        $this->getJson('/alerts/'.Str::uuid())->assertNotFound();
        $this->getJson('/alerts/abc')->assertNotFound();
    }
}
