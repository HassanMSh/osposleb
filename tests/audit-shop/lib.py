"""Shared tools: signed-in HTTP sessions, database reads, the test clock."""
import http.client, json, os, re, struct, subprocess, time, urllib.parse
from datetime import datetime
from zoneinfo import ZoneInfo

HERE = os.path.dirname(os.path.abspath(__file__))
TZ = ZoneInfo("Asia/Beirut")
PASSWORD = "pointofsale"


def read_conf():
    """Reads shop.conf. AUDIT_<NAME> in the environment wins."""
    rows = [l.strip().split("=", 1) for l in open(f"{HERE}/shop.conf", encoding="utf8") if "=" in l and l[0] != "#"]
    return {k: os.environ.get("AUDIT_" + k, v) for k, v in rows}


CONF = read_conf()


def shop_name(words, usual="main"):
    """The shop named on the command line: main or clean."""
    return next((w for w in words if w in ("main", "clean")), usual)


class Refused(Exception):
    """The app did not do what was asked. The event must not be counted as done."""


class Shop:
    def __init__(self, name="main"):
        self.name, self.port = name, int(CONF["PORT" if name == "main" else "CLEAN_PORT"])
        self.app, self.db = os.environ.get("AUDIT_APP", f"{CONF['PROJECT']}-{name}-app"), os.environ.get("AUDIT_DB", f"{CONF['PROJECT']}-{name}-db")
        self.clock_file = f"{HERE}/runtime/clock-{name}/offset"

    def sql(self, query):
        """Runs SQL and returns the rows as text. Used for set-up and for reading, never to write a sale."""
        r = subprocess.run(["docker", "exec", "-i", self.db, "sh", "-c", 'mariadb --default-character-set=utf8mb4 -uroot -p"$MYSQL_ROOT_PASSWORD" ospos -N -B'], input=query.encode(), capture_output=True)
        if r.returncode:
            raise RuntimeError(r.stderr.decode()[-600:])
        return [l.split("\t") for l in r.stdout.decode().split("\n") if l != ""]

    def one(self, query):
        """The first value of the first row, or None."""
        r = self.sql(query)
        return r[0][0] if r else None

    def set_clock(self, when):
        """Sets the shop's clock to a Beirut date and time. None gives back the real time."""
        off = 0 if when is None else round(when.replace(tzinfo=TZ).timestamp() - time.time())
        with open(self.clock_file, "r+b") as f:
            f.write(struct.pack("<q", off))


def at(text):
    """Reads a planned date and time."""
    return datetime.strptime(text, "%Y-%m-%d %H:%M:%S")


class Session:
    """One browser of one signed-in user, without the browser."""

    def __init__(self, shop, user):
        self.shop, self.user, self.cookies, self.conn, self.requests = shop, user, {}, None, 0

    def raw(self, method, path, data=None, files=None, ajax=False, timeout=240):
        """Sends one request and returns status, redirect and text. Files are (name, bytes)."""
        head = {"Host": f"127.0.0.1:{self.shop.port}", "User-Agent": "Mozilla/5.0 (audit)", "Accept": "text/html,application/json", "Cookie": "; ".join(f"{k}={v}" for k, v in self.cookies.items())}
        if ajax:
            head["X-Requested-With"] = "XMLHttpRequest"
            head["X-OSPOS-Idle"] = "0"
        body = None
        if files is not None:
            b = "auditboundary7f3a"
            parts = [f'--{b}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode() for k, v in (data or {}).items()]
            parts += [f'--{b}\r\nContent-Disposition: form-data; name="{k}"; filename="{n}"\r\nContent-Type: text/csv\r\n\r\n'.encode() + c + b"\r\n" for k, (n, c) in files.items()]
            body = b"".join(parts) + f"--{b}--\r\n".encode()
            head["Content-Type"] = f"multipart/form-data; boundary={b}"
        elif data is not None:
            body = urllib.parse.urlencode(data).encode()
            head["Content-Type"] = "application/x-www-form-urlencoded"
        for attempt in (0, 1):
            fresh = self.conn is None
            if fresh:
                self.conn = http.client.HTTPConnection("127.0.0.1", self.shop.port, timeout=timeout)
            try:
                self.conn.request(method, path, body, head)
                r = self.conn.getresponse()
                text = r.read().decode("utf-8", "replace")
                break
            except (http.client.RemoteDisconnected, BrokenPipeError, ConnectionResetError):
                # An idle connection was closed before the request was read. Never repeat on a new one.
                self.conn.close()
                self.conn = None
                if fresh or attempt:
                    raise
        self.requests += 1
        for c in r.headers.get_all("Set-Cookie") or []:
            k, v = c.split(";")[0].split("=", 1)
            self.cookies[k] = v
        if r.getheader("Connection", "").lower() == "close":
            self.conn.close()
            self.conn = None
        return r.status, r.getheader("Location") or "", text

    def get(self, path, **k):
        """GET a page. Raises Refused when it is not answered properly."""
        return self.page("GET", path, None, **k)

    def post(self, path, data=None, **k):
        """POST a form, the way the page sends it."""
        return self.page("POST", path, data or {}, **k)

    def page(self, method, path, data, **k):
        """Follows redirects. Raises Refused on a sign-out or any error page."""
        status, where, text = self.raw(method, path, data, **k)
        for _ in range(3):
            if status not in (301, 302, 303, 307):
                break
            if "login" in where:
                raise Refused(f"signed out at {path}")
            status, where, text = self.raw("GET", urllib.parse.urlsplit(where).path)
        if status != 200:
            raise Refused(f"HTTP {status} at {path}: {re.sub(r'<[^>]+>|\\s+', ' ', text)[:200]}")
        return text

    def json_get(self, path):
        """GET an address that answers with JSON."""
        return json.loads(self.get(path, ajax=True))

    def login(self):
        """Signs the user in. An account can be signed in only once, so an older session of it ends."""
        self.cookies = {k: v for k, v in self.cookies.items() if k != "ospos_login"}
        self.raw("GET", "/login")
        s, where, text = self.raw("POST", "/login", {"username": self.user, "password": PASSWORD})
        if s == 200 and "login_action" in text:
            s, where, text = self.raw("POST", "/login", {"login_action": "continue"})
        if s not in (302, 303) or "home" not in where:
            raise Refused(f"{self.user} could not sign in: {s} {where}")
        self.raw("GET", "/home")
        return self

    def json(self, path, data=None, **k):
        """Sends a request that answers with JSON."""
        t = self.post(path, data, ajax=True, **k) if data is not None else self.get(path, ajax=True, **k)
        return json.loads(t)
