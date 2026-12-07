<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** GET /admin/users: query parameters q, role, limit and offset (docs/api/eapi-web.yaml). */
class ListUsersRequest extends FormRequest
{
    /** "admin" and "Admin" are accepted for ?role=. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->query('role'))) {
            $this->merge(['role' => strtoupper($this->query('role'))]);
        }
    }

    public function rules(): array
    {
        return [
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'role' => ['sometimes', 'string', 'in:USER,ADMIN'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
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
            'limit.max' => 'O limite não pode ser superior a 100.',
            'offset.integer' => 'O offset tem de ser um número inteiro.',
            'offset.min' => 'O offset não pode ser negativo.',
        ];
    }
}
