# elastic-bridge — dados do broker no Elasticsearch / Kibana

**Um só script Python** (`bridge.py`, com `paho-mqtt`) que subscreve os três tópicos do contrato MQTT e indexa cada
mensagem no Elasticsearch, para a veres a passar no Kibana. Ao arrancar prepara também o Elasticsearch (index template)
e o Kibana (data view e pesquisa guardada). É só um observador: não publica no broker, não fala com as APIs e não altera
nenhum serviço existente.

```
 OBD / simulador ─┐                         ┌ obd/telemetry/+
 ms-obd          ─┼─MQTT─► RabbitMQ ────────┼ app/vehicle/state ──► bridge.py ──_bulk──► Elasticsearch ◄── Kibana (Discover)
 ms-alerts       ─┘                         └ app/alert/created      (lote 50 / 2 s)      data stream carmotocare-events
```

## Arrancar

Fora do arranque normal (perfil `elastic`), porque o Elasticsearch gasta RAM (~1 GB):

```bash
docker compose --profile elastic up -d                  # stack normal + Elasticsearch + Kibana + ponte
docker compose --profile simulator up obd-simulator     # (noutro terminal) gera dados
docker compose logs -f elastic-bridge                   # confirmação em log
```

Ver os dados: **http://localhost:5601/app/discover** → data view *CarMotoCare — eventos MQTT* (ou a pesquisa guardada
*CarMotoCare — dados a passar*). Sem login (ver [Segurança](#segurança)).

Sem Docker (precisas de um broker MQTT e de um Elasticsearch a correr):

```bash
pip install -r elastic-bridge/requirements.txt
MQTT_HOST=localhost ELASTICSEARCH_URL=http://localhost:9200 KIBANA_URL=http://localhost:5601 python3 elastic-bridge/bridge.py
```

Confirmação em log (cada envio ao Elasticsearch):

```
[2026-11-29T11:53:58Z] Index template 'carmotocare-events' criado.
[2026-11-29T11:53:58Z] Ligado ao broker; subscrito a obd/telemetry/+, app/vehicle/state, app/alert/created.
[2026-11-29T11:53:59Z] Indexados 4/4 documento(s) [alert_created=1, telemetry=2, vehicle_state=1]
```

No Linux, se o Elasticsearch não arrancar: `sudo sysctl -w vm.max_map_count=262144`.

## O que fica indexado

Um documento por mensagem MQTT no data stream `carmotocare-events` (retenção 7 dias; mapeamento em `index_template()` no `bridge.py`).

| Campo | Descrição |
|---|---|
| `@timestamp` | Quando a ponte recebeu a mensagem (UTC) |
| `kind` | `telemetry`, `vehicle_state`, `alert_created` ou `unknown` (tópico fora do contrato) |
| `topic`, `qos`, `retained` | Dados da mensagem MQTT |
| `valid`, `error`, `invalidFields` | `valid = false` se a leitura não cumpre as regras **V1 a V3** do contrato (JSON, `deviceId`, `readAt`, limites de `km`/`oilTemp`/`gps`). Mostra o que o ms-obd vai descartar. V4 e V5 precisam de estado e só o ms-obd as avalia |
| `deviceId`, `vehicleId`, `userId`, `alertId`, `partId`, `deadlineId` | Identificadores |
| `readAt`, `createdAt`, `dueDate`, `lagSeconds` | Datas do payload e atraso entre `readAt` e a receção |
| `km`, `previousKm`, `nextAlertKm`, `targetKm`, `kmRemaining`, `oilTemp` | Valores numéricos |
| `location` | `geo_point` (de `gps.latitude/longitude`), para mapas |
| `alertType`, `alertTrigger`, `title` | Do alerta (`type`, `trigger`, `title`) |
| `payload` | O JSON original (campo `flattened`) |
| `raw` | O texto original (até 4 KB). As mensagens inválidas, como JSON cortado, ficam aqui |

As mensagens inválidas **são indexadas** (não descartadas): o objetivo é ver o que realmente chega ao broker. Um valor com o tipo errado
(ex.: `km: 12.5`) não vai para o campo tipado, para o Elasticsearch não rejeitar o documento; fica em `payload`/`raw` e em `invalidFields`.

Filtros úteis no Discover (KQL): `valid : false`, `kind : "alert_created"`, `deviceId : "OBD-7F3A-0001"`, `lagSeconds > 30`.

## Para a parte visual (dashboard / frontend)

Não há mais nada a ligar no backend:

- **Kibana:** o data view `carmotocare-events` (id fixo) já existe; criar as visualizações/dashboard em cima dele.
- **Pesquisas diretas:** `curl -s 'localhost:9200/carmotocare-events/_search?size=20&sort=@timestamp:desc'` (só em `127.0.0.1`).
- **Frontend React:** não deve falar diretamente com o Elasticsearch. Quando for preciso, acrescenta-se um endpoint na EAPI Web
  que consulte o Elasticsearch com a credencial do servidor.

## Configuração (variáveis de ambiente)

| Variável | Por defeito | Descrição |
|---|---|---|
| `MQTT_HOST` / `MQTT_PORT` | `rabbitmq` / `1883` | Broker. Com a porta 8883 o TLS liga-se sozinho (`MQTT_USE_TLS`, `MQTT_TLS_CA_FILE`) |
| `MQTT_USERNAME` / `MQTT_PASSWORD` | — | No compose: `MQTT_ELASTIC_USER/PASSWORD` do `.env` (utilizador `elastic-bridge`, criado pelo `rabbitmq-init`) |
| `MQTT_CLIENT_ID` | `elastic-bridge` | Tem de ser único no broker |
| `MQTT_CLEAN_SESSION` | `true` | `false` guarda no broker as mensagens enquanto a ponte está em baixo |
| `ELASTICSEARCH_URL` | `http://elasticsearch:9200` | |
| `KIBANA_URL` | — (vazio = não prepara o Kibana) | No compose: `http://kibana:5601` |
| `ELASTIC_INDEX` | `carmotocare-events` | Nome do data stream |
| `ELASTIC_SETUP` | `true` | `false` salta a criação do template/data view (se já os geres à mão) |
| `ELASTIC_USERNAME` / `ELASTIC_PASSWORD` / `ELASTIC_API_KEY` | — | Para um Elasticsearch com segurança (a API key tem prioridade); `ELASTIC_CA_FILE` para TLS |
| `BATCH_SIZE` / `FLUSH_INTERVAL_S` | `50` / `2` | Envia quando o lote enche ou passa o intervalo |
| `MAX_BUFFER` | `5000` | Se o Elasticsearch estiver em baixo, guarda até aqui em memória e depois descarta os mais antigos (com aviso no log) |

O template tem de existir **antes** do primeiro documento (senão o Elasticsearch cria um índice com mapeamento automático): por isso a
ponte espera pelo Elasticsearch e cria-o antes de indexar. Se o Kibana não responder, avisa e continua a indexar.
Se o Elasticsearch falhar mais tarde, mantém o lote e volta a tentar com espera crescente (até 30 s). Se o broker cair, religa-se sozinha.

## Testes

Só biblioteca standard (não precisam de broker nem de Elasticsearch):

```bash
python3 elastic-bridge/tests/test_bridge.py
```

## Segurança

- O Elasticsearch do compose tem a segurança **desligada** e só escuta em `127.0.0.1`: serve para desenvolvimento. Antes de o expor
  é preciso ligar a segurança (`xpack.security.enabled`), TLS e usar `ELASTIC_API_KEY`.
- Os documentos têm dados pessoais (`userId`, `vehicleId`, localização GPS). Mantém a retenção curta e não exponhas o Kibana sem autenticação.
- RNF13 pede MQTT autenticado: a ponte entra com o utilizador `elastic-bridge`, que só pode ler os três tópicos e não publica em nenhum.
  Sem `MQTT_ELASTIC_PASSWORD` no `.env` o utilizador não é criado e o broker recusa a ponte.
