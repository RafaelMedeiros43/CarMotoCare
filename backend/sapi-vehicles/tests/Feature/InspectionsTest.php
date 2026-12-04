<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Deadline;
use App\Models\Inspection;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Inspeções (docs/api/sapi-vehicles.yaml): GET/POST /vehicles/{vehicleId}/inspections,
 * GET /vehicles/{vehicleId}/inspections/{inspectionId} e GET /inspections.
 */
class InspectionsTest extends TestCase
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

    private function vehicle(?string $userId = null, string $plate = 'AB-24-CD', string $type = 'CARRO', string $firstRegistration = '2021-06'): Vehicle
    {
        return Vehicle::create([
            'user_id' => $userId ?? $this->user(),
            'type' => $type,
            'brand' => 'Volkswagen',
            'model' => 'Golf',
            'first_registration' => $firstRegistration,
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
            'paid_at' => $paid ? '2024-11-20' : null,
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

    /** Inspeção já registada, gravada diretamente na base. */
    private function inspection(Vehicle $vehicle, string $date, string $result = 'APROVADA', ?string $createdAt = null): Inspection
    {
        $inspection = Inspection::create([
            'vehicle_id' => $vehicle->id,
            'date' => $date,
            'result' => $result,
            'amount' => 35.5,
            'km' => 60000,
            'valid_until' => $result === 'APROVADA' ? '2099-01-01' : null,
        ]);
        if ($createdAt !== null) {
            $inspection->forceFill(['created_at' => $createdAt])->save();
        }

        return $inspection;
    }

    /** Corpo válido do registo (InspectionCreate). */
    private function body(array $override = []): array
    {
        return array_merge([
            'date' => '2026-11-20',
            'result' => 'APROVADA',
            'amount' => 35.5,
            'deficiencies' => [['description' => 'Escovas gastas', 'severity' => 'LIGEIRA']],
        ], $override);
    }

    // ---------- POST /vehicles/{vehicleId}/inspections ----------

    public function test_an_approved_inspection_closes_the_pending_deadline_creates_the_next_one_and_closes_its_alert(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $pending = $this->deadline($vehicle, 'INSPECAO', '2026-11-30');
        $inspectionAlert = $this->alert($pending);
        $iucAlert = $this->alert($this->deadline($vehicle, 'IUC', '2027-01-31'));
        $this->inspection($vehicle, '2026-11-25', 'REPROVADA'); // posterior, mas só as aprovadas contam

        $response = $this->postJson("/vehicles/{$vehicle->id}/inspections", $this->body(), $this->headers($userId))
            ->assertCreated()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('vehicleId', $vehicle->id)
            ->assertJsonPath('date', '2026-11-20')
            ->assertJsonPath('result', 'APROVADA')
            ->assertJsonPath('km', 68420) // vem do veículo
            ->assertJsonPath('validUntil', '2028-11-20')
            ->assertJsonPath('deficiencies', [['description' => 'Escovas gastas', 'severity' => 'LIGEIRA']])
            ->assertJsonPath('nextDeadline.type', 'INSPECAO')
            ->assertJsonPath('nextDeadline.status', 'PENDENTE')
            ->assertJsonPath('nextDeadline.dueDate', '2028-11-20')
            ->assertJsonPath('closedAlertIds', [$inspectionAlert->id]);

        $this->assertSame(
            ['id', 'vehicleId', 'date', 'result', 'amount', 'km', 'validUntil', 'deficiencies', 'createdAt', 'nextDeadline', 'closedAlertIds'],
            array_keys($response->json()),
        );
        $this->assertIsNotString($response->json('amount'));
        $this->assertEquals(35.5, $response->json('amount'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $response->json('createdAt'));

        // O prazo antigo fica concluído na data da inspeção, sem valor (o valor está na inspeção).
        $pending->refresh();
        $this->assertSame('CONCLUIDO', $pending->status);
        $this->assertSame('2026-11-20', $pending->paid_at->toDateString());
        $this->assertNull($pending->amount);
        // R2: o seguinte é o único pendente do tipo.
        $this->assertSame(1, $vehicle->deadlines()->where('type', 'INSPECAO')->where('status', 'PENDENTE')->count());
        $this->assertSame('FECHADO', $inspectionAlert->fresh()->status);
        $this->assertNotNull($inspectionAlert->fresh()->closed_at);
        $this->assertSame('ABERTO', $iucAlert->fresh()->status);
        $this->assertDatabaseHas('inspection_deficiencies', ['inspection_id' => $response->json('id'), 'description' => 'Escovas gastas']);
    }

    public function test_the_validity_depends_on_the_type_and_the_age_of_the_vehicle(): void
    {
        foreach ([
            // tipo, 1.ª matrícula, data da inspeção, validade
            ['CARRO', '2021-06', '2026-11-20', '2028-11-20'], // 7 anos na nova data: +2
            ['CARRO', '2020-11', '2026-11-20', '2028-11-20'], // 8 anos certos na nova data: ainda +2
            ['CARRO', '2020-10', '2026-11-20', '2027-11-20'], // mais de 8 anos na nova data: +1
            ['MOTO', '2010-01', '2024-02-29', '2026-02-28'],  // moto: +2 sempre (29 de fevereiro passa a 28)
        ] as $i => [$type, $firstRegistration, $date, $validUntil]) {
            $vehicle = $this->vehicle(plate: "AA-0{$i}-AA", type: $type, firstRegistration: $firstRegistration);

            $this->postJson("/vehicles/{$vehicle->id}/inspections", $this->body(['date' => $date]))
                ->assertCreated()
                ->assertJsonPath('validUntil', $validUntil)
                ->assertJsonPath('nextDeadline.dueDate', $validUntil)
                // Sem prazo pendente nem alerta: só cria o seguinte.
                ->assertJsonPath('closedAlertIds', []);

            $this->assertSame(1, $vehicle->deadlines()->count());
        }
    }

    public function test_a_failed_inspection_keeps_the_deadline_and_the_alert_and_counts_in_the_expenses(): void
    {
        $vehicle = $this->vehicle();
        $pending = $this->deadline($vehicle, 'INSPECAO', '2026-11-30');
        $alert = $this->alert($pending);

        $response = $this->postJson("/vehicles/{$vehicle->id}/inspections", $this->body([
            'result' => 'REPROVADA',
            'amount' => 0,
            'deficiencies' => [['description' => 'Travão de mão ineficaz', 'severity' => 'GRAVE']],
        ]))
            ->assertCreated()
            ->assertJsonPath('validUntil', null)
            ->assertJsonPath('nextDeadline', null)
            ->assertJsonPath('closedAlertIds', []);

        $this->assertSame('PENDENTE', $pending->fresh()->status);
        $this->assertSame(1, $vehicle->deadlines()->count());
        $this->assertSame('ABERTO', $alert->fresh()->status);

        // R7: a inspeção entra nas despesas (VIEW expenses), com o mesmo id.
        $this->getJson("/vehicles/{$vehicle->id}/expenses")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $response->json('id'))
            ->assertJsonPath('0.category', 'INSPECAO');
    }

    public function test_an_approved_inspection_older_than_another_approved_one_does_not_touch_the_deadline(): void
    {
        $vehicle = $this->vehicle();
        $this->inspection($vehicle, '2026-06-10');
        $pending = $this->deadline($vehicle, 'INSPECAO', '2028-06-10');
        $alert = $this->alert($pending);

        $this->postJson("/vehicles/{$vehicle->id}/inspections", $this->body(['date' => '2025-05-15']))
            ->assertCreated()
            ->assertJsonPath('validUntil', '2027-05-15') // a validade é sempre calculada (R6)
            ->assertJsonPath('nextDeadline', null)
            ->assertJsonPath('closedAlertIds', []);

        $this->assertSame('PENDENTE', $pending->fresh()->status);
        $this->assertSame(1, $vehicle->deadlines()->count());
        $this->assertSame('ABERTO', $alert->fresh()->status);
        $this->assertSame(2, $vehicle->inspections()->count());
    }

    public function test_create_reports_invalid_fields_by_name(): void
    {
        $vehicle = $this->vehicle();
        $deficiency = ['description' => 'Escovas gastas', 'severity' => 'LIGEIRA'];

        foreach ([
            [['date' => null], 'date'],
            [['date' => '20-11-2026'], 'date'],
            [['date' => now()->addDay()->toDateString()], 'date'],
            [['result' => null], 'result'],
            [['result' => 'APROVADO'], 'result'],
            [['amount' => null], 'amount'],
            [['amount' => -1], 'amount'],
            [['amount' => 10.555], 'amount'],
            [['amount' => 100000000], 'amount'],
            [['deficiencies' => 'nenhuma'], 'deficiencies'],
            [['deficiencies' => array_fill(0, 51, $deficiency)], 'deficiencies'],
            [['deficiencies' => [['severity' => 'LIGEIRA']]], 'deficiencies.0.description'],
            [['deficiencies' => [['description' => str_repeat('a', 256), 'severity' => 'LIGEIRA']]], 'deficiencies.0.description'],
            [['deficiencies' => [['description' => 'Escovas gastas', 'severity' => 'MEDIA']]], 'deficiencies.0.severity'],
        ] as [$override, $field]) {
            // null = campo em falta.
            $body = array_filter($this->body($override), fn ($value) => $value !== null);

            $this->postJson("/vehicles/{$vehicle->id}/inspections", $body)
                ->assertStatus(400)
                ->assertHeader('Content-Type', 'application/problem+json')
                ->assertJsonPath('errors.0.field', $field);
        }

        $this->assertSame(0, $vehicle->inspections()->count());
    }

    public function test_create_on_another_users_or_unknown_vehicle_is_404_and_the_header_must_be_a_uuid(): void
    {
        $vehicle = $this->vehicle();
        $pending = $this->deadline($vehicle, 'INSPECAO', '2026-11-30');

        $this->postJson("/vehicles/{$vehicle->id}/inspections", $this->body(), $this->headers($this->user()))
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json');
        $this->postJson('/vehicles/'.Str::uuid().'/inspections', $this->body())->assertNotFound();
        $this->postJson('/vehicles/not-a-uuid/inspections', $this->body())->assertNotFound();
        $this->postJson("/vehicles/{$vehicle->id}/inspections", $this->body(), ['X-User-Id' => 'abc'])
            ->assertStatus(400)
            ->assertJsonPath('errors.0.field', 'X-User-Id');

        $this->assertSame(0, $vehicle->inspections()->count());
        $this->assertSame('PENDENTE', $pending->fresh()->status);
    }

    // ---------- GET /vehicles/{vehicleId}/inspections ----------

    public function test_list_returns_the_inspections_of_the_vehicle_most_recent_first(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $old = $this->inspection($vehicle, '2024-11-20');
        $sameDayFirst = $this->inspection($vehicle, '2026-11-20', 'REPROVADA', '2026-11-20 09:00:00');
        $sameDayLater = $this->inspection($vehicle, '2026-11-20', 'APROVADA', '2026-11-20 15:00:00');
        $this->inspection($this->vehicle($userId, 'ZZ-99-ZZ'), '2026-11-21'); // outro veículo

        $response = $this->getJson("/vehicles/{$vehicle->id}/inspections", $this->headers($userId))
            ->assertOk()
            ->assertJsonCount(3)
            ->assertJsonPath('1.validUntil', null)
            ->assertJsonPath('1.deficiencies', []);

        $this->assertSame([$sameDayLater->id, $sameDayFirst->id, $old->id], array_column($response->json(), 'id'));

        $this->getJson("/vehicles/{$vehicle->id}/inspections", $this->headers($this->user()))->assertNotFound();
        $this->getJson('/vehicles/not-a-uuid/inspections')->assertNotFound();
    }

    // ---------- GET /vehicles/{vehicleId}/inspections/{inspectionId} ----------

    public function test_show_returns_one_inspection_with_its_deficiencies(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $inspection = $this->inspection($vehicle, '2026-11-20', 'REPROVADA');
        $inspection->deficiencies()->createMany([
            ['description' => 'Travão de mão ineficaz', 'severity' => 'GRAVE'],
            ['description' => 'Escovas gastas', 'severity' => 'LIGEIRA'],
        ]);

        $response = $this->getJson("/vehicles/{$vehicle->id}/inspections/{$inspection->id}", $this->headers($userId))
            ->assertOk()
            ->assertJsonPath('id', $inspection->id)
            ->assertJsonPath('result', 'REPROVADA')
            ->assertJsonPath('km', 60000);

        $this->assertEqualsCanonicalizing(
            [['description' => 'Travão de mão ineficaz', 'severity' => 'GRAVE'], ['description' => 'Escovas gastas', 'severity' => 'LIGEIRA']],
            $response->json('deficiencies'),
        );
    }

    public function test_show_of_another_users_vehicle_or_another_vehicles_inspection_is_404(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $inspection = $this->inspection($vehicle, '2026-11-20');
        $fromOtherVehicle = $this->inspection($this->vehicle($userId, 'ZZ-99-ZZ'), '2026-11-20');
        $path = "/vehicles/{$vehicle->id}/inspections";

        $this->getJson("{$path}/{$inspection->id}", $this->headers($this->user()))
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/problem+json');
        $this->getJson("{$path}/{$fromOtherVehicle->id}", $this->headers($userId))->assertNotFound();
        $this->getJson("{$path}/".Str::uuid())->assertNotFound();
        $this->getJson("{$path}/not-a-uuid")->assertNotFound();
    }

    // ---------- GET /inspections ----------

    public function test_pending_inspections_returns_the_pending_inspection_deadlines_with_the_vehicle(): void
    {
        $userId = $this->user();
        $a = $this->vehicle($userId, 'AA-11-AA');
        $b = $this->vehicle(plate: 'BB-22-BB', type: 'MOTO');
        $late = $this->deadline($a, 'INSPECAO', '2026-12-03');
        $soon = $this->deadline($b, 'INSPECAO', '2026-12-01');
        $this->deadline($a, 'IUC', '2026-12-01');                    // outro tipo
        $this->deadline($b, 'INSPECAO', '2024-11-20', paid: true);   // já concluído

        $response = $this->getJson('/inspections')->assertOk()->assertJsonCount(2);

        $this->assertSame([$soon->id, $late->id], array_column(array_column($response->json(), 'deadline'), 'id'));
        $this->assertSame(['deadline', 'vehicle'], array_keys($response->json('1')));
        $this->assertSame(
            ['id' => $a->id, 'userId' => $userId, 'type' => 'CARRO', 'brand' => 'Volkswagen', 'model' => 'Golf', 'plate' => 'AA-11-AA', 'km' => 68420],
            $response->json('1.vehicle'),
        );

        // dueBefore inclui o próprio dia.
        $this->getJson('/inspections?dueBefore=2026-12-01')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.deadline.id', $soon->id);
        $this->getJson('/inspections?dueBefore=01-12-2026')
            ->assertStatus(400)
            ->assertJsonPath('errors.0.field', 'dueBefore');
    }
}
