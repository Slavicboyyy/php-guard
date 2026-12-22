# phpguard — PHP Security Guard Extension

**Version 1.1.1**  
**Author:** Wieslaw Golec (wieslawgolec@crazysales.com.au)

phpguard is a PHP extension that hooks a set of dangerous functions and `eval()`, logs every call, and can optionally block them according to configurable POSIX Extended Regular Expression rules. It supports PHP 7.0 through 8.7 (including current git master).

## Table of Contents

1. [Overview](#overview)
2. [Supported PHP Versions](#supported-php-versions)
3. [Features](#features)
4. [Source Code](#source-code)
5. [Configuration](#configuration)
6. [Rules and Whitelist Format](#rules-and-whitelist-format)
7. [Log Format](#log-format)
8. [WeCom Notifier](#wecom-notifier)
9. [Building and Installing](#building-and-installing)
10. [Debian Packaging](#debian-packaging)
11. [Performance](#performance)
12. [Security Considerations](#security-considerations)
13. [Known Limitations](#known-limitations)
14. [Design Notes](#design-notes)

## Overview

phpguard intercepts the following internal functions:

- `exec`, `system`, `shell_exec`, `passthru`
- `proc_open`, `popen`, `pcntl_exec`
- `putenv`, `dl`, `assert`
- `eval()` (via `zend_compile_string` hook)

For every call it records a detailed log entry. Depending on the configured mode it can:

- **log** — only record the call
- **block_all** — block every hooked function
- **block_pattern** — block only calls whose arguments match a rule (with optional whitelist override)

## Supported PHP Versions

| Version range     | `zend_compile_string` signature          | Notes                          |
|-------------------|------------------------------------------|--------------------------------|
| 7.0 – 7.4         | `(zval *, char *)`                       | Full support, ZTS-aware        |
| 8.0 – 8.1         | `(zend_string *, const char *)`          | Full support                   |
| 8.2 – 8.7 (master)| `(zend_string *, const char *, zend_compile_position)` | Identical signature; no code changes needed |

The extension is regularly tested against 8.6 (current GA) and 8.7 from git master (via shivammathur/php-ubuntu).

## Features

- Per-directory mode override via `.user.ini` (`PHP_INI_PERDIR`)
- Separate allow-log file (optional)
- Optional limited backtrace on BLOCK events
- Automatic rules reload on file modification (checked in RINIT)
- Manual reload via `phpguard_reload()`
- Fast path for small rule sets; hash index when ≥ 200 rules
- Thread-safe rule access on ZTS builds (mutex-protected)
- Robust argument extraction using `ZEND_NUM_ARGS()` + `zend_get_parameters_array_ex`
- Warning logged when a regex fails to compile (rule is ignored)
- WeCom (WeChat Work) webhook notifier with deduplication, batching and rate-limit handling

## Source Code

All source is provided as companion files:

| File | Description |
|------|-------------|
| [code/phpguard.c](code/phpguard.c) | Full C extension source (v1.1.0) |
| [code/config.m4](code/config.m4) | Autotools configuration |
| [code/phpguard-notifier.py](code/phpguard-notifier.py) | WeCom notifier daemon |
| [code/build.sh](code/build.sh) | Multi-version build script |
| [code/Makefile](code/Makefile) | Alternative multi-version Makefile |
| [code/notifier.env.example](code/notifier.env.example) | Example environment file for the notifier |
| [code/debian/](code/debian/) | Debian packaging templates |

## Configuration

### php.ini (system)

```ini
extension=phpguard.so
phpguard.log_file=/var/log/phpguard.log
phpguard.rules_file=/etc/phpguard/rules.conf
phpguard.whitelist_file=
phpguard.allow_log_file=
phpguard.mode=log
phpguard.backtrace=0
```

### .user.ini examples

```ini
; /var/www/html/upload/.user.ini
phpguard.mode=block_all

; /var/www/html/app/.user.ini
phpguard.mode=block_pattern
phpguard.allow_log_file=/var/log/phpguard-allow-app.log
```

`mode` and `allow_log_file` are `PHP_INI_PERDIR`. All other settings are `PHP_INI_SYSTEM`.

## Rules and Whitelist Format

Both files use the same format: one rule per line, `function<TAB|space>pattern`.

- Empty lines and lines starting with `#` are ignored.
- Pattern `*` or empty pattern matches everything (wildcard).
- Patterns are POSIX Extended Regular Expressions (`REG_EXTENDED | REG_NOSUB`).
- If `regcomp` fails the rule is ignored and a warning is emitted (visible in the PHP error log).

Example `rules.conf`:

```
exec        (.*)(;|\||&&|\$\(|`)(.*)
system      (.*)(;|\||&&|\$\(|`)(.*)
eval        (base64_decode|eval|system|exec|passthru)
shell_exec  .*
```

Whitelist entries override blacklist matches for the same function.

## Log Format

```
[2026-12-22 12:00:00] | 12345 | 12345-1703250000123456 | 192.168.1.100 | example.com | /index.php | GET | Mozilla/5.0 | exec | ls \| grep foo | /var/www/app.php:42 | BLOCK	(.*)(;|\||&&|\$\(|`)(.*)	@index.php:12 >> handle@/var/www/app.php:38 >> exec@/var/www/app.php:42
```

12 pipe-separated fields; the last field contains three tab-separated values: `action`, `rule`, `backtrace`.

## WeCom Notifier

See [code/phpguard-notifier.py](code/phpguard-notifier.py) and [code/notifier.env.example](code/notifier.env.example).

Key behaviour:

- Required: `WECOM_URL_BLOCK`
- Optional: `WECOM_URL_ALLOW` (with optional function filter) and `WECOM_URL_LOG`
- Deduplication window (default 300 s)
- Batching (15 s / 30 events)
- Rate-limit protection (sleeps 60 s on errcode 45009)
- Content truncated to stay under WeCom’s 4096-byte limit

Systemd unit example is included in the original design notes; place the script in `/usr/local/bin/` and the env file in `/etc/phpguard/`.

## Building and Installing

### Requirements

- `phpize` + `php-config` + headers for every PHP version you want to build against
- Supported range: 7.0 – 8.7

On Ubuntu:

```bash
sudo apt install php-dev
# or for multiple versions
sudo add-apt-repository ppa:ondrej/php
sudo apt install php8.1-dev php8.3-dev php8.5-dev php8.6-dev
# for 8.7 (git master)
sudo add-apt-repository ppa:shivammathur/php
sudo apt install php8.7-dev
```

### Quick single-version build

```bash
phpize
./configure --enable-phpguard
make -j"$(nproc)"
sudo make install
```

### Multi-version build

```bash
chmod +x code/build.sh
./code/build.sh              # all detected versions
./code/build.sh 8.1 8.6      # selected versions
```

After building, install the `.so` into the correct extension directory:

```bash
sudo cp build/php8.6/modules/phpguard.so "$(php-config8.6 --extension-dir)/"
```

Then add `extension=phpguard.so` to the relevant `php.ini` and restart PHP-FPM / the web server.

## Debian Packaging

Templates are in [code/debian/](code/debian/). Recommended approach: one package per PHP version (`phpguard8.6`, `phpguard8.1`, …).

Example build for PHP 8.6:

```bash
sudo apt install debhelper dh-php php8.6-dev
# copy phpguard.c, config.m4 and debian/ into a working directory
dpkg-buildpackage -us -uc -b
```

The resulting `.deb` works with PHP from the Ubuntu archive, Ondřej’s PPA, and shivammathur/php-ubuntu.

## Performance

| Operation                          | Approx. cost          | Notes |
|------------------------------------|-----------------------|-------|
| Request with no hooked calls       | 0                     | Hook not entered |
| Allowed call (log only)            | 10–20 µs              | Main log write |
| Blocked call + backtrace           | 30–60 µs              | Only when `backtrace=1` |
| Rule check (< 200 rules)           | 1–5 µs                | Linear scan |
| Rule check (≥ 200 rules)           | ~1 µs + k×regexec     | Hash lookup |

Numbers are essentially identical from PHP 7.0 to 8.7.

## Security Considerations

- The extension runs inside the PHP process and can see all arguments passed to hooked functions.
- Log files may contain sensitive data (command lines, URLs, user agents). Restrict permissions accordingly.
- `block_all` is the strongest mode; use it for untrusted upload directories or temporary script locations.
- Regex rules are evaluated on the string representation of arguments. Malicious payloads that avoid the string form (or use null bytes, etc.) may bypass pattern matching — treat rules as a defence-in-depth layer, not a complete sandbox.
- The WeCom notifier sends log excerpts to an external service. Use dedicated webhooks and monitor for data leakage.
- ZTS builds are now mutex-protected for rule data, but the logging path itself is not locked beyond the `flock` on the log file.

## Known Limitations

- Only the listed functions and `eval()` are hooked. Other dangerous APIs (`mail`, `file_put_contents` with PHP wrappers, etc.) are not covered.
- Argument extraction uses `zval_get_string`; complex objects or resources are reduced to their string cast.
- Failed regexes are ignored after a warning; there is no hard fail-on-bad-config mode.
- **Reload behaviour**: Auto-reload checks the mtime of both `rules_file` and `whitelist_file` once per request in RINIT. A file rewritten with an identical mtime will not trigger a reload. For immediate effect use `phpguard_reload()` or restart the workers.
- Backtrace is limited to 5 frames and ignores arguments.
- **Log write path**: Each event performs `fopen` + `flock` + `fprintf` + `fclose`. Safe across processes, but can become a bottleneck under very high QPS of hooked calls. There is no in-process mutex around the write itself.
- **request_id**: Now generated as `pid-nanoseconds-counter`. Collisions are effectively eliminated even under concurrent requests in the same process.
- **Notifier edge cases**: The internal queue is bounded (10 000). When full, events are dropped and a rate-limited warning is written to stderr (`[notifier] queue full — dropped N event(s) so far`). Under sustained overload some events can still be lost.

## Design Notes

- Whitelist takes precedence over blacklist.
- Hash table is built only when the rule count reaches 200 (linear scan is faster for small sets).
- `request_id` is generated in RINIT as `pid-nanoseconds-counter` and released in RSHUTDOWN.
- All special characters in arguments and rules are escaped before logging.
- `zend_string_release` of escaped buffers must occur **after** `fprintf` (the buffers are still in use).
- Argument extraction was changed in v1.1.0 to the standard `ZEND_NUM_ARGS()` + `zend_get_parameters_array_ex` path for better compatibility across PHP 7.0–8.7.
- ZTS mutex protects all rule-table mutations and lookups.

---

For the complete implementation see the companion source files listed above.
