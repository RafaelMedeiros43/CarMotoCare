<?php

namespace App\Http\Requests\Obd;

use App\Http\Requests\UserIdRequest;

/**
 * POST /vehicles/{vehicleId}/readings (ReadingCreate in docs/api/sapi-vehicles.yaml), called by the OBD microservice,
 * which has already validated the reading (V1 to V5 in docs/mqtt/mqtt-contract.md). The formats and the limits of V3
 * are checked again because the SAPI owns the data; the time window of V2 is not.
 * Absent km, oilTemp and gps count as null.
 */
class CreateReadingRequest extends UserIdRequest
{
    public function rules(): array
    {
        return [
            'deviceId' => PairObdDeviceRequest::DEVICE_ID,
            // Two formats because date_format formats the date back and compares it with the text: with P alone,
            // "...Z" comes back as "+00:00" and would be refused.
            'readAt' => ['required', 'string', 'date_format:Y-m-d\TH:i:s\Z,Y-m-d\TH:i:sP'],
            // The maximum is the limit of the INTEGER column, as in PUT /mileage.
            'km' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'oilTemp' => ['nullable', 'numeric', 'between:-40,200'],
            'gps' => ['nullable', 'array'],
            // Required only when gps is an object (so {} is refused). Not exclude_if: Laravel skips it when gps is
            // absent, and then the coordinates would be required.
            'gps.latitude' => ['required_unless:gps,null', 'numeric', 'between:-90,90'],
            'gps.longitude' => ['required_unless:gps,null', 'numeric', 'between:-180,180'],
        ];
    }

    public function messages(): array
    {
        return [
            'deviceId.required' => 'A referência do dispositivo é obrigatória.',
            'deviceId.string' => 'A referência do dispositivo tem de ser texto.',
            'deviceId.max' => 'A referência do dispositivo não pode ter mais de 50 caracteres.',
            'deviceId.regex' => 'A referência do dispositivo só pode ter letras sem acentos, dígitos, "-" e "_".',
            'readAt.required' => 'A data da leitura é obrigatória.',
            'readAt.string' => 'A data da leitura tem de ser texto.',
            'readAt.date_format' => 'A data da leitura tem de ser ISO 8601 com fuso horário e sem frações de segundo (ex.: 2026-11-22T21:51:00Z).',
            'km.integer' => 'A quilometragem tem de ser um número inteiro.',
            'km.min' => 'A quilometragem não pode ser negativa.',
            'km.max' => 'A quilometragem é demasiado grande.',
            'oilTemp.numeric' => 'A temperatura do óleo tem de ser um número.',
            'oilTemp.between' => 'A temperatura do óleo tem de estar entre -40 e 200 °C.',
            'gps.array' => 'O GPS tem de ser um objeto com latitude e longitude.',
            'gps.latitude.required_unless' => 'O GPS tem de ter latitude e longitude.',
            'gps.latitude.numeric' => 'A latitude tem de ser um número.',
            'gps.latitude.between' => 'A latitude tem de estar entre -90 e 90.',
            'gps.longitude.required_unless' => 'O GPS tem de ter latitude e longitude.',
            'gps.longitude.numeric' => 'A longitude tem de ser um número.',
            'gps.longitude.between' => 'A longitude tem de estar entre -180 e 180.',
        ];
    }
}
