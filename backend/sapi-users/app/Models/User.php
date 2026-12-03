<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * users. A API nunca devolve a palavra-passe nem o hash.
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids;

    /** Valores de users.role (restrição CHECK na base de dados). */
    public const ROLE_USER = 'USER';

    public const ROLE_ADMIN = 'ADMIN';

    public const ROLES = [self::ROLE_USER, self::ROLE_ADMIN];

    /** Coluna da palavra-passe (o Laravel usa "password" por defeito). */
    protected $authPasswordName = 'password_hash';

    /** Não há coluna remember_token (autenticação por JWT na EAPI). */
    protected $rememberTokenName = '';

    /**
     * Valor por defeito igual ao da coluna: sem isto, um utilizador acabado de criar com User::create()
     * teria role = null até ser relido da base de dados.
     */
    protected $attributes = [
        'role' => self::ROLE_USER,
    ];

    /** "role" não está aqui de propósito: nunca se atribui em massa (um pedido não pode fazer-se administrador). */
    protected $fillable = [
        'name',
        'email',
        'password_hash',
    ];

    protected $hidden = [
        'password_hash',
    ];

    protected function casts(): array
    {
        return [
            'password_hash' => 'hashed',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }
}
