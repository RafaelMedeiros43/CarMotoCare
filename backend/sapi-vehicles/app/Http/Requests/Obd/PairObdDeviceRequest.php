<?php

namespace App\Http\Requests\Obd;

use App\Http\Requests\UserIdRequest;

/**
 * PUT /vehicles/{vehicleId}/obd-device (ObdDevicePair in docs/api/sapi-vehicles.yaml).
 * That the deviceId is not paired with another vehicle (409) is checked in the service, which reads the database.
 */
class PairObdDeviceRequest extends UserIdRequest
{
    /**
     * Format of a device reference, also used by the readings (CreateReadingRequest).
     * \z and not $: in PHP, $ also matches before a final "\n", so "OBD-1\n" would pass.
     */
    public const DEVICE_ID = ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]+\z/'];

    public function rules(): array
    {
        return [
            'deviceId' => self::DEVICE_ID,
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
