# Microserviço Manutenção e Alertas

Cria os alertas: por km, quando `nextAlertKm - km <= 1000` no estado recebido, e por data, numa tarefa diária (IUC, seguro, inspeção e peças com intervalo em meses).

**Estado:** os alertas por km estão feitos. A tarefa diária (alertas por data) ainda não existe.

**Contrato:** [`docs/mqtt/mqtt-contract.md`](../../docs/mqtt/mqtt-contract.md) (secções 4 e 5) e [`docs/architecture/sequence-alerts.md`](../../docs/architecture/sequence-alerts.md). Sem endpoints próprios, só `/health`.

**No relatório:** Microserviço Manutenção e Alertas

Subscreve: `app/vehicle/state`. Publica: `app/alert/created`. Chama a SAPI Veículos (`GET /parts`, `POST /alerts`).

## Como funciona

O processo `php artisan alerts:consume` fica sempre ligado ao broker (sessão persistente, QoS 1). Por cada estado recebido:

1. valida o JSON (S1 a S3 do contrato); um estado inválido é descartado e fica em log;
2. se `nextAlertKm` for `null` ou faltarem mais de 1000 km (`ALERT_KM_THRESHOLD`), não faz nada;
3. senão pede à SAPI as peças do veículo com 1000 km ou menos e sem alerta aberto;
4. por cada peça, cria o alerta (`POST /alerts`) e publica `app/alert/created` com a resposta. Um 409 quer dizer que o alerta já existe e é ignorado; uma falha numa peça não impede as outras.

Se a SAPI falhar, o estado perde-se (o broker já o deu por entregue); o estado seguinte repete a regra e recupera o alerta.

| Peça | Ficheiro |
|---|---|
| Ciclo MQTT (ligar, subscrever, voltar a ligar) | `app/Console/Commands/ConsumeVehicleState.php` |
| A regra e o payload do alerta | `app/Services/VehicleStateService.php` |
| Pedidos à SAPI | `app/Clients/VehiclesApiClient.php` |
| Ligação ao broker | `app/Clients/MqttConnectionFactory.php` e `PhpMqttPublisher.php` |
| Configuração | `config/mqtt.php` e `config/services.php` |

## Correr

O serviço `ms-alerts-consumer` arranca com o `docker compose up`, depois do `rabbitmq-init` e do `ms-alerts`. Entra no broker com o utilizador `ms-alerts` (`MQTT_MS_ALERTS_USER` e `MQTT_MS_ALERTS_PASSWORD` no `.env` da raiz); sem a palavra-passe o broker recusa a ligação.

```bash
docker compose logs -f ms-alerts-consumer
```

```bash
docker compose exec ms-alerts composer install
docker compose restart ms-alerts-consumer
```

## Testes

```bash
docker compose exec ms-alerts php artisan test
```

Os testes usam uma SAPI e um broker de mentira (`Http::fake` e `tests/Support/FakeMqttPublisher.php`), por isso não precisam do resto do sistema.

## Experimentar

Com o simulador a andar (ver o README do `obd-simulator`), um veículo com uma peça a 1000 km ou menos recebe o alerta. Para ver as mensagens no broker:

```bash
docker run --rm --network carmotocare_default eclipse-mosquitto:2 mosquitto_sub -h rabbitmq -u admin -P <palavra-passe> -t 'app/#' -v
```
