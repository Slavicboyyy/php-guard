# Changelog

All notable changes to php-guard are documented here. Format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [0.0.2-alpha] - 2026-12-28

### Added

- Extended rule and whitelist syntax with optional `field=pattern` conditions
  (ANDed). Supported fields: `file`, `backtrace_file`, `header`,
  `header.<Name>`, `user_agent`. Glob wildcards (`*`) via `fnmatch` (no
  `FNM_PATHNAME`) and quoted values are supported. Classic two-token rules
  remain fully backward compatible.
- Rule matching for the process-execution functions (`exec`, `system`,
  `shell_exec`, `passthru`, `proc_open`, `popen`, `pcntl_exec`) also
  evaluates a **shell-normalized** copy of the stringified arguments:
  quote stripping, `\x`/octal and ANSI-C `$'…'` escape decoding,
  `${IFS}`/`$IFS` expansion to a space, and unquoted newline/tab folding.
  Obfuscations such as `c'a't /etc/passwd`, `cat${IFS}/etc/passwd` or
  `$'ca\x74'` are now matched by plain rules (regex detection of arbitrary
  shell commands remains unsolvable — see the security notes).
- Bounded array rendering: array arguments are stringified as
  `[elem1 elem2 …]` (strings/ints inlined, up to 8 elements, nesting
  depth 1; deeper or empty arrays render as `<array>`) instead of the
  opaque `<array>`. This makes `proc_open(['/bin/sh','-c',$cmd])` and
  `pcntl_exec` argv visible to rules.
- Quote-aware lexer for rule lines.
- Per-request HTTP header cache for efficient named-header matching.
- `guard.max_arg_length` (default 65536 = 64 KiB) — hard cap on the string
  used for regex matching and logging. Prevents memory/CPU amplification
  and one-request disk-fill from huge arguments. In blocking modes an
  oversize capture is blocked with the synthetic rule `(oversize_args)`
  (fail closed); logged captures are truncated with an explicit
  ` ...[guard:TRUNCATED]` marker so operators can tell a truncated capture
  from a complete one.
- CLI context in log lines: when `guard.backtrace=1` and the SAPI is `cli`
  or `phpdbg`, every entry (including LOG/ALLOW, which normally carry no
  frame list) is annotated with
  `[cli:user=…,script=…,parent=…]` (effective user incl. `sudo:` note,
  entry-point script, parent process name on Linux).
- WeCom notifier source labelling (`src: …`) with configurable
  `NOTIFIER_SOURCE_LABEL` and automatic fallback (hostname → FQDN →
  HTTP_HOST → REMOTE_ADDR).
- WeCom notifier hardening: exfil guard (on by default) redacts
  secret-looking values and strips URI query strings unless
  `NOTIFIER_INCLUDE_URI_QUERY=1`; arguments and backtraces are omitted
  unless `NOTIFIER_INCLUDE_ARGS` / `NOTIFIER_INCLUDE_BACKTRACE` is set;
  `NOTIFIER_ARG_MAX` / `NOTIFIER_BT_MAX` truncate fields; webhook URLs
  are validated at startup (HTTPS, no credentials, host must be in
  `NOTIFIER_ALLOWED_WEBHOOK_HOSTS`, default `qyapi.weixin.qq.com`);
  every interpolated field is markdown-escaped; dropped events on a full
  queue are counted and logged.
- Rules and whitelist files are loaded through the same hardened path as
  directory policies: `O_NOFOLLOW`, owner/group checked against
  `guard.policy_owner` / `guard.policy_group`, refusal of world-writable
  and non-regular files, and a 4 MiB size limit.
- Load-time rule validation: unknown or malformed field conditions,
  unterminated quotes, stray tokens after conditions, and a known field
  name misused as the args pattern each reject the line with a warning;
  rules are capped at 32 tokens per line.
- Load-time warning for whitelist entries keyed on client-controlled
  `header.*` / `user_agent` conditions (spoofable bypass by construction).
- Additional startup warnings: `mail()` is not hooked and its 5th
  parameter is a sendmail argument-injection vector; `block_pattern` is a
  best-effort denylist notice.
- Packaging: example `logrotate.conf` and default `whitelist.conf`.
- Tests covering field-matching behaviour.

### Changed

- Default value of `guard.empty_rules_action` is now `block` (fail-closed).
- Default value of `guard.whitelist_file` is now
  `/etc/php-guard/<PHP_MAJOR.MINOR>/whitelist.conf` (was empty); the
  package ships a default whitelist with no active entries.
- Request ID generation prefers `/dev/urandom`: `request_id` has the form
  `<32 hex digits>-<pid>-<nanoseconds>-<counter>`, where the hex portion
  is 128 random bits (fallback without `/dev/urandom`:
  pid/time/clock/rand).

### Fixed

- Nested function definition in `guard_build_hash()`, uninitialized
  atomics, and a duplicated (shadowed) `tokens` array declaration that
  broke the build; the rule token cap is now a single 32-token limit
  (lines that exceed it are rejected with a warning).
- `pcntl_exec` argv (and other array arguments) are now visible to rules
  via the bounded array rendering.
- Test suite: PHP 7.0 support, `proc_open` warning on PHP 7.0–7.3, and
  the internal proxy header test.
- `packaging/logrotate.conf` no longer pins a user/group; logrotate
  uses its defaults.

### Security

- Field conditions enable finer-grained rules (e.g. block `exec` only from
  upload directories) without weakening the model. `block_all` via directory
  policies remains the only bypass-resistant mode.
- `max_arg_length` closes a log-flood / DoS vector from multi-megabyte
  arguments, and fails closed (blocks) in blocking modes.
- Shell normalization and bounded array rendering close the classic
  quote / `${IFS}` / escape-encoded and array-wrapped `proc_open()`
  evasions for the hooked process functions — while remaining
  best-effort heuristics, not a guarantee.
- Rules, whitelist and policy files are opened with `O_NOFOLLOW` and
  ownership/world-writability checks, so a PHP-worker-writable or
  symlinked rules file is refused instead of silently loaded.

## [0.0.1-alpha] - 2026-12-25

### Added

- Initial public release.
- Hooks for `exec`, `system`, `shell_exec`, `passthru`, `proc_open`,
  `popen`, `pcntl_exec`, `putenv`, `dl`, `assert`, and `eval()`.
- Modes: `log`, `block_all`, `block_pattern`, `none`/`disabled`.
- Directory policy system (`guard.policy_dir`).
- `guard.empty_rules_action`, `guard.allow_runtime_reload`,
  `guard.max_log_lines_per_request`, `guard.max_log_size`.
- Automatic rules reload on mtime change.
- Startup warnings for uncovered sinks (`ffi`, `imap`, `mailparse`).
- Optional WeCom notifier.
- Signed APT packages for Ubuntu 22.04/24.04/26.04 (`phpX.Y-guard`).
- Documentation in English, Polish, and Chinese.

### Security

- Documented as a detection/friction layer, not a sandbox.
- Recommended posture: `block_all` directory policies + `disable_functions`
  + `empty_rules_action=block`.