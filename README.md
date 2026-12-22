# phpguard

**phpguard** is a PHP extension that hooks a set of dangerous functions and `eval()`, logs every call, and can optionally block them according to configurable POSIX Extended Regular Expression rules.  
It supports PHP 7.0 through 8.7 (including the current git master).

## Features

- Hooks dangerous functions: `exec`, `system`, `shell_exec`, `passthru`, `proc_open`, `popen`, `pcntl_exec`, `putenv`, `dl`, `assert`, and `eval()`.
- Three operating modes: `log` (log only), `block_all` (block every hooked call), and `block_pattern` (block calls whose arguments match a rule, with optional whitelist override).
- Per-directory mode override via `.user.ini`.
- Separate allow-log file (optional).
- Automatic rules reload when the rules or whitelist file changes.
- Manual reload via `phpguard_reload()`.
- Thread-safe rule access on ZTS builds.
- Optional WeCom (WeChat Work) webhook notifier with deduplication, batching, and rate-limit handling.

## Supported PHP Versions

PHP 7.0 through 8.7 (including the current git master). The extension is regularly tested against PHP 8.6 (GA) and 8.7 (git master).

## Documentation

Complete documentation is available in three languages.  
Choose the one that suits you:

- [English documentation](docs/phpguard-documentation-en.md)
- [Polish documentation](docs/phpguard-documentation-pl.md)
- [Chinese documentation](docs/phpguard-documentation-zh.md)

The documentation covers:

- Configuration directives (`php.ini` and `.user.ini`)
- Rules and whitelist file format
- Log format
- Building and installing (single-version and multi-version)
- Debian packaging templates
- Performance considerations
- Security notes and known limitations
- WeCom notifier setup

## Quick Start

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
sudo cp build/php8.6/modules/phpguard.so "$(php-config8.6 --extension-dir)/"
```
3. **Enable the extension** by adding the following line to the relevant php.ini:
```ini
extension=phpguard.so
```
4. **Configure** `phpguard.mode` and the rule/whitelist file paths as needed.
For full configuration examples and explanations, see the documentation linked above.

## Repository Contents
* `phpguard.c` – main C extension source
* `config.m4` – Autotools configuration
* `build.sh` – multi-version build script
* `phpguard-notifier.py` – WeCom notifier daemon
* `notifier.env.example` – example environment file for the notifier
* `docs/` – detailed documentation in English, Polish, and Chinese
* `debian/` – Debian packaging templates

## License

This project is licensed under the **MIT License**.
See the [LICENSE](LICENSE) file for the full text.
   
