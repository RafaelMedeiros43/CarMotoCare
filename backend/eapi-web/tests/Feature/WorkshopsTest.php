<?php

namespace Tests\Feature;

use App\Services\JwtService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Oficinas na EAPI (docs/api/eapi-web.yaml): GET /workshops encaminha para GET /workshops da
 * sapi-workshops. A sapi-workshops é simulada.
 */
class WorkshopsTest extends TestCase
{
    private const URL = 'http://sapi-workshops.test';

    private const WORKSHOP = [
        'id' => 'node/4342520674',
        'name' => 'Yamaha',
        'type' => 'OFICINA',
        'address' => 'Rua Manuel Augusto de Amaral, 9500 Ponta Delgada',
        'latitude' => 37.7425985,
        'longitude' => -25.6728388,
        'distanceKm' => 0.3,
        'services' => null,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.sapi_workshops.url' => self::URL,
            'jwt.secret' => 'test-secret-with-more-than-32-characters!',
            'jwt.ttl' => 3600,
        ]);
    }

    private function bearer(): array
    {
        return ['Authorization' => 'Bearer '.app(JwtService::class)->issue('0b6f3a3e-6a3c-4d57-9c1b-2f1f0d6f7a11')['token']];
    }

    public function test_requires_a_valid_token(): void
    {
        Http::fake();

        $this->getJson('/workshops?lat=37.74&lon=-25.67')->assertUnauthorized();
        $this->getJson('/workshops?lat=37.74&lon=-25.67', ['Authorization' => 'Bearer not-a-token'])->assertUnauthorized();

        Http::assertNothingSent();
    }

    public function test_forwards_only_the_contract_parameters_and_returns_the_sapi_list(): void
    {
        Http::fake([self::URL.'/workshops*' => Http::response([self::WORKSHOP], 200)]);

        $this->getJson('/workshops?lat=37.74&lon=-25.67&radiusKm=25&type=OFICINA&q=yamaha&foo=x', $this->bearer())
            ->assertOk()
            ->assertExactJson([self::WORKSHOP]);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r): bool {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

            return $r->method() === 'GET'
                && str_starts_with($r->url(), self::URL.'/workshops?')
                && $query === ['lat' => '37.74', 'lon' => '-25.67', 'radiusKm' => '25', 'type' => 'OFICINA', 'q' => 'yamaha'];
        });
    }

    public function test_passes_the_400_and_turns_other_sapi_errors_into_502(): void
    {
        $errors = [['field' => 'lat', 'message' => 'The lat field is required.']];

        Http::fake([self::URL.'/workshops*' => Http::sequence()
            ->push(['type' => 'about:blank', 'title' => 'Pedido inválido', 'status' => 400, 'errors' => $errors], 400)
            ->push(['title' => 'Serviço externo indisponível', 'status' => 502, 'detail' => 'Overpass em baixo'], 502)
            ->pushFailedConnection(),
        ]);

        $this->getJson('/workshops?lon=-25.67', $this->bearer())
            ->assertStatus(400)
            ->assertJsonPath('errors', $errors);

        $this->getJson('/workshops?lat=37.74&lon=-25.67', $this->bearer())
            ->assertStatus(502)
            ->assertHeader('Content-Type', 'application/problem+json');

        // SAPI parada ou tempo esgotado.
        $this->getJson('/workshops?lat=37.74&lon=-25.67', $this->bearer())->assertStatus(502);
    }
}
