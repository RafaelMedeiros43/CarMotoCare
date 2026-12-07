<?php

namespace App\Http\Requests\Servicing;

use App\Http\Requests\UserIdRequest;
use App\Models\Inspection;
use App\Models\InspectionDeficiency;
use Illuminate\Validation\Rule;

/**
 * POST /vehicles/{vehicleId}/inspections (InspectionCreate in docs/api/sapi-vehicles.yaml).
 * The km is not in the body: it comes from the vehicle (InspectionService).
 */
class CreateInspectionRequest extends UserIdRequest
{
    public const DEFICIENCIES_MAX = 50;

    public function rules(): array
    {
        return [
            // An inspection that has not happened yet cannot be registered.
            'date' => ['required', 'string', 'date_format:Y-m-d', 'before_or_equal:today'],
            'result' => ['required', 'string', Rule::in(Inspection::RESULTS)],
            // min:0 (in MONEY): an inspection can cost nothing (CHECK amount >= 0 in the database).
            'amount' => ['required', ...CreateMaintenanceRequest::MONEY],
            'deficiencies' => ['sometimes', 'array', 'max:'.self::DEFICIENCIES_MAX],
            'deficiencies.*' => ['array'],
            'deficiencies.*.description' => ['required', 'string', 'max:255'],
            'deficiencies.*.severity' => ['required', 'string', Rule::in(InspectionDeficiency::SEVERITIES)],
        ];
    }

    public function messages(): array
    {
        return [
            'date.required' => 'A data é obrigatória.',
            'date.string' => 'A data tem de ser texto no formato AAAA-MM-DD.',
            'date.date_format' => 'A data tem de ter o formato AAAA-MM-DD.',
            'date.before_or_equal' => 'A data não pode ser no futuro.',
            'result.required' => 'O resultado é obrigatório.',
            'result.string' => 'O resultado tem de ser APROVADA ou REPROVADA.',
            'result.in' => 'O resultado tem de ser APROVADA ou REPROVADA.',
            'amount.required' => 'O valor é obrigatório.',
            'amount.numeric' => 'O valor tem de ser um número.',
            'amount.decimal' => 'O valor tem no máximo 2 casas decimais.',
            'amount.min' => 'O valor não pode ser negativo.',
            'amount.max' => 'O valor é demasiado grande.',
            'deficiencies.array' => 'As deficiências têm de ser uma lista.',
            'deficiencies.max' => 'Uma inspeção não pode ter mais de '.self::DEFICIENCIES_MAX.' deficiências.',
            'deficiencies.*.array' => 'Cada deficiência tem de ser um objeto com description e severity.',
            'deficiencies.*.description.required' => 'A descrição da deficiência é obrigatória.',
            'deficiencies.*.description.string' => 'A descrição da deficiência tem de ser texto.',
            'deficiencies.*.description.max' => 'A descrição da deficiência não pode ter mais de 255 caracteres.',
            'deficiencies.*.severity.required' => 'A gravidade da deficiência é obrigatória.',
            'deficiencies.*.severity.string' => 'A gravidade tem de ser LIGEIRA ou GRAVE.',
            'deficiencies.*.severity.in' => 'A gravidade tem de ser LIGEIRA ou GRAVE.',
        ];
    }
}
