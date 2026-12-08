<?php

namespace App\Http\Requests\Costs;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /vehicles/{vehicleId}/deadlines/{deadlineId}/due-date (DeadlineDueDate in docs/api/eapi-web.yaml).
 * The 409 for a deadline that is already paid is decided by the sapi-vehicles.
 */
class ChangeDueDateRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'dueDate' => ['required', 'string', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return [
            'dueDate.required' => 'A data limite é obrigatória.',
            'dueDate.string' => 'A data limite tem de ser texto no formato AAAA-MM-DD.',
            'dueDate.date_format' => 'A data limite tem de ter o formato AAAA-MM-DD.',
        ];
    }
}
