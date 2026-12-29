#!/usr/bin/env python3
"""php-guard-wecom-notifier — routing + dedup + rate-limit + drop logging + source label.

Modes:
  (no arguments)  run the daemon: tail the PHPGUARD_LOG file(s) and forward
                  events to the configured WeCom webhooks (what the systemd
                  service runs)
  --check         validate the configuration and print a report — no network,
                  no message sent; exit 0 = configured, 1 = not configured
  --test          send one test message to every configured webhook URL and
                  report per-URL results; exit 0 only when all sends succeed
  --env-file F    load the configuration from F (default: notifier.env next to
                  this script — /etc/php-guard/<ver>/notifier.env when
                  installed by install-notifier.sh)

When run as a script, the configuration file is loaded into the environment
before any variable below is read; file values win over inherited variables,
so a manual run sees exactly what the systemd service (EnvironmentFile=)
would see.  Configuration errors exit with code 2 — the unit sets
RestartPreventExitStatus=2, so an unconfigured service reports the problem
once and stays stopped instead of restart-looping.

PHPGUARD_LOG may name several log files: a comma-separated list of paths,
each optionally containing shell wildcards (* ? [seq]) — e.g.
"/var/log/php8.6-guard.log,/home/*/guard-cli.log".  This covers CLI PHP
runs by normal users, whose guard log is not the global file the FPM pool
writes to.  Wildcard entries are re-scanned every 30 s, so log files
created after startup are picked up automatically.
"""
import argparse, glob, os, sys, json, time, queue, signal, threading, subprocess
import urllib.request, urllib.error
import socket
from dataclasses import dataclass
import re
from urllib.parse import urlsplit

# ---------------------------------------------------------------------------
# Configuration file loading (see module docstring)
# ---------------------------------------------------------------------------
SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
SCRIPT_PATH = os.path.abspath(__file__)
DEFAULT_ENV_FILE = os.path.join(SCRIPT_DIR, "notifier.env")

def load_env_file(path: str) -> int:
    """Load KEY=VALUE pairs from a systemd EnvironmentFile-style config into
    os.environ.  Blank lines and '#' comments are skipped, simple matching
    single/double quotes around values are stripped.  Values from the file
    override inherited variables.  Returns the number of keys loaded (0 when
    the file is missing)."""
    if not path or not os.path.isfile(path):
        return 0
    loaded = 0
    with open(path, "r", encoding="utf-8", errors="replace") as f:
        for raw in f:
            line = raw.strip()
            if not line or line[0] in "#;":
                continue
            if "=" not in line:
                continue
            key, _, val = line.partition("=")
            key, val = key.strip(), val.strip()
            if not key:
                continue
            if len(val) >= 2 and val[0] == val[-1] and val[0] in ("'", '"'):
                val = val[1:-1]
            os.environ[key] = val
            loaded += 1
    return loaded

def parse_args(argv):
    parser = argparse.ArgumentParser(
        prog="guard-notifier.py",
        description="php-guard WeCom webhook notifier — tails the guard log "
                    "and forwards BLOCK/ALLOW/LOG events to WeCom webhooks.")
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument("--run", action="store_true",
                      help="run the notifier daemon (default)")
    mode.add_argument("--check", action="store_true",
                      help="validate the configuration and print a report "
                           "(no network); exit 0 = configured, 1 = not")
    mode.add_argument("--test", action="store_true",
                      help="send one test message to every configured "
                           "webhook URL; exit 0 only when all succeed")
    parser.add_argument("--env-file", metavar="FILE", default=None,
                        help="configuration file to load "
                             f"(default: {DEFAULT_ENV_FILE})")
    args = parser.parse_args(argv)
    args.mode = "check" if args.check else ("test" if args.test else "run")
    return args

_ARGS = None
_ENV_FILE = DEFAULT_ENV_FILE
_ENV_KEYS_LOADED = 0
if __name__ == "__main__":
    _ARGS = parse_args(sys.argv[1:])
    if _ARGS.env_file:
        _ENV_FILE = _ARGS.env_file
    _ENV_KEYS_LOADED = load_env_file(_ENV_FILE)

# Hardcoded origin label ("src: ...") shown in every notice.  When left
# empty the source is resolved automatically — see resolve_source() below.
SOURCE_LABEL     = os.environ.get("NOTIFIER_SOURCE_LABEL", "").strip()

WECOM_URL_BLOCK  = os.environ.get("WECOM_URL_BLOCK", "")
WECOM_URL_ALLOW  = os.environ.get("WECOM_URL_ALLOW", "")
WECOM_URL_LOG    = os.environ.get("WECOM_URL_LOG", "")
LOG_SPEC         = os.environ.get("PHPGUARD_LOG", "/var/log/php-guard.log")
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

# The shipped sample config uses webhook URLs like
#   https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=YOUR_BLOCK_KEY
# Any "YOUR_" marker means the placeholder was never replaced: the notifier
# treats that URL as NOT configured and refuses to run against it.
PLACEHOLDER_MARK = "YOUR_"

def validate_webhook_url(name: str, url: str):
    """Return an error message for an invalid webhook URL, None when OK."""
    if not url:
        return None
    p = urlsplit(url)
    if p.scheme != "https" or p.username or p.password:
        return f"{name} must be an https URL without credentials"
    if p.hostname not in ALLOWED_WEBHOOK_HOSTS:
        return (f"{name} host {p.hostname!r} is not in "
                "NOTIFIER_ALLOWED_WEBHOOK_HOSTS")
    return None

def config_errors() -> list:
    """All configuration problems as human-readable messages (empty = OK).
    Used by the daemon (fatal), --check (report) and --test (refuse to send)."""
    errs = []
    if not WECOM_URL_BLOCK.strip():
        errs.append("WECOM_URL_BLOCK is not set (required)")
    for name, url in (("WECOM_URL_BLOCK", WECOM_URL_BLOCK),
                      ("WECOM_URL_ALLOW", WECOM_URL_ALLOW),
                      ("WECOM_URL_LOG", WECOM_URL_LOG)):
        if not url:
            continue
        if PLACEHOLDER_MARK in url:
            errs.append(
                f"{name} still contains the sample placeholder "
                "(…key=YOUR_…_KEY) — put your own webhook URL in the config")
        verr = validate_webhook_url(name, url)
        if verr:
            errs.append(verr)
    return errs

def fatal_config(errs) -> None:
    """Print configuration errors and exit.  Exit code 2 is special for the
    systemd unit: RestartPreventExitStatus=2 stops the Restart=always loop,
    so an unconfigured service reports the problem to the journal once and
    stays stopped until an operator fixes the configuration."""
    for e in errs:
        print(f"FATAL: {e}", file=sys.stderr)
    print(f"FATAL: notifier is not configured — edit {_ENV_FILE}, then "
          f"check with 'python3 {SCRIPT_PATH} --check' and test the webhooks "
          f"with 'python3 {SCRIPT_PATH} --test'", file=sys.stderr)
    sys.exit(2)

# The PHP version directory this installed copy lives in (/etc/php-guard/
# <ver>/ when installed by install-notifier.sh), used for the service-name
# hints printed by --check / --test; "<version>" for a non-installed copy.
_DIR_VER = os.path.basename(SCRIPT_DIR)
PHP_MM = _DIR_VER if re.fullmatch(r"\d+\.\d+", _DIR_VER) else "<version>"
SERVICE_NAME = f"php{PHP_MM}-guard-notifier"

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

# ---------------------------------------------------------------------------
# Log file expansion — PHPGUARD_LOG is a comma-separated list of paths; each
# entry may contain shell wildcards (* ? [seq]).  Literal entries are kept
# even when the file does not exist yet (tail -F waits for it to appear);
# wildcard entries expand to the files that exist right now.  The reader
# below re-expands the spec periodically, so logs created later — e.g. a CLI
# user's guard log — are picked up without a restart.
# ---------------------------------------------------------------------------
_GLOB_CHARS = ("*", "?", "[")

def expand_log_spec(spec: str = None) -> list:
    """Expand the PHPGUARD_LOG spec into a sorted, de-duplicated list of
    concrete log paths (possibly empty when a wildcard matches nothing)."""
    spec = LOG_SPEC if spec is None else spec
    found = set()
    for entry in (e.strip() for e in (spec or "").split(",") if e.strip()):
        if any(c in entry for c in _GLOB_CHARS):
            found.update(glob.glob(entry))
        else:
            found.add(entry)
    return sorted(found)

def tail_file(path: str, q: queue.Queue, stop: threading.Event,
              remove: threading.Event, procbox: dict):
    """Follow one log file (tail -F) and feed its lines into the shared
    queue.  Exits when stop or remove is set; restarts tail with a 1 s
    backoff after a failure (tail -F itself waits for missing files).
    procbox holds the current tail process so the supervisor can kill it
    promptly when this file is no longer wanted."""
    drop_count = 0
    last_drop_log = 0.0
    while not stop.is_set() and not remove.is_set():
        proc = subprocess.Popen(
            ["tail", "-F", "-n", "0", path],
            stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
            text=True, bufsize=1)
        procbox["proc"] = proc
        try:
            for line in proc.stdout:
                if stop.is_set() or remove.is_set(): break
                try:
                    q.put_nowait(line)
                except queue.Full:
                    drop_count += 1
                    now = time.time()
                    if now - last_drop_log >= 10.0:  # rate-limit the warning
                        print(f"[notifier] queue full — dropped {drop_count} "
                              f"event(s) so far ({path})", file=sys.stderr)
                        last_drop_log = now
        finally:
            proc.terminate()
            try: proc.wait(timeout=2)
            except Exception: proc.kill()
        if not stop.is_set() and not remove.is_set():
            time.sleep(1)

# How often the reader re-expands the PHPGUARD_LOG spec (picks up new files
# matched by wildcard entries; also prunes files that stopped matching).
LOG_RESCAN_SECONDS = 30.0

def reader(q: queue.Queue, stop: threading.Event):
    """Supervisor: keeps one tail thread per log file in the expanded
    PHPGUARD_LOG spec and re-expands it every LOG_RESCAN_SECONDS."""
    active: dict = {}  # path -> (thread, remove-event, procbox)
    while not stop.is_set():
        wanted = set(expand_log_spec())
        for path in sorted(wanted):
            if path not in active:
                remove = threading.Event()
                procbox: dict = {}
                t = threading.Thread(target=tail_file,
                                     args=(path, q, stop, remove, procbox),
                                     daemon=True)
                t.start()
                active[path] = (t, remove, procbox)
        # Prune files that stopped matching (wildcard entries only; literal
        # paths always stay in the expansion).
        for path in [p for p in active if p not in wanted]:
            t, remove, procbox = active.pop(path)
            remove.set()
            proc = procbox.get("proc")
            if proc is not None:
                proc.terminate()   # unblock readline; the thread exits
        stop.wait(LOG_RESCAN_SECONDS)

def dedup_key(e: Event):
    return (e.func, e.ip, md_escape(e.rule), e.action)

def main():
    errs = config_errors()
    if errs:
        fatal_config(errs)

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

def run_check() -> int:
    """--check: offline configuration report (no network, nothing sent).
    Exit 0 = ready to run, 1 = not configured / invalid.  This is also the
    pre-enable check for the operator: run it after editing notifier.env."""
    print("php-guard WeCom notifier — configuration check")
    if os.path.isfile(_ENV_FILE):
        print(f"  config file  : {_ENV_FILE} "
              f"({_ENV_KEYS_LOADED} variable(s) loaded)")
    else:
        print(f"  config file  : {_ENV_FILE} — not found "
              "(using the process environment)")
    for name, url in (("WECOM_URL_BLOCK", WECOM_URL_BLOCK),
                      ("WECOM_URL_ALLOW", WECOM_URL_ALLOW),
                      ("WECOM_URL_LOG", WECOM_URL_LOG)):
        if not url:
            req = " (required)" if name == "WECOM_URL_BLOCK" else " (optional)"
            print(f"  {name}: not set{req}")
        elif PLACEHOLDER_MARK in url:
            print(f"  {name}: sample placeholder — needs your own webhook URL")
        else:
            host = urlsplit(url).hostname or "?"
            print(f"  {name}: configured → https://{host}/…")
    print(f"  PHPGUARD_LOG : {LOG_SPEC}")
    log_paths = expand_log_spec()
    if log_paths:
        for p in log_paths:
            note = ("" if os.path.isfile(p)
                    else " — does not exist yet (tail -F waits for it)")
            print(f"    tailing: {p}{note}")
    else:
        print("    (no files match yet — wildcard entries are re-scanned "
              f"every {int(LOG_RESCAN_SECONDS)} s)")
    errs = config_errors()
    if errs:
        print("\n✗ configuration is NOT ready:")
        for e in errs:
            print(f"    {e}")
        print("\nEdit the config file, then re-run:")
        print(f"  python3 {SCRIPT_PATH} --check")
        print(f"The service stays stopped while unconfigured — the unit "
              f"({SERVICE_NAME}) uses RestartPreventExitStatus=2, so it "
              "does not restart-loop.")
        return 1
    print("\n✓ configuration OK — next steps:")
    print(f"  test the webhooks  : python3 {SCRIPT_PATH} --test")
    print(f"  enable the service : systemctl enable --now {SERVICE_NAME}")
    return 0

def run_test() -> int:
    """--test: send one test message to every configured webhook URL so the
    operator can verify the configured URLs work before enabling the
    service.  Exit 0 only when every configured URL answered errcode=0.
    Refuses to send (exit 1, no traffic) while the configuration is invalid."""
    errs = config_errors()
    if errs:
        for e in errs:
            print(f"[test] configuration problem: {e}", file=sys.stderr)
        print("[test] fix the configuration first — run "
              f"'python3 {SCRIPT_PATH} --check'", file=sys.stderr)
        return 1
    targets = [(n, u) for n, u in (("WECOM_URL_BLOCK", WECOM_URL_BLOCK),
                                   ("WECOM_URL_ALLOW", WECOM_URL_ALLOW),
                                   ("WECOM_URL_LOG", WECOM_URL_LOG)) if u]
    src = md_escape(resolve_source())
    stamp = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())
    print(f"[test] sending one test message to {len(targets)} configured "
          f"webhook(s) (config: {_ENV_FILE})")
    all_ok = True
    for name, url in targets:
        host = urlsplit(url).hostname or "?"
        content = "\n".join([
            f"**phpguard** — 🔔 test notice — {name}",
            f"> src: `{src}`",
            f"> sent: `{stamp}`",
            f"> config: `{md_escape(_ENV_FILE)}`",
            "> If you can read this message, this webhook URL works.",
        ])
        print(f"[test] {name} → https://{host}/… : ", end="", flush=True)
        ok = send_wecom(url, truncate(content, MAX_CONTENT))
        print("OK (errcode=0)" if ok else "FAILED (details above)")
        all_ok = all_ok and ok
    if all_ok:
        print("[test] all configured webhooks answered errcode=0 — "
              "enable the service with:")
        print(f"  systemctl enable --now {SERVICE_NAME}")
        return 0
    print("[test] at least one webhook failed — check the URL/key and "
          "NOTIFIER_ALLOWED_WEBHOOK_HOSTS, then re-run --test")
    return 1

if __name__ == "__main__":
    if _ARGS.mode == "check":
        sys.exit(run_check())
    if _ARGS.mode == "test":
        sys.exit(run_test())
    main()
