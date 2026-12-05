#!/bin/sh
# Cria no broker os utilizadores MQTT e as permissões (docs/mqtt/mqtt-contract.md, secção 1).
# Corre no serviço "rabbitmq-init" do docker-compose e pode correr as vezes que for preciso:
# um utilizador que já existe fica com a palavra-passe e as permissões atuais.
set -eu
set -f # os valores do .env nunca são expandidos como nomes de ficheiros

ctl() { rabbitmqctl -q -n rabbit@rabbitmq "$@"; }

fail() {
    echo "rabbitmq-init: $*" >&2
    exit 1
}

# ---------- Validar o .env todo antes de mexer no broker ----------

check_service() { # variável do utilizador, nome esperado, utilizador, palavra-passe
    [ "$3" = "$2" ] || fail "$1 tem de ser '$2' (ver o .env.example)"
    [ -n "$4" ] || fail "falta no .env a palavra-passe do utilizador '$2'"
}

check_service MQTT_MS_OBD_USER ms-obd "${MQTT_MS_OBD_USER:-}" "${MQTT_MS_OBD_PASSWORD:-}"
check_service MQTT_MS_ALERTS_USER ms-alerts "${MQTT_MS_ALERTS_USER:-}" "${MQTT_MS_ALERTS_PASSWORD:-}"
check_service MQTT_EAPI_USER eapi "${MQTT_EAPI_USER:-}" "${MQTT_EAPI_PASSWORD:-}"

# A ponte do Elasticsearch é opcional (perfil "elastic"): só se cria se tiver palavra-passe no .env.
if [ -n "${MQTT_ELASTIC_USER:-}${MQTT_ELASTIC_PASSWORD:-}" ]; then
    check_service MQTT_ELASTIC_USER elastic-bridge "${MQTT_ELASTIC_USER:-}" "${MQTT_ELASTIC_PASSWORD:-}"
fi

[ -n "${MQTT_DEVICES:-}" ] || fail "falta no .env a MQTT_DEVICES (deviceId:palavra-passe, ...)"

# Daqui em diante, "$@" é a lista de entradas da MQTT_DEVICES.
IFS=','
set -- $MQTT_DEVICES
unset IFS

# As mensagens de erro nunca mostram a entrada inteira, porque tem a palavra-passe.
n=0
for entry in "$@"; do
    n=$((n + 1))
    case $entry in
        *:*) ;;
        *) fail "MQTT_DEVICES, entrada $n: falta o ':' (formato deviceId:palavra-passe)" ;;
    esac
    id=${entry%%:*}
    password=${entry#*:}
    case $id in
        '' | *[!A-Za-z0-9_-]*) fail "MQTT_DEVICES, entrada $n: deviceId inválido (só letras, dígitos, - e _)" ;;
    esac
    [ "${#id}" -le 50 ] || fail "MQTT_DEVICES, entrada $n: deviceId com mais de 50 caracteres"
    case $id in
        admin | guest | ms-obd | ms-alerts | eapi | elastic-bridge | "${RABBITMQ_DEFAULT_USER:-admin}")
            fail "MQTT_DEVICES, entrada $n: '$id' é um nome reservado"
            ;;
    esac
    case $password in
        '' | *:*) fail "MQTT_DEVICES, entrada $n ($id): a palavra-passe está vazia ou tem ':'" ;;
    esac
done

# ---------- Criar ou atualizar ----------

ctl await_startup

upsert_user() { # nome, palavra-passe
    if ctl list_users --silent | cut -f1 | grep -qxF -- "$1"; then
        action=change_password
    else
        action=add_user
    fi
    # A palavra-passe vai pelo stdin, para não aparecer na lista de processos.
    printf '%s\n' "$2" | ctl "$action" "$1"
}

# Um serviço publica numa routing key e subscreve outra. Além disso só mexe nas suas filas de
# subscrição, e por isso o seu client id MQTT tem de começar pelo nome do utilizador.
service_user() { # nome, palavra-passe, regex do que publica, regex do que subscreve
    queue="mqtt-subscription-$1.*qos1"
    upsert_user "$1" "$2"
    # filas e exchanges: configurar, escrever, ler
    ctl set_permissions "$1" "^$queue\$" "^(amq\.topic|$queue)\$" "^(amq\.topic|$queue)\$"
    # tópicos dentro da amq.topic: publicar, subscrever
    ctl set_topic_permissions "$1" amq.topic "$3" "$4"
}

# '^$' não corresponde a nenhum tópico.
service_user ms-obd "$MQTT_MS_OBD_PASSWORD" '^app\.vehicle\.state$' '^obd\.telemetry\.\*$'
service_user ms-alerts "$MQTT_MS_ALERTS_PASSWORD" '^app\.alert\.created$' '^app\.vehicle\.state$'
service_user eapi "$MQTT_EAPI_PASSWORD" '^$' '^app\.alert\.created$'
if [ -n "${MQTT_ELASTIC_PASSWORD:-}" ]; then
    # Só observa: lê os três tópicos e não publica em nenhum.
    service_user elastic-bridge "$MQTT_ELASTIC_PASSWORD" '^$' \
        '^(obd\.telemetry\.\*|app\.vehicle\.state|app\.alert\.created)$'
    services="ms-obd, ms-alerts, eapi, elastic-bridge"
else
    services="ms-obd, ms-alerts, eapi"
fi

# Um dispositivo só publica no seu tópico; o broker troca {username} pelo nome de quem está ligado.
for entry in "$@"; do
    id=${entry%%:*}
    upsert_user "$id" "${entry#*:}"
    ctl set_permissions "$id" '^$' '^amq\.topic$' '^$'
    ctl set_topic_permissions "$id" amq.topic '^obd\.telemetry\.{username}$' '^$'
done

echo "rabbitmq-init: utilizadores prontos ($services e $# dispositivo(s))."
