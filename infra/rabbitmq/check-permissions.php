<?php

/**
 * Verifica no broker a autenticação e as permissões do contrato MQTT (docs/mqtt/mqtt-contract.md, secção 1).
 * Correr, com o broker de pé:  docker compose run --rm rabbitmq-check
 *
 * Cada permissão é verificada vendo se uma mensagem CHEGA a um subscritor. É a prova fiável: no MQTT 3.1.1
 * uma publicação recusada não devolve erro, o broker apenas fecha a ligação.
 */

declare(strict_types=1);

require '/app/vendor/autoload.php';

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\MqttClient;

/** Uma identidade no broker. O client id começa pelo nome do utilizador, como pede o contrato. */
final readonly class Account
{
    public function __construct(
        public ?string $user,
        public ?string $password,
        private ?string $clientName = null,
    ) {}

    public function clientId(string $suffix): string
    {
        // O "-check" evita tirar a ligação ao consumidor e ao simulador, se estiverem a correr.
        return ($this->clientName ?? $this->user ?? 'anonimo')."-check-{$suffix}";
    }
}

function env(string $name): string
{
    $value = getenv($name);

    if ($value === false || $value === '') {
        fwrite(STDERR, "rabbitmq-check: falta no .env a variável {$name}\n");
        exit(2);
    }

    return $value;
}

function connect(Account $account, string $suffix): MqttClient
{
    $client = new MqttClient('rabbitmq', 1883, $account->clientId($suffix), MqttClient::MQTT_3_1_1);
    $client->connect(
        (new ConnectionSettings)
            ->setUsername($account->user)
            ->setPassword($account->password)
            ->setConnectTimeout(5)
            ->setSocketTimeout(2),
        true, // sessão limpa: as filas de teste desaparecem quando a ligação fecha
    );

    return $client;
}

function disconnect(MqttClient $client): void
{
    try {
        $client->disconnect();
    } catch (MqttClientException) {
        // O broker já tinha fechado a ligação.
    }
}

/** Processa o tráfego do cliente até $done() dar verdadeiro ou passarem $seconds. */
function wait(MqttClient $client, float $seconds, Closure $done): void
{
    $start = microtime(true);

    while (! $done() && microtime(true) - $start < $seconds) {
        $client->loopOnce($start, true);
    }
}

function canConnect(Account $account): bool
{
    try {
        disconnect(connect($account, 'login'));

        return true;
    } catch (MqttClientException) {
        return false;
    }
}

/** $sender publica em $topic; diz se $receiver, que subscreveu $filter, recebeu essa mensagem. */
function delivered(Account $sender, string $topic, Account $receiver, string $filter): bool
{
    $token = bin2hex(random_bytes(8));
    $received = false;

    // Fora dos try: se uma das contas não se conseguir ligar, é um erro e não uma "recusa".
    $subscriber = connect($receiver, 'sub');
    $publisher = connect($sender, 'pub');

    try {
        $subscriber->subscribe($filter, function (string $t, string $message) use ($token, &$received): void {
            $received = $received || $message === $token;
        }, MqttClient::QOS_AT_LEAST_ONCE);
        wait($subscriber, 1.0, fn (): bool => false); // tempo para o broker confirmar a subscrição

        try {
            $publisher->publish($topic, $token, MqttClient::QOS_AT_LEAST_ONCE);
            $publisher->loop(true, true, 2);
        } catch (MqttClientException) {
            // Publicação recusada: o broker fechou a ligação.
        }

        wait($subscriber, 2.0, function () use (&$received): bool {
            return $received;
        });
    } catch (MqttClientException) {
        // Subscrição recusada: o broker fechou a ligação.
    } finally {
        disconnect($publisher);
        disconnect($subscriber);
    }

    return $received;
}

// ---------- Contas ----------

$admin = new Account(env('RABBITMQ_DEFAULT_USER'), env('RABBITMQ_DEFAULT_PASS'));
$msObd = new Account('ms-obd', env('MQTT_MS_OBD_PASSWORD'));
$msAlerts = new Account('ms-alerts', env('MQTT_MS_ALERTS_PASSWORD'));
$eapi = new Account('eapi', env('MQTT_EAPI_PASSWORD'));

// Os casos do dispositivo usam o primeiro da MQTT_DEVICES.
[$id, $devicePassword] = explode(':', explode(',', env('MQTT_DEVICES'))[0], 2);
$device = new Account($id, $devicePassword);

$own = "obd/telemetry/{$id}";
$other = "obd/telemetry/{$id}-outro";
$telemetry = 'obd/telemetry/+';
$state = 'app/vehicle/state';
$alert = 'app/alert/created';

// ---------- Casos: [descrição, o broker deve permitir?, verificação] ----------

$cases = [
    ['o admin liga-se', true, fn () => canConnect($admin)],
    ['entrar sem utilizador', false, fn () => canConnect(new Account(null, null))],
    ['entrar com a palavra-passe errada', false, fn () => canConnect(new Account($id, "{$devicePassword}-errada"))],

    ["{$id} publica no seu tópico", true, fn () => delivered($device, $own, $admin, $own)],
    ["{$id} publica no tópico de outro dispositivo", false, fn () => delivered($device, $other, $admin, $other)],
    ["{$id} publica em {$state}", false, fn () => delivered($device, $state, $admin, $state)],
    ["{$id} subscreve o seu tópico", false, fn () => delivered($admin, $own, $device, $own)],

    ["ms-obd subscreve {$telemetry}", true, fn () => delivered($admin, $own, $msObd, $telemetry)],
    ["ms-obd publica {$state}", true, fn () => delivered($msObd, $state, $admin, $state)],
    ["ms-obd publica {$alert}", false, fn () => delivered($msObd, $alert, $admin, $alert)],
    ["ms-obd subscreve {$alert}", false, fn () => delivered($admin, $alert, $msObd, $alert)],

    ["ms-alerts subscreve {$state}", true, fn () => delivered($admin, $state, $msAlerts, $state)],
    ["ms-alerts publica {$alert}", true, fn () => delivered($msAlerts, $alert, $admin, $alert)],
    ["ms-alerts publica {$own}", false, fn () => delivered($msAlerts, $own, $admin, $own)],
    ["ms-alerts subscreve {$telemetry}", false, fn () => delivered($admin, $own, $msAlerts, $telemetry)],

    ["eapi subscreve {$alert}", true, fn () => delivered($admin, $alert, $eapi, $alert)],
    ["eapi publica {$alert}", false, fn () => delivered($eapi, $alert, $admin, $alert)],
    ["eapi subscreve {$state}", false, fn () => delivered($admin, $state, $eapi, $state)],

    [
        'eapi subscreve com um client id de ms-alerts (fila de outro serviço)',
        false,
        fn () => delivered($admin, $alert, new Account('eapi', $eapi->password, 'ms-alerts'), $alert),
    ],
];

// A ponte do Elasticsearch é opcional: sem palavra-passe no .env o rabbitmq-init não a cria.
if (getenv('MQTT_ELASTIC_PASSWORD')) {
    $bridge = new Account('elastic-bridge', getenv('MQTT_ELASTIC_PASSWORD'));

    array_push(
        $cases,
        ["elastic-bridge subscreve {$telemetry}", true, fn () => delivered($admin, $own, $bridge, $telemetry)],
        ["elastic-bridge subscreve {$state}", true, fn () => delivered($admin, $state, $bridge, $state)],
        ["elastic-bridge subscreve {$alert}", true, fn () => delivered($admin, $alert, $bridge, $alert)],
        ["elastic-bridge publica {$alert}", false, fn () => delivered($bridge, $alert, $admin, $alert)],
    );
} else {
    echo "Sem MQTT_ELASTIC_PASSWORD: os casos do elastic-bridge ficam de fora.\n\n";
}

$failures = 0;

foreach ($cases as [$description, $expected, $verify]) {
    try {
        $actual = $verify();
        $ok = $actual === $expected;
        $note = $ok ? '' : ($actual ? ' (o broker permitiu)' : ' (o broker recusou)');
    } catch (Throwable $e) {
        $ok = false;
        $note = " (erro: {$e->getMessage()})";
    }

    $failures += $ok ? 0 : 1;
    printf("%s  %s: %s%s\n", $ok ? 'ok    ' : 'FALHOU', $expected ? 'permitido' : 'recusado ', $description, $note);
}

printf("\n%d casos, %d falhados.\n", count($cases), $failures);

exit($failures === 0 ? 0 : 1);
