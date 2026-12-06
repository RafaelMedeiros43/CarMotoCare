# Microserviço Manutenção e Alertas

Cria os alertas: por km, quando `nextAlertKm - km <= 1000` no estado recebido, e por data, numa tarefa diária (IUC, seguro, inspeção e peças com intervalo em meses).

**Estado:** os alertas por km e a tarefa diária (alertas por data) estão feitos.

**Contrato:** [`docs/mqtt/mqtt-contract.md`](../../docs/mqtt/mqtt-contract.md) (secções 4 a 6) e [`docs/architecture/sequence-alerts.md`](../../docs/architecture/sequence-alerts.md). Sem endpoints próprios, só `/health`.

**No relatório:** Microserviço Manutenção e Alertas

Subscreve: `app/vehicle/state`. Publica: `app/alert/created`. Chama a SAPI Veículos (`GET /deadlines`, `GET /parts`, `POST /alerts`).

## Como funciona

### Alertas por km

O processo `php artisan alerts:consume` fica sempre ligado ao broker (sessão persistente, QoS 1). Por cada estado recebido:

1. valida o JSON (S1 a S3 do contrato); um estado inválido é descartado e fica em log;
2. se `nextAlertKm` for `null` ou faltarem mais de 1000 km (`ALERT_KM_THRESHOLD`), não faz nada;
3. senão pede à SAPI as peças do veículo com 1000 km ou menos e sem alerta aberto;
4. por cada peça, cria o alerta (`POST /alerts`) e publica `app/alert/created` com a resposta. Um 409 quer dizer que o alerta já existe e é ignorado; uma falha numa peça não impede as outras.

Se a SAPI falhar, o estado perde-se (o broker já o deu por entregue); o estado seguinte, ou a tarefa diária, recupera o alerta.

### Tarefa diária (alertas por data)

O comando `php artisan alerts:daily` corre às 08:00 (hora dos Açores) e sempre que o serviço `ms-alerts-scheduler` arranca. Faz três blocos, independentes entre si:

1. **prazos** pendentes (IUC, seguro, inspeção) até daqui a 30 dias (`ALERT_DAYS_AHEAD`), incluindo os vencidos;
2. **peças por data** (intervalo em meses) com a data prevista nesses 30 dias; o alerta não leva `targetKm`;
3. **peças por km** de todos os veículos, para os que estão parados e não publicam estados.

Cada alerta criado é publicado em `app/alert/created`. Os 409 são normais (o prazo ou a peça já tem alerta aberto). Se a SAPI falhar, fica em log e o dia seguinte repete. No fim escreve uma linha com as contagens, por exemplo `Tarefa diária: 1 alertas criados, 0 já abertos, 0 falhas.`

| Peça | Ficheiro |
|---|---|
| Ciclo MQTT (ligar, subscrever, receber; se a ligação cair, o Docker reinicia o processo) | `app/Console/Commands/ConsumeVehicleState.php` |
| A regra dos alertas por km | `app/Services/VehicleStateService.php` |
| Tarefa diária: comando e agendamento | `app/Console/Commands/RunDailyAlerts.php` e `routes/console.php` |
| Tarefa diária: os três blocos | `app/Services/DailyAlertsService.php` |
| Corpo do POST, payload e publicação de cada alerta | `app/Services/AlertPublisher.php` |
| Pedidos à SAPI | `app/Clients/VehiclesApiClient.php` |
| Ligação ao broker | `app/Clients/MqttConnectionFactory.php` e `PhpMqttPublisher.php` |
| Configuração | `config/alerts.php` (limites e hora dos alertas), `config/mqtt.php` (broker) e `config/services.php` (SAPI) |

## Correr

Os serviços `ms-alerts-consumer` e `ms-alerts-scheduler` arrancam com o `docker compose up`, depois do `rabbitmq-init` e do `ms-alerts` (o scheduler espera também que a `sapi-vehicles` esteja pronta). Entram no broker com o utilizador `ms-alerts` (`MQTT_MS_ALERTS_USER` e `MQTT_MS_ALERTS_PASSWORD` no `.env` da raiz); sem a palavra-passe o broker recusa a ligação.

```bash
docker compose logs -f ms-alerts-consumer ms-alerts-scheduler
```

Correr a tarefa diária à mão (no `ms-alerts-scheduler`, que tem as credenciais MQTT e o client id próprio; no `ms-alerts` não funciona):

```bash
docker compose exec ms-alerts-scheduler php artisan alerts:daily
```

Ver a próxima execução (a hora aparece em UTC):

```bash
docker compose exec ms-alerts-scheduler php artisan schedule:list
```

A hora, o fuso e os dias mudam-se no `backend/ms-alerts/.env` (`ALERTS_DAILY_AT`, `ALERTS_TIMEZONE`, `ALERT_DAYS_AHEAD`), seguido de `docker compose restart ms-alerts-scheduler`.

Depois de um `git pull` com dependências novas:

```bash
docker compose exec ms-alerts composer install
docker compose restart ms-alerts-consumer ms-alerts-scheduler
```

## Testes

```bash
docker compose exec ms-alerts php artisan test
```

Os testes usam uma SAPI e um broker de mentira (`Http::fake` e `tests/Support/FakeMqttPublisher.php`), por isso não precisam do resto do sistema.

## Experimentar

Com o simulador a andar (ver o README do `obd-simulator`), um veículo com uma peça a 1000 km ou menos recebe o alerta. Um prazo a vencer nos próximos 30 dias recebe o alerta ao correr a tarefa diária à mão. Para ver as mensagens no broker:

```bash
docker run --rm --network carmotocare_default eclipse-mosquitto:2 mosquitto_sub -h rabbitmq -u admin -P <palavra-passe> -t 'app/#' -v
```
