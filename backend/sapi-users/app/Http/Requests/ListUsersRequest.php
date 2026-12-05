<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /users: query parameters q, role, limit and offset (docs/api/sapi-users.yaml). */
class ListUsersRequest extends FormRequest
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 100;

    public function rules(): array
    {
        return [
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'role' => ['sometimes', 'string', Rule::in(User::ROLES)],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
            'offset' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'q.string' => 'A pesquisa tem de ser texto.',
            'q.max' => 'A pesquisa não pode ter mais de 100 caracteres.',
            'role.in' => 'O papel tem de ser USER ou ADMIN.',
            'limit.integer' => 'O limite tem de ser um número inteiro.',
            'limit.min' => 'O limite tem de ser pelo menos 1.',
            'limit.max' => 'O limite não pode ser superior a '.self::MAX_LIMIT.'.',
            'offset.integer' => 'O offset tem de ser um número inteiro.',
            'offset.min' => 'O offset não pode ser negativo.',
        ];
    }
}
