<?php

namespace App\Http\Requests\Servicing;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /vehicles/{vehicleId}/inspections (InspectionCreate in docs/api/eapi-web.yaml).
 * The same rules as in the sapi-vehicles, so an invalid body never leaves the EAPI. Fields without a rule (km,
 * vehicleId...) are left out of validated(), so they never reach the SAPI.
 */
class CreateInspectionRequest extends FormRequest
{
    public const DEFICIENCIES_MAX = 50;

    public function rules(): array
    {
        return [
            // An inspection that has not happened yet cannot be registered.
            'date' => ['required', 'string', 'date_format:Y-m-d', 'before_or_equal:today'],
            'result' => ['required', 'string', 'in:APROVADA,REPROVADA'],
            // min:0 (in MONEY): an inspection can cost nothing.
            'amount' => ['required', ...CreateMaintenanceRequest::MONEY],
            'deficiencies' => ['sometimes', 'array', 'max:'.self::DEFICIENCIES_MAX],
            'deficiencies.*' => ['array'],
            'deficiencies.*.description' => ['required', 'string', 'max:255'],
            'deficiencies.*.severity' => ['required', 'string', 'in:LIGEIRA,GRAVE'],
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
