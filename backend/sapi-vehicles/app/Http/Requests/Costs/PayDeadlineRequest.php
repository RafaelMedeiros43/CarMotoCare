<?php

namespace App\Http\Requests\Costs;

use App\Http\Requests\Servicing\CreateMaintenanceRequest;
use App\Http\Requests\UserIdRequest;

/**
 * PATCH /vehicles/{vehicleId}/deadlines/{deadlineId} (DeadlinePay in docs/api/sapi-vehicles.yaml).
 * What needs the database (the deadline exists, is pending and is not an INSPECAO) is checked in DeadlineService.
 */
class PayDeadlineRequest extends UserIdRequest
{
    public function rules(): array
    {
        return [
            // gt:0: a paid IUC or insurance has a value (CHECK amount > 0 in the database).
            'amount' => ['required', ...CreateMaintenanceRequest::MONEY, 'gt:0'],
            'paidAt' => ['required', 'string', 'date_format:Y-m-d', 'before_or_equal:today'],
            'validUntil' => ['required', 'string', 'date_format:Y-m-d', 'after:paidAt'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'amount.required' => 'O valor é obrigatório.',
            'amount.numeric' => 'O valor tem de ser um número.',
            'amount.decimal' => 'O valor tem no máximo 2 casas decimais.',
            'amount.min' => 'O valor tem de ser superior a 0.',
            'amount.gt' => 'O valor tem de ser superior a 0.',
            'amount.max' => 'O valor é demasiado grande.',
            'paidAt.required' => 'A data do pagamento é obrigatória.',
            'paidAt.string' => 'A data do pagamento tem de ser texto no formato AAAA-MM-DD.',
            'paidAt.date_format' => 'A data do pagamento tem de ter o formato AAAA-MM-DD.',
            'paidAt.before_or_equal' => 'A data do pagamento não pode ser no futuro.',
            'validUntil.required' => 'A nova validade é obrigatória.',
            'validUntil.string' => 'A nova validade tem de ser texto no formato AAAA-MM-DD.',
            'validUntil.date_format' => 'A nova validade tem de ter o formato AAAA-MM-DD.',
            'validUntil.after' => 'A nova validade tem de ser depois da data do pagamento.',
            'description.string' => 'A descrição tem de ser texto.',
            'description.max' => 'A descrição não pode ter mais de 255 caracteres.',
        ];
    }
}
