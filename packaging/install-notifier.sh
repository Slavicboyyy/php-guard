#!/bin/sh
# install-notifier.sh — install or remove the optional php@PHP_VER@-guard
# WeCom (WeChat Work) webhook notifier on Ubuntu.
#
#   install (default)  copy the notifier script and a sample configuration
#                      into /etc/php-guard/@PHP_VER@/ and the systemd unit
#                      php@PHP_VER@-guard-notifier.service into
#                      /etc/systemd/system/.  The unit is installed
#                      DISABLED — nothing is enabled or started here; the
#                      commands printed on success show how to enable,
#                      start, stop and restart the service.
#   remove             stop/disable and delete the unit and the notifier
#                      script.  The configuration file notifier.env is KEPT
#                      (it holds your webhook keys).
#
# The PHP version is baked in at package build time, so co-installed
# phpX.Y-guard packages each manage their own /etc/php-guard/X.Y/ tree and
# their own unit name.
#
# Environment overrides (testing only):
#   PHPGUARD_NOTIFIER_ROOT  path prefix applied to the /usr/share and /etc
#                           destinations; also skips the root check and all
#                           systemctl calls, so tests can run unprivileged
set -eu

PHP_VER="@PHP_VER@"
ROOT="${PHPGUARD_NOTIFIER_ROOT:-}"

SHARE_DIR="${ROOT}/usr/share/php-guard/${PHP_VER}"
ETC_DIR="${ROOT}/etc/php-guard/${PHP_VER}"
UNIT_DST="${ROOT}/etc/systemd/system/php${PHP_VER}-guard-notifier.service"

SRC_PY="${SHARE_DIR}/guard-notifier.py"
SRC_ENV="${SHARE_DIR}/notifier.env.example"
SRC_UNIT="${SHARE_DIR}/php${PHP_VER}-guard-notifier.service"

DST_PY="${ETC_DIR}/guard-notifier.py"
DST_ENV="${ETC_DIR}/notifier.env"
UNIT="php${PHP_VER}-guard-notifier.service"

need_root() {
    # The root check does not apply to prefixed test runs
    # (PHPGUARD_NOTIFIER_ROOT set).
    if [ -n "$ROOT" ]; then
        return 0
    fi
    if [ "$(id -u)" -ne 0 ]; then
        echo "install-notifier: must run as root — try: sudo $0 $*" >&2
        exit 1
    fi
}

daemon_reload() {
    # Best effort: skipped in chroots/containers without a running systemd
    # and in test runs (PHPGUARD_NOTIFIER_ROOT set).
    if [ -z "$ROOT" ] && [ -d /run/systemd/system ]; then
        systemctl daemon-reload >/dev/null 2>&1 || true
    fi
}

do_install() {
    need_root
    for f in "$SRC_PY" "$SRC_ENV" "$SRC_UNIT"; do
        if [ ! -f "$f" ]; then
            echo "install-notifier: package file missing: $f" >&2
            echo "  (reinstall the php${PHP_VER}-guard package)" >&2
            exit 1
        fi
    done

    mkdir -p "$ETC_DIR"
    install -m 0755 "$SRC_PY" "$DST_PY"

    # The sample config becomes the live config on first install and is
    # NEVER overwritten afterwards — it carries the operator's webhook keys.
    if [ -f "$DST_ENV" ]; then
        echo "kept existing config: $DST_ENV (not overwritten)"
    else
        install -m 0600 "$SRC_ENV" "$DST_ENV"
        echo "installed sample config: $DST_ENV (contains placeholder URLs — edit it)"
    fi

    mkdir -p "$(dirname "$UNIT_DST")"
    install -m 0644 "$SRC_UNIT" "$UNIT_DST"
    daemon_reload

    cat <<EOF

php-guard WeCom notifier for PHP ${PHP_VER} installed successfully:

  notifier script : ${DST_PY}
  configuration   : ${DST_ENV}   (sample — edit before enabling)
  systemd unit    : ${UNIT_DST}   (installed DISABLED)

Next steps
  1. Put your WeCom webhook URL(s) into the configuration:
       sudo ${EDITOR:-nano} ${DST_ENV}
     (WECOM_URL_BLOCK is required; WECOM_URL_ALLOW / WECOM_URL_LOG are optional)
  2. Send a test message to every configured webhook to verify the URL(s):
       sudo python3 ${DST_PY} --test
     (offline configuration check, nothing is sent:
       sudo python3 ${DST_PY} --check)
  3. Enable and start the service (it stays disabled until you do this):
       sudo systemctl enable --now ${UNIT}

Manage the service
  sudo systemctl start    ${UNIT}
  sudo systemctl stop     ${UNIT}
  sudo systemctl restart  ${UNIT}
  sudo systemctl status   ${UNIT}
  sudo systemctl disable  ${UNIT}

The service does NOT restart-loop while the configuration is missing or
still contains the sample placeholder: the notifier exits with code 2 and
the unit sets RestartPreventExitStatus=2.  Check the journal with:
  journalctl -u ${UNIT}
EOF
}

do_remove() {
    need_root
    if [ -z "$ROOT" ] && [ -d /run/systemd/system ]; then
        systemctl disable --now "$UNIT" >/dev/null 2>&1 || true
    fi
    if [ -f "$UNIT_DST" ]; then
        rm -f "$UNIT_DST"
        daemon_reload
        echo "removed unit: $UNIT_DST"
    fi
    if [ -f "$DST_PY" ]; then
        rm -f "$DST_PY"
        echo "removed notifier script: $DST_PY"
    fi
    if [ -f "$DST_ENV" ]; then
        echo "kept configuration (contains your webhook keys): $DST_ENV"
        echo "  delete it manually if you no longer need it"
    fi
    echo "php-guard WeCom notifier for PHP ${PHP_VER} removed."
}

usage() {
    cat <<EOF
Usage: install-notifier.sh [install|remove|help]

  install (default)  install the notifier into /etc/php-guard/${PHP_VER}/
                     and the DISABLED systemd unit into /etc/systemd/system/
  remove             stop/disable and remove the unit and the notifier
                     script (keeps ${DST_ENV})
  help               show this help

Environment overrides (testing only):
  PHPGUARD_NOTIFIER_ROOT   path prefix for the /usr/share and /etc destinations
EOF
}

case "${1:-install}" in
    install)        do_install ;;
    remove)         do_remove ;;
    help|-h|--help) usage ;;
    *)
        echo "install-notifier: unknown command: $1" >&2
        usage >&2
        exit 2
        ;;
esac
