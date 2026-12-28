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
- Quote-aware lexer for rule lines.
- Per-request HTTP header cache for efficient named-header matching.
- `guard.max_arg_length` (default 65536 = 64 KiB) — hard cap on the string
  used for regex matching and logging. Prevents memory/CPU amplification
  and one-request disk-fill from huge arguments.
- CLI context in log lines: when running under the `cli` or `phpdbg` SAPI,
  every entry is annotated with `[cli:user=…,script=…,parent=…]`.
- WeCom notifier source labelling (`src: …`) with configurable
  `NOTIFIER_SOURCE_LABEL` and automatic fallback (hostname → FQDN →
  HTTP_HOST → REMOTE_ADDR).
- Packaging: example `logrotate.conf` and default `whitelist.conf`.
- Load-time validation: unknown field names are a parse error.
- Tests covering field-matching behaviour.

### Changed

- Default value of `guard.empty_rules_action` is now `block` (fail-closed).
- Request ID generation prefers `/dev/urandom`.

### Security

- Field conditions enable finer-grained rules (e.g. block `exec` only from
  upload directories) without weakening the model. `block_all` via directory
  policies remains the only bypass-resistant mode.
- `max_arg_length` closes a log-flood / DoS vector from multi-megabyte
  arguments.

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