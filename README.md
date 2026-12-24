# php-guard

**php-guard** is a PHP extension that hooks a set of dangerous functions and `eval()`, logs every call, and can optionally block them according to configurable POSIX Extended Regular Expression rules.  
It supports PHP 7.0 through 8.7 (including the current git master).

**Version:** 0.0.1-alpha (first release)

## Features

- Hooks dangerous functions: `exec`, `system`, `shell_exec`, `passthru`, `proc_open`, `popen`, `pcntl_exec`, `putenv`, `dl`, `assert`, and `eval()`.
- Three operating modes: `log` (log only), `block_all` (block every hooked call), and `block_pattern` (block calls whose arguments match a rule, with optional whitelist override).
- Directory policies via `/etc/php-guard/<version>/policy.d/` (INI-style files that override mode and allow-log per path prefix).
- Per-request log line cap (`guard.max_log_lines_per_request`, default 1000); after the cap, one `TRUNCATED` line per request is emitted and further lines are suppressed.
- Log file size cap (`guard.max_log_size`, default 104857600 = 100 MiB); writes are skipped and a single warning is emitted until the file is rotated.
- `guard_reload()` is gated behind `guard.allow_runtime_reload` (default `0`) so userland code cannot trigger a reload unless the administrator enabled it.
- Startup warnings when `ffi` is loaded with `ffi.enable=true`, or when `imap` or `mailparse` is present (these are known bypass surfaces the hook list does not cover).
- `guard.empty_rules_action` controls behaviour when no usable rules are loaded (`allow` / `block` / `log`; default `allow` for compatibility, recommend `block` in production).
- Separate allow-log file (optional).
- Automatic rules reload when the rules or whitelist file mtime changes (checked in RINIT).
- Thread-safe rule access on ZTS builds.
- Optional WeCom (WeChat Work) webhook notifier with deduplication, batching, and rate-limit handling.

## Supported PHP Versions

PHP 7.0 through 8.7 (including the current git master). The extension is regularly tested against PHP 8.6 (GA) and 8.7 (git master).

## Documentation

Complete documentation is available in three languages.  
Choose the one that suits you:

- [English documentation](docs/php-guard-documentation-en.md)
- [Polish documentation](docs/php-guard-documentation-pl.md)
- [Chinese documentation](docs/php-guard-documentation-zh.md)

The documentation covers:

- Configuration directives (`php.ini` and directory policies)
- Rules and whitelist file format
- Log format
- Building and installing (single-version and multi-version)
- APT repository installation
- Performance considerations
- Security notes and known limitations
- WeCom notifier setup

## Security Model

**php-guard is a detection and friction layer, not a sandbox.** It intercepts a fixed list of internal functions and `eval()`, logs every call, and can block some of them. It is **not** a replacement for `disable_functions`, `open_basedir`, or a WAF, and it does not attempt to prevent code execution through paths it does not hook.

For directories that must not execute shell commands or `eval()` at all, the recommended pattern is:

1. **A drop-in policy with `guard.mode = block_all`.** `block_all` blocks unconditionally before any regex is evaluated, so it is not bypassable by argument obfuscation. This is the correct mode for upload directories and any path where the application does not legitimately need `exec`/`system`/`eval`.
2. **Pair it with `disable_functions` in the FPM pool or Apache config.** `disable_functions` runs at the interpreter level before the guard hook is reached. For functions that should never exist in a given pool, this is the correct mechanism — the regex layer is not.
3. **Use `block_pattern` only as a heuristic** for shared application directories where some `exec()` calls are legitimate. Regex rules over stringified arguments are trivially bypassable via string concatenation, `base64_decode()`, `chr()`, shell quoting, or `eval` of constructed code.

### Uncovered execution paths

The following are known execution sinks that php-guard does **not** hook. Operators must treat them as out of scope and cover them with `disable_functions`, extension disabling, or `php.ini` policy:

- `mail()`, `mb_send_mail()`, `error_log()` (they can trigger `LD_PRELOAD`-style attacks through `sendmail_path`)
- `imap_open()` (CVE-2018-19518 style RCE)
- `FFI` — `FFI::cdef()` is usable from a web request only when `ffi.enable=true`. The default `preload` blocks it. The extension emits a startup warning if `ffi.enable` is `true`.
- `ReflectionFunction` — not an execution sink on its own; a reflection API
- `create_function()` — PHP 7.x only, removed in PHP 8.0
- `include` / `require` of an attacker-controlled file — outside the extension's scope

**A denylist of hooked functions cannot be complete.** The extension does not claim otherwise. See the full documentation for the complete list.

Full guidance: [English documentation](docs/php-guard-documentation-en.md#security-considerations).

## Quick Start

### APT repository (recommended)

Official signed packages are available for Ubuntu 22.04 (`jammy`), 24.04 (`noble`), and 26.04 (`resolute`).

```bash
sudo bash -c '
set -e
REPO_URL="https://wieslawgolec.github.io/php-guard-apt"
KEYRING="/usr/share/keyrings/php-guard.gpg"
LIST="/etc/apt/sources.list.d/php-guard.list"

. /etc/os-release
SUITE="${VERSION_CODENAME}"
ARCH="$(dpkg --print-architecture)"

mkdir -p /usr/share/keyrings
curl -fsSL "${REPO_URL}/KEY.gpg" | gpg --dearmor -o "${KEYRING}"
chmod 0644 "${KEYRING}"

echo "deb [signed-by=${KEYRING} arch=${ARCH}] ${REPO_URL} ${SUITE} main" > "${LIST}"

apt-get update
'

# Install the package matching your PHP version (example for 8.6)
sudo apt-get install php8.6-guard
```

The package is named `phpX.Y-guard` (e.g. `php8.6-guard`) and provides the virtual package `php-guard`.  
It installs `guard.so`, enables the extension via `phpenmod`, and places a default `rules.conf` under `/etc/php-guard/<version>/`.

See the full documentation for verification steps, directory policies, and configuration.  
The default `guard.mode=log` is safe to deploy; set `guard.empty_rules_action=block` if you rely on `block_pattern` (recommended default for production). See [Security Model](#security-model) and the docs for details.

### Build from source (alternative)

1. **Build the extension** (a multi-version build script is provided):

```bash
chmod +x build.sh
./build.sh
```

or build for selected PHP versions only:

```bash
./build.sh 8.1 8.6
```

2. **Install the compiled** `.so` **file** into the PHP extension directory:

```bash
sudo cp build/php8.6/modules/guard.so "$(php-config8.6 --extension-dir)/"
```

3. **Enable the extension**:

```bash
echo "extension=guard.so" | sudo tee /etc/php/8.6/mods-available/guard.ini
sudo phpenmod -v 8.6 guard
```

4. **Configure** `guard.mode` and the rule/whitelist file paths as needed.  
For full configuration examples and explanations, see the documentation linked above.

## Repository Contents

* `guard.c` – main C extension source
* `config.m4` – Autotools configuration
* `build.sh` – multi-version build script
* `tools/package.sh` – generates the Debian packages (`phpX.Y-guard`)
* `guard-notifier.py` – WeCom notifier daemon
* `notifier.env.example` – example environment file for the notifier
* `docs/` – detailed documentation in English, Polish, and Chinese
* `packaging/` – packaging templates (`guard.ini`, `rules.conf`, etc.)

## Support the project

If this plugin saves you time, you can support development:

- **GitHub Sponsors:** [github.com/sponsors/wieslawgolec](https://github.com/sponsors/wieslawgolec)
- **Buy Me a Coffee:** [buymeacoffee.com/wieslawgolec](https://buymeacoffee.com/wieslawgolec)

## License

This project is licensed under the **MIT License**.  
See the [LICENSE](LICENSE) file for the full text.
