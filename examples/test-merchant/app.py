#!/usr/bin/env python3
"""Standalone test merchant. Run behind the /demo/ reverse proxy."""
import hashlib
import hmac
import html
import json
import os
import re
import secrets
import sqlite3
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from http.cookies import SimpleCookie
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

CONFIG = os.environ.get("PAY_DEMO_CONFIG", "/etc/pay-gateway-demo/config.json")
DB = os.environ.get("PAY_DEMO_DB", "/var/lib/pay-gateway-demo/demo.sqlite3")
AMOUNT = 1
ORDER_RE = re.compile(r"demo-[a-f0-9]{32}\Z")
ID_RE = re.compile(r"[a-f0-9]{32}\Z")
CHECKOUT_RE = re.compile(r"/checkout/[a-f0-9]{32}\.[a-f0-9]{64}\Z")
LIMITS = {}
LIMIT_LOCK = threading.Lock()


def connect():
    db = sqlite3.connect(DB, timeout=5)
    db.row_factory = sqlite3.Row
    return db


def initialize():
    with connect() as db:
        db.executescript("""
        CREATE TABLE IF NOT EXISTS sessions (
          token TEXT PRIMARY KEY, csrf TEXT NOT NULL, authenticated INTEGER NOT NULL, expires INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS orders (
          merchant_no TEXT PRIMARY KEY, gateway_id TEXT UNIQUE, amount INTEGER NOT NULL,
          created INTEGER NOT NULL, paid_event_id TEXT UNIQUE, paid_at INTEGER);
        CREATE TABLE IF NOT EXISTS events (event_id TEXT PRIMARY KEY, digest TEXT NOT NULL, received INTEGER NOT NULL);
        """)


def sign_request(config, method, path, body=b"", idempotency=""):
    timestamp = str(int(time.time()))
    nonce = secrets.token_hex(16)
    canonical = "\n".join(("v1", method, path, config["app_id"], config["key_id"], timestamp,
                            nonce, idempotency, hashlib.sha256(body).hexdigest()))
    signature = hmac.new(config["api_secret"].encode(), canonical.encode(), hashlib.sha256).hexdigest()
    headers = {"X-App-Id": config["app_id"], "X-Key-Id": config["key_id"], "X-Timestamp": timestamp,
               "X-Nonce": nonce, "X-Signature": signature, "User-Agent": "PayTestMerchant/1.0"}
    if idempotency:
        headers["Idempotency-Key"] = idempotency
    if body:
        headers["Content-Type"] = "application/json"
    return headers


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def gateway(config, method, path, body=b"", idempotency=""):
    origin = config["gateway_origin"]
    request = urllib.request.Request(origin + path, data=body if method == "POST" else None,
                                     headers=sign_request(config, method, path, body, idempotency), method=method)
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    with opener.open(request, timeout=10) as response:
        raw = response.read(65537)
        if len(raw) > 65536:
            raise ValueError("Response too large")
        result = json.loads(raw)
    if not isinstance(result, dict) or not ID_RE.fullmatch(str(result.get("order_id", ""))):
        raise ValueError("Invalid gateway response")
    return result


def verify_event(config, body, event_id, timestamp, signature, now=None):
    now = int(time.time()) if now is None else now
    if (len(body) > 16384 or not ID_RE.fullmatch(event_id) or not re.fullmatch(r"[0-9]{10}", timestamp)
            or abs(now - int(timestamp)) > 300 or not re.fullmatch(r"[a-f0-9]{64}", signature)):
        raise ValueError("Invalid signature")
    message = "\n".join(("v1", timestamp, event_id, hashlib.sha256(body).hexdigest()))
    expected = hmac.new(config["webhook_secret"].encode(), message.encode(), hashlib.sha256).hexdigest()
    if not hmac.compare_digest(expected, signature):
        raise ValueError("Invalid signature")
    event = json.loads(body)
    data = event.get("data") if isinstance(event, dict) else None
    if (not isinstance(data, dict) or event.get("event_id") != event_id or event.get("type") != "order.paid"
            or data.get("app_id") != config["app_id"] or data.get("status") != "paid"
            or data.get("currency") != "CNY" or type(data.get("amount_minor")) is not int
            or data["amount_minor"] != AMOUNT or not isinstance(data.get("order_id"), str)
            or not ID_RE.fullmatch(data["order_id"]) or not isinstance(data.get("merchant_order_no"), str)
            or not ORDER_RE.fullmatch(data["merchant_order_no"]) or type(data.get("paid_at")) is not int):
        raise ValueError("Invalid event")
    return data


def record_event(body, event_id, data):
    digest = hashlib.sha256(body).hexdigest()
    with connect() as db:
        db.execute("BEGIN IMMEDIATE")
        previous = db.execute("SELECT digest FROM events WHERE event_id = ?", (event_id,)).fetchone()
        if previous:
            if not hmac.compare_digest(previous["digest"], digest):
                raise ValueError("Conflicting event")
            return
        order = db.execute("SELECT * FROM orders WHERE merchant_no = ?", (data["merchant_order_no"],)).fetchone()
        if (not order or order["gateway_id"] != data["order_id"] or order["amount"] != data["amount_minor"]
                or order["paid_event_id"] is not None):
            raise ValueError("Order mismatch")
        db.execute("INSERT INTO events VALUES (?, ?, ?)", (event_id, digest, int(time.time())))
        db.execute("UPDATE orders SET paid_event_id = ?, paid_at = ? WHERE merchant_no = ?",
                   (event_id, data["paid_at"], data["merchant_order_no"]))


def escape(value):
    return html.escape(str(value), quote=True)


def page(title, content):
    return f"""<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1"><title>{escape(title)} · 支付测试</title>
    <style>body{{font:16px/1.6 system-ui,sans-serif;background:#f3f5f8;color:#182336;margin:0}}
    main{{max-width:740px;margin:6vh auto;padding:24px}}section{{background:white;border:1px solid #dde3eb;
    border-radius:14px;padding:24px;margin:16px 0}}h1,h2{{line-height:1.25}}small,.muted{{color:#53647a}}
    button,.button{{display:inline-block;background:#155eef;color:white;border:0;border-radius:8px;padding:10px 16px;
    font:inherit;text-decoration:none;cursor:pointer}}input{{font:inherit;padding:9px;border:1px solid #9daabd;border-radius:7px}}
    a{{color:#155eef}}li{{margin:8px 0;overflow-wrap:anywhere}}.notice{{color:#784400;background:#fff5df;padding:12px;
    border-radius:8px}}form{{margin:12px 0}}code{{overflow-wrap:anywhere}}</style></head>
    <body><main><small>PAYMENT TEST / 独立测试业务</small><h1>{escape(title)}</h1>{content}</main></body></html>"""


def hidden(name, value):
    return f'<input type="hidden" name="{escape(name)}" value="{escape(value)}">'


class Handler(BaseHTTPRequestHandler):
    server_version = "PayDemo"
    sys_version = ""

    def log_message(self, *args):
        pass  # Do not log passwords, cookies, URLs or request bodies.

    def send(self, status, body="", content_type="text/html; charset=utf-8", headers=()):
        data = body.encode()
        self.send_response(status)
        for key, value in (("Content-Type", content_type), ("Content-Length", str(len(data))),
                           ("Cache-Control", "no-store"), ("Referrer-Policy", "no-referrer"),
                           ("X-Content-Type-Options", "nosniff"),
                           ("Content-Security-Policy", "default-src 'none'; style-src 'unsafe-inline'; "
                            "form-action 'self'; base-uri 'none'; frame-ancestors 'none'")):
            self.send_header(key, value)
        for key, value in headers:
            self.send_header(key, value)
        self.end_headers()
        self.wfile.write(data)

    def redirect(self, path, cookie=None):
        headers = [("Location", path)]
        if cookie:
            headers.append(("Set-Cookie", cookie))
        self.send(303, headers=headers)

    def body(self):
        if self.headers.get("Transfer-Encoding"):
            raise ValueError("Invalid encoding")
        length = int(self.headers.get("Content-Length", "0"))
        if length < 0 or length > 16384:
            raise ValueError("Invalid length")
        data = self.rfile.read(length)
        if len(data) != length:
            raise ValueError("Incomplete body")
        return data

    def session(self):
        cookie = SimpleCookie()
        try:
            cookie.load(self.headers.get("Cookie", ""))
            token = cookie["paydemo_session"].value
        except (KeyError, ValueError):
            return None
        if not re.fullmatch(r"[a-f0-9]{64}", token):
            return None
        with connect() as db:
            return db.execute("SELECT * FROM sessions WHERE token = ? AND expires > ?",
                              (token, int(time.time()))).fetchone()

    def new_session(self, authenticated, old=None):
        token, csrf = secrets.token_hex(32), secrets.token_hex(32)
        with connect() as db:
            db.execute("DELETE FROM sessions WHERE expires <= ?", (int(time.time()),))
            if not authenticated:
                db.execute("DELETE FROM sessions WHERE token IN (SELECT token FROM sessions WHERE authenticated = 0 "
                           "ORDER BY expires LIMIT MAX(0, (SELECT COUNT(*) FROM sessions WHERE authenticated = 0) - 999))")
            if old:
                db.execute("DELETE FROM sessions WHERE token = ?", (old["token"],))
            db.execute("INSERT INTO sessions VALUES (?, ?, ?, ?)",
                       (token, csrf, int(authenticated), int(time.time()) + (28800 if authenticated else 600)))
        return f"paydemo_session={token}; Path=/demo/; Secure; HttpOnly; SameSite=Lax; Max-Age=28800", csrf

    def form(self):
        if self.headers.get_content_type() != "application/x-www-form-urlencoded":
            raise ValueError("Invalid form")
        parsed = urllib.parse.parse_qs(self.body().decode("utf-8"), max_num_fields=8, strict_parsing=True)
        if any(len(v) != 1 for v in parsed.values()):
            raise ValueError("Duplicate field")
        return {k: v[0] for k, v in parsed.items()}

    def get(self):
        path = urllib.parse.urlsplit(self.path).path
        session = self.session()
        if path == "/demo/login":
            if session and session["authenticated"]:
                return self.redirect("/demo/")
            cookie, csrf = self.new_session(False, session)
            content = '<section><p>使用测试访问口令登录。</p><form method="post" action="/demo/login">'
            content += hidden("csrf", csrf) + '<input type="password" name="token" required autocomplete="current-password"> '
            content += '<button>登录</button></form></section>'
            return self.send(200, page("测试业务登录", content), headers=(("Set-Cookie", cookie),))
        if not session or not session["authenticated"]:
            return self.redirect("/demo/login")
        if path == "/demo/return":
            query = urllib.parse.parse_qs(urllib.parse.urlsplit(self.path).query, max_num_fields=4)
            no = query.get("merchant_order_no", [""])[0]
            return self.redirect("/demo/order/" + no if ORDER_RE.fullmatch(no) else "/demo/")
        if path == "/demo/":
            with connect() as db:
                orders = db.execute("SELECT * FROM orders ORDER BY created DESC LIMIT 20").fetchall()
            rows = "".join(f'<li><a href="/demo/order/{escape(o["merchant_no"])}">{escape(o["merchant_no"])}</a> '
                           f'{"已收到通知" if o["paid_event_id"] else "待确认"}</li>' for o in orders)
            content = '<section><p class="notice">此业务使用上游测试商户。付款可能产生真实扣款，请确认金额后操作。</p>'
            content += '<p>固定金额 ¥0.01。创建订单不会自动付款。</p><form method="post" action="/demo/create">'
            content += hidden("csrf", session["csrf"]) + hidden("nonce", secrets.token_hex(16))
            content += '<button>创建测试订单</button></form></section><section><h2>最近订单</h2>'
            content += '<ul>' + (rows or '<li>暂无订单</li>') + '</ul></section>'
            content += '<form method="post" action="/demo/logout">' + hidden("csrf", session["csrf"])
            content += '<button>退出登录</button></form>'
            return self.send(200, page("支付测试业务", content))
        if path.startswith("/demo/order/") and ORDER_RE.fullmatch(path.removeprefix("/demo/order/")):
            no = path.removeprefix("/demo/order/")
            with connect() as db:
                order = db.execute("SELECT * FROM orders WHERE merchant_no = ?", (no,)).fetchone()
            if not order:
                return self.send(404, page("订单不存在", '<a href="/demo/">返回</a>'))
            content = f'<section><p>业务订单 <code>{escape(no)}</code></p><p>金额 ¥0.01</p>'
            content += f'<p>业务通知 {"已验签并保存" if order["paid_event_id"] else "尚未收到"}</p>'
            if order["gateway_id"]:
                try:
                    result = gateway(self.server.config, "GET", "/v1/orders/" + order["gateway_id"])
                    self.check_result(result, no)
                    content += f'<p>网关状态 {"已支付" if result["status"] == "paid" else "待支付"}</p>'
                    url = result.get("checkout_url")
                    if isinstance(url, str) and url.startswith(self.server.config["gateway_origin"]):
                        relative = url[len(self.server.config["gateway_origin"]):]
                        if CHECKOUT_RE.fullmatch(relative):
                            content += f'<a class="button" rel="noreferrer" href="{escape(url)}">打开收银台</a>'
                except (OSError, ValueError, KeyError, urllib.error.URLError):
                    content += '<p class="muted">暂时无法查询网关状态，请刷新重试。</p>'
            else:
                content += '<p>建单尚未确认，可安全重试同一订单。</p><form method="post" action="/demo/retry">'
                content += hidden("csrf", session["csrf"]) + hidden("merchant_no", no) + '<button>重试建单</button></form>'
            content += '</section><a href="/demo/">返回订单列表</a>'
            return self.send(200, page("订单详情", content))
        return self.send(404, page("页面不存在", '<a href="/demo/">返回</a>'))

    def check_result(self, result, no):
        if (result.get("merchant_order_no") != no or result.get("amount_minor") != AMOUNT
                or result.get("currency") != "CNY" or result.get("status") not in ("pending", "paid")):
            raise ValueError("Invalid order response")

    def create_order(self, no):
        with connect() as db:
            db.execute("INSERT OR IGNORE INTO orders (merchant_no, amount, created) VALUES (?, ?, ?)",
                       (no, AMOUNT, int(time.time())))
        body = json.dumps({"merchant_order_no": no, "name": "支付联调测试", "amount_minor": AMOUNT,
                           "currency": "CNY"}, ensure_ascii=False, separators=(",", ":")).encode()
        try:
            result = gateway(self.server.config, "POST", "/v1/orders", body, no)
            self.check_result(result, no)
            with connect() as db:
                db.execute("UPDATE orders SET gateway_id = ? WHERE merchant_no = ? AND (gateway_id IS NULL OR gateway_id = ?)",
                           (result["order_id"], no, result["order_id"]))
        except (OSError, ValueError, KeyError, urllib.error.URLError):
            pass  # Keep the local order for an idempotent retry after an uncertain response.
        return self.redirect("/demo/order/" + no)

    def post(self):
        path = urllib.parse.urlsplit(self.path).path
        if path == "/demo/notify":
            body = self.body()
            event_id = self.headers.get("X-Gateway-Event-Id", "")
            try:
                data = verify_event(self.server.config, body, event_id, self.headers.get("X-Gateway-Timestamp", ""),
                                    self.headers.get("X-Gateway-Signature", ""))
            except (ValueError, TypeError, KeyError):
                return self.send(401, "invalid notification", "text/plain")
            try:
                record_event(body, event_id, data)
            except ValueError:
                return self.send(409, "order mismatch", "text/plain")
            return self.send(200, "ok", "text/plain")
        session = self.session()
        form = self.form()
        csrf = form.get("csrf", "")
        if not session or not re.fullmatch(r"[a-f0-9]{64}", csrf) or not hmac.compare_digest(session["csrf"], csrf):
            return self.send(403, page("请求已过期", '<a href="/demo/login">重新登录</a>'))
        if path == "/demo/login":
            address = self.headers.get("X-Real-IP", self.client_address[0])[:64]
            now = int(time.time())
            with LIMIT_LOCK:
                count, until = LIMITS.get(address, (0, now + 300))
                if until <= now:
                    count, until = 0, now + 300
                if count >= 10:
                    return self.send(429, page("尝试次数过多", "请稍后重试。"))
                valid = hmac.compare_digest(self.server.config["login_token"].encode(), form.get("token", "").encode())
                if not valid:
                    if len(LIMITS) >= 4096:
                        for key in list(LIMITS):
                            if LIMITS[key][1] <= now:
                                del LIMITS[key]
                    if len(LIMITS) < 4096 or address in LIMITS:
                        LIMITS[address] = (count + 1, until)
            if not valid:
                return self.send(403, page("口令错误", '<a href="/demo/login">重试</a>'))
            cookie, _ = self.new_session(True, session)
            return self.redirect("/demo/", cookie)
        if not session["authenticated"]:
            return self.send(403, page("请先登录", '<a href="/demo/login">登录</a>'))
        if path == "/demo/logout":
            with connect() as db:
                db.execute("DELETE FROM sessions WHERE token = ?", (session["token"],))
            return self.redirect("/demo/login", "paydemo_session=; Path=/demo/; Secure; HttpOnly; SameSite=Lax; Max-Age=0")
        if path == "/demo/create" and ID_RE.fullmatch(form.get("nonce", "")):
            return self.create_order("demo-" + form["nonce"])
        if path == "/demo/retry" and ORDER_RE.fullmatch(form.get("merchant_no", "")):
            no = form["merchant_no"]
            with connect() as db:
                exists = db.execute("SELECT 1 FROM orders WHERE merchant_no = ?", (no,)).fetchone()
            if exists:
                return self.create_order(no)
        return self.send(404, page("页面不存在", '<a href="/demo/">返回</a>'))

    def do_GET(self):
        try:
            self.get()
        except (ValueError, KeyError, OSError, sqlite3.Error):
            self.send(503, page("暂时无法处理", '<a href="/demo/">返回</a>'))

    def do_POST(self):
        try:
            self.post()
        except (ValueError, KeyError, OSError, sqlite3.Error):
            self.send(400, page("请求无法处理", '<a href="/demo/">返回</a>'))


class Server(ThreadingHTTPServer):
    daemon_threads = True
    allow_reuse_address = True
    slots = threading.BoundedSemaphore(16)

    def get_request(self):
        sock, address = super().get_request()
        sock.settimeout(15)
        return sock, address

    def process_request(self, request, client_address):
        if not self.slots.acquire(blocking=False):
            self.shutdown_request(request)
            return
        try:
            super().process_request(request, client_address)
        except BaseException:
            self.slots.release()
            raise

    def process_request_thread(self, request, client_address):
        try:
            super().process_request_thread(request, client_address)
        finally:
            self.slots.release()


if __name__ == "__main__":
    os.umask(0o077)
    with open(CONFIG, encoding="utf-8") as f:
        config = json.load(f)
    if not re.fullmatch(r"https://[A-Za-z0-9.-]+(?::[0-9]+)?", config["gateway_origin"]):
        raise ValueError("Invalid gateway origin")
    initialize()
    server = Server(("127.0.0.1", 18741), Handler)
    server.config = config
    server.serve_forever()
