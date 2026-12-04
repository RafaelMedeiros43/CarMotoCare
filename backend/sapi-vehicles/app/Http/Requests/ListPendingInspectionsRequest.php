<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** GET /inspections: optional filter dueBefore (used by the maintenance and alerts microservice). */
class ListPendingInspectionsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'dueBefore' => ['sometimes', 'string', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return [
            'dueBefore.date_format' => 'A data tem de ter o formato AAAA-MM-DD.',
        ];
    }
}
