<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DailyAlertsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Tarefa diária (docs/mqtt/mqtt-contract.md, secção 6). Agendada em routes/console.php e corrida pelo serviço
 * ms-alerts-scheduler; também se pode correr à mão nesse serviço.
 */
final class RunDailyAlerts extends Command
{
    protected $signature = 'alerts:daily';

    protected $description = 'Cria os alertas por data e verifica as peças por km de todos os veículos';

    public function handle(DailyAlertsService $service): int
    {
        $counts = $service->run();

        Log::info(sprintf(
            'Tarefa diária: %d alertas criados, %d já abertos, %d falhas.',
            $counts['created'],
            $counts['existing'],
            $counts['failed'],
        ));

        // Com falhas, o schedule:work mostra a execução como falhada. Os alertas em falta vêm na execução seguinte.
        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
