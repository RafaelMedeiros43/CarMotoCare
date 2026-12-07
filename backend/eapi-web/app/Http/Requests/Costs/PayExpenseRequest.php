<?php

namespace App\Http\Requests\Costs;

use App\Http\Requests\Servicing\CreateMaintenanceRequest;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /vehicles/{vehicleId}/expenses (ExpenseCreate in docs/api/eapi-web.yaml).
 * The same rules as the payment in the sapi-vehicles, but with the names of the browser (date, not paidAt), so an
 * error reaches the right field of the form. That the deadline is still pending is decided by the sapi-vehicles.
 */
class PayExpenseRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'category' => ['required', 'string', 'in:IUC,SEGURO'],
            'date' => ['required', 'string', 'date_format:Y-m-d', 'before_or_equal:today'],
            // gt:0: a paid IUC or insurance has a value.
            'amount' => ['required', ...CreateMaintenanceRequest::MONEY, 'gt:0'],
            'validUntil' => ['required', 'string', 'date_format:Y-m-d', 'after:date'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'category.required' => 'A categoria é obrigatória.',
            'category.in' => 'A categoria tem de ser IUC ou SEGURO.',
            'date.required' => 'A data é obrigatória.',
            'date.string' => 'A data tem de ser texto no formato AAAA-MM-DD.',
            'date.date_format' => 'A data tem de ter o formato AAAA-MM-DD.',
            'date.before_or_equal' => 'A data não pode ser no futuro.',
            'amount.required' => 'O valor é obrigatório.',
            'amount.numeric' => 'O valor tem de ser um número.',
            'amount.decimal' => 'O valor tem no máximo 2 casas decimais.',
            'amount.min' => 'O valor tem de ser superior a 0.',
            'amount.gt' => 'O valor tem de ser superior a 0.',
            'amount.max' => 'O valor é demasiado grande.',
            'validUntil.required' => 'A nova validade é obrigatória.',
            'validUntil.string' => 'A nova validade tem de ser texto no formato AAAA-MM-DD.',
            'validUntil.date_format' => 'A nova validade tem de ter o formato AAAA-MM-DD.',
            'validUntil.after' => 'A nova validade tem de ser depois da data do pagamento.',
            'description.string' => 'A descrição tem de ser texto.',
            'description.max' => 'A descrição não pode ter mais de 255 caracteres.',
        ];
    }
}
