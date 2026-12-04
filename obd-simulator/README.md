# Simulador OBD (PHP + php-mqtt/client)

Faz de dispositivo OBD de um carro do CarMotoCare: publica uma leitura (km, temperatura do óleo e GPS) a cada
~5 segundos no tópico `obd/telemetry/{deviceId}` do RabbitMQ. Representa o dispositivo no carro, por isso fica
fora do `backend/`: só fala com o broker. Quem trata as leituras é o Microserviço OBD (`backend/ms-obd`).

**Contrato:** [`docs/mqtt/mqtt-contract.md`](../docs/mqtt/mqtt-contract.md), secção 3 (payload e validações) e
secção 7 (simulador).

## Tópico e payload

- Tópico `obd/telemetry/{DEVICE_ID}`, QoS 1, `retain = false`.
- Payload:

```json
{
  "deviceId": "OBD-7F3A-0001",
  "readAt": "2026-11-28T12:00:00Z",
  "km": 68421,
  "oilTemp": 89.5,
  "gps": { "latitude": 37.7417, "longitude": -25.671 }
}
```

## Como as leituras são geradas (`MODE=normal`)

- **Velocidade:** entre 0 e 120 km/h e muda no máximo 10 km/h por leitura. O carro escolhe uma velocidade-alvo e
  acelera ou trava até lá; de vez em quando o alvo é 0 e o carro fica parado 2 a 6 leituras. Dá uma média de
  ~48 km/h, com uma paragem a cada ~2,5 minutos. A velocidade não vai no payload, só no log.
- **km:** distância percorrida × `SPEED_FACTOR`, enviada como inteiro. Nunca desce.
- **GPS:** começa em Ponta Delgada e avança na direção do carro, que vira até 15° por leitura. Anda à velocidade
  real, sem o `SPEED_FACTOR`, para o carro não sair da ilha na demo. Parado, não se mexe.
- **oilTemp:** começa a 20 °C (motor frio) e sobe até ficar entre 88 e 95 °C.
- **readAt:** hora UTC do envio, com `Z`.

## Variáveis de ambiente

No Docker, cada variável vem do `.env` da raiz com o nome da 2.ª coluna (ou da linha de comando). Os valores por
defeito são os do `docker-compose.yml`; fora do Docker, `DEVICE_ID` é obrigatório.

| Variável           | No `.env` da raiz   | Por defeito             | Descrição |
|--------------------|---------------------|-------------------------|-----------|
| `DEVICE_ID`        | `OBD_DEVICE_ID`     | `OBD-7F3A-0001`         | Dispositivo emparelhado na app: 1 a 50 letras, dígitos, `-` ou `_` (as regras da SAPI) |
| `MQTT_HOST`        | (fixo no compose)   | `rabbitmq`              | Endereço do broker |
| `MQTT_PORT`        | (fixo no compose)   | `1883`                  | Porta do broker; com `8883` o TLS liga-se sozinho |
| `MQTT_USERNAME`    | `OBD_MQTT_USERNAME` | o `DEVICE_ID`           | Utilizador MQTT; deixar vazio |
| `MQTT_PASSWORD`    | `OBD_MQTT_PASSWORD` | (nenhum)                | Palavra-passe do dispositivo, igual à da `MQTT_DEVICES` |
| `START_KM`         | `OBD_START_KM`      | `68420`                 | km inicial: igual à km do veículo na app |
| `INTERVAL_S`       | `OBD_INTERVAL_S`    | `5`                     | Segundos entre leituras |
| `SPEED_FACTOR`     | `OBD_SPEED_FACTOR`  | `1`                     | Multiplica os km (`200` para a demo chegar aos 1000 km do alerta em ~6 minutos) |
| `MODE`             | `OBD_MODE`          | `normal`                | `normal`, `invalid-km` ou `bad-payload` |
| `MQTT_USE_TLS`     | —                   | `true` só na porta 8883 | Liga ou desliga o TLS (fora do Docker) |
| `MQTT_TLS_CA_FILE` | —                   | —                       | Certificado da CA, para o TLS (fora do Docker) |

O broker tem um utilizador por dispositivo, com o nome igual ao `deviceId`, e cada um só publica no seu tópico.
O `OBD_DEVICE_ID` tem de estar na `MQTT_DEVICES` do `.env` da raiz, com a mesma palavra-passe do
`OBD_MQTT_PASSWORD` (ver [Broker MQTT](../README.md#broker-mqtt)):

```
MQTT_DEVICES=OBD-SIM-0001:mudar
OBD_DEVICE_ID=OBD-SIM-0001
OBD_MQTT_PASSWORD=mudar
```

## Executar em Docker

O serviço `obd-simulator` está no perfil `simulator`, por isso não arranca com o `docker compose up` normal.
Na raiz do projeto, com o resto do ambiente já a correr:

```bash
docker compose --profile simulator up obd-simulator
```

Com um dispositivo e uma km à escolha (o dispositivo tem de estar emparelhado com um veículo na app):

```bash
OBD_DEVICE_ID=OBD-SIM-0001 OBD_START_KM=9100 docker compose --profile simulator up obd-simulator
```

Para escolher na linha de comando um dispositivo diferente do que está no `.env`, indicar também o
`OBD_MQTT_PASSWORD` desse dispositivo.

Para testar as validações do ms-obd, `OBD_MODE=invalid-km` ou `OBD_MODE=bad-payload` antes do comando.
Ctrl+C (ou `docker compose stop obd-simulator`) desliga do broker de forma limpa. No primeiro arranque, o
contentor corre o `composer install` (dependências no volume `obd_simulator_vendor`).

## Ver as leituras no broker

Se ninguém subscrever o tópico, o broker deita as mensagens fora. Para as ver, na consola do RabbitMQ
(<http://localhost:15672>): criar uma fila `obd-test`, ligá-la à exchange `amq.topic` com a routing key
`obd.telemetry.#` e usar "Get messages". A pasta "4. Simulador OBD → RabbitMQ (API de gestão)" da coleção do Postman
(`docs/api/CarMotoCare_postman_collection.json`) faz o mesmo. No fim, apagar a fila.

## Modos de erro

Em `invalid-km` e `bad-payload` todas as mensagens são inválidas de propósito; o ms-obd deve descartá-las e
registá-las no log.

- `invalid-km`: alterna entre km negativo (V3), km com casas decimais (V3) e um salto de +1 000 000 km (V5).
- `bad-payload`: alterna entre JSON cortado (V1), `deviceId` diferente do tópico (V1), `readAt` 1 h no futuro
  (V2), `readAt` com 2 dias (V2), e `oilTemp` e latitude fora dos limites (V3).

## Validação V5 do ms-obd na demo

O ms-obd recusa saltos de km acima de `MAX_SPEED_KMH` (em `backend/ms-obd/.env`, 250 por defeito). Com um
`SPEED_FACTOR` alto, usar `MAX_SPEED_KMH` = 200 × `SPEED_FACTOR` (com fator 200, `40000`) e reiniciar o
consumidor (`docker compose restart ms-obd-consumer`).

Problema conhecido do ms-obd: como os km são inteiros, cada vez que a km sobe 1 o salto é de +1 km em 5 s
(720 km/h), por isso mesmo com `SPEED_FACTOR=1` algumas leituras são descartadas. Até ser corrigido,
`MAX_SPEED_KMH=1000` evita-o em desenvolvimento.

## Comportamento

- Se o broker não estiver acessível, volta a tentar com esperas cada vez maiores (2, 4, 8, 16 e depois 30 s),
  sem terminar.
- Se a ligação cair durante a execução, volta a ligar sozinho.
- Utilizador ou palavra-passe errados: termina com o código 1 (não vale a pena tentar outra vez). O Docker
  repete até 5 vezes (`restart: on-failure:5`).
- Configuração inválida: termina com o código 78 e diz qual é a variável errada.
- `SIGINT`/`SIGTERM` (Ctrl+C, `docker compose stop`): termina o ciclo e desliga do broker de forma limpa.

## Executar sem Docker

Precisa de PHP 8.3 ou mais recente, Composer e a extensão `pcntl` (para parar de forma limpa). Na pasta
`obd-simulator/`, com o broker do Docker a correr (a porta 1883 está aberta em `localhost`):

```bash
composer install
```

```bash
DEVICE_ID=OBD-SIM-0001 MQTT_HOST=localhost MQTT_PASSWORD=<palavra-passe do dispositivo> php simulator.php
```
