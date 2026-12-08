<?php

namespace App\Http\Requests\Costs;

use App\Http\Requests\UserIdRequest;

/**
 * PUT /vehicles/{vehicleId}/deadlines/{deadlineId}/due-date (DeadlineDueDate in docs/api/sapi-vehicles.yaml).
 * A past date is accepted, as on creation.
 */
class ChangeDueDateRequest extends UserIdRequest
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
