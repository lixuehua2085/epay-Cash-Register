import hashlib
import hmac
import http.client
import importlib.util
import json
import re
import tempfile
import threading
import time
import unittest
import urllib.parse
from pathlib import Path
from unittest.mock import patch

spec = importlib.util.spec_from_file_location("merchant_app", Path(__file__).with_name("app.py"))
app = importlib.util.module_from_spec(spec)
spec.loader.exec_module(app)


class MerchantTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.old_db = app.DB
        app.DB = str(Path(self.tmp.name) / "test.sqlite3")
        app.initialize()
        self.config = {"app_id": "test_shop", "key_id": "key1", "api_secret": "a" * 32,
                       "webhook_secret": "b" * 32, "login_token": "test-login-token",
                       "gateway_origin": "https://pay.example.test"}

    def tearDown(self):
        app.DB = self.old_db
        self.tmp.cleanup()

    def test_request_signature(self):
        with patch.object(app.time, "time", return_value=1760000000), patch.object(app.secrets, "token_hex", return_value="c" * 32):
            h = app.sign_request(self.config, "POST", "/v1/orders", b"{}", "order-1234")
        canonical = "\n".join(("v1", "POST", "/v1/orders", "test_shop", "key1", "1760000000", "c" * 32,
                               "order-1234", hashlib.sha256(b"{}").hexdigest()))
        self.assertEqual(h["X-Signature"], hmac.new(b"a" * 32, canonical.encode(), hashlib.sha256).hexdigest())

    def test_notification_verification_and_deduplication(self):
        no, oid, eid = "demo-" + "1" * 32, "2" * 32, "3" * 32
        with app.connect() as db:
            db.execute("INSERT INTO orders (merchant_no, gateway_id, amount, created) VALUES (?, ?, 1, 1)", (no, oid))
        data = {"app_id": "test_shop", "order_id": oid, "merchant_order_no": no, "amount_minor": 1,
                "currency": "CNY", "status": "paid", "paid_at": 1760000000}
        body = json.dumps({"event_id": eid, "type": "order.paid", "data": data}).encode()
        ts = "1760000000"
        message = "\n".join(("v1", ts, eid, hashlib.sha256(body).hexdigest()))
        sig = hmac.new(b"b" * 32, message.encode(), hashlib.sha256).hexdigest()
        verified = app.verify_event(self.config, body, eid, ts, sig, int(ts))
        app.record_event(body, eid, verified)
        app.record_event(body, eid, verified)
        with app.connect() as db:
            self.assertEqual(db.execute("SELECT COUNT(*) FROM events").fetchone()[0], 1)
            self.assertEqual(db.execute("SELECT paid_event_id FROM orders").fetchone()[0], eid)
        for bad_body, bad_sig, now in ((body + b" ", sig, int(ts)), (body, "0" * 64, int(ts)), (body, sig, int(ts) + 301)):
            with self.assertRaises(ValueError):
                app.verify_event(self.config, bad_body, eid, ts, bad_sig, now)

    def test_login_create_and_unsigned_notification(self):
        server = app.Server(("127.0.0.1", 0), app.Handler)
        server.config = self.config
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        def request(method, path, body=None, cookie=None, content_type=None):
            c = http.client.HTTPConnection(*server.server_address, timeout=5)
            headers = {}
            if cookie:
                headers["Cookie"] = cookie
            if content_type:
                headers["Content-Type"] = content_type
            c.request(method, path, body=body, headers=headers)
            r = c.getresponse()
            result = (r.status, dict(r.getheaders()), r.read().decode())
            c.close()
            return result
        try:
            status, headers, body = request("GET", "/demo/login")
            self.assertEqual(status, 200)
            cookie = headers["Set-Cookie"].split(";", 1)[0]
            csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', body)[1]
            form = urllib.parse.urlencode({"csrf": csrf, "token": "test-login-token"})
            status, headers, _ = request("POST", "/demo/login", form, cookie, "application/x-www-form-urlencoded")
            self.assertEqual(status, 303)
            cookie = headers["Set-Cookie"].split(";", 1)[0]
            status, _, body = request("GET", "/demo/", cookie=cookie)
            csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', body)[1]
            nonce = re.search(r'name="nonce" value="([a-f0-9]+)"', body)[1]
            def fake_gateway(config, method, path, body=b"", idempotency=""):
                order = json.loads(body)
                return {"order_id": "2" * 32, "merchant_order_no": order["merchant_order_no"],
                        "amount_minor": 1, "currency": "CNY", "status": "pending"}
            form = urllib.parse.urlencode({"csrf": csrf, "nonce": nonce})
            with patch.object(app, "gateway", side_effect=fake_gateway):
                for _ in range(2):
                    self.assertEqual(request("POST", "/demo/create", form, cookie, "application/x-www-form-urlencoded")[0], 303)
            with app.connect() as db:
                self.assertEqual(db.execute("SELECT COUNT(*) FROM orders").fetchone()[0], 1)
            self.assertEqual(request("POST", "/demo/notify", "{}", content_type="application/json")[0], 401)
            self.assertEqual(request("POST", "/demo/create", "csrf=bad", cookie, "application/x-www-form-urlencoded")[0], 403)
        finally:
            server.shutdown()
            server.server_close()
            thread.join()


if __name__ == "__main__":
    unittest.main()
