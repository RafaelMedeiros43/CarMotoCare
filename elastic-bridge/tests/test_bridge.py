"""Testes sem broker nem Elasticsearch:  python3 elastic-bridge/tests/test_bridge.py   (só biblioteca standard)."""
import base64
import http.server
import json
import os
import sys
import threading
import unittest
from datetime import datetime, timezone

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))
import bridge  # noqa: E402

NOW = datetime(2026, 11, 22, 21, 51, 5, tzinfo=timezone.utc)


def m(topic, payload, qos=1, retained=False):
    return bridge.map_event(topic, payload if isinstance(payload, (bytes, str)) else json.dumps(payload), qos, retained, NOW)


def tel(**kw):
    return {"deviceId": "OBD-1", "readAt": "2026-11-22T21:51:00Z", **kw}


class MapperTests(unittest.TestCase):
    def test_valid_telemetry(self):
        d = m("obd/telemetry/OBD-7F3A-0001", {"deviceId": "OBD-7F3A-0001", "readAt": "2026-11-22T21:51:00Z", "km": 9100,
                                              "oilTemp": 89.5, "gps": {"latitude": 37.7417, "longitude": -25.671}})
        self.assertEqual((d["kind"], d["deviceId"], d["valid"]), ("telemetry", "OBD-7F3A-0001", True))
        self.assertEqual((d["km"], d["oilTemp"], d["location"]), (9100, 89.5, {"lat": 37.7417, "lon": -25.671}))
        self.assertEqual((d["@timestamp"], d["lagSeconds"]), ("2026-11-22T21:51:05.000Z", 5))
        self.assertNotIn("error", d)
        self.assertEqual(d["payload"]["km"], 9100)

    def test_nulls_are_omitted(self):
        d = m("obd/telemetry/OBD-1", tel(km=None, oilTemp=None, gps=None))
        self.assertTrue(d["valid"])
        self.assertFalse({"km", "oilTemp", "location"} & d.keys())

    def test_truncated_json_is_indexed_as_invalid(self):
        d = m("obd/telemetry/OBD-1", '{"deviceId":"OBD-1","readAt":"2026-11')
        self.assertFalse(d["valid"])
        self.assertNotIn("payload", d)
        self.assertTrue(d["raw"])

    def test_device_mismatch(self):
        d = m("obd/telemetry/OBD-1", {"deviceId": "OUTRO", "readAt": "2026-11-22T21:51:00Z", "km": 5})
        self.assertFalse(d["valid"])
        self.assertEqual((d["deviceId"], d["deviceIdMismatch"], d["payloadDeviceId"]), ("OBD-1", True, "OUTRO"))

    def test_read_at_window(self):
        for ts in ("2026-11-22T22:51:00Z", "2026-11-20T21:51:00Z"):  # +1 h e -2 dias
            d = m("obd/telemetry/OBD-1", tel(readAt=ts, km=5))
            self.assertFalse(d["valid"], ts)
            self.assertIn("readAt", d["invalidFields"])
            self.assertEqual(d["readAt"], ts)

    def test_bad_read_at_format_is_omitted(self):
        d = m("obd/telemetry/OBD-1", tel(readAt="ontem", km=5))
        self.assertFalse(d["valid"])
        self.assertNotIn("readAt", d)

    def test_out_of_range_values(self):
        d = m("obd/telemetry/OBD-1", tel(km=-5, oilTemp=999, gps={"latitude": 123.0, "longitude": -25.6}))
        self.assertFalse(d["valid"])
        self.assertEqual((d["km"], d["oilTemp"]), (-5, 999))
        self.assertNotIn("location", d)
        self.assertTrue({"km", "oilTemp", "gps"} <= set(d["invalidFields"]))

    def test_wrong_types_never_reach_typed_fields(self):
        for payload in (tel(km=12.5), tel(km="abc", oilTemp="quente", gps={"latitude": "x", "longitude": 1}), tel(km=True)):
            d = m("obd/telemetry/OBD-1", payload)
            self.assertFalse(d["valid"])
            self.assertFalse({"km", "oilTemp", "location"} & d.keys(), payload)

    def test_binary_and_non_object(self):
        d = m("obd/telemetry/OBD-1", b"\xb1\x31 bin\xe1rio")
        json.dumps(d)  # tem de ser serializável
        self.assertFalse(d["valid"])
        self.assertFalse(m("obd/telemetry/OBD-1", "[1,2]")["valid"])
        self.assertFalse(m("obd/telemetry/OBD-1", "42")["valid"])

    def test_raw_truncated(self):
        d = m("obd/telemetry/OBD-1", "a" * 10000)
        self.assertEqual((len(d["raw"]), d["rawTruncated"]), (4096, True))

    def test_vehicle_state(self):
        d = m("app/vehicle/state", {"vehicleId": "v-1", "userId": "u-1", "km": 9100, "previousKm": 9095, "nextAlertKm": 10000,
                                    "readAt": "2026-11-22T21:51:00Z"})
        self.assertEqual((d["kind"], d["vehicleId"], d["userId"], d["previousKm"], d["nextAlertKm"], d["valid"]),
                         ("vehicle_state", "v-1", "u-1", 9095, 10000, True))
        self.assertNotIn("deviceId", d)

    def test_alert_created(self):
        d = m("app/alert/created", {"alertId": "a-1", "userId": "u-1", "vehicleId": "v-1", "type": "MANUTENCAO", "trigger": "KM",
                                    "title": "Óleo e filtro de óleo", "partId": "p-1", "deadlineId": None, "dueDate": None,
                                    "targetKm": 10000, "kmRemaining": 900, "createdAt": "2026-11-22T21:51:01Z"})
        self.assertEqual((d["kind"], d["alertType"], d["alertTrigger"], d["kmRemaining"], d["createdAt"], d["valid"]),
                         ("alert_created", "MANUTENCAO", "KM", 900, "2026-11-22T21:51:01Z", True))

    def test_alert_by_date(self):
        d = m("app/alert/created", {"alertId": "a-2", "userId": "u-1", "type": "PRAZO", "trigger": "DATA", "dueDate": "2026-12-15", "deadlineId": "d-1"})
        self.assertEqual((d["dueDate"], d["deadlineId"]), ("2026-12-15T00:00:00Z", "d-1"))

    def test_unknown_topics(self):
        for topic in ("foo/bar", "obd/telemetry/a/b", "obd/telemetry/"):
            d = m(topic, {"a": 1})
            self.assertEqual(d["kind"], "unknown", topic)
            self.assertFalse(d["valid"])
            self.assertIn("fora do contrato", d["error"])


class ShipperTests(unittest.TestCase):
    def setUp(self):
        self.logs, self.sent, self.fail, self.reject = [], [], 0, 0

    def send(self, docs):
        if self.fail:
            self.fail -= 1
            raise bridge.HttpError("ES em baixo")
        self.sent.append(list(docs))
        return len(docs) - self.reject, self.reject, ["mapper_parsing_exception: x"] if self.reject else []

    def shipper(self, batch=3, interval=2.0, max_buffer=100):
        return bridge.Shipper(self.send, batch, interval, max_buffer, self.logs.append, 0.0)

    def test_waits_for_interval_then_confirms_in_log(self):
        s = self.shipper()
        s.add({"kind": "telemetry"})
        s.tick(0.5)
        self.assertEqual(self.sent, [])
        s.tick(2.1)
        self.assertEqual((len(self.sent), s.buffer), (1, []))
        self.assertIn("Indexados 1/1", self.logs[-1])
        self.assertIn("telemetry=1", self.logs[-1])

    def test_full_batch_sends_immediately(self):
        s = self.shipper()
        for k in ("telemetry", "telemetry", "alert_created"):
            s.add({"kind": k})
        s.tick(0.1)
        self.assertEqual(len(self.sent[0]), 3)

    def test_failure_keeps_batch_and_backs_off(self):
        self.fail = 2
        s = self.shipper(batch=2, interval=1.0)
        s.add({"kind": "t"}); s.add({"kind": "t"})
        s.tick(0.0)
        self.assertEqual((len(s.buffer), self.sent), (2, []))
        s.tick(0.5)
        self.assertEqual(len(self.logs), 1)  # a espera é respeitada
        s.tick(2.5)
        self.assertIn("dentro de 4 s", self.logs[-1])
        s.tick(7.0)
        self.assertEqual((s.buffer, len(self.sent)), ([], 1))

    def test_rejected_docs_are_not_retried(self):
        self.reject = 1
        s = self.shipper(batch=1)
        s.add({"kind": "t"})
        s.tick(0.0)
        self.assertEqual(s.buffer, [])
        self.assertIn("rejeitado", self.logs[-1])
        self.assertIn("mapper_parsing_exception", self.logs[-1])

    def test_overflow_drops_oldest_and_warns(self):
        self.fail = 99
        s = self.shipper(batch=10, max_buffer=3)
        for i in range(5):
            s.add({"kind": "t", "n": i})
        s.flush(0.0)
        self.assertEqual([d["n"] for d in s.buffer], [2, 3, 4])
        self.assertIn("2 documento(s) descartados", self.logs[-1])


class ConfigTests(unittest.TestCase):
    def test_defaults(self):
        c = bridge.load_config({})
        self.assertEqual((c["mqtt_host"], c["mqtt_port"], c["es_url"], c["index"], c["clean_session"], c["mqtt_tls"], c["kibana_url"]),
                         ("rabbitmq", 1883, "http://elasticsearch:9200", "carmotocare-events", True, False, None))

    def test_tls_on_8883_and_password_untouched(self):
        c = bridge.load_config({"MQTT_PORT": "8883", "MQTT_PASSWORD": " com espaço ", "MQTT_CLEAN_SESSION": "false"})
        self.assertEqual((c["mqtt_tls"], c["mqtt_password"], c["clean_session"]), (True, " com espaço ", False))

    def test_rejects_bad_values(self):
        for bad in ({"ELASTICSEARCH_URL": "localhost:9200"}, {"ELASTIC_INDEX": "Maiusculas"}, {"BATCH_SIZE": "0"},
                    {"FLUSH_INTERVAL_S": "-1"}, {"MQTT_PORT": "abc"}):
            with self.assertRaises(ValueError, msg=str(bad)):
                bridge.load_config(bad)


class FakeStack(http.server.BaseHTTPRequestHandler):
    calls, mode = [], "ok"

    def log_message(self, *a):
        pass

    def reply(self, code, body):
        b = json.dumps(body).encode()
        self.send_response(code); self.send_header("Content-Type", "application/json"); self.send_header("Content-Length", str(len(b))); self.end_headers()
        self.wfile.write(b)

    def do_PUT(self): self.handle_any()
    def do_POST(self): self.handle_any()

    def handle_any(self):
        body = self.rfile.read(int(self.headers.get("Content-Length", 0))).decode()
        FakeStack.calls.append({"method": self.command, "path": self.path, "auth": self.headers.get("Authorization"),
                                "ct": self.headers.get("Content-Type"), "xsrf": self.headers.get("kbn-xsrf"), "body": body})
        if FakeStack.mode == "429":
            return self.reply(429, {"error": "too_many_requests"})
        if self.path.endswith("/_bulk"):
            n = body.count("\n") // 2
            if FakeStack.mode == "partial":
                return self.reply(200, {"errors": True, "items": [{"create": {"status": 201}},
                                                                   {"create": {"status": 400, "error": {"type": "document_parsing_exception", "reason": "campo km"}}}]})
            return self.reply(200, {"errors": False, "items": [{"create": {"status": 201}}] * n})
        self.reply(200, {"acknowledged": True})


class HttpTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.srv = http.server.HTTPServer(("127.0.0.1", 0), FakeStack)
        cls.url = f"http://127.0.0.1:{cls.srv.server_port}"
        threading.Thread(target=cls.srv.serve_forever, daemon=True).start()

    @classmethod
    def tearDownClass(cls):
        cls.srv.shutdown()

    def setUp(self):
        FakeStack.calls, FakeStack.mode = [], "ok"

    def test_bulk_ndjson_and_basic_auth(self):
        docs = [{"kind": "telemetry", "title": "Óleo/filtro"}, {"kind": "alert_created"}]
        res = bridge.bulk(bridge.Http("elastic", "s3cr3t"), self.url, "carmotocare-events", docs)
        call = FakeStack.calls[-1]
        lines = call["body"].rstrip("\n").split("\n")
        self.assertEqual((call["method"], call["path"]), ("POST", "/carmotocare-events/_bulk"))
        self.assertTrue(call["ct"].startswith("application/x-ndjson"))
        self.assertEqual((len(lines), lines[0], lines[2]), (4, '{"create":{}}', '{"create":{}}'))
        self.assertEqual(json.loads(lines[1])["title"], "Óleo/filtro")
        self.assertEqual(call["auth"], "Basic " + base64.b64encode(b"elastic:s3cr3t").decode())
        self.assertEqual(res, (2, 0, []))

    def test_api_key_wins(self):
        bridge.bulk(bridge.Http("u", "p", "abc123"), self.url, "idx", [{"kind": "x"}])
        self.assertEqual(FakeStack.calls[-1]["auth"], "ApiKey abc123")

    def test_per_document_failures_are_counted(self):
        FakeStack.mode = "partial"
        self.assertEqual(bridge.bulk(bridge.Http(), self.url, "idx", [{"a": 1}, {"b": 2}]),
                         (1, 1, ["document_parsing_exception: campo km"]))

    def test_429_raises_so_batch_is_kept(self):
        FakeStack.mode = "429"
        with self.assertRaisesRegex(bridge.HttpError, "HTTP 429"):
            bridge.bulk(bridge.Http(), self.url, "idx", [{"a": 1}])

    def test_unreachable_raises_and_empty_batch_is_free(self):
        with self.assertRaisesRegex(bridge.HttpError, "inacessível"):
            bridge.bulk(bridge.Http(timeout=2), "http://127.0.0.1:1", "idx", [{"a": 1}])
        self.assertEqual(bridge.bulk(bridge.Http(), "http://127.0.0.1:1", "idx", []), (0, 0, []))

    def test_setup_creates_template_data_view_and_search(self):
        logs = []
        bridge.setup_elastic(bridge.Http(), self.url, self.url, "carmotocare-events", logs.append, retries=2, delay=0.01)
        paths = [(c["method"], c["path"]) for c in FakeStack.calls]
        self.assertEqual(paths, [("PUT", "/_index_template/carmotocare-events"), ("POST", "/api/data_views/data_view"),
                                 ("POST", "/api/saved_objects/search/carmotocare-events-live?overwrite=true")])
        tpl = json.loads(FakeStack.calls[0]["body"])
        self.assertEqual((tpl["index_patterns"], tpl["data_stream"], tpl["template"]["mappings"]["properties"]["location"]["type"]),
                         (["carmotocare-events*"], {}, "geo_point"))
        self.assertTrue(all(c["xsrf"] for c in FakeStack.calls[1:]))
        self.assertEqual(json.loads(FakeStack.calls[1]["body"])["data_view"]["id"], "carmotocare-events")

    def test_setup_without_kibana_only_template(self):
        bridge.setup_elastic(bridge.Http(), self.url, None, "idx", lambda _m: None, retries=1, delay=0.01)
        self.assertEqual([c["path"] for c in FakeStack.calls], ["/_index_template/idx"])

    def test_kibana_down_is_not_fatal(self):
        logs = []
        bridge.setup_elastic(bridge.Http(timeout=2), self.url, "http://127.0.0.1:1", "idx", logs.append, retries=1, delay=0.01)
        self.assertTrue(any("AVISO" in l for l in logs))


if __name__ == "__main__":
    unittest.main(verbosity=1)
