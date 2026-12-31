"""Shared configuration, safety checks, result output and shop access."""
import json
import os
import re
import subprocess
import sys
import time
import http.client
import urllib.parse
from datetime import datetime, timezone
from pathlib import Path

HERE = Path(__file__).resolve().parent
RESULTS = HERE / "results"
DATA = HERE / "data"
LABEL = "osposleb.perf-shop"


def config():
    """Reads perf.conf with PERF_* environment values taking precedence."""
    values = {}
    for line in (HERE / "perf.conf").read_text(encoding="utf8").splitlines():
        line = line.strip()
        if line and not line.startswith("#") and "=" in line:
            key, value = line.split("=", 1)
            values[key] = os.environ.get("PERF_" + key, value)
    return values


CONF = config()
_TARGET = None


def profile(name):
    """Returns a validated CPU and memory pair for a named computer profile."""
    raw = CONF.get(name.upper(), "")
    if not re.fullmatch(r"\d+(?:\.\d+)?,\d+(?:m|g)", raw, re.I):
        raise ValueError(f"Unknown profile {name!r}; expected quiet, small, min or rec")
    cpus, memory = raw.split(",", 1)
    return cpus, memory


def run(args, *, check=True, capture=True, timeout=30):
    """Runs a command and returns its completed process result."""
    result = subprocess.run(args, text=True, capture_output=capture, timeout=timeout)
    if check and result.returncode:
        raise RuntimeError((result.stderr or result.stdout or "command failed")[-1200:])
    return result


def container_names():
    """Returns configured app and database container names."""
    project = target()["project"]
    return f"{project}-main-app", f"{project}-main-db"


def require_label(name):
    """Stops unless the named container carries the dedicated perf label."""
    result = run(["docker", "inspect", "--format", "{{ index .Config.Labels \"osposleb.perf-shop\" }}", name], check=False)
    if result.returncode or result.stdout.strip() != "true":
        raise RuntimeError(f"Refusing to use {name}: missing {LABEL}=true label")


def target():
    """Resolves and verifies the labelled benchmark pod and its exact loopback port once."""
    global _TARGET
    if _TARGET is not None:
        return _TARGET
    project, port = CONF["PROJECT"], int(CONF["PORT"])
    app, db, pod = f"{project}-main-app", f"{project}-main-db", f"{project}-main"
    for name in (app, db):
        require_label(name)
        info = json.loads(run(["docker", "inspect", name, "--format", "{{json .}}"] ).stdout)
        if info.get("Config", {}).get("Labels", {}).get(LABEL) != "true":
            raise RuntimeError(f"Refusing {name}: it is not a labelled member of {pod}")
    info = json.loads(run(["docker", "pod", "inspect", pod, "--format", "{{json .}}"] ).stdout)
    labels = info.get("Labels", {})
    if labels.get(LABEL) != "true":
        raise RuntimeError(f"Refusing pod {pod}: missing {LABEL}=true label")
    members = info.get("Containers", [])
    member_names = {entry.get("Name", "") for entry in members}
    if not {app, db}.issubset(member_names):
        raise RuntimeError(f"Refusing pod {pod}: members are incomplete or not all labelled")
    for member in member_names:
        require_label(member)
    ports = info.get("InfraConfig", {}).get("PortBindings", {})
    if not published_port(ports, port):
        raise RuntimeError(f"Refusing pod {pod}: expected 127.0.0.1:{port}:80 publish")
    _TARGET = {"project": project, "port": port, "app": app, "db": db}
    return _TARGET


def published_port(bindings, port):
    """Checks the pod publishes container port 80 on the exact configured loopback port."""
    rows = bindings.get("80/tcp", []) if isinstance(bindings, dict) else []
    return any(row.get("HostIp") == "127.0.0.1" and str(row.get("HostPort")) == str(port) for row in rows)


def once(session, method, path, data=None, ajax=True, timeout=180):
    """Sends exactly one HTTP attempt on a fresh connection and returns its response."""
    destination = target()
    body = None if data is None else urllib.parse.urlencode(data).encode()
    headers = {"Host": f"127.0.0.1:{destination['port']}", "Cookie": "; ".join(f"{k}={v}" for k, v in session.cookies.items())}
    if ajax:
        headers.update({"X-Requested-With": "XMLHttpRequest", "X-OSPOS-Idle": "0"})
    if body is not None:
        headers["Content-Type"] = "application/x-www-form-urlencoded"
    connection = http.client.HTTPConnection("127.0.0.1", destination["port"], timeout=timeout)
    try:
        connection.request(method, path, body, headers)
        response = connection.getresponse()
        payload = response.read()
        for cookie in response.headers.get_all("Set-Cookie") or []:
            key, value = cookie.split(";", 1)[0].split("=", 1)
            session.cookies[key] = value
        return response.status, dict(response.getheaders()), payload
    except (OSError, http.client.HTTPException) as exc:
        raise RuntimeError(f"single HTTP attempt lost its answer: {exc}") from exc
    finally:
        connection.close()


def refused(status, body):
    """Says whether an answer is a failure: an HTTP error, an error page, or a refusal shown to the user."""
    return not 200 <= status < 300 or bool(re.search(r'<div[^>]*class="[^"]*alert-danger|data-op-status="(?:error|stale)"|"success"\s*:\s*false|<h1>Whoops|login_required', body, re.I))


def shown_reason(status, body):
    """Returns the message a user sees in a refused answer, or the start of the page text."""
    shown = re.findall(r'<div[^>]*class="[^"]*alert-danger[^>]*>(.*?)</div>|data-message="([^"]+)"', body, re.S)
    text = " / ".join(a or b for a, b in shown) or body
    return re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", text)).strip()[:300] or f"HTTP {status}"


def safe_name(name):
    """Accepts one plain result basename and rejects paths or empty names."""
    if not isinstance(name, str) or not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,79}", name) or name in (".", ".."):
        raise ValueError("name must be a simple result basename")
    return name


def profile_text(note):
    """Returns a normalized CPU and binary-megabyte memory profile string."""
    if isinstance(note, dict) and "pod" in note:
        quota, period = (int(v) for v in note["pod"]["cpu_max"].split())
        return f"cpus={quota / period:g} memory={int(note['pod']['limit']) // 1048576}m"
    raw = note if isinstance(note, str) else note.get("profile", "")
    if raw in CONF.values():
        raw = next((v for v in CONF.values() if v == raw), raw)
    match = re.fullmatch(r"(\d+(?:\.\d+)?),(\d+(?:\.\d+)?)(m|g)", str(raw), re.I)
    if not match:
        raise ValueError("profile must be written as cpus,memory")
    memory = float(match[2]) * (1024 if match[3].lower() == "g" else 1)
    return f"cpus={match[1]} memory={round(memory)}m"


def settings():
    """Reads the image and requested database settings from the verified benchmark shop."""
    destination = target()
    image = run(["docker", "inspect", "--format", "{{.Config.Image}}", destination["app"]]).stdout.strip()
    values = run(["docker", "exec", destination["db"], "mariadb", "-N", "-B", "-uroot", "-ppointofsale", "ospos", "-e", "SELECT @@max_heap_table_size,@@innodb_buffer_pool_size"]).stdout.split()
    db = shop()
    result = {"image": image, "max_heap_table_size": int(values[0]), "innodb_buffer_pool_size": int(values[1]), "till_layout": db.one("SELECT value FROM ospos_app_config WHERE `key`='till_layout'"), "active_items": int(db.one("SELECT COUNT(*) FROM ospos_items WHERE deleted=0"))}
    selected = os.environ.get("PERF_ACTIVE_PROFILE")
    if selected:
        result["profile"] = profile_text(CONF[selected.upper()])
    return result


def shop():
    """Loads audit-shop's Shop class with perf-specific names and port."""
    os.environ["AUDIT_PROJECT"] = CONF["PROJECT"]
    os.environ["AUDIT_PORT"] = CONF["PORT"]
    audit = str(HERE.parent / "audit-shop")
    if audit not in sys.path:
        sys.path.insert(0, audit)
    from lib import Shop
    app, db = container_names()
    instance = Shop("main")
    instance.app, instance.db, instance.port = app, db, int(CONF["PORT"])
    require_label(app)
    require_label(db)
    return instance


def pod_cgroup():
    """Returns the cgroup folder that holds the app and the database together."""
    pod = f"{CONF['PROJECT']}-main"
    label, path = run(["docker", "pod", "inspect", pod, "--format", '{{ index .Labels "osposleb.perf-shop" }} {{ .CgroupPath }}']).stdout.split()
    if label != "true":
        raise RuntimeError(f"Refusing pod {pod}: missing {LABEL}=true label")
    return Path("/sys/fs/cgroup") / path


def pod_usage():
    """Returns the memory and CPU counters of the pod, in bytes and microseconds."""
    base = pod_cgroup()
    pairs = lambda name: {k: int(v) for k, v in (line.split() for line in (base / name).read_text().splitlines())}
    memory, cpu, events = pairs("memory.stat"), pairs("cpu.stat"), pairs("memory.events")
    return {"memory": int((base / "memory.current").read_text()), "memory_peak": int((base / "memory.peak").read_text()), "anon": memory["anon"], "file": memory["file"], "limit": (base / "memory.max").read_text().strip(), "cpu_max": (base / "cpu.max").read_text().strip(),
            "cpu_usec": cpu["usage_usec"], "throttled_usec": cpu.get("throttled_usec", 0), "nr_throttled": cpu.get("nr_throttled", 0), "oom_kills": events.get("oom_kill", 0)}


def load_note():
    """Returns the load of the laptop, the containers of others and the usage of the pod."""
    app, db = container_names()
    require_label(app)
    require_label(db)
    names = run(["docker", "ps", "--format", "{{.Names}}"]).stdout.split()
    free = {k: int(v.split()[0]) // 1024 for k, v in (l.split(":") for l in Path("/proc/meminfo").read_text().splitlines()) if k in ("MemAvailable", "SwapFree")}
    return {"load": Path("/proc/loadavg").read_text().split()[:3], "running_containers_not_ours": sum(not n.startswith(CONF["PROJECT"] + "-") for n in names), "host_mb": free, "pod": pod_usage(), "image": run(["docker", "inspect", "--format", "{{.Config.Image}}", app]).stdout.strip(), "db_args": run(["docker", "inspect", "--format", "{{json .Config.Cmd}}", db]).stdout.strip(), "at": now()}


def data_size(database):
    """Returns how many items, sales, deliveries and their lines the shop holds."""
    return {t: int(database.one(f"SELECT COUNT(*) FROM ospos_{t}")) for t in ("items", "sales", "sales_items", "receivings", "receivings_items", "inventory")}


def write_json(path, value):
    """Writes JSON atomically below results or data."""
    path = Path(path)
    if not (path.resolve().is_relative_to(RESULTS.resolve()) or path.resolve().is_relative_to(DATA.resolve())):
        raise ValueError("Result path must stay under tests/perf-shop/results or data")
    path.parent.mkdir(parents=True, exist_ok=True)
    temp = path.with_suffix(path.suffix + ".tmp")
    temp.write_text(json.dumps(value, ensure_ascii=False, indent=2) + "\n", encoding="utf8")
    temp.replace(path)


def now():
    """Returns a UTC timestamp suitable for result records."""
    return datetime.now(timezone.utc).isoformat()


def timed(action):
    """Runs an action and returns its value and elapsed seconds."""
    start = time.perf_counter()
    value = action()
    return value, time.perf_counter() - start


def self_test():
    """Checks normalized profiles, rejected output paths, and successful basename handling."""
    assert refused(200, '<div class="alert alert-dismissible alert-danger">x</div>') and refused(200, 'data-op-status="error"') and refused(200, '{"success": false}') and refused(500, "")
    assert not refused(200, "find('.alert-danger')") and not refused(200, 'data-op-status="ok"')
    assert profile_text("4,3584m") == "cpus=4 memory=3584m"
    assert profile_text("4,3.5g") == "cpus=4 memory=3584m"
    assert safe_name("trial-1") == "trial-1"
    assert published_port({"80/tcp": [{"HostIp": "127.0.0.1", "HostPort": "18600"}]}, 18600)
    assert not published_port({"80/tcp": [{"HostIp": "127.0.0.1", "HostPort": "80"}]}, 18600)
    for name in ("../escape", "", "/tmp/file", "a/b"):
        try:
            safe_name(name)
        except ValueError:
            continue
        raise AssertionError(f"unsafe name accepted: {name}")


if __name__ == "__main__" and sys.argv[1:] == ["--stats"]:
    note = load_note(); pod = note["pod"]; mb = lambda key: pod[key] // 1048576
    print(f"load={','.join(note['load'])} others={note['running_containers_not_ours']} memory={mb('memory')}MB peak={mb('memory_peak')}MB programs={mb('anon')}MB throttled={pod['throttled_usec'] / 1e6:.1f}s oom={pod['oom_kills']}")
elif __name__ == "__main__" and sys.argv[1:] == ["--note"]:
    print(json.dumps(load_note()))
elif __name__ == "__main__" and sys.argv[1:] == ["--target"]:
    print(json.dumps(target()))
elif __name__ == "__main__" and sys.argv[1:] == ["--settings"]:
    print(json.dumps(settings()))
elif __name__ == "__main__" and sys.argv[1:] == ["--self-test"]:
    self_test(); print("common self-test passed")
