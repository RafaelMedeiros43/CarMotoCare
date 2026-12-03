#!/usr/bin/env python3
"""CarMotoCare — ponte MQTT -> Elasticsearch (um só ficheiro).

Subscreve os tópicos do contrato MQTT (docs/mqtt/mqtt-contract.md) e indexa cada mensagem no data stream
ELASTIC_INDEX, para a ver no Kibana. Ao arrancar, prepara também o Elasticsearch (index template) e o Kibana
(data view e pesquisa guardada). É só um observador: não publica no broker nem fala com as APIs.

Variáveis de ambiente: ver elastic-bridge/README.md.   Dependência: paho-mqtt (requirements.txt).
"""
from __future__ import annotations

import base64
import json
import os
import queue
import re
import signal
import sys
import threading
import time
import urllib.error
import urllib.request
from datetime import datetime, timezone

KIND_TELEMETRY, KIND_VEHICLE_STATE, KIND_ALERT, KIND_UNKNOWN = "telemetry", "vehicle_state", "alert_created", "unknown"
TELEMETRY_PREFIX = "obd/telemetry/"
TOPIC_VEHICLE_STATE = "app/vehicle/state"
TOPIC_ALERT_CREATED = "app/alert/created"
SUBSCRIPTIONS = [TELEMETRY_PREFIX + "+", TOPIC_VEHICLE_STATE, TOPIC_ALERT_CREATED]

RAW_MAX_BYTES = 4096
MAX_FUTURE_SECONDS = 60  # regra V2 do ms-obd
MAX_AGE_SECONDS = 86400
ISO_8601 = re.compile(r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$")
DATE_ONLY = re.compile(r"^\d{4}-\d{2}-\d{2}$")
STRING_FIELDS = {"vehicleId": "vehicleId", "userId": "userId", "alertId": "alertId", "partId": "partId",
                 "deadlineId": "deadlineId", "type": "alertType", "trigger": "alertTrigger", "title": "title"}


# --------------------------------------------------------------------------- mapeamento

def kind_of(topic: str) -> str:
    if device_id_from_topic(topic) is not None:
        return KIND_TELEMETRY
    return {TOPIC_VEHICLE_STATE: KIND_VEHICLE_STATE, TOPIC_ALERT_CREATED: KIND_ALERT}.get(topic, KIND_UNKNOWN)


def device_id_from_topic(topic: str) -> str | None:
    if not topic.startswith(TELEMETRY_PREFIX):
        return None
    device_id = topic[len(TELEMETRY_PREFIX):]
    return None if device_id == "" or "/" in device_id else device_id


def _is_int(v) -> bool:
    return isinstance(v, int) and not isinstance(v, bool)


def _is_num(v) -> bool:
    return (_is_int(v) or isinstance(v, float)) and v == v and v not in (float("inf"), float("-inf"))


def _parse_date(value, allow_date_only: bool) -> datetime | None:
    if not isinstance(value, str):
        return None
    try:
        if allow_date_only and DATE_ONLY.match(value):
            return datetime.fromisoformat(value + "T00:00:00+00:00")
        if ISO_8601.match(value):
            d = datetime.fromisoformat(value.replace("Z", "+00:00"))
            return d.astimezone(timezone.utc)
    except ValueError:
        return None
    return None


def _iso(d: datetime) -> str:
    return d.astimezone(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def map_event(topic: str, message: bytes | str, qos: int, retained: bool, received_at: datetime) -> dict:
    """Mensagem MQTT -> documento. Nunca falha e nunca descarta: o que é inválido também é indexado (valid=false).

    Os campos tipados só são preenchidos com o tipo certo (senão o Elasticsearch rejeitava o documento todo); o que
    não coube fica em invalidFields. "valid" = cumpre as regras V1 a V3 do contrato (V4/V5 precisam de estado e só o
    ms-obd as avalia): serve para filtrar no Kibana o que o ms-obd vai descartar.
    """
    raw_bytes = message if isinstance(message, bytes) else message.encode()
    text = raw_bytes.decode("utf-8", errors="replace")
    kind = kind_of(topic)
    received = received_at.astimezone(timezone.utc)

    doc: dict = {
        "@timestamp": received.strftime("%Y-%m-%dT%H:%M:%S.") + f"{received.microsecond // 1000:03d}Z",
        "kind": kind, "topic": topic, "qos": qos, "retained": retained, "valid": True,
    }
    topic_device = device_id_from_topic(topic)
    if topic_device is not None:
        doc["deviceId"] = topic_device

    doc["raw"] = text[:RAW_MAX_BYTES]
    if len(raw_bytes) > RAW_MAX_BYTES:
        doc["raw"] = raw_bytes[:RAW_MAX_BYTES].decode("utf-8", errors="replace")
        doc["rawTruncated"] = True

    try:
        data = json.loads(text)
    except ValueError:
        data = None
    if not isinstance(data, dict):
        doc.update(valid=False, error="O payload não é um objeto JSON válido.")
        return doc

    doc["payload"] = data
    invalid: list[str] = []

    payload_device = data.get("deviceId")
    if isinstance(payload_device, str):
        if topic_device is None:
            doc["deviceId"] = payload_device
        elif payload_device != topic_device:  # regra V1
            doc.update(deviceIdMismatch=True, payloadDeviceId=payload_device)
            invalid.append("deviceId")

    for src, dst in STRING_FIELDS.items():
        if isinstance(data.get(src), str):
            doc[dst] = data[src]

    for field in ("readAt", "createdAt", "dueDate"):
        if data.get(field) is None:
            continue
        d = _parse_date(data[field], field == "dueDate")
        if d is None:
            invalid.append(field)
        else:
            doc[field] = _iso(d)

    for field in ("km", "previousKm", "nextAlertKm", "targetKm", "kmRemaining"):
        if data.get(field) is None:
            continue
        if _is_int(data[field]):
            doc[field] = data[field]
        else:
            invalid.append(field)

    if data.get("oilTemp") is not None:
        if _is_num(data["oilTemp"]):
            doc["oilTemp"] = data["oilTemp"]
        else:
            invalid.append("oilTemp")

    if data.get("gps") is not None:
        gps = data["gps"]
        lat, lon = (gps.get("latitude"), gps.get("longitude")) if isinstance(gps, dict) else (None, None)
        if _is_num(lat) and _is_num(lon) and -90 <= lat <= 90 and -180 <= lon <= 180:
            doc["location"] = {"lat": lat, "lon": lon}
        else:
            invalid.append("gps")

    if "readAt" in doc:
        doc["lagSeconds"] = int(received.timestamp() - datetime.fromisoformat(doc["readAt"].replace("Z", "+00:00")).timestamp())

    if kind == KIND_TELEMETRY:  # regras V2 e V3: os valores ficam no documento, só se marca o campo
        lag = doc.get("lagSeconds")
        if lag is not None and (lag < -MAX_FUTURE_SECONDS or lag > MAX_AGE_SECONDS):
            invalid.append("readAt")
        if "km" in doc and doc["km"] < 0:
            invalid.append("km")
        if "oilTemp" in doc and not -40 <= doc["oilTemp"] <= 200:
            invalid.append("oilTemp")

    if invalid:
        doc["invalidFields"] = list(dict.fromkeys(invalid))
        doc["valid"] = False
        doc["error"] = "Campos inválidos: " + ", ".join(doc["invalidFields"]) + "."
    if kind == KIND_UNKNOWN:
        doc["valid"] = False
        doc["error"] = (doc.get("error", "") + " Tópico fora do contrato MQTT.").strip()
    return doc


# --------------------------------------------------------------------------- Elasticsearch / Kibana

class HttpError(RuntimeError):
    pass


class Http:
    """Cliente HTTP mínimo (urllib) para o Elasticsearch e o Kibana."""

    def __init__(self, username=None, password=None, api_key=None, timeout=10, ca_file=None):
        self.timeout, self.ca_file = timeout, ca_file
        self.auth = None
        if api_key:
            self.auth = "ApiKey " + api_key
        elif username:
            self.auth = "Basic " + base64.b64encode(f"{username}:{password or ''}".encode()).decode()

    def request(self, method: str, url: str, body: bytes | None = None, content_type="application/json", extra=None) -> bytes:
        headers = {"Content-Type": content_type, "Accept": "application/json", **(extra or {})}
        if self.auth:
            headers["Authorization"] = self.auth
        req = urllib.request.Request(url, data=body, method=method, headers=headers)
        ctx = None
        if url.startswith("https") and self.ca_file:
            import ssl
            ctx = ssl.create_default_context(cafile=self.ca_file)
        try:
            with urllib.request.urlopen(req, timeout=self.timeout, context=ctx) as r:
                return r.read()
        except urllib.error.HTTPError as e:
            raise HttpError(f"HTTP {e.code} em {method} {url}: {e.read()[:300].decode(errors='replace')}") from e
        except (urllib.error.URLError, OSError) as e:
            raise HttpError(f"{url} inacessível: {e}") from e


def bulk(http: Http, es_url: str, index: str, docs: list[dict]) -> tuple[int, int, list[str]]:
    """Envia os documentos com "create" (obrigatório nos data streams). Levanta HttpError se o pedido falhar."""
    if not docs:
        return 0, 0, []
    lines = []
    for d in docs:
        lines += ['{"create":{}}', json.dumps(d, ensure_ascii=False, separators=(",", ":"), default=str)]
    resp = http.request("POST", f"{es_url}/{index}/_bulk", ("\n".join(lines) + "\n").encode(), "application/x-ndjson")
    failed, errors = 0, []
    for item in json.loads(resp).get("items", []):
        res = item.get("create") or item.get("index") or {}
        if "error" in res:
            failed += 1
            if len(errors) < 3:
                errors.append(f"{res['error'].get('type', 'erro')}: {res['error'].get('reason', '')}")
    return len(docs) - failed, failed, errors


def index_template() -> dict:
    kw, lng = {"type": "keyword"}, {"type": "long"}
    return {
        "index_patterns": ["carmotocare-events*"], "data_stream": {}, "priority": 200,
        "_meta": {"description": "CarMotoCare: mensagens MQTT indexadas pelo elastic-bridge"},
        "template": {
            "settings": {"number_of_shards": 1, "number_of_replicas": 0},
            "lifecycle": {"data_retention": "7d"},
            "mappings": {"properties": {
                "@timestamp": {"type": "date"}, "kind": kw, "topic": kw, "qos": {"type": "byte"},
                "retained": {"type": "boolean"}, "valid": {"type": "boolean"}, "error": {"type": "text"},
                "invalidFields": kw, "deviceId": kw, "deviceIdMismatch": {"type": "boolean"}, "payloadDeviceId": kw,
                "vehicleId": kw, "userId": kw, "alertId": kw, "partId": kw, "deadlineId": kw,
                "alertType": kw, "alertTrigger": kw, "title": kw,
                "readAt": {"type": "date"}, "createdAt": {"type": "date"}, "dueDate": {"type": "date"},
                "lagSeconds": lng, "km": lng, "previousKm": lng, "nextAlertKm": lng, "targetKm": lng, "kmRemaining": lng,
                "oilTemp": {"type": "float"}, "location": {"type": "geo_point"}, "payload": {"type": "flattened"},
                "raw": {"type": "text", "index": False}, "rawTruncated": {"type": "boolean"},
            }},
        },
    }


def setup_elastic(http: Http, es_url: str, kibana_url: str | None, index: str, log, retries=90, delay=2.0) -> None:
    """Cria o index template (obrigatório antes do 1.º documento, senão o ES cria um índice com mapeamento automático)
    e, se houver Kibana, o data view e a pesquisa guardada. Idempotente."""
    def wait(fn, what):
        for i in range(retries):
            try:
                return fn()
            except HttpError as e:
                if i == 0:
                    log(f"A esperar por {what}... ({e})")
                time.sleep(delay)
        raise HttpError(f"{what} não ficou pronto a tempo.")

    tpl = index_template()
    tpl["index_patterns"] = [index + "*"]
    wait(lambda: http.request("PUT", f"{es_url}/_index_template/{index}", json.dumps(tpl).encode()), "o Elasticsearch")
    log(f"Index template '{index}' criado.")

    if not kibana_url:
        return
    xsrf = {"kbn-xsrf": "carmotocare"}
    try:
        wait(lambda: http.request("POST", f"{kibana_url}/api/data_views/data_view", json.dumps({"data_view": {
            "id": index, "name": "CarMotoCare — eventos MQTT", "title": index + "*", "timeFieldName": "@timestamp"},
            "override": True}).encode(), extra=xsrf), "o Kibana")
        search = {"attributes": {
            "title": "CarMotoCare — dados a passar",
            "description": "Todas as mensagens MQTT, da mais recente para a mais antiga. Filtrar por valid:false para ver o que o ms-obd vai descartar.",
            "columns": ["kind", "deviceId", "vehicleId", "km", "oilTemp", "valid", "error"],
            "sort": [["@timestamp", "desc"]], "grid": {}, "hideChart": False, "isTextBasedQuery": False,
            "kibanaSavedObjectMeta": {"searchSourceJSON": json.dumps({
                "indexRefName": "kibanaSavedObjectMeta.searchSourceJSON.index",
                "query": {"query": "", "language": "kuery"}, "filter": []})}},
            "references": [{"name": "kibanaSavedObjectMeta.searchSourceJSON.index", "type": "index-pattern", "id": index}]}
        http.request("POST", f"{kibana_url}/api/saved_objects/search/{index}-live?overwrite=true", json.dumps(search).encode(), extra=xsrf)
        log("Kibana pronto: data view e pesquisa guardada 'CarMotoCare — dados a passar' criados.")
    except HttpError as e:  # o Kibana é só para ver; a ingestão não depende dele
        log(f"AVISO: não consegui preparar o Kibana ({e}). A ingestão continua.")


# --------------------------------------------------------------------------- lote e envio

class Shipper:
    """Junta documentos e envia-os quando o lote enche ou passa o intervalo. Se falhar, mantém o lote e volta a
    tentar com espera crescente (até 30 s). Com o buffer cheio descarta os mais antigos (e avisa)."""

    def __init__(self, send, batch_size: int, flush_interval: float, max_buffer: int, log, now: float):
        self.send, self.batch_size, self.flush_interval, self.max_buffer, self.log = send, batch_size, flush_interval, max_buffer, log
        self.buffer: list[dict] = []
        self.dropped = 0
        self.last_flush, self.next_attempt, self.failures = now, 0.0, 0

    def add(self, doc: dict) -> None:
        self.buffer.append(doc)
        overflow = len(self.buffer) - self.max_buffer
        if overflow > 0:
            del self.buffer[:overflow]
            self.dropped += overflow

    def tick(self, now: float) -> None:
        if not self.buffer or now < self.next_attempt:
            return
        if len(self.buffer) >= self.batch_size or now - self.last_flush >= self.flush_interval:
            self.flush(now)

    def flush(self, now: float) -> None:
        self.last_flush = now
        while self.buffer:
            chunk = self.buffer[: self.batch_size]
            try:
                indexed, failed, errors = self.send(chunk)
            except HttpError as e:
                self.failures += 1
                wait = min(30.0, self.flush_interval * 2 ** self.failures)
                self.next_attempt = now + wait
                self.log(f"Falha ao enviar {len(chunk)} documento(s) ao Elasticsearch ({len(self.buffer)} em espera); "
                         f"nova tentativa dentro de {wait:.0f} s. {e}")
                break
            self.failures, self.next_attempt = 0, 0.0
            del self.buffer[: len(chunk)]
            kinds: dict[str, int] = {}
            for d in chunk:
                kinds[d.get("kind", "unknown")] = kinds.get(d.get("kind", "unknown"), 0) + 1
            self.log(f"Indexados {indexed}/{len(chunk)} documento(s) [" + ", ".join(f"{k}={n}" for k, n in sorted(kinds.items())) + "]"
                     + (f" — {failed} rejeitado(s) pelo Elasticsearch: " + " | ".join(errors) if failed else ""))
        if self.dropped:
            self.log(f"ATENÇÃO: {self.dropped} documento(s) descartados porque o buffer encheu (Elasticsearch em baixo?).")
            self.dropped = 0


# --------------------------------------------------------------------------- configuração e ciclo principal

def load_config(env) -> dict:
    def get(name, default=None):
        v = env.get(name)
        v = v.strip() if isinstance(v, str) else None
        return v or default

    def integer(name, default, lo, hi):
        try:
            v = int(get(name, str(default)))
        except ValueError:
            v = None
        if v is None or not lo <= v <= hi:
            raise ValueError(f"{name} inválido: inteiro entre {lo} e {hi}.")
        return v

    port = integer("MQTT_PORT", 1883, 1, 65535)
    es_url = get("ELASTICSEARCH_URL", "http://elasticsearch:9200").rstrip("/")
    if not re.match(r"^https?://[^\s/]+", es_url):
        raise ValueError("ELASTICSEARCH_URL tem de começar por http:// ou https://.")
    index = get("ELASTIC_INDEX", "carmotocare-events")
    if not re.match(r"^[a-z0-9][a-z0-9._-]*$", index):
        raise ValueError("ELASTIC_INDEX inválido: só minúsculas, dígitos, '.', '_' e '-'.")
    try:
        flush = float(get("FLUSH_INTERVAL_S", "2"))
    except ValueError:
        flush = 0
    if not 0 < flush <= 300:
        raise ValueError("FLUSH_INTERVAL_S tem de estar entre 0 (exclusive) e 300 segundos.")
    batch = integer("BATCH_SIZE", 50, 1, 5000)
    tls = get("MQTT_USE_TLS")
    kibana = get("KIBANA_URL", "")
    return {
        "mqtt_host": get("MQTT_HOST", "rabbitmq"), "mqtt_port": port,
        "mqtt_user": get("MQTT_USERNAME"), "mqtt_password": env.get("MQTT_PASSWORD") or None,  # sem trim: pode ter espaços
        "mqtt_tls": (port == 8883) if tls is None else tls.lower() in ("1", "true", "yes", "on"),
        "mqtt_ca": get("MQTT_TLS_CA_FILE"), "client_id": get("MQTT_CLIENT_ID", "elastic-bridge"),
        "clean_session": get("MQTT_CLEAN_SESSION", "true").lower() not in ("0", "false", "no", "off"),
        "es_url": es_url, "index": index, "kibana_url": kibana.rstrip("/") if kibana else None,
        "es_user": get("ELASTIC_USERNAME"), "es_password": env.get("ELASTIC_PASSWORD") or None,
        "es_api_key": get("ELASTIC_API_KEY"), "es_ca": get("ELASTIC_CA_FILE"),
        "setup": get("ELASTIC_SETUP", "true").lower() not in ("0", "false", "no", "off"),
        "batch": batch, "flush": flush, "max_buffer": integer("MAX_BUFFER", 5000, batch, 1_000_000),
    }


def main() -> int:
    def log(msg: str) -> None:
        print(f"[{datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')}] {msg}", flush=True)

    try:
        cfg = load_config(os.environ)
    except ValueError as e:
        print(f"Configuração inválida: {e}", file=sys.stderr)
        return 2

    import paho.mqtt.client as mqtt

    http = Http(cfg["es_user"], cfg["es_password"], cfg["es_api_key"], 10, cfg["es_ca"])
    stop = threading.Event()
    signal.signal(signal.SIGINT, lambda *_: stop.set())
    signal.signal(signal.SIGTERM, lambda *_: stop.set())

    log(f"A arrancar: broker {cfg['mqtt_host']}:{cfg['mqtt_port']}, Elasticsearch {cfg['es_url']} (data stream '{cfg['index']}').")
    if cfg["setup"]:
        try:
            setup_elastic(http, cfg["es_url"], cfg["kibana_url"], cfg["index"], log)
        except HttpError as e:
            log(f"ERRO: {e}")
            return 1

    shipper = Shipper(lambda docs: bulk(http, cfg["es_url"], cfg["index"], docs), cfg["batch"], cfg["flush"],
                      cfg["max_buffer"], log, time.monotonic())
    inbox: queue.Queue = queue.Queue()

    client = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2, client_id=cfg["client_id"], clean_session=cfg["clean_session"])
    if cfg["mqtt_user"]:
        client.username_pw_set(cfg["mqtt_user"], cfg["mqtt_password"])
    if cfg["mqtt_tls"]:
        client.tls_set(ca_certs=cfg["mqtt_ca"])
    client.reconnect_delay_set(1, 30)

    def on_connect(c, _u, _f, reason, _p):
        if reason.is_failure:
            log(f"Broker recusou a ligação: {reason}")
            return
        c.subscribe([(t, 1) for t in SUBSCRIPTIONS])
        log("Ligado ao broker; subscrito a " + ", ".join(SUBSCRIPTIONS) + ".")

    def on_disconnect(_c, _u, _f, reason, _p):
        if not stop.is_set():
            log(f"Ligação ao broker perdida ({reason}); a religar sozinho.")

    def on_message(_c, _u, msg):
        inbox.put((msg.topic, bytes(msg.payload), msg.qos, bool(msg.retain), datetime.now(timezone.utc)))

    client.on_connect, client.on_disconnect, client.on_message = on_connect, on_disconnect, on_message
    # Corre numa thread à parte: se o broker ainda não estiver pronto, tenta de novo em vez de terminar.
    client.connect_async(cfg["mqtt_host"], cfg["mqtt_port"], keepalive=30)
    client.loop_start()

    while not stop.is_set():
        try:
            item = inbox.get(timeout=0.2)
            while True:
                try:
                    shipper.add(map_event(*item))
                except Exception as e:  # uma mensagem esquisita nunca derruba a ponte
                    print(f"Erro ao tratar a mensagem de {item[0]}: {e}", file=sys.stderr)
                item = inbox.get_nowait()
        except queue.Empty:
            pass
        shipper.tick(time.monotonic())

    client.loop_stop()
    client.disconnect()
    while not inbox.empty():
        shipper.add(map_event(*inbox.get_nowait()))
    shipper.flush(time.monotonic())  # não deixa mensagens já recebidas por enviar
    log("Ponte terminada.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
