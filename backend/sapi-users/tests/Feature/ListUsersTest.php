<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET /users (usado pelos endpoints /admin da EAPI). */
class ListUsersTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $name, string $email, string $role = 'USER', ?string $createdAt = null): User
    {
        $user = User::factory()->create(['name' => $name, 'email' => $email]);
        $user->role = $role;
        if ($createdAt !== null) {
            $user->created_at = $createdAt;
        }
        $user->save();

        return $user;
    }

    public function test_lists_newest_first_with_the_total_in_a_header(): void
    {
        $this->makeUser('Ana', 'ana@carmotocare.pt', 'USER', '2026-11-01T10:00:00Z');
        $this->makeUser('Bruno', 'bruno@carmotocare.pt', 'ADMIN', '2026-11-03T10:00:00Z');
        $this->makeUser('Carla', 'carla@carmotocare.pt', 'USER', '2026-11-02T10:00:00Z');

        $response = $this->getJson('/users')
            ->assertOk()
            ->assertHeader('X-Total-Count', '3');

        $this->assertSame(['Bruno', 'Carla', 'Ana'], array_column($response->json(), 'name'));
        $this->assertSame(['id', 'name', 'email', 'role', 'createdAt'], array_keys($response->json()[0]));
        $this->assertStringNotContainsString('password', $response->getContent());
    }

    public function test_limit_and_offset_page_the_result_and_the_total_ignores_them(): void
    {
        foreach (['a', 'b', 'c', 'd'] as $i => $letter) {
            $this->makeUser(strtoupper($letter), "{$letter}@carmotocare.pt", 'USER', '2026-11-0'.($i + 1).'T10:00:00Z');
        }

        $response = $this->getJson('/users?limit=2&offset=1')
            ->assertOk()
            ->assertHeader('X-Total-Count', '4');

        $this->assertSame(['C', 'B'], array_column($response->json(), 'name'));
    }

    public function test_filters_by_role(): void
    {
        $this->makeUser('Ana', 'ana@carmotocare.pt', 'ADMIN');
        $this->makeUser('Bruno', 'bruno@carmotocare.pt');

        $response = $this->getJson('/users?role=ADMIN')->assertOk()->assertHeader('X-Total-Count', '1');

        $this->assertSame(['ana@carmotocare.pt'], array_column($response->json(), 'email'));
    }

    public function test_searches_name_or_email_ignoring_case_and_treating_wildcards_as_text(): void
    {
        $this->makeUser('Ana Silva', 'ana@carmotocare.pt');
        $this->makeUser('Bruno Costa', 'bruno@exemplo.pt');
        $this->makeUser('Carla 100%', 'carla@carmotocare.pt');

        $byName = $this->getJson('/users?q=SILVA')->assertOk();
        $this->assertSame(['ana@carmotocare.pt'], array_column($byName->json(), 'email'));

        $byEmail = $this->getJson('/users?q=exemplo')->assertOk();
        $this->assertSame(['bruno@exemplo.pt'], array_column($byEmail->json(), 'email'));

        // "%" é um carácter literal: só a Carla tem um "%" no nome.
        $literal = $this->getJson('/users?q=%25')->assertOk();
        $this->assertSame(['carla@carmotocare.pt'], array_column($literal->json(), 'email'));
    }

    public function test_an_empty_database_returns_an_empty_list(): void
    {
        $this->getJson('/users')->assertOk()->assertExactJson([])->assertHeader('X-Total-Count', '0');
    }

    public function test_invalid_parameters_return_400(): void
    {
        $this->getJson('/users?role=ROOT&limit=0&offset=-1')
            ->assertStatus(400)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('errors', [
                ['field' => 'role', 'message' => 'O papel tem de ser USER ou ADMIN.'],
                ['field' => 'limit', 'message' => 'O limite tem de ser pelo menos 1.'],
                ['field' => 'offset', 'message' => 'O offset não pode ser negativo.'],
            ]);

        $this->getJson('/users?limit=101')->assertStatus(400)->assertJsonPath('errors.0.field', 'limit');
    }
}
