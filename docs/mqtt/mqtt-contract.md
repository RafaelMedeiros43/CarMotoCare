# Contrato MQTT e simulador OBD (v2)

Alinhado com a arquitetura v17 e a SAPI Veículos v8.

== 1. Broker ==
- RabbitMQ com o plugin rabbitmq_mqtt (MQTT 3.1.1; os "/" dos tópicos passam a "." nas routing keys da
  exchange amq.topic).
- Porta 8883 (MQTT + TLS) exposta só para os dispositivos OBD; porta 1883 só na rede interna (microserviços e
  EAPI Web). O TLS está POR FAZER: até lá só existe a 1883, aberta no computador apenas em 127.0.0.1.
- Payloads em JSON UTF-8, nomes em camelCase, datas em ISO 8601 UTC (ex.: "2026-11-22T21:51:00Z").

Autenticação (quem pode entrar): obrigatória, ligações sem utilizador são recusadas. Cada cliente tem o seu
utilizador RabbitMQ e a sua palavra-passe:
  - um por dispositivo, com username = deviceId;
  - um por serviço: ms-obd, ms-alerts e eapi, e elastic-bridge (opcional, perfil elastic);
  - o admin serve só para gerir o broker (consola); nenhum serviço nem dispositivo o usa.

Autorização (o que cada um pode fazer): permissões por tópico; o que não está na tabela é recusado.

| Utilizador             | Pode publicar em         | Pode subscrever   |
|------------------------|--------------------------|-------------------|
| dispositivo (deviceId) | obd/telemetry/{deviceId} | nada              |
| ms-obd                 | app/vehicle/state        | obd/telemetry/+   |
| ms-alerts              | app/alert/created        | app/vehicle/state |
| eapi                   | nada                     | app/alert/created |
| elastic-bridge         | nada                     | obd/telemetry/+, app/vehicle/state, app/alert/created |

- Um cliente que publique onde não pode é desligado pelo broker.
- O client id MQTT de um serviço começa pelo seu username (ex.: ms-obd, ms-obd-publisher). Cada serviço só tem
  acesso às suas filas de subscrição (mqtt-subscription-{clientId}qos1).

Criação dos utilizadores: o serviço rabbitmq-init do docker-compose cria-os no arranque, com as permissões, a
partir do .env da raiz:
  - serviços: MQTT_MS_OBD_USER e _PASSWORD, MQTT_MS_ALERTS_USER e _PASSWORD, MQTT_EAPI_USER e _PASSWORD;
    MQTT_ELASTIC_USER e _PASSWORD só se a palavra-passe estiver preenchida;
  - dispositivos: MQTT_DEVICES, pares deviceId:palavra-passe separados por vírgulas (palavras-passe sem "," nem
    ":"; um deviceId não pode ser admin, ms-obd, ms-alerts, eapi nem elastic-bridge).
Emparelhar um dispositivo na app não cria o utilizador no broker: o dispositivo tem de estar no MQTT_DEVICES.

== 2. Resumo ==
| Tópico                   | Publica                      | Subscreve                          | QoS | Sessão do subscritor |
|--------------------------|------------------------------|------------------------------------|-----|----------------------|
| obd/telemetry/{deviceId} | Dispositivo OBD (simulador)  | Microserviço OBD                   | 1   | persistente          |
| app/vehicle/state        | Microserviço OBD             | Microserviço Manutenção e Alertas  | 1   | persistente          |
| app/alert/created        | Microserviço Manutenção e Al.| EAPI Web (um só ouvinte)           | 1   | temporária           |

- QoS 1 = entregue pelo menos uma vez; repetições são inofensivas (km nunca desce e POST /alerts dá 409).
- Sessão persistente (clean session = false): se o microserviço estiver em baixo, o broker guarda as mensagens.
- A EAPI usa sessão temporária: um alerta perdido com a EAPI em baixo continua visível em GET /alerts.
- Fase 3: uma instância de cada microserviço (duas instâncias leriam a mesma mensagem duas vezes). O mesmo vale
  para o ouvinte de app/alert/created da EAPI (processo eapi-alerts-listener): as ligações WebSocket dos browsers
  estão no Reverb, que é central; com dois ouvintes, cada alerta seria enviado duas vezes. A API REST da EAPI
  pode ter várias instâncias, porque não ouve o broker.
- Nenhuma mensagem é retida (retain = false).

== 3. obd/telemetry/{deviceId} ==
Leitura do dispositivo a cada ~5 s.

{
  "deviceId": "OBD-7F3A-0001",
  "readAt": "2026-11-22T21:51:00Z",
  "km": 9100,
  "oilTemp": 89.5,
  "gps": { "latitude": 37.741700, "longitude": -25.671000 }
}

Campos: deviceId e readAt obrigatórios; km, oilTemp e gps podem ser null (o dispositivo pode não suportar).
Campos extra são ignorados.

Validação no Microserviço OBD (leitura inválida é descartada e registada em log, sem resposta ao dispositivo):
V1  JSON válido e deviceId do payload igual ao {deviceId} do tópico.
V2  readAt não está mais de 1 min no futuro nem tem mais de 24 h.
V3  km inteiro >= 0; oilTemp entre -40 e 200; latitude -90..90, longitude -180..180.
V4  Dispositivo emparelhado: GET /obd-devices/{deviceId} na SAPI (404 = descartar).
V5  Salto de km plausível: aumento <= 250 km/h × tempo desde a leitura anterior + 1 km (evita valores absurdos;
    o 1 km cobre o arredondamento, porque a km é inteira).
Depois de validada:
  1. POST /vehicles/{vehicleId}/readings (guarda a leitura, mesmo que a km não tenha subido).
  2. Se km não for null e for maior que a km do veículo: PUT /vehicles/{vehicleId}/mileage.
     Se a km for igual ou menor, não publica estado (R3: leitura inferior é ignorada para a km). Se a SAPI
     receber uma km inferior à atual responde 409; uma km igual responde 200 sem alterar nada.
  3. Se a km subiu: publica app/vehicle/state.

== 4. app/vehicle/state ==
Publicado só quando a km do veículo sobe.

{
  "vehicleId": "3f6c1a52-8a7e-4c2b-9d61-0b8f2e7a4c11",
  "userId": "9b2d7e14-1c3a-4f5e-8a90-6d4c2b1e7f03",
  "km": 9100,
  "previousKm": 9095,
  "nextAlertKm": 10000,
  "readAt": "2026-11-22T21:51:00Z"
}

- userId vem de GET /obd-devices/{deviceId}; km, previousKm e nextAlertKm vêm da resposta de PUT /mileage.
- nextAlertKm pode ser null (nenhuma peça com limite por km sem alerta aberto).
Regra no Microserviço Manutenção e Alertas:
  se nextAlertKm != null e nextAlertKm - km <= 1000:
      GET /parts?vehicleId={vehicleId}&kmRemainingLte=1000&openAlert=false
      por cada peça: POST /alerts (vehicleId, type MANUTENCAO, trigger KM, partId, targetKm = nextKm,
                     title = nome da peça) e publica app/alert/created com a resposta 201 (traz o
                     kmRemaining calculado pela SAPI)
  senão: nada.

Validação do estado recebido (o que não cumprir é descartado e registado em log, sem chamar a SAPI):
  S1  JSON objeto válido.
  S2  vehicleId é um UUID.
  S3  km é um inteiro >= 0 e nextAlertKm é um inteiro >= 0 ou null.
      Campos extra (userId, previousKm, readAt) são ignorados: o userId vem na resposta do POST /alerts.
Falhas ao criar os alertas:
  - Cada peça é tratada à parte: uma peça que falhe não impede as outras.
  - POST /alerts com 409 (já há alerta aberto): ignora, sem publicar.
  - Qualquer outra falha (SAPI em baixo, 5xx, publicação falhada): fica em log e o processo continua.
    Não há fila de repetição: o broker já recebeu a confirmação (PUBACK) quando a mensagem foi entregue. O
    estado seguinte repete a regra e recupera o alerta, porque a peça continua sem alerta aberto
    (openAlert=false) e criar de novo é inofensivo (409).

== 5. app/alert/created ==
Publicado depois de cada POST /alerts com sucesso (201), tanto por km como pela tarefa diária.

{
  "alertId": "c1e8b3f0-5d2a-4e7b-9a14-2f6d8c0b7e95",
  "userId": "9b2d7e14-1c3a-4f5e-8a90-6d4c2b1e7f03",
  "vehicleId": "3f6c1a52-8a7e-4c2b-9d61-0b8f2e7a4c11",
  "type": "MANUTENCAO",
  "trigger": "KM",
  "title": "Óleo e filtro de óleo",
  "partId": "5a0d9c3e-7b21-4f68-8e4a-1c9b6d2f0a77",
  "deadlineId": null,
  "dueDate": null,
  "targetKm": 10000,
  "kmRemaining": 900,
  "createdAt": "2026-11-22T21:51:01Z"
}

- O payload constrói-se a partir da resposta 201 da SAPI: alertId é o id do Alert; status e closedAt não se
  publicam; os restantes campos são iguais.
- userId é obrigatório: a EAPI usa-o para escolher o canal do WebSocket (canal privado users.{userId} no
  Laravel Reverb). Por isso a SAPI Veículos v8 passou a devolver userId no Alert (o microserviço não precisa
  de outro pedido para os alertas por data).
- A EAPI não guarda nada: reencaminha o alerta para o browser, que atualiza a lista e o contador.

Lado da EAPI Web (comando alerts:listen, serviço eapi-alerts-listener):
- Liga-se como utilizador eapi, com client id a começar por "eapi" (ex.: eapi-alerts-listener), sessão
  temporária (clean session = true) e QoS 1 em app/alert/created.
- Validação (o que não cumprir é descartado e registado em log; não há resposta a ninguém):
    A1  JSON objeto válido.
    A2  alertId e userId são UUID.
  Os restantes campos já foram construídos pelo ms-alerts a partir da resposta da SAPI: a EAPI não os revalida.
- Envio ao browser (Laravel Reverb): canal privado users.{userId}; nome do evento alert.created; corpo = o alerta
  na mesma forma do GET /alerts (Alert do eapi-web.yaml): alertId passa a id, e a EAPI acrescenta
  status = "ABERTO" e closedAt = null; os restantes campos seguem como estão (userId não vai ao browser).
- Falhas: se o Reverb estiver em baixo ou recusar o envio, fica em log e o processo continua. Não há repetição:
  o alerta continua visível no GET /alerts.
- O evento mostra o alerta como estava quando foi criado. Se for fechado depois (ex.: ao registar a manutenção),
  o browser só o descobre ao voltar a pedir o GET /alerts.
- Como o browser se liga: ver a descrição do eapi-web.yaml (autorização em POST /broadcasting/auth).

== 6. Tarefa diária (Microserviço Manutenção e Alertas, sem tópico de entrada) ==
Comando alerts:daily, corrido pelo Laravel scheduler (serviço ms-alerts-scheduler, schedule:work) uma vez por
dia às ALERTS_DAILY_AT (08:00 por defeito) no fuso ALERTS_TIMEZONE (Atlantic/Azores por defeito), e também
sempre que o serviço arranca, para não perder o dia em que o servidor esteve desligado. Pode correr-se à mão:
  docker compose exec ms-alerts-scheduler php artisan alerts:daily
N = ALERT_DAYS_AHEAD (30 por defeito); "hoje" é a data UTC do ms-alerts.

  1. Prazos: GET /deadlines?dueBefore={hoje + N dias}
     por cada prazo: POST /alerts (vehicleId, type = tipo do prazo, trigger DATA, deadlineId,
                     dueDate = dueDate do prazo, title = "IUC", "Seguro" ou "Inspeção")
  2. Peças por data: GET /parts?dueWithinDays={N}&openAlert=false
     por cada peça: POST /alerts (vehicleId, type MANUTENCAO, trigger DATA, partId, dueDate = nextDate,
                    title = nome da peça), sem targetKm, mesmo que a peça também tenha limite em km
  3. Peças por km (verificação de segurança): GET /parts?kmRemainingLte={ALERT_KM_THRESHOLD}&openAlert=false
     por cada peça: o mesmo POST /alerts da secção 4 (trigger KM, targetKm = nextKm).
     Serve para os veículos parados (não publicam estados) e para os estados perdidos quando a SAPI falhou.

Cada 201 publica app/alert/created (secção 5); cada 409 é ignorado, sem publicar. O 409 é normal: o GET /deadlines
devolve também os prazos que já têm alerta aberto, e uma peça só tem um alerta aberto, seja qual for o gatilho (R1).
Não se usa o GET /inspections: o GET /deadlines já traz os prazos de inspeção e o userId vem na resposta do POST.

Uma resposta da SAPI que não seja uma lista com os campos que o POST usa é descartada inteira e fica em log
(como o GET /parts da secção 4).

Falhas:
  - Os três blocos são independentes: um GET que falhe não impede os outros.
  - Cada prazo ou peça é tratado à parte, como na secção 4.
  - Qualquer falha (SAPI em baixo, 5xx, publicação falhada) fica em log e a tarefa continua. Não há repetição
    dentro do dia: a execução seguinte recupera os alertas em falta (criar de novo é inofensivo, 409).
  - No fim, o comando regista quantos alertas criou, quantos já estavam abertos (409) e quantas falhas houve.

== 7. Simulador OBD (PHP) ==
Código em obd-simulator/simulator.php (PHP com a biblioteca php-mqtt/client). Faz de dispositivo OBD: publica
uma leitura da secção 3 a cada INTERVAL_S segundos, com QoS 1 e retain = false. Um processo por dispositivo,
configurado por variáveis de ambiente. No Docker, cada variável lê-se do .env da raiz com o nome da 2.ª coluna.

| Variável      | No .env da raiz   | Por defeito           | Descrição                                            |
|---------------|-------------------|-----------------------|------------------------------------------------------|
| DEVICE_ID     | OBD_DEVICE_ID     | OBD-7F3A-0001         | etiqueta emparelhada na app (1 a 50 letras, dígitos, |
|               |                   |                       | - ou _, as mesmas regras da SAPI)                    |
| MQTT_HOST     | (fixo no compose) | rabbitmq              | endereço do broker                                   |
| MQTT_PORT     | (fixo no compose) | 1883                  | 1883 sem TLS; com 8883 o TLS liga-se sozinho         |
| MQTT_USERNAME | OBD_MQTT_USERNAME | o deviceId            | utilizador MQTT; deixar vazio (secção 1)             |
| MQTT_PASSWORD | OBD_MQTT_PASSWORD | (nenhum)              | palavra-passe do dispositivo, igual à que está no    |
|               |                   |                       | MQTT_DEVICES                                         |
| START_KM      | OBD_START_KM      | 68420                 | km inicial: igual à km do veículo na app             |
| INTERVAL_S    | OBD_INTERVAL_S    | 5                     | segundos entre leituras                              |
| SPEED_FACTOR  | OBD_SPEED_FACTOR  | 1                     | multiplica os km (1 = real; 200 para a demo chegar   |
|               |                   |                       | aos 1000 km do alerta em poucos minutos)             |
| MODE          | OBD_MODE          | normal                | normal, invalid-km ou bad-payload (ver abaixo)       |

O OBD_DEVICE_ID tem de estar no MQTT_DEVICES (secção 1) com a mesma palavra-passe do OBD_MQTT_PASSWORD, senão
o broker recusa a ligação.

Arrancar (na raiz do projeto; não arranca com o "docker compose up" normal, por causa do perfil "simulator"):
  docker compose --profile simulator up obd-simulator
  OBD_DEVICE_ID=OBD-SIM-0001 OBD_START_KM=9100 docker compose --profile simulator up obd-simulator
Ctrl+C (ou "docker compose stop obd-simulator") desliga do broker de forma limpa.

Leituras geradas em MODE=normal (como num carro a andar):
  - velocidade entre 0 e 120 km/h, que muda no máximo 10 km/h por leitura; de vez em quando o carro trava e
    fica parado algumas leituras (semáforo, trânsito);
  - km: distância percorrida × SPEED_FACTOR, enviada como inteiro; nunca desce;
  - gps: começa em Ponta Delgada (37.741700, -25.671000) e avança na direção do carro, à velocidade real
    (sem o SPEED_FACTOR, para o carro não sair da ilha na demo); a direção vai mudando aos poucos e, parado,
    o gps não se mexe;
  - oilTemp: começa a 20 °C (motor frio) e sobe até ficar entre 88 e 95 °C;
  - readAt: hora UTC do envio, com "Z".

Modos de erro (todas as mensagens são inválidas de propósito, para testar as validações do Microserviço OBD):
  - invalid-km:  alterna entre km negativo (V3), km com casas decimais (V3) e um salto de +1 000 000 km (V5);
  - bad-payload: alterna entre JSON cortado (V1), deviceId diferente do tópico (V1), readAt 1 h no futuro (V2),
                 readAt com 2 dias (V2), e oilTemp e latitude fora dos limites (V3).

Nota (V5): o limite vem de MAX_SPEED_KMH em backend/ms-obd/.env (250 por defeito), que chega até SPEED_FACTOR 2
(o simulador anda a 120 km/h × SPEED_FACTOR). Acima disso, usar MAX_SPEED_KMH = 200 × SPEED_FACTOR (ex.: SPEED_FACTOR 200 → MAX_SPEED_KMH 40000) e reiniciar
o ms-obd-consumer.
