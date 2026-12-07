<?php

namespace App\Http\Requests\Vehicles;

use Illuminate\Foundation\Http\FormRequest;

/** GET /parts: optional filters, used by the maintenance and alerts microservice (no X-User-Id). */
class ListPartsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'vehicleId' => ['sometimes', 'uuid'],
            // The limits are the ones of the INTEGER column.
            'kmRemainingLte' => ['sometimes', 'integer', 'min:-2147483648', 'max:2147483647'],
            'dueWithinDays' => ['sometimes', 'integer', 'min:0', 'max:36500'],
            // The "boolean" rule refuses the texts "true" and "false", which is how a query string brings them.
            'openAlert' => ['sometimes', 'in:true,false'],
        ];
    }

    public function messages(): array
    {
        return [
            'vehicleId.uuid' => 'O veículo tem de ser um UUID.',
            'kmRemainingLte.integer' => 'Os km em falta têm de ser um número inteiro.',
            'kmRemainingLte.min' => 'Os km em falta são demasiado pequenos.',
            'kmRemainingLte.max' => 'Os km em falta são demasiado grandes.',
            'dueWithinDays.integer' => 'O número de dias tem de ser um número inteiro.',
            'dueWithinDays.min' => 'O número de dias não pode ser negativo.',
            'dueWithinDays.max' => 'O número de dias não pode ser superior a 36500.',
            'openAlert.in' => 'O filtro openAlert tem de ser true ou false.',
        ];
    }
}
