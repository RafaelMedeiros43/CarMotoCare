<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Deadline;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Prazos legais (docs/api/sapi-vehicles.yaml): GET/POST /vehicles/{vehicleId}/deadlines, o pagamento
 * (PATCH /vehicles/{vehicleId}/deadlines/{deadlineId}) e GET /deadlines.
 */
class DeadlinesTest extends TestCase
{
    use RefreshDatabase;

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
            'km' => 68420,
        ]);
    }

    private function deadline(Vehicle $vehicle, string $type, string $dueDate, bool $paid = false): Deadline
    {
        return Deadline::create([
            'vehicle_id' => $vehicle->id,
            'type' => $type,
            'status' => $paid ? 'CONCLUIDO' : 'PENDENTE',
            'due_date' => $dueDate,
            'paid_at' => $paid ? '2026-01-10' : null,
            'amount' => $paid ? 146 : null,
            'description' => $paid ? 'IUC 2025' : null,
        ]);
    }

    private function alert(Deadline $deadline): Alert
    {
        return Alert::create([
            'vehicle_id' => $deadline->vehicle_id,
            'type' => $deadline->type,
            'trigger' => 'DATA',
            'status' => 'ABERTO',
            'title' => $deadline->type,
            'deadline_id' => $deadline->id,
            'due_date' => $deadline->due_date,
        ]);
    }

    /** Corpo válido do pagamento (DeadlinePay). */
    private function payBody(): array
    {
        return ['amount' => 146.5, 'paidAt' => '2026-11-20', 'description' => 'IUC 2026', 'validUntil' => '2027-11-30'];
    }

    // ---------- POST /vehicles/{vehicleId}/deadlines ----------

    public function test_creates_a_pending_deadline_and_returns_201(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);

        $response = $this->postJson("/vehicles/{$vehicle->id}/deadlines", ['type' => 'IUC', 'dueDate' => '2027-01-31'], $this->headers($userId))
            ->assertCreated()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('vehicleId', $vehicle->id)
            ->assertJsonPath('type', 'IUC')
            ->assertJsonPath('status', 'PENDENTE')
            ->assertJsonPath('dueDate', '2027-01-31')
            ->assertJsonPath('paidAt', null)
            ->assertJsonPath('amount', null)
            ->assertJsonPath('description', null);

        $this->assertSame(
            ['id', 'vehicleId', 'type', 'status', 'dueDate', 'paidAt', 'amount', 'description', 'createdAt'],
            array_keys($response->json()),
        );
        $this->assertTrue(Str::isUuid($response->json('id')));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $response->json('createdAt'));
        $this->assertDatabaseHas('deadlines', ['id' => $response->json('id'), 'status' => 'PENDENTE', 'due_date' => '2027-01-31']);
    }

    public function test_a_deadline_in_the_past_is_accepted(): void
    {
        $vehicle = $this->vehicle();

        $this->postJson("/vehicles/{$vehicle->id}/deadlines", ['type' => 'SEGURO', 'dueDate' => '2020-01-01'])
            ->assertCreated()
            ->assertJsonPath('dueDate', '2020-01-01');
    }

    public function test_each_type_can_have_its_own_pending_deadline(): void
    {
        $vehicle = $this->vehicle();

        foreach (['IUC', 'SEGURO', 'INSPECAO'] as $type) {
            $this->postJson("/vehicles/{$vehicle->id}/deadlines", ['type' => $type, 'dueDate' => '2027-01-31'])->assertCreated();
        }

        $this->assertSame(3, $vehicle->deadlines()->count());
    }

    public function test_a_second_pending_deadline_of_the_same_type_is_a_409(): void
    {
        $vehicle = $this->vehicle();
        $this->deadline($vehicle, 'IUC', '2027-01-31');

        $this->postJson("/vehicles/{$vehicle->id}/deadlines", ['type' => 'IUC', 'dueDate' => '2028-01-31'])
            ->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('status', 409);

        $this->assertSame(1, $vehicle->deadlines()->count());
    }

    public function test_the_same_type_is_allowed_when_the_previous_one_is_already_paid(): void
    {
        $vehicle = $this->vehicle();
        $this->deadline($vehicle, 'IUC', '2026-01-31', paid: true);

        $this->postJson("/vehicles/{$vehicle->id}/deadlines", ['type' => 'IUC', 'dueDate' => '2027-01-31'])->assertCreated();
    }

    public function test_the_same_type_is_allowed_on_another_vehicle(): void
    {
        $this->deadline($this->vehicle(plate: 'AA-11-AA'), 'IUC', '2027-01-31');
        $other = $this->vehicle(plate: 'BB-22-BB');

        $this->postJson("/vehicles/{$other->id}/deadlines", ['type' => 'IUC', 'dueDate' => '2027-01-31'])->assertCreated();
    }

    public function test_create_reports_invalid_fields_by_name(): void
    {
        $vehicle = $this->vehicle();

        foreach ([
            [['type' => 'IPO', 'dueDate' => '2027-01-31'], 'type'],
            [['dueDate' => '2027-01-31'], 'type'],
            [['type' => 'IUC'], 'dueDate'],
            [['type' => 'IUC', 'dueDate' => '31/01/2027'], 'dueDate'],
            [['type' => 'IUC', 'dueDate' => '2027-02-30'], 'dueDate'],
            [['type' => 'IUC', 'dueDate' => 20270131], 'dueDate'],
        ] as [$body, $field]) {
            $this->postJson("/vehicles/{$vehicle->id}/deadlines", $body)
                ->assertStatus(400)
                ->assertHeader('Content-Type', 'application/problem+json')
                ->assertJsonPath('errors.0.field', $field);
        }

        $this->assertSame(0, $vehicle->deadlines()->count());
    }

    public function test_create_ignores_status_and_payment_fields(): void
    {
        $vehicle = $this->vehicle();

        $this->postJson("/vehicles/{$vehicle->id}/deadlines", [
            'type' => 'IUC', 'dueDate' => '2027-01-31', 'status' => 'CONCLUIDO', 'amount' => 99, 'paidAt' => '2026-01-01',
        ])
            ->assertCreated()
            ->assertJsonPath('status', 'PENDENTE')
            ->assertJsonPath('amount', null)
            ->assertJsonPath('paidAt', null);
    }

    public function test_create_on_another_users_or_unknown_vehicle_is_404(): void
    {
        $vehicle = $this->vehicle();
        $body = ['type' => 'IUC', 'dueDate' => '2027-01-31'];

        $this->postJson("/vehicles/{$vehicle->id}/deadlines", $body, $this->headers($this->user()))
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json');
        $this->postJson('/vehicles/'.Str::uuid().'/deadlines', $body)->assertNotFound();
        $this->postJson('/vehicles/not-a-uuid/deadlines', $body)->assertNotFound();

        $this->assertSame(0, $vehicle->deadlines()->count());
    }

    public function test_create_rejects_a_header_that_is_not_a_uuid(): void
    {
        $vehicle = $this->vehicle();

        $this->postJson("/vehicles/{$vehicle->id}/deadlines", ['type' => 'IUC', 'dueDate' => '2027-01-31'], ['X-User-Id' => 'abc'])
            ->assertStatus(400)
            ->assertJsonPath('errors.0.field', 'X-User-Id');
    }

    // ---------- GET /vehicles/{vehicleId}/deadlines ----------

    public function test_list_returns_the_deadlines_of_the_vehicle_pending_first(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $paidOld = $this->deadline($vehicle, 'IUC', '2025-01-31', paid: true);
        $paidRecent = $this->deadline($vehicle, 'SEGURO', '2026-03-31', paid: true);
        $pendingLate = $this->deadline($vehicle, 'INSPECAO', '2027-06-30');
        $pendingSoon = $this->deadline($vehicle, 'IUC', '2027-01-31');
        $this->deadline($this->vehicle(plate: 'ZZ-99-ZZ'), 'IUC', '2027-01-31'); // outro veículo

        $response = $this->getJson("/vehicles/{$vehicle->id}/deadlines", $this->headers($userId))
            ->assertOk()
            ->assertJsonCount(4);

        // Pendentes primeiro (data mais próxima primeiro); depois os concluídos, o mais recente primeiro.
        $this->assertSame(
            [$pendingSoon->id, $pendingLate->id, $paidRecent->id, $paidOld->id],
            array_column($response->json(), 'id'),
        );
    }

    public function test_list_shows_the_payment_data_of_a_paid_deadline_with_amount_as_a_number(): void
    {
        $vehicle = $this->vehicle();
        $this->deadline($vehicle, 'IUC', '2026-01-31', paid: true);

        $response = $this->getJson("/vehicles/{$vehicle->id}/deadlines")
            ->assertOk()
            ->assertJsonPath('0.status', 'CONCLUIDO')
            ->assertJsonPath('0.paidAt', '2026-01-10')
            ->assertJsonPath('0.description', 'IUC 2025');

        // A JSON number (146 or 146.0), not the text "146.00".
        $this->assertIsNotString($response->json('0.amount'));
        $this->assertEquals(146, $response->json('0.amount'));
    }

    public function test_list_is_empty_for_a_vehicle_without_deadlines(): void
    {
        $vehicle = $this->vehicle();

        $this->getJson("/vehicles/{$vehicle->id}/deadlines")->assertOk()->assertExactJson([]);
    }

    public function test_list_of_another_users_or_unknown_vehicle_is_404(): void
    {
        $vehicle = $this->vehicle();

        $this->getJson("/vehicles/{$vehicle->id}/deadlines", $this->headers($this->user()))->assertNotFound();
        $this->getJson('/vehicles/'.Str::uuid().'/deadlines')->assertNotFound();
        $this->getJson('/vehicles/not-a-uuid/deadlines')->assertNotFound();
    }

    // ---------- PATCH /vehicles/{vehicleId}/deadlines/{deadlineId} ----------

    public function test_pay_marks_the_deadline_paid_creates_the_next_one_and_closes_only_its_alert(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $iuc = $this->deadline($vehicle, 'IUC', '2026-11-30');
        $iucAlert = $this->alert($iuc);
        $seguroAlert = $this->alert($this->deadline($vehicle, 'SEGURO', '2027-03-31'));

        $response = $this->patchJson("/vehicles/{$vehicle->id}/deadlines/{$iuc->id}", $this->payBody(), $this->headers($userId))
            ->assertOk()
            ->assertJsonPath('deadline.id', $iuc->id)
            ->assertJsonPath('deadline.status', 'CONCLUIDO')
            ->assertJsonPath('deadline.paidAt', '2026-11-20')
            ->assertJsonPath('deadline.description', 'IUC 2026')
            ->assertJsonPath('nextDeadline.type', 'IUC')
            ->assertJsonPath('nextDeadline.status', 'PENDENTE')
            ->assertJsonPath('nextDeadline.dueDate', '2027-11-30')
            ->assertJsonPath('closedAlertIds', [$iucAlert->id]);
        $this->assertEquals(146.5, $response->json('deadline.amount'));

        $this->assertSame('FECHADO', $iucAlert->fresh()->status);
        $this->assertNotNull($iucAlert->fresh()->closed_at);
        $this->assertSame('ABERTO', $seguroAlert->fresh()->status);
        // R2: o seguinte é o único pendente do tipo.
        $this->assertSame(1, $vehicle->deadlines()->where('type', 'IUC')->where('status', 'PENDENTE')->count());
    }

    public function test_pay_without_description_or_alert_and_the_payment_appears_in_the_expenses(): void
    {
        $vehicle = $this->vehicle();
        $seguro = $this->deadline($vehicle, 'SEGURO', '2026-12-31');

        $this->patchJson("/vehicles/{$vehicle->id}/deadlines/{$seguro->id}", [
            'amount' => 320, 'paidAt' => '2026-11-15', 'validUntil' => '2027-12-31',
        ])
            ->assertOk()
            ->assertJsonPath('deadline.description', null)
            ->assertJsonPath('closedAlertIds', []);

        // A despesa é o próprio prazo pago (VIEW expenses), com o mesmo id.
        $this->getJson("/vehicles/{$vehicle->id}/expenses")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $seguro->id)
            ->assertJsonPath('0.category', 'SEGURO')
            ->assertJsonPath('0.date', '2026-11-15');
    }

    public function test_paying_a_paid_or_an_inspection_deadline_is_a_409(): void
    {
        $vehicle = $this->vehicle();
        $paid = $this->deadline($vehicle, 'IUC', '2026-01-31', paid: true);
        $inspection = $this->deadline($vehicle, 'INSPECAO', '2026-12-31');

        foreach ([$paid, $inspection] as $deadline) {
            $this->patchJson("/vehicles/{$vehicle->id}/deadlines/{$deadline->id}", $this->payBody())
                ->assertStatus(409)
                ->assertHeader('Content-Type', 'application/problem+json');
        }

        $this->assertSame(2, $vehicle->deadlines()->count());
        $this->assertSame('IUC 2025', $paid->fresh()->description);
        $this->assertSame('PENDENTE', $inspection->fresh()->status);
    }

    public function test_pay_reports_invalid_fields_by_name(): void
    {
        $vehicle = $this->vehicle();
        $iuc = $this->deadline($vehicle, 'IUC', '2026-11-30');
        $tomorrow = now()->addDay()->toDateString();

        foreach ([
            [['amount' => null], 'amount'],
            [['amount' => 0], 'amount'],
            [['amount' => 10.555], 'amount'],
            [['amount' => 100000000], 'amount'],
            [['paidAt' => null], 'paidAt'],
            [['paidAt' => '20-11-2026'], 'paidAt'],
            [['paidAt' => $tomorrow, 'validUntil' => '2099-01-01'], 'paidAt'],
            [['validUntil' => null], 'validUntil'],
            [['validUntil' => '2026-11-20'], 'validUntil'],
            [['description' => str_repeat('a', 256)], 'description'],
        ] as [$override, $field]) {
            // null = campo em falta.
            $body = array_filter(array_merge($this->payBody(), $override), fn ($value) => $value !== null);

            $this->patchJson("/vehicles/{$vehicle->id}/deadlines/{$iuc->id}", $body)
                ->assertStatus(400)
                ->assertHeader('Content-Type', 'application/problem+json')
                ->assertJsonPath('errors.0.field', $field);
        }

        $this->assertSame('PENDENTE', $iuc->fresh()->status);
        $this->assertSame(1, $vehicle->deadlines()->count());
    }

    public function test_pay_on_another_users_vehicle_or_another_vehicles_deadline_is_404(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $iuc = $this->deadline($vehicle, 'IUC', '2026-11-30');
        $fromOtherVehicle = $this->deadline($this->vehicle($userId, 'ZZ-99-ZZ'), 'IUC', '2026-11-30');
        $path = "/vehicles/{$vehicle->id}/deadlines";

        $this->patchJson("{$path}/{$iuc->id}", $this->payBody(), $this->headers($this->user()))
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json');
        $this->patchJson("{$path}/{$fromOtherVehicle->id}", $this->payBody(), $this->headers($userId))->assertNotFound();
        $this->patchJson("{$path}/".Str::uuid(), $this->payBody())->assertNotFound();
        $this->patchJson("{$path}/not-a-uuid", $this->payBody())->assertNotFound();

        $this->assertSame(2, Deadline::query()->where('status', 'PENDENTE')->count());
    }

    public function test_pay_rejects_a_header_that_is_not_a_uuid(): void
    {
        $vehicle = $this->vehicle();
        $iuc = $this->deadline($vehicle, 'IUC', '2026-11-30');

        $this->patchJson("/vehicles/{$vehicle->id}/deadlines/{$iuc->id}", $this->payBody(), ['X-User-Id' => 'abc'])
            ->assertStatus(400)
            ->assertJsonPath('errors.0.field', 'X-User-Id');
    }

    // ---------- GET /deadlines ----------

    public function test_pending_list_returns_only_pending_deadlines_of_every_vehicle_ordered_by_date(): void
    {
        $a = $this->vehicle(plate: 'AA-11-AA');
        $b = $this->vehicle(plate: 'BB-22-BB');
        $late = $this->deadline($a, 'IUC', '2027-06-30');
        $soon = $this->deadline($b, 'SEGURO', '2027-01-31');
        $this->deadline($a, 'SEGURO', '2026-01-31', paid: true);

        $response = $this->getJson('/deadlines')->assertOk()->assertJsonCount(2);

        $this->assertSame([$soon->id, $late->id], array_column($response->json(), 'id'));
    }

    public function test_pending_list_filters_by_type(): void
    {
        $vehicle = $this->vehicle();
        $this->deadline($vehicle, 'IUC', '2027-01-31');
        $seguro = $this->deadline($vehicle, 'SEGURO', '2027-02-28');

        $this->getJson('/deadlines?type=SEGURO')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $seguro->id);
    }

    public function test_pending_list_filters_by_due_before_inclusive(): void
    {
        $vehicle = $this->vehicle();
        $this->deadline($vehicle, 'IUC', '2026-12-01');
        $this->deadline($vehicle, 'SEGURO', '2026-12-02');
        $this->deadline($vehicle, 'INSPECAO', '2026-12-03');

        $response = $this->getJson('/deadlines?dueBefore=2026-12-02')->assertOk()->assertJsonCount(2);

        $this->assertSame(['2026-12-01', '2026-12-02'], array_column($response->json(), 'dueDate'));
    }

    public function test_pending_list_rejects_invalid_filters(): void
    {
        foreach (['type=IPO', 'dueBefore=31-12-2026', 'dueBefore=2026-02-30'] as $query) {
            $this->getJson("/deadlines?{$query}")
                ->assertStatus(400)
                ->assertHeader('Content-Type', 'application/problem+json');
        }
    }

    public function test_pending_list_is_empty_without_deadlines(): void
    {
        $this->getJson('/deadlines')->assertOk()->assertExactJson([]);
    }

    // ---------- PUT /vehicles/{vehicleId}/deadlines/{deadlineId}/due-date ----------

    private function dueDatePath(Deadline $deadline, ?Vehicle $vehicle = null): string
    {
        return '/vehicles/'.($vehicle->id ?? $deadline->vehicle_id)."/deadlines/{$deadline->id}/due-date";
    }

    public function test_changing_the_due_date_closes_the_alert_of_the_old_date(): void
    {
        $userId = $this->user();
        $deadline = $this->deadline($this->vehicle($userId), 'IUC', '2026-12-20');
        $alert = $this->alert($deadline);

        // Same date: nothing changes, the alert stays open.
        $this->putJson($this->dueDatePath($deadline), ['dueDate' => '2026-12-20'], $this->headers($userId))->assertOk();
        $this->assertSame('ABERTO', $alert->fresh()->status);

        $this->putJson($this->dueDatePath($deadline), ['dueDate' => '2027-03-15'], $this->headers($userId))
            ->assertOk()
            ->assertJson(['id' => $deadline->id, 'status' => 'PENDENTE', 'dueDate' => '2027-03-15', 'paidAt' => null]);

        $this->assertSame('FECHADO', $alert->fresh()->status);
    }

    public function test_the_due_date_of_a_paid_or_foreign_deadline_cannot_be_changed(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $paid = $this->deadline($vehicle, 'IUC', '2026-01-31', paid: true);
        $pending = $this->deadline($vehicle, 'SEGURO', '2027-01-31');
        $body = ['dueDate' => '2027-03-15'];

        $this->putJson($this->dueDatePath($paid), $body, $this->headers($userId))->assertStatus(409);
        $this->putJson($this->dueDatePath($pending), $body, $this->headers($this->user()))->assertNotFound();
        $this->putJson($this->dueDatePath($pending, $this->vehicle($userId, 'ZZ-99-ZZ')), $body, $this->headers($userId))->assertNotFound();
        $this->putJson($this->dueDatePath($pending), ['dueDate' => '15/03/2027'], $this->headers($userId))
            ->assertStatus(400)
            ->assertJsonPath('errors.0.field', 'dueDate');

        $this->assertSame('2027-01-31', $pending->fresh()->due_date->toDateString());
    }
}
