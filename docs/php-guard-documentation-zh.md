# php-guard — PHP 安全防护扩展

**版本 0.0.1-alpha**（首个版本）  
**作者：** Wieslaw Golec (wieslawgolec@crazysales.com.au)  
**仓库：** https://github.com/wieslawgolec/php-guard  
**APT 仓库：** https://github.com/wieslawgolec/php-guard-apt  
**许可证：** MIT

**php-guard** 是一个 PHP 扩展，用于钩住一组危险函数和 `eval()`，记录每次调用，并可按配置的 POSIX 扩展正则表达式规则选择性地阻止这些调用。

支持 PHP 7.0 至 8.7（含当前 git master）。

## 目录

1. [概述](#概述)
2. [支持的 PHP 版本](#支持的-php-版本)
3. [功能特性](#功能特性)
4. [安装](#安装)
   - [APT 仓库（推荐）](#apt-仓库推荐)
   - [从源码构建](#从源码构建)
5. [配置](#配置)
6. [目录策略](#目录策略)
7. [规则与白名单格式](#规则与白名单格式)
8. [日志格式](#日志格式)
9. [企业微信通知器](#企业微信通知器)
10. [性能](#性能)
11. [安全注意事项](#安全注意事项)
12. [已知限制](#已知限制)
13. [设计说明](#设计说明)

## 概述

php-guard 拦截以下内部函数：

- `exec`、`system`、`shell_exec`、`passthru`
- `proc_open`、`popen`、`pcntl_exec`
- `putenv`、`dl`、`assert`
- `eval()`（通过 `zend_compile_string` 钩子）

每次调用都会记录详细日志。根据配置的模式可以：

- **none** / **disabled** — 扩展有效关闭
- **log** — 仅记录调用
- **block_all** — 阻止所有被钩住的函数
- **block_pattern** — 仅阻止参数匹配规则的调用（支持白名单覆盖）

模块名称为 `guard`。共享对象安装为 `guard.so`。INI 指令以 `guard.` 为前缀。用户空间函数为 `guard_reload()`。

**重要：** 不再通过 `.user.ini` 实现按目录覆盖。改用安全的目录策略系统（参见 [目录策略](#目录策略)）。

## 支持的 PHP 版本

| 版本范围          | `zend_compile_string` 签名                                 | 说明                     |
|-------------------|------------------------------------------------------------|--------------------------|
| 7.0 – 7.4         | `(zval *, char *)`                                         | 完整支持，ZTS 感知       |
| 8.0 – 8.1         | `(zend_string *, const char *)`                            | 完整支持                 |
| 8.2 – 8.7 (master)| `(zend_string *, const char *, zend_compile_position)`     | 签名相同，无需修改代码   |

扩展已针对 8.6（当前 GA）和来自 shivammathur/php-ubuntu 的 8.7 git master 进行测试。

## 功能特性

- 钩住列出的危险函数和 `eval()`。
- 运行模式：`log`、`block_all`、`block_pattern`，外加显式 `none`/`disabled`。
- 安全的目录策略系统（`guard.policy_dir`），用于按路径前缀覆盖模式和允许日志文件。
- 策略文件会验证所有权、组和权限（拒绝 world-writable、错误所有者/组，或位于 DOCUMENT_ROOT 内的文件）。
- 可配置当 `block_pattern` 无可用规则时的行为（`guard.empty_rules_action`：allow / block / log）。
- 可选的独立允许日志文件。
- 在 BLOCK 事件上可选的有限回溯（5 帧，忽略参数）。
- 规则文件修改后自动重新加载（在 RINIT 中检查 mtime）。
- 通过 `guard_reload()` 手动重新加载。
- 小规则集快速路径；≥ 200 条规则时使用哈希索引。
- ZTS 构建下的规则访问线程安全（互斥锁保护）。
- 额外的进程级互斥锁用于序列化日志写入。
- 稳健的参数提取和增强转义（包括空字节）。
- 正则编译失败时发出警告。
- 可选企业微信 Webhook 通知器（支持去重、批量与限流处理）。
- 版本化默认路径：`/etc/php-guard/<major.minor>/...` 和 `/var/log/php-<major.minor>-guard.log`。

## 安装

### APT 仓库（推荐）

官方 Debian 包发布到托管在 GitHub Pages 上的签名 APT 仓库。

- **仓库 URL：** https://wieslawgolec.github.io/php-guard-apt
- **签名密钥：** https://wieslawgolec.github.io/php-guard-apt/KEY.gpg
- **包名：** `phpX.Y-guard`（例如 `php8.6-guard`）— 提供虚拟包 `php-guard`
- **支持的 Ubuntu 版本：** 22.04 (`jammy`)、24.04 (`noble`)、26.04 (`resolute`)

包由 `tools/package.sh` 生成（每个 PHP 版本一个二进制包）。没有 `php-guard-common` 包。

#### 快速安装（一键命令）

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
sudo apt-get install php8.6-guard
```

**包安装的内容**（来自 `tools/package.sh`）：

- `guard.so` 到 PHP 扩展目录
- `guard.ini`（`extension=guard.so`）到 `/etc/php/<版本>/mods-available/`
- 示例 `rules.conf` 到 `/etc/php-guard/<版本>/rules.conf`
- postinst 通过 `phpenmod` 为所有 SAPI 启用模块
- prerm 通过 `phpdismod` 禁用它

安装后重启 PHP-FPM。如需使用策略，请创建策略目录：

```bash
sudo mkdir -p /etc/php-guard/8.6/policy.d
sudo chown root:root /etc/php-guard/8.6/policy.d
sudo chmod 0755 /etc/php-guard/8.6/policy.d
```

### 从源码构建

```bash
phpize
./configure --enable-guard
make -j"$(nproc)"
sudo make install
```

或使用 `build.sh` 进行多版本构建。

## 配置

所有主要设置均为 `PHP_INI_SYSTEM`。

```ini
extension=guard.so

guard.log_file=/var/log/php-8.6-guard.log
guard.rules_file=/etc/php-guard/8.6/rules.conf
guard.whitelist_file=
guard.allow_log_file=
guard.mode=log
guard.backtrace=0
guard.empty_rules_action=allow
guard.policy_dir=/etc/php-guard/8.6/policy.d
guard.policy_owner=root
guard.policy_group=root
```

`guard.empty_rules_action` 控制在 `block_pattern` 模式下无可用规则时的行为：`allow`（默认）、`block` 或 `log`。

## 目录策略

按路径前缀的覆盖通过 `guard.policy_dir`（默认 `/etc/php-guard/<major.minor>/policy.d`）中的 drop-in 文件配置。

每个 `*.conf` 文件为 INI 格式：

```ini
path = /var/www/html/upload
guard.mode = block_all
guard.allow_log_file = /var/log/php-guard-upload-allow.log
```

- `path` 必须是绝对路径（通过 `realpath` 规范化）。
- 匹配规则：最长前缀优先。
- 仅接受属于 `guard.policy_owner` / `guard.policy_group`（默认 root）的文件。
- 拒绝 world-writable 文件。
- 策略文件或策略目录不得位于 `DOCUMENT_ROOT` 内。

示例：

```bash
sudo tee /etc/php-guard/8.6/policy.d/10-upload.conf <<EOF
path = /var/www/html/upload
guard.mode = block_all
EOF
sudo chown root:root /etc/php-guard/8.6/policy.d/10-upload.conf
sudo chmod 0640 /etc/php-guard/8.6/policy.d/10-upload.conf
```

策略在 MINIT 时加载。更改后请重启 PHP-FPM。

## 规则与白名单格式

两个文件使用相同格式：每行一条规则，`函数名<TAB|空格>模式`。

- 空行和以 `#` 开头的行会被忽略。
- 模式 `*` 或空模式匹配所有内容。
- 模式为 POSIX 扩展正则表达式。
- 如果 `regcomp` 失败，该规则会被忽略并输出警告。

示例：

```
exec        (.*)(;|\||&&|\$\(|`)(.*)
system      (.*)(;|\||&&|\$\(|`)(.*)
eval        (base64_decode|eval|system|exec|passthru)
shell_exec  .*
```

白名单条目优先于黑名单匹配。

## 日志格式

```
[2026-12-24 14:00:00] | 12345 | 12345-1703250000123456 | 192.168.1.100 | example.com | /index.php | GET | Mozilla/5.0 | exec | ls \| grep foo | /var/www/app.php:42 | BLOCK	(.*)(;|\||&&|\$\(|`)(.*)	@index.php:12 >> handle@/var/www/app.php:38 >> exec@/var/www/app.php:42
```

共 12 个以 `|` 分隔的字段；最后一个字段包含三个以制表符分隔的值：`action`、`rule`、`backtrace`。

## 企业微信通知器

参见 `guard-notifier.py` 和 `notifier.env.example`。

## 性能

从 PHP 7.0 到 8.7 开销基本相同。日志写入受进程互斥锁 + 文件锁保护。

## 安全注意事项

- 扩展运行在 PHP 进程内部，可以看到所有被钩函数的参数。
- 日志文件可能包含敏感数据，请限制文件权限。
- `block_all` 是最强模式，适合（通过策略文件）用于不受信任的上传目录。
- 正则规则基于参数的字符串表示进行匹配，属于纵深防御。
- 目录策略故意受到限制（所有权、组、权限、位于 DOCUMENT_ROOT 之外），以防止不受信任的用户削弱保护。
- 企业微信通知器会将日志片段发送到外部服务，请使用专用 Webhook。

## 已知限制

- 仅钩住列出的函数和 `eval()`。
- 参数提取使用字符串转换。
- 正则编译失败的规则会被忽略（仅发出警告）。
- 自动重载在 RINIT 中检查规则/白名单的 mtime。策略仅在 MINIT 时加载。
- 回溯限制为 5 帧且忽略参数。
- `request_id` 生成为 `pid-纳秒-计数器` 形式。

## 设计说明

- 白名单优先于黑名单。
- 仅当规则数达到 200 时才构建哈希表。
- 目录策略在 `realpath` 规范化后使用最长前缀匹配。
- 所有者/组解析错误时策略加载以失败关闭（fail-closed）方式处理。
- 模块注册为 `"guard"`。

---

完整实现请参见仓库中的 `guard.c`、`config.m4`、`build.sh`、`Makefile`、`tools/package.sh`、`packaging/` 以及 `guard-notifier.py`。

APT 仓库与签名密钥来源：https://github.com/wieslawgolec/php-guard-apt
