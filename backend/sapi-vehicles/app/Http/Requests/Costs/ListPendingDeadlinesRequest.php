<?php

namespace App\Http\Requests\Costs;

use App\Models\Deadline;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /deadlines: optional filters type and dueBefore (used by the maintenance and alerts microservice). */
class ListPendingDeadlinesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'type' => ['sometimes', 'string', Rule::in(Deadline::TYPES)],
            'dueBefore' => ['sometimes', 'string', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return [
            'type.in' => 'O tipo tem de ser IUC, SEGURO ou INSPECAO.',
            'dueBefore.date_format' => 'A data tem de ter o formato AAAA-MM-DD.',
        ];
    }
}
