<?php

namespace App\Http\Requests;

/**
 * PUT /vehicles/{vehicleId}/obd-device (ObdDevicePair in docs/api/sapi-vehicles.yaml).
 * That the deviceId is not paired with another vehicle (409) is checked in the service, which reads the database.
 */
class PairObdDeviceRequest extends UserScopedRequest
{
    public function rules(): array
    {
        return [
            // \z and not $: in PHP, $ also matches before a final "\n", so "OBD-1\n" would pass.
            'deviceId' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]+\z/'],
            'name' => ['nullable', 'string', 'max:60'],
        ];
    }

    public function messages(): array
    {
        return [
            'deviceId.required' => 'A referência do dispositivo é obrigatória.',
            'deviceId.string' => 'A referência do dispositivo tem de ser texto.',
            'deviceId.max' => 'A referência do dispositivo não pode ter mais de 50 caracteres.',
            'deviceId.regex' => 'A referência do dispositivo só pode ter letras sem acentos, dígitos, "-" e "_".',
            'name.string' => 'O nome tem de ser texto.',
            'name.max' => 'O nome não pode ter mais de 60 caracteres.',
        ];
    }
}
