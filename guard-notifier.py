#!/usr/bin/env python3
"""php-guard-wecom-notifier — routing + dedup + rate-limit + drop logging + source label."""
import os, sys, json, time, queue, signal, threading, subprocess
import urllib.request, urllib.error
import socket
from dataclasses import dataclass
import re
from urllib.parse import urlsplit

# Hardcoded origin label ("src: ...") shown in every notice.  When left
# empty the source is resolved automatically — see resolve_source() below.
SOURCE_LABEL     = os.environ.get("NOTIFIER_SOURCE_LABEL", "").strip()

WECOM_URL_BLOCK  = os.environ.get("WECOM_URL_BLOCK", "")
WECOM_URL_ALLOW  = os.environ.get("WECOM_URL_ALLOW", "")
WECOM_URL_LOG    = os.environ.get("WECOM_URL_LOG", "")
LOG_FILE         = os.environ.get("PHPGUARD_LOG", "/var/log/php-guard.log")
MIN_ACTION       = os.environ.get("MIN_ACTION", "BLOCK").upper()
ALLOW_FUNCS      = set(f.strip() for f in
                       os.environ.get("ALLOW_FUNC_FILTER", "").split(",") if f.strip())
DEDUP_WINDOW     = float(os.environ.get("DEDUP_WINDOW", "300"))
BATCH_WINDOW     = float(os.environ.get("BATCH_WINDOW", "15"))
BATCH_MAX        = int(os.environ.get("BATCH_MAX", "30"))
RATE_LIMIT       = int(os.environ.get("RATE_LIMIT_PER_MIN", "18"))
MAX_CONTENT      = int(os.environ.get("MAX_CONTENT", "3800"))

EXFIL_GUARD = os.environ.get("NOTIFIER_EXFIL_GUARD", "1") != "0"
INCLUDE_ARGS = os.environ.get("NOTIFIER_INCLUDE_ARGS", "0") == "1"
INCLUDE_BACKTRACE = os.environ.get("NOTIFIER_INCLUDE_BACKTRACE", "0") == "1"
INCLUDE_URI_QUERY = os.environ.get("NOTIFIER_INCLUDE_URI_QUERY", "0") == "1"

ARG_MAX = int(os.environ.get("NOTIFIER_ARG_MAX", "80"))
BT_MAX = int(os.environ.get("NOTIFIER_BT_MAX", "160"))

ALLOWED_WEBHOOK_HOSTS = {
    h.strip().lower()
    for h in os.environ.get(
        "NOTIFIER_ALLOWED_WEBHOOK_HOSTS",
        "qyapi.weixin.qq.com"
    ).split(",")
    if h.strip()
}

_SECRET_RE = re.compile(
    r"(?i)((?:password|passwd|pwd|secret|token|api[_-]?key|"
    r"authorization|bearer|session|cookie)\s*[:=]\s*)([^\s&;,'\"<>]+)"
)

def redact_secrets(s: str) -> str:
    return _SECRET_RE.sub(r"\1***", s)

def safe_uri(uri: str) -> str:
    if not EXFIL_GUARD:
        return uri
    p = urlsplit(uri)
    if not INCLUDE_URI_QUERY or not p.query:
        return p.path or "/"
    return (p.path or "/") + "?" + redact_secrets(p.query)

def validate_webhook_url(name: str, url: str) -> None:
    if not url:
        return
    p = urlsplit(url)
    if p.scheme != "https" or p.username or p.password:
        raise SystemExit(
            f"FATAL: {name} must be an https URL without credentials"
        )
    if p.hostname not in ALLOWED_WEBHOOK_HOSTS:
        raise SystemExit(
            f"FATAL: {name} host {p.hostname!r} is not in "
            f"NOTIFIER_ALLOWED_WEBHOOK_HOSTS"
        )

validate_webhook_url("WECOM_URL_BLOCK", WECOM_URL_BLOCK)
validate_webhook_url("WECOM_URL_ALLOW", WECOM_URL_ALLOW)
validate_webhook_url("WECOM_URL_LOG", WECOM_URL_LOG)

if not WECOM_URL_BLOCK:
    print("FATAL: WECOM_URL_BLOCK not set", file=sys.stderr); sys.exit(2)

@dataclass
class Event:
    ts: str; pid: str; rid: str; ip: str; host: str; uri: str
    method: str; ua: str; func: str; args: str; file: str; line: str
    action: str; rule: str = ""; backtrace: str = ""
    referer: str = ""; request_vars: str = ""   # trailing tab fields (optional)

def parse_line(line: str):
    line = line.rstrip("\r\n")
    if not line.startswith("["):
        return None
    parts = line.split(" | ")
    if len(parts) != 12:
        return None
    try:
        ts = parts[0][1:-1]
        pid, rid = parts[1], parts[2]
        ip, host, uri, meth, ua, func, args = parts[3:10]
        fl = parts[10]
        f, ln = fl.rsplit(":", 1) if ":" in fl else (fl, "?")
        ar = parts[11].split("\t")
        action = ar[0] if len(ar) > 0 else ""
        rule   = ar[1] if len(ar) > 1 else ""
        bt     = ar[2] if len(ar) > 2 else ""
        # Trailing tab fields added by later guard versions: the
        # request-variable capture (BLOCK lines), then the referer.
        # Older log lines (3 fields) parse unchanged.
        rvars   = ar[3] if len(ar) > 3 and ar[3] else ""
        referer = ar[4] if len(ar) > 4 and ar[4] else ""
        return Event(ts, pid, rid, ip, host, uri, meth, ua,
                     func, args, f, ln, action, rule, bt,
                     referer, rvars)
    except Exception:
        return None

_ORDER = {"LOG": 0, "ALLOW": 1, "BLOCK": 2}
def passes_min(e: Event) -> bool:
    return _ORDER.get(e.action, 0) >= _ORDER.get(MIN_ACTION, 2)

def route(e: Event):
    if e.action == "BLOCK":
        return WECOM_URL_BLOCK or None
    if e.action == "ALLOW":
        if not WECOM_URL_ALLOW:
            return None
        if ALLOW_FUNCS and e.func not in ALLOW_FUNCS:
            return None
        return WECOM_URL_ALLOW
    if e.action == "LOG":
        return WECOM_URL_LOG or None
    return None

def truncate(s: str, n: int) -> str:
    if len(s.encode("utf-8")) <= n:
        return s
    return s.encode("utf-8")[:n].decode("utf-8", errors="ignore") + "\n…(truncated)"

_MD_SPECIALS = str.maketrans({
    "`": "'", "*": "\\*", "_": "\\_", "[": "\\[",
    "]": "\\]", "(": "\\(", ")": "\\)",
})

def md_escape(s: str) -> str:
    return s.translate(_MD_SPECIALS) if s else ""

# ---------------------------------------------------------------------------
# Source identification — where did the events in this notice come from?
#
# guard.c logs REMOTE_ADDR / HTTP_HOST from $_SERVER; when PHP runs from the
# command line both are absent and the log line carries "-", so a
# CLI-originated event used to carry no origin information at all.  The
# source label is resolved by checking candidates in this order (first
# non-empty wins):
#
#   1. NOTIFIER_SOURCE_LABEL  hardcoded override in the notifier config;
#                             when defined it wins over every probe below
#   2. source server name     socket.gethostname() of the machine running
#                             the notifier (the log tailer runs on the
#                             source server, so this names the origin box)
#   3. main server DNS        socket.getfqdn() when the machine has a FQDN
#   4. server defined host    HTTP_HOST as logged for the event
#   5. server defined ip      REMOTE_ADDR as logged for the event
#   6. literal "unknown"      never expected; keeps messages well-formed
#
# Whatever reaches the markdown message is md_escape()d by the caller:
# HTTP_HOST is client-controlled, and the label itself may contain
# markdown metacharacters.
# ---------------------------------------------------------------------------
def _machine_names():
    name = fqdn = ""
    try:
        name = (socket.gethostname() or "").strip()
    except Exception:
        pass
    try:
        fqdn = (socket.getfqdn() or "").strip()
    except Exception:
        pass
    return name, fqdn

_HOSTNAME, _FQDN = _machine_names()

def resolve_source(e=None) -> str:
    if SOURCE_LABEL:
        return SOURCE_LABEL
    if _HOSTNAME:
        return _HOSTNAME
    if _FQDN:
        return _FQDN
    if e is not None:
        if e.host and e.host != "-":
            return e.host
        if e.ip and e.ip != "-":
            return e.ip
    return "unknown"

def format_batch(events):
    src = md_escape(resolve_source(events[0][0] if events else None)) or "unknown"
    lines = [f"**phpguard** — {sum(c for _, c in events)} events — src: {src}"]
    for e, cnt in events:
        icon = {"BLOCK": "🛑", "ALLOW": "✅", "LOG": "📝"}.get(e.action, "•")
        # every field interpolated into the message must be
        # md_escape()d.  func/ip/method/file/line come from the log and
        # REMOTE_ADDR/REQUEST_METHOD/headers are client-influenced; a raw
        # backtick or bracket lets an attacker close the code span and
        # inject markdown into the admin's WeCom client.
        lines.append(f"\n{icon} **{e.action}** `{md_escape(e.func)}` from `{md_escape(e.ip)}` × {cnt}")
        lines.append(f"> `{md_escape(e.method)} {md_escape(safe_uri(e.uri))}`")

        if (not EXFIL_GUARD) or INCLUDE_ARGS:
            arg = redact_secrets(e.args) if EXFIL_GUARD else e.args
            lines.append(f"> args: `{md_escape(truncate(arg, ARG_MAX))}`")

        if md_escape(e.rule):
            lines.append(f"> rule: `{md_escape(e.rule)[:140]}`")

        if (not EXFIL_GUARD) or INCLUDE_BACKTRACE:
            bt = redact_secrets(e.backtrace) if EXFIL_GUARD else e.backtrace
            lines.append(f"> bt: `{md_escape(truncate(bt, BT_MAX))}`")
        lines.append(f"> @ `{md_escape(e.file)}:{md_escape(e.line)}` | pid={md_escape(e.pid)} rid={md_escape(e.rid)}")
    return truncate("\n".join(lines), MAX_CONTENT)

def send_wecom(url: str, content: str) -> bool:
    payload = json.dumps({
        "msgtype": "markdown",
        "markdown": {"content": content}
    }).encode()
    req = urllib.request.Request(
        url, data=payload,
        headers={"Content-Type": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=10) as r:
            data = json.loads(r.read().decode())
        errcode = data.get("errcode")
        if errcode != 0:
            print(f"[wecom] errcode={errcode} errmsg={data.get('errmsg')}",
                  file=sys.stderr)
            if errcode == 45009:
                print("[wecom] rate limit hit — sleeping 60s", file=sys.stderr)
                time.sleep(60)
            return False
        return True
    except urllib.error.HTTPError as ex:
        print(f"[wecom] HTTP {ex.code}: {ex.read()[:200]!r}", file=sys.stderr)
        return False
    except Exception as ex:
        print(f"[wecom] {ex}", file=sys.stderr)
        return False

def reader(q: queue.Queue, stop: threading.Event):
    drop_count = 0
    last_drop_log = 0.0
    while not stop.is_set():
        proc = subprocess.Popen(
            ["tail", "-F", "-n", "0", LOG_FILE],
            stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
            text=True, bufsize=1)
        try:
            for line in proc.stdout:
                if stop.is_set(): break
                try:
                    q.put_nowait(line)
                except queue.Full:
                    drop_count += 1
                    now = time.time()
                    if now - last_drop_log >= 10.0:  # rate-limit the warning
                        print(f"[notifier] queue full — dropped {drop_count} event(s) so far",
                              file=sys.stderr)
                        last_drop_log = now
        finally:
            proc.terminate()
            try: proc.wait(timeout=2)
            except Exception: proc.kill()
        if not stop.is_set(): time.sleep(1)

def dedup_key(e: Event):
    return (e.func, e.ip, md_escape(e.rule), e.action)

def main():
    stop = threading.Event()
    signal.signal(signal.SIGTERM, lambda *_: stop.set())
    signal.signal(signal.SIGINT,  lambda *_: stop.set())

    q: queue.Queue = queue.Queue(maxsize=10000)
    threading.Thread(target=reader, args=(q, stop), daemon=True).start()

    batch = {}
    last_sent = {}
    last_flush = time.time()
    min_interval = 60.0 / max(RATE_LIMIT, 1)

    while not stop.is_set():
        now = time.time()
        if batch and (len(batch) >= BATCH_MAX or
                      now - last_flush >= BATCH_WINDOW):
            items = list(batch.values())
            batch.clear()
            by_url = {}
            for e, cnt in items:
                url = route(e)
                if url:
                    by_url.setdefault(url, []).append((e, cnt))
            # Prune stale dedup entries so the map cannot grow without bound.
            now = time.time()
            stale = [k for k, ts in last_sent.items() if now - ts >= DEDUP_WINDOW]
            for k in stale:
                del last_sent[k]
            for url, group in by_url.items():
                if send_wecom(url, format_batch(group)):
                    for e, _ in group:
                        last_sent[dedup_key(e)] = time.time()
                    time.sleep(min_interval)
            last_flush = time.time()
            continue

        try:
            line = q.get(timeout=0.5)
        except queue.Empty:
            continue
        e = parse_line(line)
        if not e or not passes_min(e) or not route(e):
            continue
        key = dedup_key(e)
        if key in last_sent and now - last_sent[key] < DEDUP_WINDOW:
            if key in batch:
                batch[key][1] += 1
            continue
        if key in batch:
            batch[key][1] += 1
        else:
            batch[key] = [e, 1]

if __name__ == "__main__":
    main()
