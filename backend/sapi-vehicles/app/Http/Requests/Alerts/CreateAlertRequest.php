<?php

namespace App\Http\Requests\Alerts;

use App\Models\Alert;
use App\Models\Deadline;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /alerts (AlertCreate in docs/api/sapi-vehicles.yaml), called by the maintenance and alerts microservice.
 * A MANUTENCAO alert points to a part; the other types point to a deadline. What needs the database (404 and 409)
 * is checked in the service. Fields without a rule (status, kmRemaining...) are ignored.
 */
class CreateAlertRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'vehicleId' => ['required', 'uuid'],
            'type' => ['required', Rule::in(Alert::TYPES)],
            // A deadline only fires by date.
            'trigger' => ['required', Rule::in($this->isForDeadline() ? [Alert::TRIGGER_DATE] : Alert::TRIGGERS)],
            'title' => ['required', 'string', 'max:100'],
            'partId' => [
                'required_if:type,'.Alert::TYPE_MAINTENANCE,
                'prohibited_unless:type,'.Alert::TYPE_MAINTENANCE,
                'nullable',
                'uuid',
            ],
            'deadlineId' => [
                'required_unless:type,'.Alert::TYPE_MAINTENANCE,
                'prohibited_if:type,'.Alert::TYPE_MAINTENANCE,
                'nullable',
                'uuid',
            ],
            // The value of the other trigger is optional and is kept. The maximum is the limit of the INTEGER column.
            'targetKm' => ['required_if:trigger,'.Alert::TRIGGER_KM, 'nullable', 'integer', 'min:0', 'max:2147483647'],
            'dueDate' => ['required_if:trigger,'.Alert::TRIGGER_DATE, 'nullable', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return [
            'vehicleId.required' => 'O veículo é obrigatório.',
            'vehicleId.uuid' => 'O veículo tem de ser um UUID.',
            'type.required' => 'O tipo é obrigatório.',
            'type.in' => 'O tipo tem de ser MANUTENCAO, IUC, SEGURO ou INSPECAO.',
            'trigger.required' => 'O gatilho é obrigatório.',
            'trigger.in' => $this->isForDeadline()
                ? 'Um alerta de prazo só pode ter o gatilho DATA.'
                : 'O gatilho tem de ser KM ou DATA.',
            'title.required' => 'O título é obrigatório.',
            'title.string' => 'O título tem de ser um texto.',
            'title.max' => 'O título não pode ter mais de 100 caracteres.',
            'partId.required_if' => 'Um alerta de manutenção precisa da peça.',
            'partId.prohibited_unless' => 'Só um alerta de manutenção tem peça.',
            'partId.uuid' => 'A peça tem de ser um UUID.',
            'deadlineId.required_unless' => 'Um alerta de IUC, seguro ou inspeção precisa do prazo.',
            'deadlineId.prohibited_if' => 'Um alerta de manutenção não tem prazo.',
            'deadlineId.uuid' => 'O prazo tem de ser um UUID.',
            'targetKm.required_if' => 'Um alerta por km precisa da quilometragem prevista.',
            'targetKm.integer' => 'A quilometragem prevista tem de ser um número inteiro.',
            'targetKm.min' => 'A quilometragem prevista não pode ser negativa.',
            'targetKm.max' => 'A quilometragem prevista é demasiado grande.',
            'dueDate.required_if' => 'Um alerta por data precisa da data prevista.',
            'dueDate.date_format' => 'A data tem de ter o formato AAAA-MM-DD.',
        ];
    }

    private function isForDeadline(): bool
    {
        return in_array($this->input('type'), Deadline::TYPES, true);
    }
}
