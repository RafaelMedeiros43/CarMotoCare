<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** users.role: valor por defeito, restrição na base de dados, exposição na API e comando users:role. */
class UserRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_accounts_are_users_and_the_role_cannot_be_set_through_the_api(): void
    {
        $this->postJson('/users', [
            'name' => 'Miguel Santos',
            'email' => 'miguel@carmotocare.pt',
            'password' => 'segredo123',
            'role' => 'ADMIN', // ignorado: não faz parte do contrato
        ])->assertCreated()->assertJsonPath('role', 'USER');

        $this->assertSame('USER', DB::table('users')->where('email', 'miguel@carmotocare.pt')->value('role'));
    }

    public function test_the_model_has_the_default_role_before_being_reloaded(): void
    {
        $user = User::create(['name' => 'Demo', 'email' => 'demo@carmotocare.pt', 'password_hash' => 'demo1234']);

        $this->assertSame('USER', $user->role);
        $this->assertFalse($user->isAdmin());
    }

    public function test_role_is_not_mass_assignable(): void
    {
        $user = User::create([
            'name' => 'Demo',
            'email' => 'demo@carmotocare.pt',
            'password_hash' => 'demo1234',
            'role' => 'ADMIN',
        ]);

        $this->assertSame('USER', $user->fresh()->role);
    }

    public function test_the_database_refuses_an_unknown_role(): void
    {
        $user = User::factory()->create();

        $this->expectException(\Illuminate\Database\QueryException::class);

        DB::table('users')->where('id', $user->id)->update(['role' => 'SUPERUSER']);
    }

    public function test_authentication_and_show_return_the_role(): void
    {
        $admin = User::factory()->create(['email' => 'ana@carmotocare.pt', 'password_hash' => 'segredo123']);
        $admin->role = User::ROLE_ADMIN;
        $admin->save();

        $this->postJson('/authentications', ['email' => 'ana@carmotocare.pt', 'password' => 'segredo123'])
            ->assertOk()
            ->assertJsonPath('role', 'ADMIN');

        $this->getJson('/users/'.$admin->id)->assertOk()->assertJsonPath('role', 'ADMIN');
    }

    public function test_command_promotes_and_demotes_by_email(): void
    {
        $ana = User::factory()->create(['email' => 'ana@carmotocare.pt']);
        $bruno = User::factory()->create(['email' => 'bruno@carmotocare.pt']);

        $this->artisan('users:role', ['email' => ' ANA@carmotocare.pt ', 'role' => 'admin'])->assertSuccessful();
        $this->assertSame('ADMIN', $ana->fresh()->role);

        // Há outro administrador, por isso já se pode retirar o papel à Ana sem --force.
        $this->artisan('users:role', ['email' => 'bruno@carmotocare.pt', 'role' => 'ADMIN'])->assertSuccessful();
        $this->artisan('users:role', ['email' => 'ana@carmotocare.pt', 'role' => 'USER'])->assertSuccessful();

        $this->assertSame('USER', $ana->fresh()->role);
        $this->assertSame('ADMIN', $bruno->fresh()->role);
    }

    public function test_command_refuses_to_demote_the_last_admin_without_force(): void
    {
        $ana = User::factory()->create(['email' => 'ana@carmotocare.pt']);
        $ana->role = User::ROLE_ADMIN;
        $ana->save();

        $this->artisan('users:role', ['email' => 'ana@carmotocare.pt', 'role' => 'USER'])->assertFailed();
        $this->assertSame('ADMIN', $ana->fresh()->role);

        $this->artisan('users:role', ['email' => 'ana@carmotocare.pt', 'role' => 'USER', '--force' => true])->assertSuccessful();
        $this->assertSame('USER', $ana->fresh()->role);
    }

    public function test_command_rejects_an_unknown_role_or_account(): void
    {
        User::factory()->create(['email' => 'ana@carmotocare.pt']);

        $this->artisan('users:role', ['email' => 'ana@carmotocare.pt', 'role' => 'ROOT'])->assertFailed();
        $this->artisan('users:role', ['email' => 'ninguem@carmotocare.pt', 'role' => 'ADMIN'])->assertFailed();
    }
}
