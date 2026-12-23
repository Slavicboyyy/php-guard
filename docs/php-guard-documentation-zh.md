# php-guard — PHP 安全防护扩展

**版本 1.1.2**  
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
6. [规则与白名单格式](#规则与白名单格式)
7. [日志格式](#日志格式)
8. [企业微信通知器](#企业微信通知器)
9. [性能](#性能)
10. [安全注意事项](#安全注意事项)
11. [已知限制](#已知限制)
12. [设计说明](#设计说明)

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

## 支持的 PHP 版本

| 版本范围          | `zend_compile_string` 签名                                 | 说明                     |
|-------------------|------------------------------------------------------------|--------------------------|
| 7.0 – 7.4         | `(zval *, char *)`                                         | 完整支持，ZTS 感知       |
| 8.0 – 8.1         | `(zend_string *, const char *)`                            | 完整支持                 |
| 8.2 – 8.7 (master)| `(zend_string *, const char *, zend_compile_position)`     | 签名相同，无需修改代码   |

扩展已针对 8.6（当前 GA）和来自 shivammathur/php-ubuntu 的 8.7 git master 进行测试。

## 功能特性

- 钩住列出的危险函数和 `eval()`。
- 三种主要运行模式外加显式 `none`/`disabled` 状态。
- 通过 `.user.ini` 实现按目录模式覆盖（`guard.mode` 和 `guard.allow_log_file` 为 `PHP_INI_PERDIR`）。
- 可选的独立允许日志文件。
- 在 BLOCK 事件上可选的有限回溯（5 帧，忽略参数）。
- 规则文件修改后自动重新加载（在 RINIT 中检查 mtime）。
- 通过 `guard_reload()` 手动重新加载。
- 小规则集快速路径；≥ 200 条规则时使用哈希索引。
- ZTS 构建下的规则访问线程安全（互斥锁保护）。
- 额外的进程级互斥锁用于序列化日志写入。
- 稳健的参数提取。
- 正则编译失败时发出警告（规则被忽略）。
- 可选企业微信 Webhook 通知器（支持去重、批量与限流处理）。
- 默认规则路径包含 PHP 版本：`/etc/php-guard/<PHP_VERSION>/rules.conf`。
- 默认日志路径：`/var/log/php-guard.log`。

## 安装

### APT 仓库（推荐）

官方 Debian 包发布到托管在 GitHub Pages 上的签名 APT 仓库。

- **仓库 URL：** https://wieslawgolec.github.io/php-guard-apt
- **签名密钥：** https://wieslawgolec.github.io/php-guard-apt/KEY.gpg
- **包名：** `phpX.Y-guard`（例如 `php8.6-guard`）— 提供虚拟包 `php-guard`
- **支持的 Ubuntu 版本：** 22.04 (`jammy`)、24.04 (`noble`)、26.04 (`resolute`)

包由 `tools/package.sh` 生成（每个 PHP 版本一个二进制包）。没有 `php-guard-common` 包或元包 — 每个包都是自包含的。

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
# 安装与你的 PHP 版本匹配的包（示例为 8.6）
sudo apt-get install php8.6-guard
# 或者，如果虚拟包 php-guard 能正确解析：
# sudo apt-get install php-guard
```

#### 手动安装

```bash
sudo mkdir -p /usr/share/keyrings
curl -fsSL https://wieslawgolec.github.io/php-guard-apt/KEY.gpg \
  | sudo gpg --dearmor -o /usr/share/keyrings/php-guard.gpg
sudo chmod 0644 /usr/share/keyrings/php-guard.gpg

echo "deb [signed-by=/usr/share/keyrings/php-guard.gpg arch=$(dpkg --print-architecture)] https://wieslawgolec.github.io/php-guard-apt noble main" \
  | sudo tee /etc/apt/sources.list.d/php-guard.list > /dev/null

sudo apt-get update
sudo apt-get install php8.6-guard   # 根据需要调整版本
```

检测代号：

```bash
. /etc/os-release && echo "$VERSION_CODENAME"
```

验证：

```bash
apt-cache policy php8.6-guard
```

**包安装的内容**（来自 `tools/package.sh`）：

- `guard.so` 到 PHP 扩展目录
- `guard.ini`（`extension=guard.so`）到 `/etc/php/<版本>/mods-available/`
- 示例 `rules.conf` 到 `/etc/php-guard/<版本>/rules.conf`
- postinst 通过 `phpenmod` 为所有 SAPI 启用模块
- prerm 通过 `phpdismod` 禁用它

安装后重启 PHP-FPM 或 Web 服务器。

### 从源码构建

依赖：

- 每个目标 PHP 版本的 `phpize` + `php-config` + 头文件
- 支持范围：7.0 – 8.7

Ubuntu 示例：

```bash
sudo apt install php-dev
sudo add-apt-repository ppa:ondrej/php
sudo apt install php8.1-dev php8.3-dev php8.5-dev php8.6-dev
sudo add-apt-repository ppa:shivammathur/php
sudo apt install php8.7-dev
```

#### 快速单版本构建

```bash
phpize
./configure --enable-guard
make -j"$(nproc)"
sudo make install
```

#### 多版本构建

```bash
chmod +x build.sh
./build.sh
./build.sh 8.1 8.6
```

```bash
sudo cp build/php8.6/modules/guard.so "$(php-config8.6 --extension-dir)/"
echo "extension=guard.so" | sudo tee /etc/php/8.6/mods-available/guard.ini
sudo phpenmod -v 8.6 guard
```

也可以使用 `Makefile` 中的目标。

## 配置

### php.ini（系统级）

```ini
extension=guard.so

guard.log_file=/var/log/php-guard.log
guard.rules_file=/etc/php-guard/8.6/rules.conf
guard.whitelist_file=
guard.allow_log_file=
guard.mode=log
guard.backtrace=0
```

`guard.mode` 和 `guard.allow_log_file` 为 `PHP_INI_PERDIR`。其余设置为 `PHP_INI_SYSTEM`。

### .user.ini 示例

```ini
; /var/www/html/upload/.user.ini
guard.mode=block_all

; /var/www/html/app/.user.ini
guard.mode=block_pattern
guard.allow_log_file=/var/log/php-guard-allow-app.log
```

## 规则与白名单格式

两个文件使用相同格式：每行一条规则，`函数名<TAB|空格>模式`。

- 空行和以 `#` 开头的行会被忽略。
- 模式 `*` 或空模式匹配所有内容（通配符）。
- 模式为 POSIX 扩展正则表达式（`REG_EXTENDED | REG_NOSUB`）。
- 如果 `regcomp` 失败，该规则会被忽略并输出警告。

`rules.conf` 示例：

```
exec        (.*)(;|\||&&|\$\(|`)(.*)
system      (.*)(;|\||&&|\$\(|`)(.*)
eval        (base64_decode|eval|system|exec|passthru)
shell_exec  .*
```

白名单条目优先于黑名单匹配。

## 日志格式

```
[2026-12-23 16:00:00] | 12345 | 12345-1703250000123456 | 192.168.1.100 | example.com | /index.php | GET | Mozilla/5.0 | exec | ls \| grep foo | /var/www/app.php:42 | BLOCK	(.*)(;|\||&&|\$\(|`)(.*)	@index.php:12 >> handle@/var/www/app.php:38 >> exec@/var/www/app.php:42
```

共 12 个以 `|` 分隔的字段；最后一个字段包含三个以制表符分隔的值：`action`、`rule`、`backtrace`。

## 企业微信通知器

参见 `guard-notifier.py` 和 `notifier.env.example`。

主要行为：

- 必需：`WECOM_URL_BLOCK`
- 可选：`WECOM_URL_ALLOW`（可带函数过滤）和 `WECOM_URL_LOG`
- 去重窗口（默认 300 秒）
- 批量发送（15 秒 / 30 事件）
- 限流保护（遇到 errcode 45009 时休眠 60 秒）
- 内容截断以保持在企业微信 4096 字节限制以内
- 内部队列有界（10 000）

## 性能

| 操作                          | 大约开销          | 说明 |
|-------------------------------|-------------------|------|
| 无钩子调用的请求              | ~0                | 不进入钩子 |
| 允许的调用（仅日志）          | 10–20 µs          | 主日志写入 |
| 阻止的调用 + 回溯             | 30–60 µs          | 仅当 `backtrace=1` |
| 规则检查（< 200 条）          | 1–5 µs            | 线性扫描 |
| 规则检查（≥ 200 条）          | ~1 µs + k×regexec | 哈希查找 |

从 PHP 7.0 到 8.7 开销基本相同。

## 安全注意事项

- 扩展运行在 PHP 进程内部，可以看到所有被钩函数的参数。
- 日志文件可能包含敏感数据，请限制文件权限。
- `block_all` 是最强模式，适合不受信任的上传目录。
- 正则规则基于参数的字符串表示进行匹配，属于纵深防御，不能替代完整沙箱。
- 企业微信通知器会将日志片段发送到外部服务，请使用专用 Webhook。
- ZTS 构建下规则数据已受互斥锁保护；日志写入使用额外互斥锁 + 文件锁。

## 已知限制

- 仅钩住列出的函数和 `eval()`。其他危险 API 未被覆盖。
- 参数提取使用字符串转换，复杂对象会被转换为字符串。
- 正则编译失败的规则会被忽略（仅发出警告）。
- **重载行为**：每次请求在 RINIT 中检查 `rules_file` 和 `whitelist_file` 的 mtime。若文件被重写但 mtime 不变，则不会触发重载。需要立即生效时请调用 `guard_reload()` 或重启工作进程。
- 回溯限制为 5 帧且忽略参数。
- **日志写入路径**：每个事件都执行 `fopen` + `flock` + `fprintf` + `fclose`（在进程互斥锁下）。跨进程安全，但在钩子调用 QPS 极高时可能成为瓶颈。
- **request_id**：生成为 `pid-纳秒-计数器` 形式，同一进程内并发请求基本不会碰撞。
- **通知器边界情况**：内部队列有界（10 000）。队列满时事件会被丢弃。

## 设计说明

- 白名单优先于黑名单。
- 仅当规则数达到 200 时才构建哈希表。
- `request_id` 在 RINIT 中生成为 `pid-纳秒-计数器`，在 RSHUTDOWN 中释放。
- 参数和规则中的特殊字符在记录前会被转义。
- ZTS 互斥锁保护所有规则表的修改与查找。
- 额外的始终可用互斥锁序列化进程内的日志写入。
- 模块注册为 `"guard"`。

---

完整实现请参见仓库中的 `guard.c`、`config.m4`、`build.sh`、`Makefile`、`tools/package.sh`、`packaging/` 以及 `guard-notifier.py`。

APT 仓库与签名密钥来源：https://github.com/wieslawgolec/php-guard-apt
