<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Resultado de criar e anunciar um alerta (AlertPublisher).
 */
enum AlertOutcome: string
{
    /** Alerta criado na SAPI e anunciado em app/alert/created. */
    case Created = 'created';

    /** 409: já há um alerta aberto para a peça ou o prazo, que já foi anunciado. */
    case Existing = 'existing';

    /** Erro da SAPI ou do broker: registado em log, sem exceção. */
    case Failed = 'failed';
}
