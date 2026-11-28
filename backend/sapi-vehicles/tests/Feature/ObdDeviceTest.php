<?php

namespace Tests\Feature;

use App\Models\ObdDevice;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Emparelhamento do OBD (docs/api/sapi-vehicles.yaml): PUT, GET e DELETE /vehicles/{vehicleId}/obd-device
 * e GET /obd-devices/{deviceId}, usado pelo Microserviço OBD.
 * Um veículo tem no máximo um dispositivo e um dispositivo só pode estar num veículo.
 */
class ObdDeviceTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE = 'OBD-7F3A-0001';

    private const OTHER_DEVICE = 'OBD-7F3A-0002';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-25 10:00:00', 'UTC'));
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

    private function vehicle(?string $userId = null, string $plate = 'AB-24-CD'): Vehicle
    {
        return Vehicle::create([
            'user_id' => $userId ?? $this->user(),
            'type' => 'CARRO',
            'brand' => 'Volkswagen',
            'model' => 'Golf',
            'first_registration' => '2021-06',
            'plate' => $plate,
            'km' => 60000,
        ]);
    }

    /** A device paired directly in the database, so GET and DELETE do not depend on PUT. */
    private function device(Vehicle $vehicle, string $deviceId = self::DEVICE, array $overrides = []): ObdDevice
    {
        return ObdDevice::create(array_merge([
            'device_id' => $deviceId,
            'vehicle_id' => $vehicle->id,
            'name' => 'OBD do Golf',
            'paired_at' => '2026-11-06 10:48:00+00',
            'last_reading_at' => null,
        ], $overrides));
    }

    private function reading(Vehicle $vehicle, string $deviceId = self::DEVICE): void
    {
        $vehicle->obdReadings()->create([
            'device_id' => $deviceId,
            'read_at' => '2026-11-20 08:00:00+00',
            'km' => 60000,
        ]);
    }

    private function pair(Vehicle $vehicle, array $body, array $headers = []): TestResponse
    {
        return $this->putJson("/vehicles/{$vehicle->id}/obd-device", $body, $headers);
    }

    private function assertProblem(TestResponse $response, int $status): TestResponse
    {
        return $response->assertStatus($status)->assertHeader('Content-Type', 'application/problem+json');
    }

    // ---------------------------------------------------------------------------------------------
    // PUT /vehicles/{vehicleId}/obd-device
    // ---------------------------------------------------------------------------------------------

    public function test_pairs_a_device_and_returns_it(): void
    {
        $vehicle = $this->vehicle();

        $this->pair($vehicle, ['deviceId' => self::DEVICE, 'name' => 'OBD do Golf'])
            ->assertOk()
            ->assertExactJson([
                'deviceId' => self::DEVICE,
                'name' => 'OBD do Golf',
                'vehicleId' => $vehicle->id,
                'pairedAt' => '2026-11-25T10:00:00Z',
                'lastReadingAt' => null,
            ]);

        $this->assertDatabaseHas('obd_devices', [
            'device_id' => self::DEVICE,
            'vehicle_id' => $vehicle->id,
            'name' => 'OBD do Golf',
        ]);
        $this->assertDatabaseCount('obd_devices', 1);
    }

    public function test_the_name_is_optional(): void
    {
        $this->pair($this->vehicle(), ['deviceId' => self::DEVICE])
            ->assertOk()
            ->assertJsonPath('name', null);

        $this->pair($this->vehicle(plate: 'ZZ-99-ZZ'), ['deviceId' => self::OTHER_DEVICE, 'name' => null])
            ->assertOk()
            ->assertJsonPath('name', null);
    }

    public function test_pairing_the_same_device_again_keeps_the_dates_and_changes_the_name(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle, overrides: ['last_reading_at' => '2026-11-20 08:00:00+00']);

        $this->pair($vehicle, ['deviceId' => self::DEVICE, 'name' => 'Novo nome'])
            ->assertOk()
            ->assertExactJson([
                'deviceId' => self::DEVICE,
                'name' => 'Novo nome',
                'vehicleId' => $vehicle->id,
                'pairedAt' => '2026-11-06T10:48:00Z',
                'lastReadingAt' => '2026-11-20T08:00:00Z',
            ]);

        // PUT substitui: sem name, o nome fica vazio.
        $this->pair($vehicle, ['deviceId' => self::DEVICE])
            ->assertOk()
            ->assertJsonPath('name', null)
            ->assertJsonPath('pairedAt', '2026-11-06T10:48:00Z')
            ->assertJsonPath('lastReadingAt', '2026-11-20T08:00:00Z');

        $this->assertDatabaseCount('obd_devices', 1);
    }

    public function test_a_different_device_replaces_the_current_one_and_resets_the_dates(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle, overrides: ['last_reading_at' => '2026-11-20 08:00:00+00']);
        $this->reading($vehicle);

        $this->pair($vehicle, ['deviceId' => self::OTHER_DEVICE])
            ->assertOk()
            ->assertExactJson([
                'deviceId' => self::OTHER_DEVICE,
                'name' => null,
                'vehicleId' => $vehicle->id,
                'pairedAt' => '2026-11-25T10:00:00Z',
                'lastReadingAt' => null,
            ]);

        $this->assertDatabaseCount('obd_devices', 1);
        $this->assertDatabaseMissing('obd_devices', ['device_id' => self::DEVICE]);
        $this->assertDatabaseCount('obd_readings', 1); // as leituras ficam

        // O dispositivo antigo fica livre para outro veículo.
        $this->pair($this->vehicle(plate: 'ZZ-99-ZZ'), ['deviceId' => self::DEVICE])->assertOk();
    }

    public function test_a_device_of_another_vehicle_is_409_and_changes_nothing(): void
    {
        $userId = $this->user();
        $owner = $this->vehicle($userId);
        $this->device($owner);
        $vehicle = $this->vehicle($userId, 'ZZ-99-ZZ');
        $this->device($vehicle, self::OTHER_DEVICE);

        $this->assertProblem($this->pair($vehicle, ['deviceId' => self::DEVICE]), 409);

        // Nenhum dos dois muda: o veículo não perde o dispositivo que já tinha.
        $this->assertDatabaseHas('obd_devices', ['device_id' => self::DEVICE, 'vehicle_id' => $owner->id]);
        $this->assertDatabaseHas('obd_devices', ['device_id' => self::OTHER_DEVICE, 'vehicle_id' => $vehicle->id]);
        $this->assertDatabaseCount('obd_devices', 2);
    }

    public function test_the_409_of_another_users_device_reveals_nothing_about_its_vehicle(): void
    {
        $owner = $this->vehicle();
        $this->device($owner);
        $userId = $this->user();
        $vehicle = $this->vehicle($userId, 'ZZ-99-ZZ');

        $response = $this->assertProblem(
            $this->pair($vehicle, ['deviceId' => self::DEVICE], ['X-User-Id' => $userId]),
            409,
        );

        foreach ([$owner->id, $owner->user_id, $owner->plate] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
        $this->assertDatabaseHas('obd_devices', ['device_id' => self::DEVICE, 'vehicle_id' => $owner->id]);
    }

    /**
     * Dois pedidos ao mesmo tempo: outro veículo fica com o dispositivo entre a verificação e a gravação.
     * É a base de dados que o impede (chave primária), e a resposta tem de ser 409 e não 500.
     * O teste usa o evento "creating", por isso o dispositivo tem de ser criado através do Eloquent.
     */
    public function test_a_device_taken_at_the_same_time_is_409(): void
    {
        $other = $this->vehicle();
        $vehicle = $this->vehicle(plate: 'ZZ-99-ZZ');
        $raced = false;

        ObdDevice::creating(function () use ($other, &$raced): void {
            $raced = true;
            DB::table('obd_devices')->insert(['device_id' => self::DEVICE, 'vehicle_id' => $other->id]);
        });

        $this->assertProblem($this->pair($vehicle, ['deviceId' => self::DEVICE]), 409);

        $this->assertTrue($raced);
        $this->assertDatabaseMissing('obd_devices', ['vehicle_id' => $vehicle->id]);
    }

    public function test_accepts_the_longest_device_id_and_name(): void
    {
        $deviceId = str_repeat('a', 46).'_Z-9';
        $name = str_repeat('é', 60);

        $this->pair($this->vehicle(), ['deviceId' => $deviceId, 'name' => $name])
            ->assertOk()
            ->assertJsonPath('deviceId', $deviceId)
            ->assertJsonPath('name', $name);
    }

    public function test_an_invalid_body_is_400_and_changes_nothing(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);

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
            ['deviceId', ['deviceId' => 'OBD+1']],
            ['deviceId', ['deviceId' => 'OBD#1']],
            ['deviceId', ['deviceId' => 'OBD-ção']],
            ['name', ['deviceId' => self::OTHER_DEVICE, 'name' => str_repeat('a', 61)]],
            ['name', ['deviceId' => self::OTHER_DEVICE, 'name' => 123]],
        ];

        foreach ($cases as [$field, $body]) {
            $response = $this->pair($vehicle, $body);

            $this->assertSame(
                [400, $field],
                [$response->status(), $response->json('errors.0.field')],
                json_encode($body),
            );
        }

        $this->assertDatabaseHas('obd_devices', ['device_id' => self::DEVICE, 'name' => 'OBD do Golf']);
        $this->assertDatabaseCount('obd_devices', 1);
    }

    public function test_fields_that_are_not_part_of_the_pairing_are_ignored(): void
    {
        $vehicle = $this->vehicle();
        $other = $this->vehicle(plate: 'ZZ-99-ZZ');

        $this->pair($vehicle, [
            'deviceId' => self::DEVICE,
            'vehicleId' => $other->id,
            'pairedAt' => '2020-01-01T00:00:00Z',
            'lastReadingAt' => '2020-01-01T00:00:00Z',
        ])
            ->assertOk()
            ->assertJsonPath('vehicleId', $vehicle->id)
            ->assertJsonPath('pairedAt', '2026-11-25T10:00:00Z')
            ->assertJsonPath('lastReadingAt', null);
    }

    public function test_pairing_another_users_vehicle_is_404(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);

        // O dono emparelha: assim o 404 seguinte não vem de a rota não existir.
        $this->pair($vehicle, ['deviceId' => self::DEVICE], ['X-User-Id' => $userId])->assertOk();

        $this->assertProblem(
            $this->pair($vehicle, ['deviceId' => self::OTHER_DEVICE], ['X-User-Id' => $this->user()]),
            404,
        );

        $this->assertDatabaseHas('obd_devices', ['device_id' => self::DEVICE, 'vehicle_id' => $vehicle->id]);
        $this->assertDatabaseCount('obd_devices', 1);
    }

    public function test_pairing_an_unknown_or_malformed_vehicle_id_is_404(): void
    {
        $this->pair($this->vehicle(), ['deviceId' => self::DEVICE])->assertOk();

        $body = ['deviceId' => self::OTHER_DEVICE];
        $this->assertProblem($this->putJson('/vehicles/'.Str::uuid().'/obd-device', $body), 404);
        $this->assertProblem($this->putJson('/vehicles/not-a-uuid/obd-device', $body), 404);
        $this->assertDatabaseCount('obd_devices', 1);
    }

    // ---------------------------------------------------------------------------------------------
    // GET /vehicles/{vehicleId}/obd-device
    // ---------------------------------------------------------------------------------------------

    public function test_shows_the_paired_device(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $this->device($vehicle, overrides: ['last_reading_at' => '2026-11-20 08:00:00+00']);

        $this->getJson("/vehicles/{$vehicle->id}/obd-device", ['X-User-Id' => $userId])
            ->assertOk()
            ->assertExactJson([
                'deviceId' => self::DEVICE,
                'name' => 'OBD do Golf',
                'vehicleId' => $vehicle->id,
                'pairedAt' => '2026-11-06T10:48:00Z',
                'lastReadingAt' => '2026-11-20T08:00:00Z',
            ]);
    }

    public function test_showing_a_vehicle_without_device_is_404(): void
    {
        $paired = $this->vehicle();
        $this->device($paired);
        $this->getJson("/vehicles/{$paired->id}/obd-device")->assertOk();

        $unpaired = $this->vehicle(plate: 'ZZ-99-ZZ');
        $this->assertProblem($this->getJson("/vehicles/{$unpaired->id}/obd-device"), 404);
    }

    public function test_showing_the_device_of_another_users_vehicle_is_404(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $this->device($vehicle);
        $this->getJson("/vehicles/{$vehicle->id}/obd-device", ['X-User-Id' => $userId])->assertOk();

        $this->assertProblem(
            $this->getJson("/vehicles/{$vehicle->id}/obd-device", ['X-User-Id' => $this->user()]),
            404,
        );
    }

    // ---------------------------------------------------------------------------------------------
    // DELETE /vehicles/{vehicleId}/obd-device
    // ---------------------------------------------------------------------------------------------

    public function test_unpairs_only_the_device_of_that_vehicle_and_keeps_the_readings(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $this->device($vehicle);
        $this->reading($vehicle);
        $other = $this->vehicle($userId, 'ZZ-99-ZZ');
        $this->device($other, self::OTHER_DEVICE);

        $this->deleteJson("/vehicles/{$vehicle->id}/obd-device", [], ['X-User-Id' => $userId])
            ->assertNoContent();

        $this->assertDatabaseMissing('obd_devices', ['vehicle_id' => $vehicle->id]);
        $this->assertDatabaseHas('obd_devices', ['device_id' => self::OTHER_DEVICE, 'vehicle_id' => $other->id]);
        $this->assertDatabaseCount('obd_readings', 1);
        $this->assertNotNull($vehicle->fresh());

        // Já não há nada para remover, e o dispositivo pode ser emparelhado noutro lado.
        $this->assertProblem($this->deleteJson("/vehicles/{$vehicle->id}/obd-device"), 404);
        $this->pair($this->vehicle($userId, '00-AA-00'), ['deviceId' => self::DEVICE])->assertOk();
    }

    public function test_unpairing_another_users_vehicle_is_404_and_changes_nothing(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $this->device($vehicle);
        // O dono vê o dispositivo: assim o 404 seguinte não vem de a rota não existir.
        $this->getJson("/vehicles/{$vehicle->id}/obd-device", ['X-User-Id' => $userId])->assertOk();

        $this->assertProblem(
            $this->deleteJson("/vehicles/{$vehicle->id}/obd-device", [], ['X-User-Id' => $this->user()]),
            404,
        );

        $this->assertDatabaseCount('obd_devices', 1);
    }

    public function test_a_user_id_header_that_is_not_a_uuid_is_400(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);
        $url = "/vehicles/{$vehicle->id}/obd-device";
        $headers = ['X-User-Id' => 'abc'];

        $responses = [
            'PUT' => $this->putJson($url, ['deviceId' => self::DEVICE], $headers),
            'GET' => $this->getJson($url, $headers),
            'DELETE' => $this->deleteJson($url, [], $headers),
        ];

        foreach ($responses as $method => $response) {
            $this->assertSame([400, 'X-User-Id'], [$response->status(), $response->json('errors.0.field')], $method);
        }
        $this->assertDatabaseCount('obd_devices', 1);
    }

    // ---------------------------------------------------------------------------------------------
    // GET /obd-devices/{deviceId} (Microserviço OBD, sem X-User-Id)
    // ---------------------------------------------------------------------------------------------

    public function test_finds_the_vehicle_and_the_owner_of_a_device(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);
        $this->device($this->vehicle(plate: 'ZZ-99-ZZ'), self::OTHER_DEVICE);

        $this->getJson('/obd-devices/'.self::DEVICE)
            ->assertOk()
            ->assertExactJson([
                'deviceId' => self::DEVICE,
                'vehicleId' => $vehicle->id,
                'userId' => $vehicle->user_id,
            ]);
    }

    public function test_an_unknown_device_is_404(): void
    {
        $this->device($this->vehicle());
        $this->getJson('/obd-devices/'.self::DEVICE)->assertOk();

        $this->assertProblem($this->getJson('/obd-devices/'.self::OTHER_DEVICE), 404);
        $this->assertProblem($this->getJson('/obd-devices/nao.existe'), 404);
    }

    public function test_a_replaced_or_unpaired_device_is_no_longer_found(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);
        $this->getJson('/obd-devices/'.self::DEVICE)->assertOk();

        $this->pair($vehicle, ['deviceId' => self::OTHER_DEVICE])->assertOk();
        $this->getJson('/obd-devices/'.self::DEVICE)->assertNotFound();
        $this->getJson('/obd-devices/'.self::OTHER_DEVICE)->assertOk();

        $this->deleteJson("/vehicles/{$vehicle->id}/obd-device")->assertNoContent();
        $this->getJson('/obd-devices/'.self::OTHER_DEVICE)->assertNotFound();
    }
}
