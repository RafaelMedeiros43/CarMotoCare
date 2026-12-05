<?php

namespace Tests\Feature;

use App\Services\JwtService;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Middleware "admin" e endpoints GET /admin/... */
class AdminTest extends TestCase
{
    private const USERS_URL = 'http://sapi-users.test';

    private const VEHICLES_URL = 'http://sapi-vehicles.test';

    private const SECRET = 'test-secret-with-more-than-32-characters!';

    private const ADMIN_ID = '11111111-1111-4111-8111-111111111111';

    private const USER_ID = '0b6f3a3e-6a3c-4d57-9c1b-2f1f0d6f7a11';

    private const USER = [
        'id' => self::USER_ID,
        'name' => 'Miguel Santos',
        'email' => 'miguel@carmotocare.pt',
        'role' => 'USER',
        'createdAt' => '2026-11-06T10:48:00Z',
    ];

    private const ADMIN = [
        'id' => self::ADMIN_ID,
        'name' => 'Ana Admin',
        'email' => 'ana@carmotocare.pt',
        'role' => 'ADMIN',
        'createdAt' => '2026-11-01T09:00:00Z',
    ];

    private const VEHICLE = [
        'id' => '5d1f6f5e-9a3b-4c7e-8f2a-3b9c1d4e7a10',
        'userId' => self::USER_ID,
        'type' => 'CARRO',
        'brand' => 'Volkswagen',
        'model' => 'Golf',
        'firstRegistration' => '2018-03',
        'plate' => 'AA-00-BB',
        'km' => 120000,
        'nextService' => null,
        'openAlerts' => 0,
        'createdAt' => '2026-11-06T10:48:00Z',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.sapi_users.url' => self::USERS_URL,
            'services.sapi_vehicles.url' => self::VEHICLES_URL,
            'jwt.secret' => self::SECRET,
            'jwt.ttl' => 3600,
        ]);
    }

    private function adminBearer(): array
    {
        return ['Authorization' => 'Bearer '.app(JwtService::class)->issue(self::ADMIN_ID, 'ADMIN')['token']];
    }

    private function userBearer(): array
    {
        return ['Authorization' => 'Bearer '.app(JwtService::class)->issue(self::USER_ID)['token']];
    }

    /** @return array<int, string> */
    private function adminPaths(): array
    {
        return [
            '/admin/stats',
            '/admin/users',
            '/admin/users/'.self::USER_ID,
            '/admin/users/'.self::USER_ID.'/vehicles',
        ];
    }

    // ---------- access control ----------

    public function test_admin_routes_require_a_token(): void
    {
        Http::fake();

        foreach ($this->adminPaths() as $path) {
            $this->getJson($path)->assertUnauthorized();
        }

        Http::assertNothingSent();
    }

    public function test_a_normal_user_gets_403_and_nothing_is_sent_to_the_sapis(): void
    {
        Http::fake();

        foreach ($this->adminPaths() as $path) {
            $this->getJson($path, $this->userBearer())
                ->assertForbidden()
                ->assertHeader('Content-Type', 'application/problem+json')
                ->assertJsonPath('title', 'Acesso negado')
                ->assertJsonPath('detail', 'Esta operação requer permissões de administrador.');
        }

        Http::assertNothingSent();
    }

    public function test_a_token_without_the_role_claim_is_a_normal_user(): void
    {
        Http::fake();

        // Token como os emitidos antes de existir o claim "role".
        $old = JWT::encode(['sub' => self::ADMIN_ID, 'iat' => time(), 'exp' => time() + 3600], self::SECRET, 'HS256');

        $this->getJson('/admin/users', ['Authorization' => 'Bearer '.$old])->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_a_role_other_than_admin_in_the_token_does_not_grant_access(): void
    {
        Http::fake();

        foreach (['admin', 'SUPERUSER', true, ['ADMIN']] as $role) {
            $token = JWT::encode(['sub' => self::ADMIN_ID, 'role' => $role, 'iat' => time(), 'exp' => time() + 3600], self::SECRET, 'HS256');

            $this->getJson('/admin/users', ['Authorization' => 'Bearer '.$token])->assertForbidden();
        }

        Http::assertNothingSent();
    }

    public function test_normal_routes_keep_working_for_an_admin(): void
    {
        Http::fake([self::USERS_URL.'/users/'.self::ADMIN_ID => Http::response(self::ADMIN)]);

        $this->getJson('/users/me', $this->adminBearer())
            ->assertOk()
            ->assertJsonPath('role', 'ADMIN');
    }

    // ---------- GET /admin/users ----------

    public function test_list_users_passes_the_filters_and_returns_the_total_header(): void
    {
        Http::fake([self::USERS_URL.'/users*' => Http::response([self::USER], 200, ['X-Total-Count' => '41'])]);

        $this->getJson('/admin/users?q=miguel&role=user&limit=10&offset=20', $this->adminBearer())
            ->assertOk()
            ->assertHeader('X-Total-Count', '41')
            ->assertExactJson([self::USER]);

        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && str_starts_with($r->url(), self::USERS_URL.'/users?')
            && $r['q'] === 'miguel' && $r['role'] === 'USER' && $r['limit'] === '10' && $r['offset'] === '20');
    }

    public function test_list_users_without_filters_sends_none(): void
    {
        Http::fake([self::USERS_URL.'/users*' => Http::response([self::ADMIN, self::USER], 200, ['X-Total-Count' => '2'])]);

        $this->getJson('/admin/users?q=', $this->adminBearer())->assertOk()->assertJsonCount(2);

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), self::USERS_URL.'/users') && ! isset($r['q']));
    }

    public function test_list_users_never_returns_fields_beyond_the_contract(): void
    {
        Http::fake([self::USERS_URL.'/users*' => Http::response([self::USER + ['passwordHash' => 'x']], 200, ['X-Total-Count' => '1'])]);

        $response = $this->getJson('/admin/users', $this->adminBearer())->assertOk()->assertExactJson([self::USER]);

        $this->assertStringNotContainsString('assword', $response->getContent());
    }

    public function test_list_users_rejects_invalid_parameters_without_calling_the_sapi(): void
    {
        Http::fake();

        $this->getJson('/admin/users?role=ROOT&limit=0&offset=-1', $this->adminBearer())
            ->assertStatus(400)
            ->assertJsonPath('errors', [
                ['field' => 'role', 'message' => 'O papel tem de ser USER ou ADMIN.'],
                ['field' => 'limit', 'message' => 'O limite tem de ser pelo menos 1.'],
                ['field' => 'offset', 'message' => 'O offset não pode ser negativo.'],
            ]);

        Http::assertNothingSent();
    }

    public function test_list_users_returns_502_when_the_sapi_is_down(): void
    {
        Http::fake([self::USERS_URL.'/users*' => Http::response('', 503)]);

        $this->getJson('/admin/users', $this->adminBearer())->assertStatus(502);
    }

    // ---------- GET /admin/users/{userId} ----------

    public function test_show_user_returns_the_account(): void
    {
        Http::fake([self::USERS_URL.'/users/'.self::USER_ID => Http::response(self::USER)]);

        $this->getJson('/admin/users/'.self::USER_ID, $this->adminBearer())
            ->assertOk()
            ->assertExactJson(self::USER);
    }

    public function test_show_unknown_user_returns_404(): void
    {
        Http::fake([self::USERS_URL.'/users/*' => Http::response([
            'type' => 'about:blank', 'title' => 'Não encontrado', 'status' => 404, 'detail' => 'A conta não existe.',
        ], 404)]);

        $this->getJson('/admin/users/'.self::USER_ID, $this->adminBearer())
            ->assertNotFound()
            ->assertJsonPath('detail', 'A conta não existe.');
    }

    public function test_an_id_that_is_not_a_uuid_is_404_without_calling_the_sapis(): void
    {
        Http::fake();

        $this->getJson('/admin/users/not-a-uuid', $this->adminBearer())->assertNotFound();
        $this->getJson('/admin/users/not-a-uuid/vehicles', $this->adminBearer())->assertNotFound();

        Http::assertNothingSent();
    }

    // ---------- GET /admin/users/{userId}/vehicles ----------

    public function test_user_vehicles_are_read_on_behalf_of_that_user(): void
    {
        Http::fake([
            self::USERS_URL.'/users/'.self::USER_ID => Http::response(self::USER),
            self::VEHICLES_URL.'/vehicles*' => Http::response([self::VEHICLE], 200, ['X-Total-Count' => '1']),
        ]);

        $this->getJson('/admin/users/'.self::USER_ID.'/vehicles?type=CARRO&limit=5', $this->adminBearer())
            ->assertOk()
            ->assertHeader('X-Total-Count', '1')
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', self::VEHICLE['id']);

        // X-User-Id é o utilizador consultado, não o administrador do token.
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), self::VEHICLES_URL.'/vehicles')
            && $r->header('X-User-Id') === [self::USER_ID]
            && $r['type'] === 'CARRO' && $r['limit'] === '5');
    }

    public function test_vehicles_of_an_unknown_user_are_404_and_the_vehicles_sapi_is_not_called(): void
    {
        Http::fake([
            self::USERS_URL.'/users/*' => Http::response([
                'type' => 'about:blank', 'title' => 'Não encontrado', 'status' => 404, 'detail' => 'A conta não existe.',
            ], 404),
            self::VEHICLES_URL.'/*' => Http::response([]),
        ]);

        $this->getJson('/admin/users/'.self::USER_ID.'/vehicles', $this->adminBearer())->assertNotFound();

        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), self::VEHICLES_URL));
    }

    // ---------- GET /admin/stats ----------

    public function test_stats_count_users_and_admins_from_the_total_header(): void
    {
        Http::fake(function (Request $request) {
            return Http::response([self::USER], 200, [
                'X-Total-Count' => ($request['role'] ?? null) === 'ADMIN' ? '2' : '57',
            ]);
        });

        $this->getJson('/admin/stats', $this->adminBearer())
            ->assertOk()
            ->assertExactJson(['users' => ['total' => 57, 'admins' => 2]]);

        Http::assertSent(fn (Request $r) => (string) $r['limit'] === '1' && ($r['role'] ?? null) === 'ADMIN');
    }
}
