<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\Part;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * GET /parts (docs/api/sapi-vehicles.yaml): peças de todos os veículos filtradas, para o Microserviço
 * Manutenção e Alertas (sem X-User-Id). Os campos de cada peça já são verificados no PartsTest.
 */
class PartsFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Data fixa: dueWithinDays depende do dia de hoje.
        $this->travelTo('2026-11-25 12:00:00');
    }

    private function vehicle(int $km = 60000, string $plate = 'AB-24-CD'): Vehicle
    {
        $userId = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $userId,
            'name' => 'Demo',
            'email' => "{$userId}@example.com",
            'password_hash' => 'x',
        ]);

        return Vehicle::create([
            'user_id' => $userId,
            'type' => 'CARRO',
            'brand' => 'Volkswagen',
            'model' => 'Golf',
            'first_registration' => '2021-06',
            'plate' => $plate,
            'km' => $km,
        ]);
    }

    private function part(Vehicle $vehicle, array $overrides = []): Part
    {
        return $vehicle->parts()->create(array_merge([
            'name' => 'Peça '.Str::random(8), // o nome é único em cada veículo
            'interval_km' => 10000,
            'interval_months' => null,
            'interval_source' => 'CATALOGO',
            'last_service_km' => 55000,
            'last_service_date' => '2026-06-10',
        ], $overrides));
    }

    private function alert(Part $part, string $status = 'ABERTO'): void
    {
        Alert::create([
            'vehicle_id' => $part->vehicle_id,
            'type' => 'MANUTENCAO',
            'trigger' => 'KM',
            'status' => $status,
            'title' => $part->name,
            'part_id' => $part->id,
            'target_km' => 65000,
            'closed_at' => $status === 'FECHADO' ? now() : null,
        ]);
    }

    /** @param  array<int, Part>  $parts  as peças esperadas, em qualquer ordem e sem repetições */
    private function assertParts(array $parts, TestResponse $response): void
    {
        $response->assertOk();

        $this->assertEqualsCanonicalizing(array_column($parts, 'id'), array_column($response->json(), 'id'));
    }

    public function test_without_filters_returns_the_parts_of_every_vehicle_by_vehicle_and_plan_order(): void
    {
        $golf = $this->vehicle(km: 60000);
        $polo = $this->vehicle(km: 20000, plate: 'ZZ-99-ZZ');

        // Criadas alternadamente: ordenar só pela data de criação misturava os dois veículos.
        $golfOil = $this->part($golf);
        $poloOil = $this->part($polo, ['last_service_km' => 18000]);
        $golfBrakes = $this->part($golf);
        $poloBrakes = $this->part($polo, ['last_service_km' => 18000]);

        $byVehicle = [
            $golf->id => [$golfOil->id, $golfBrakes->id],
            $polo->id => [$poloOil->id, $poloBrakes->id],
        ];
        ksort($byVehicle);

        $response = $this->getJson('/parts')
            ->assertOk()
            ->assertJsonStructure(['*' => [
                'id', 'vehicleId', 'name', 'intervalKm', 'intervalMonths', 'intervalSource',
                'lastServiceKm', 'lastServiceDate', 'nextKm', 'nextDate', 'kmRemaining', 'daysRemaining',
            ]]);

        $this->assertSame(array_merge(...array_values($byVehicle)), array_column($response->json(), 'id'));

        // Cada peça usa a quilometragem do seu veículo.
        $parts = collect($response->json())->keyBy('id');
        $this->assertSame([$golf->id, 5000], [$parts[$golfOil->id]['vehicleId'], $parts[$golfOil->id]['kmRemaining']]);
        $this->assertSame([$polo->id, 8000], [$parts[$poloOil->id]['vehicleId'], $parts[$poloOil->id]['kmRemaining']]);
    }

    public function test_filters_by_vehicle_and_an_unknown_vehicle_gives_an_empty_list(): void
    {
        $vehicle = $this->vehicle();
        $mine = $this->part($vehicle);
        $this->part($this->vehicle(plate: 'ZZ-99-ZZ'));

        $this->assertParts([$mine], $this->getJson("/parts?vehicleId={$vehicle->id}"));

        $this->getJson('/parts?vehicleId='.Str::uuid())->assertOk()->assertExactJson([]);
    }

    public function test_km_remaining_includes_the_limit_and_the_overdue_parts(): void
    {
        $golf = $this->vehicle(km: 60000);
        $atLimit = $this->part($golf, ['last_service_km' => 51000]); // faltam 1000
        $overdue = $this->part($golf, ['last_service_km' => 45000]); // faltam -5000
        $this->part($golf, ['last_service_km' => 51001]); // faltam 1001
        $this->part($golf, ['interval_km' => null, 'interval_months' => 12]);

        // Outro veículo, com outra quilometragem: com a km errada o resultado era diferente.
        $polo = $this->vehicle(km: 5000, plate: 'ZZ-99-ZZ');
        $near = $this->part($polo, ['interval_km' => 6000, 'last_service_km' => 0]); // faltam 1000
        $this->part($polo, ['last_service_km' => 0]); // faltam 5000

        $this->assertParts([$atLimit, $overdue, $near], $this->getJson('/parts?kmRemainingLte=1000'));
    }

    public function test_due_within_days_includes_the_last_day_and_the_overdue_parts(): void
    {
        $vehicle = $this->vehicle();
        // Daqui a 5 dias é 2026-11-30. 31 de agosto + 3 meses também (novembro não tem dia 31).
        $lastDay = $this->part($vehicle, ['interval_months' => 3, 'last_service_date' => '2026-08-31']);
        $overdue = $this->part($vehicle, ['interval_months' => 12, 'last_service_date' => '2025-01-10']);
        $this->part($vehicle, ['interval_months' => 6, 'last_service_date' => '2026-06-01']); // 1 de dezembro
        $this->part($vehicle, ['last_service_date' => '2020-01-01']); // sem intervalo em meses

        $response = $this->getJson('/parts?dueWithinDays=5');

        $this->assertParts([$lastDay, $overdue], $response);
        $this->assertSame('2026-11-30', collect($response->json())->firstWhere('id', $lastDay->id)['nextDate']);
    }

    public function test_open_alert_separates_the_parts_with_and_without_an_open_alert(): void
    {
        $vehicle = $this->vehicle();
        $open = $this->part($vehicle);
        $this->alert($open, 'FECHADO');
        $this->alert($open);
        $closed = $this->part($vehicle);
        $this->alert($closed, 'FECHADO');
        $never = $this->part($vehicle);

        $this->assertParts([$open], $this->getJson('/parts?openAlert=true'));
        $this->assertParts([$closed, $never], $this->getJson('/parts?openAlert=false'));
    }

    public function test_the_filters_are_combined(): void
    {
        $vehicle = $this->vehicle();
        $wanted = $this->part($vehicle, ['last_service_km' => 50000]);
        $this->alert($this->part($vehicle, ['last_service_km' => 50000]));
        $this->part($vehicle, ['last_service_km' => 58000]); // longe da manutenção
        $this->part($this->vehicle(plate: 'ZZ-99-ZZ'), ['last_service_km' => 50000]);

        // O pedido do microserviço de alertas (docs/mqtt/mqtt-contract.md, secção 4).
        $this->assertParts(
            [$wanted],
            $this->getJson("/parts?vehicleId={$vehicle->id}&kmRemainingLte=1000&openAlert=false"),
        );
    }

    public function test_rejects_invalid_filters_naming_the_field(): void
    {
        $cases = [
            ['vehicleId', 'abc'],
            ['kmRemainingLte', 'mil'],
            ['kmRemainingLte', '2147483648'], // não cabe na coluna INTEGER
            ['kmRemainingLte', '-2147483649'],
            ['dueWithinDays', '1.5'],
            ['dueWithinDays', '-1'],
            ['dueWithinDays', '36501'],
            ['openAlert', '1'],
        ];

        foreach ($cases as [$field, $value]) {
            $response = $this->getJson("/parts?{$field}={$value}");

            $this->assertSame(
                [400, $field],
                [$response->status(), $response->json('errors.0.field')],
                "{$field} = {$value}",
            );
        }
    }
}
