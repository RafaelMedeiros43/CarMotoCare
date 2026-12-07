<?php

namespace App\Http\Requests\Alerts;

use App\Http\Requests\UserIdRequest;
use App\Models\Alert;
use Illuminate\Validation\Rule;

/** GET /alerts: the optional X-User-Id header (sent by the eapi-web) and the vehicleId, status and type filters. */
class ListAlertsRequest extends UserIdRequest
{
    public function rules(): array
    {
        return [
            'vehicleId' => ['sometimes', 'uuid'],
            'status' => ['sometimes', Rule::in(Alert::STATUSES)],
            'type' => ['sometimes', Rule::in(Alert::TYPES)],
        ];
    }

    public function messages(): array
    {
        return [
            'vehicleId.uuid' => 'O veículo tem de ser um UUID.',
            'status.in' => 'O estado tem de ser ABERTO ou FECHADO.',
            'type.in' => 'O tipo tem de ser MANUTENCAO, IUC, SEGURO ou INSPECAO.',
        ];
    }
}
