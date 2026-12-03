<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Único sítio onde se muda users.role: a API não tem nenhum endpoint que o faça, para que ninguém
 * se possa promover a administrador por um pedido. Exemplo: php artisan users:role ana@carmotocare.pt ADMIN
 */
class SetUserRole extends Command
{
    protected $signature = 'users:role
        {email : E-mail da conta}
        {role : USER ou ADMIN}
        {--force : Permite retirar o papel ADMIN ao último administrador}';

    protected $description = 'Define o papel (USER ou ADMIN) de uma conta';

    public function handle(): int
    {
        $role = strtoupper(trim((string) $this->argument('role')));

        if (! in_array($role, User::ROLES, true)) {
            $this->error('O papel tem de ser USER ou ADMIN.');

            return self::FAILURE;
        }

        $user = User::where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();

        if ($user === null) {
            $this->error('Não existe nenhuma conta com esse e-mail.');

            return self::FAILURE;
        }

        if ($user->role === $role) {
            $this->info("{$user->email} já é {$role}.");

            return self::SUCCESS;
        }

        if ($user->isAdmin() && $role === User::ROLE_USER
            && User::where('role', User::ROLE_ADMIN)->count() <= 1
            && ! $this->option('force')) {
            $this->error('É o último administrador. Use --force se é mesmo isso que quer.');

            return self::FAILURE;
        }

        $user->role = $role;
        $user->save();

        $this->info("{$user->email} passou a {$role}.");

        return self::SUCCESS;
    }
}
