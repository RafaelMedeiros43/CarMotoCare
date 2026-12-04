<?php

declare(strict_types=1);

namespace App\Services;

use App\Clients\VehiclesApiClient;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tarefa diária (docs/mqtt/mqtt-contract.md, secção 6): alertas dos prazos, das peças por data e verificação das
 * peças por km de todos os veículos. Corre pelo comando alerts:daily.
 */
final class DailyAlertsService
{
    /** @var array{created: int, existing: int, failed: int} */
    private array $counts;

    public function __construct(
        private readonly VehiclesApiClient $vehicles,
        private readonly AlertPublisher $alerts,
    ) {}

    /**
     * Nunca lança exceções: cada bloco é independente e as falhas ficam em log.
     *
     * @return array{created: int, existing: int, failed: int}
     */
    public function run(): array
    {
        $this->counts = [AlertPublisher::CREATED => 0, AlertPublisher::EXISTING => 0, AlertPublisher::FAILED => 0];
        $days = (int) config('alerts.days_ahead', 30);

        // 1. Prazos (IUC, seguro, inspeção) até hoje + N dias. "Hoje" é a data UTC (config/app.php).
        $this->block(
            'os prazos',
            fn (): array => $this->vehicles->pendingDeadlines(today()->addDays($days)->toDateString()),
            fn (array $deadline): string => $this->alerts->deadline($deadline['vehicleId'], $deadline['id'], $deadline['type'], $deadline['dueDate']),
        );

        // 2. Peças com data prevista até daqui a N dias.
        $this->block(
            'as peças por data',
            fn (): array => $this->vehicles->partsDueWithinDays($days),
            fn (array $part): string => $this->alerts->partByDate($part['vehicleId'], $part['id'], $part['name'], $part['nextDate']),
        );

        // 3. Peças por km de todos os veículos: os parados não publicam estados.
        $this->block(
            'as peças por km',
            fn (): array => $this->vehicles->partsNeedingKmAlert(null, (int) config('alerts.km_threshold', 1000)),
            fn (array $part): string => $this->alerts->partByKm($part['vehicleId'], $part['id'], $part['name'], $part['nextKm']),
        );

        return $this->counts;
    }

    /**
     * Pede uma lista à SAPI e cria um alerta por item. Se a lista falhar, conta uma falha e passa ao bloco seguinte.
     *
     * @param  Closure(): array<int, array<string, mixed>>  $list
     * @param  Closure(array<string, mixed>): string  $alert  devolve um resultado do AlertPublisher
     */
    private function block(string $name, Closure $list, Closure $alert): void
    {
        try {
            $items = $list();
        } catch (Throwable $e) {
            Log::error(
                sprintf('Falha ao pedir %s à SAPI: %s', $name, $e->getMessage()),
                ['exception' => $e::class],
            );
            $this->counts[AlertPublisher::FAILED]++;

            return;
        }

        foreach ($items as $item) {
            $this->counts[$alert($item)]++;
        }
    }
}
