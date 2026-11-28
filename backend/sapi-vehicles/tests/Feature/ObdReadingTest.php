<?php

namespace Tests\Feature;

use App\Models\ObdDevice;
use App\Models\ObdReading;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Leituras do OBD (docs/api/sapi-vehicles.yaml): POST /vehicles/{vehicleId}/readings, usado pelo Microserviço OBD,
 * e GET /vehicles/{vehicleId}/readings/latest, o estado do OBD (ObdState) que o microserviço e a EAPI Web leem.
 * O estado é o do dispositivo emparelhado agora: as leituras de dispositivos anteriores ficam guardadas, mas não
 * contam.
 */
class ObdReadingTest extends TestCase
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

    private function vehicle(?string $userId = null, string $plate = 'AB-24-CD', int $km = 60000): Vehicle
    {
        return Vehicle::create([
            'user_id' => $userId ?? $this->user(),
            'type' => 'CARRO',
            'brand' => 'Volkswagen',
            'model' => 'Golf',
            'first_registration' => '2021-06',
            'plate' => $plate,
            'km' => $km,
        ]);
    }

    /** A device paired directly in the database, so the tests do not depend on PUT /obd-device. */
    private function device(Vehicle $vehicle, string $deviceId = self::DEVICE): ObdDevice
    {
        return ObdDevice::create([
            'device_id' => $deviceId,
            'vehicle_id' => $vehicle->id,
            'name' => null,
            'paired_at' => '2026-11-06 10:48:00+00',
            'last_reading_at' => null,
        ]);
    }

    /** A reading saved directly in the database, so GET does not depend on POST. */
    private function reading(Vehicle $vehicle, string $readAt, array $overrides = []): ObdReading
    {
        return $vehicle->obdReadings()->create(array_merge([
            'device_id' => self::DEVICE,
            'read_at' => $readAt,
            'km' => 60000,
            'oil_temp' => 89.5,
            'latitude' => 37.7417,
            'longitude' => -25.671,
        ], $overrides));
    }

    /** A valid ReadingCreate, like the one the OBD microservice sends. */
    private function body(array $overrides = []): array
    {
        return array_merge([
            'deviceId' => self::DEVICE,
            'readAt' => '2026-11-25T09:59:55Z',
            'km' => 60010,
            'oilTemp' => 89.5,
            'gps' => ['latitude' => 37.7417, 'longitude' => -25.671],
        ], $overrides);
    }

    /** The ObdState of a vehicle without readings of its device (or without a device). */
    private function emptyState(Vehicle $vehicle, ?string $deviceId = null): array
    {
        return [
            'vehicleId' => $vehicle->id,
            'deviceId' => $deviceId,
            'readAt' => null,
            'km' => null,
            'oilTemp' => null,
            'gps' => null,
        ];
    }

    private function store(Vehicle $vehicle, array $body, array $headers = []): TestResponse
    {
        return $this->postJson("/vehicles/{$vehicle->id}/readings", $body, $headers);
    }

    private function latest(Vehicle $vehicle, array $headers = []): TestResponse
    {
        return $this->getJson("/vehicles/{$vehicle->id}/readings/latest", $headers);
    }

    private function lastReadingAt(string $deviceId): ?string
    {
        return ObdDevice::query()->findOrFail($deviceId)->last_reading_at?->toIso8601ZuluString();
    }

    private function assertProblem(TestResponse $response, int $status): TestResponse
    {
        return $response->assertStatus($status)->assertHeader('Content-Type', 'application/problem+json');
    }

    // ---------------------------------------------------------------------------------------------
    // POST /vehicles/{vehicleId}/readings (Microserviço OBD)
    // ---------------------------------------------------------------------------------------------

    public function test_stores_a_reading_and_returns_it_as_an_obd_state(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);

        $this->store($vehicle, $this->body())
            ->assertCreated()
            ->assertExactJson([
                'vehicleId' => $vehicle->id,
                'deviceId' => self::DEVICE,
                'readAt' => '2026-11-25T09:59:55Z',
                'km' => 60010,
                'oilTemp' => 89.5,
                'gps' => ['latitude' => 37.7417, 'longitude' => -25.671],
            ]);

        $this->assertDatabaseHas('obd_readings', [
            'vehicle_id' => $vehicle->id,
            'device_id' => self::DEVICE,
            'read_at' => '2026-11-25 09:59:55+00',
            'km' => 60010,
            'oil_temp' => 89.5,
            'latitude' => 37.7417,
            'longitude' => -25.671,
        ]);
        $this->assertDatabaseCount('obd_readings', 1);
    }

    public function test_the_reading_never_changes_the_km_of_the_vehicle(): void
    {
        $vehicle = $this->vehicle(km: 60000);
        $this->device($vehicle);

        // Inferior, igual e superior: a leitura é sempre guardada; a km do veículo só muda com PUT /mileage.
        foreach ([59000, 60000, 61000] as $km) {
            $this->store($vehicle, $this->body(['km' => $km]))->assertCreated()->assertJsonPath('km', $km);
        }

        $this->assertSame(60000, $vehicle->fresh()->km);
        $this->assertDatabaseCount('obd_readings', 3);
    }

    public function test_km_oil_temp_and_gps_can_be_null_or_missing(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);
        $nulls = ['km' => null, 'oilTemp' => null, 'gps' => null];

        $bodies = [
            $this->body($nulls),
            ['deviceId' => self::DEVICE, 'readAt' => '2026-11-25T09:59:55Z'],
        ];

        foreach ($bodies as $body) {
            $this->store($vehicle, $body)
                ->assertCreated()
                ->assertExactJson(['vehicleId' => $vehicle->id, 'deviceId' => self::DEVICE, 'readAt' => '2026-11-25T09:59:55Z'] + $nulls);
        }

        $this->assertSame(2, ObdReading::query()
            ->whereNull('km')->whereNull('oil_temp')->whereNull('latitude')->whereNull('longitude')
            ->count());
    }

    public function test_a_read_at_with_an_offset_is_stored_in_utc(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);

        $this->store($vehicle, $this->body(['readAt' => '2026-11-25T10:59:55+01:00']))
            ->assertCreated()
            ->assertJsonPath('readAt', '2026-11-25T09:59:55Z');
    }

    public function test_oil_temp_is_stored_with_one_decimal(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);

        // NUMERIC(5,1) arredonda e a resposta mostra o que ficou guardado. assertJsonPath compara com ===, por
        // isso também falha se vier como texto ("89.6"): o Eloquent dá as colunas NUMERIC como texto e o
        // frontend faz contas com estes valores (toFixed).
        $this->store($vehicle, $this->body(['oilTemp' => 89.55]))
            ->assertCreated()
            ->assertJsonPath('oilTemp', 89.6);

        $this->assertDatabaseHas('obd_readings', ['vehicle_id' => $vehicle->id, 'oil_temp' => 89.6]);
    }

    public function test_accepts_the_limits_of_each_value(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);

        $bodies = [
            $this->body(['km' => 0, 'oilTemp' => -40, 'gps' => ['latitude' => -90, 'longitude' => -180]]),
            $this->body(['km' => 2147483647, 'oilTemp' => 200, 'gps' => ['latitude' => 90, 'longitude' => 180]]),
            $this->body(['deviceId' => str_repeat('a', 46).'_Z-9']),
        ];

        foreach ($bodies as $body) {
            $this->store($vehicle, $body)->assertCreated();
        }

        $this->assertDatabaseCount('obd_readings', 3);
    }

    public function test_updates_the_last_reading_at_of_the_paired_device_only_forward(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);

        $this->store($vehicle, $this->body(['readAt' => '2026-11-25T09:59:00Z']))->assertCreated();
        $this->assertSame('2026-11-25T09:59:00Z', $this->lastReadingAt(self::DEVICE));

        // Uma leitura mais antiga (o QoS 1 pode entregar fora de ordem) é guardada, mas não faz recuar a data.
        $this->store($vehicle, $this->body(['readAt' => '2026-11-25T09:50:00Z']))->assertCreated();
        $this->assertSame('2026-11-25T09:59:00Z', $this->lastReadingAt(self::DEVICE));

        $this->store($vehicle, $this->body(['readAt' => '2026-11-25T09:59:55Z']))->assertCreated();
        $this->assertSame('2026-11-25T09:59:55Z', $this->lastReadingAt(self::DEVICE));

        // É no GET /obd-device que a EAPI o lê.
        $this->getJson("/vehicles/{$vehicle->id}/obd-device")
            ->assertOk()
            ->assertJsonPath('lastReadingAt', '2026-11-25T09:59:55Z');
        $this->assertDatabaseCount('obd_readings', 3);
    }

    public function test_a_reading_of_a_device_that_is_not_paired_with_the_vehicle_is_stored_but_changes_no_device(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);
        // O outro dispositivo está noutro veículo (por exemplo, mudou entre a V4 do microserviço e este pedido).
        $other = $this->vehicle(plate: 'ZZ-99-ZZ');
        $this->device($other, self::OTHER_DEVICE);

        $this->store($vehicle, $this->body(['deviceId' => self::OTHER_DEVICE]))
            ->assertCreated()
            ->assertJsonPath('vehicleId', $vehicle->id)
            ->assertJsonPath('deviceId', self::OTHER_DEVICE);

        $this->assertDatabaseHas('obd_readings', ['vehicle_id' => $vehicle->id, 'device_id' => self::OTHER_DEVICE]);
        $this->assertNull($this->lastReadingAt(self::DEVICE));
        $this->assertNull($this->lastReadingAt(self::OTHER_DEVICE));

        // Um veículo sem dispositivo também aceita a leitura.
        $this->store($this->vehicle(plate: '00-AA-00'), $this->body())->assertCreated();
        $this->assertDatabaseCount('obd_readings', 2);
    }

    public function test_an_invalid_body_is_400_and_stores_nothing(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);
        $without = fn (string $field): array => array_diff_key($this->body(), [$field => true]);

        // Um caso por regra.
        $cases = [
            ['deviceId', $without('deviceId')],
            ['deviceId', $this->body(['deviceId' => 123])],
            ['deviceId', $this->body(['deviceId' => str_repeat('a', 51)])],
            ['deviceId', $this->body(['deviceId' => 'OBD 1'])],
            ['readAt', $without('readAt')],
            ['readAt', $this->body(['readAt' => 1764064795])],
            ['readAt', $this->body(['readAt' => '2026-11-25T09:59:55'])], // sem fuso horário
            ['readAt', $this->body(['readAt' => '2026-11-25T09:59:55.123Z'])],
            ['readAt', $this->body(['readAt' => '2026-13-25T09:59:55Z'])],
            ['km', $this->body(['km' => -1])],
            ['km', $this->body(['km' => 1.5])],
            ['km', $this->body(['km' => 2147483648])],
            ['oilTemp', $this->body(['oilTemp' => 200.1])],
            ['oilTemp', $this->body(['oilTemp' => 'quente'])],
            ['gps', $this->body(['gps' => 'Ponta Delgada'])],
            ['gps.latitude', $this->body(['gps' => (object) []])],
            ['gps.longitude', $this->body(['gps' => ['latitude' => 37.7417]])],
            ['gps.latitude', $this->body(['gps' => ['latitude' => 90.1, 'longitude' => 0]])],
            ['gps.longitude', $this->body(['gps' => ['latitude' => 0, 'longitude' => -180.1]])],
        ];

        foreach ($cases as [$field, $body]) {
            $response = $this->store($vehicle, $body);

            $this->assertSame(
                [400, $field],
                [$response->status(), $response->json('errors.0.field')],
                json_encode($body),
            );
        }

        $this->assertDatabaseCount('obd_readings', 0);
        $this->assertNull($this->lastReadingAt(self::DEVICE));
    }

    public function test_fields_that_are_not_part_of_the_reading_are_ignored(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);
        $other = $this->vehicle(plate: 'ZZ-99-ZZ');

        $this->store($vehicle, $this->body([
            'vehicleId' => $other->id,
            'speed' => 120,
            'gps' => ['latitude' => 37.7417, 'longitude' => -25.671, 'altitude' => 30],
        ]))
            ->assertCreated()
            ->assertJsonPath('vehicleId', $vehicle->id)
            ->assertJsonPath('gps', ['latitude' => 37.7417, 'longitude' => -25.671]);

        $this->assertDatabaseHas('obd_readings', ['vehicle_id' => $vehicle->id]);
        $this->assertDatabaseMissing('obd_readings', ['vehicle_id' => $other->id]);
    }

    // ---------------------------------------------------------------------------------------------
    // GET /vehicles/{vehicleId}/readings/latest
    // ---------------------------------------------------------------------------------------------

    public function test_returns_the_most_recent_reading_of_the_paired_device(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $this->device($vehicle);

        // Guardadas da mais recente para a mais antiga: conta o readAt, não a ordem em que chegaram.
        $this->reading($vehicle, '2026-11-25 09:59:00+00', [
            'km' => 60020, 'oil_temp' => 91.5, 'latitude' => 37.75, 'longitude' => -25.68,
        ]);
        $this->travel(1)->seconds();
        $this->reading($vehicle, '2026-11-25 09:58:00+00', ['km' => 60010]);
        $this->travel(1)->seconds();
        $this->reading($vehicle, '2026-11-24 18:00:00+00', ['km' => 59990]);

        $this->latest($vehicle, ['X-User-Id' => $userId])
            ->assertOk()
            ->assertExactJson([
                'vehicleId' => $vehicle->id,
                'deviceId' => self::DEVICE,
                'readAt' => '2026-11-25T09:59:00Z',
                'km' => 60020,
                'oilTemp' => 91.5,
                'gps' => ['latitude' => 37.75, 'longitude' => -25.68],
            ]);
    }

    public function test_without_readings_only_the_paired_device_is_filled(): void
    {
        $vehicle = $this->vehicle();
        $this->latest($vehicle)->assertOk()->assertExactJson($this->emptyState($vehicle));

        // É assim que o frontend distingue "emparelhado, à espera de leituras" de "sem dispositivo".
        $this->device($vehicle);
        $this->latest($vehicle)->assertOk()->assertExactJson($this->emptyState($vehicle, self::DEVICE));
    }

    public function test_readings_of_a_previous_device_do_not_count(): void
    {
        $vehicle = $this->vehicle();
        $this->reading($vehicle, '2026-11-25 09:00:00+00'); // de DEVICE, que já não está emparelhado
        $this->device($vehicle, self::OTHER_DEVICE);

        $this->latest($vehicle)->assertOk()->assertExactJson($this->emptyState($vehicle, self::OTHER_DEVICE));

        // A leitura do dispositivo atual conta, mesmo sendo mais antiga do que a do anterior.
        $this->reading($vehicle, '2026-11-25 08:00:00+00', ['device_id' => self::OTHER_DEVICE, 'km' => 59000]);
        $this->latest($vehicle)
            ->assertOk()
            ->assertJsonPath('deviceId', self::OTHER_DEVICE)
            ->assertJsonPath('readAt', '2026-11-25T08:00:00Z')
            ->assertJsonPath('km', 59000);

        // Desemparelhado: volta tudo a nulo, mas as leituras ficam guardadas.
        ObdDevice::query()->whereKey(self::OTHER_DEVICE)->delete();
        $this->latest($vehicle)->assertOk()->assertExactJson($this->emptyState($vehicle));
        $this->assertDatabaseCount('obd_readings', 2);
    }

    public function test_the_latest_reading_counts_as_a_whole_even_with_null_values(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);
        $this->reading($vehicle, '2026-11-25 09:58:00+00');
        $this->reading($vehicle, '2026-11-25 09:59:00+00', [
            'km' => null, 'oil_temp' => null, 'latitude' => null, 'longitude' => null,
        ]);

        // Um parâmetro só conta como suportado se vier preenchido: nada vem de uma leitura anterior.
        $this->latest($vehicle)
            ->assertOk()
            ->assertExactJson(['readAt' => '2026-11-25T09:59:00Z'] + $this->emptyState($vehicle, self::DEVICE));
    }

    // ---------------------------------------------------------------------------------------------
    // Os dois endpoints
    // ---------------------------------------------------------------------------------------------

    public function test_another_users_vehicle_is_404(): void
    {
        $userId = $this->user();
        $vehicle = $this->vehicle($userId);
        $this->device($vehicle);

        // O dono consegue: assim os 404 seguintes não vêm de a rota não existir.
        $this->store($vehicle, $this->body(), ['X-User-Id' => $userId])->assertCreated();
        $this->latest($vehicle, ['X-User-Id' => $userId])->assertOk();

        $stranger = ['X-User-Id' => $this->user()];
        $this->assertProblem($this->store($vehicle, $this->body(), $stranger), 404);
        $this->assertProblem($this->latest($vehicle, $stranger), 404);
        $this->assertDatabaseCount('obd_readings', 1);
    }

    public function test_an_unknown_or_malformed_vehicle_id_is_404(): void
    {
        $vehicle = $this->vehicle();
        $this->store($vehicle, $this->body())->assertCreated();
        $this->latest($vehicle)->assertOk();

        foreach ([(string) Str::uuid(), 'not-a-uuid'] as $id) {
            $this->assertProblem($this->postJson("/vehicles/{$id}/readings", $this->body()), 404);
            $this->assertProblem($this->getJson("/vehicles/{$id}/readings/latest"), 404);
        }

        $this->assertDatabaseCount('obd_readings', 1);
    }

    public function test_a_user_id_header_that_is_not_a_uuid_is_400(): void
    {
        $vehicle = $this->vehicle();
        $this->device($vehicle);
        $headers = ['X-User-Id' => 'abc'];

        $responses = [
            'POST' => $this->store($vehicle, $this->body(), $headers),
            'GET' => $this->latest($vehicle, $headers),
        ];

        foreach ($responses as $method => $response) {
            $this->assertSame([400, 'X-User-Id'], [$response->status(), $response->json('errors.0.field')], $method);
        }
        $this->assertDatabaseCount('obd_readings', 0);
    }
}
