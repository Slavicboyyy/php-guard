# phpguard — PHP 安全防护扩展

**版本 1.1.1**  
**作者：** Wieslaw Golec (wieslawgolec@crazysales.com.au)

phpguard 是一个 PHP 扩展，用于钩住一组危险函数和 `eval()`，记录每次调用，并可按配置的 POSIX 扩展正则表达式规则选择性地阻止这些调用。支持 PHP 7.0 至 8.7（含当前 git master）。

## 目录

1. [概述](#概述)
2. [支持的 PHP 版本](#支持的-php-版本)
3. [功能特性](#功能特性)
4. [源代码](#源代码)
5. [配置](#配置)
6. [规则与白名单格式](#规则与白名单格式)
7. [日志格式](#日志格式)
8. [企业微信通知器](#企业微信通知器)
9. [编译与安装](#编译与安装)
10. [Debian 打包](#debian-打包)
11. [性能](#性能)
12. [安全注意事项](#安全注意事项)
13. [已知限制](#已知限制)
14. [设计说明](#设计说明)

## 概述

phpguard 拦截以下内部函数：

- `exec`、`system`、`shell_exec`、`passthru`
- `proc_open`、`popen`、`pcntl_exec`
- `putenv`、`dl`、`assert`
- `eval()`（通过 `zend_compile_string` 钩子）

每次调用都会记录详细日志。根据配置的模式可以：

- **log** — 仅记录调用
- **block_all** — 阻止所有被钩住的函数
- **block_pattern** — 仅阻止参数匹配规则的调用（支持白名单覆盖）

## 支持的 PHP 版本

| 版本范围          | `zend_compile_string` 签名                     | 说明                     |
|-------------------|------------------------------------------------|--------------------------|
| 7.0 – 7.4         | `(zval *, char *)`                             | 完整支持，ZTS 感知       |
| 8.0 – 8.1         | `(zend_string *, const char *)`                | 完整支持                 |
| 8.2 – 8.7 (master)| `(zend_string *, const char *, zend_compile_position)` | 签名相同，无需修改代码   |

扩展已针对 8.6（当前 GA）和来自 shivammathur/php-ubuntu 的 8.7 git master 进行测试。

## 功能特性

- 通过 `.user.ini` 实现按目录模式覆盖（`PHP_INI_PERDIR`）
- 可选的独立允许日志文件
- 在 BLOCK 事件上可选的有限回溯
- 规则文件修改后自动重新加载（在 RINIT 中检查）
- 通过 `phpguard_reload()` 手动重新加载
- 小规则集快速路径；≥ 200 条规则时使用哈希索引
- ZTS 构建下的规则访问线程安全（互斥锁保护）
- 使用 `ZEND_NUM_ARGS()` + `zend_get_parameters_array_ex` 进行稳健的参数提取
- 正则编译失败时发出警告（规则被忽略）
- 企业微信 Webhook 通知器（支持去重、批量与限流处理）

## 源代码

所有源代码以配套文件形式提供：

| 文件 | 说明 |
|------|------|
| [code/phpguard.c](code/phpguard.c) | 完整 C 扩展源码（v1.1.0） |
| [code/config.m4](code/config.m4) | Autotools 配置 |
| [code/phpguard-notifier.py](code/phpguard-notifier.py) | 企业微信通知守护进程 |
| [code/build.sh](code/build.sh) | 多版本构建脚本 |
| [code/Makefile](code/Makefile) | 替代多版本 Makefile |
| [code/notifier.env.example](code/notifier.env.example) | 通知器环境文件示例 |
| [code/debian/](code/debian/) | Debian 打包模板 |

## 配置

### php.ini（系统级）

```ini
extension=phpguard.so
phpguard.log_file=/var/log/phpguard.log
phpguard.rules_file=/etc/phpguard/rules.conf
phpguard.whitelist_file=
phpguard.allow_log_file=
phpguard.mode=log
phpguard.backtrace=0
```

### .user.ini 示例

```ini
; /var/www/html/upload/.user.ini
phpguard.mode=block_all

; /var/www/html/app/.user.ini
phpguard.mode=block_pattern
phpguard.allow_log_file=/var/log/phpguard-allow-app.log
```

`mode` 和 `allow_log_file` 为 `PHP_INI_PERDIR`。其余设置为 `PHP_INI_SYSTEM`。

## 规则与白名单格式

两个文件使用相同格式：每行一条规则，`函数名<TAB|空格>模式`。

- 空行和以 `#` 开头的行会被忽略。
- 模式 `*` 或空模式匹配所有内容（通配符）。
- 模式为 POSIX 扩展正则表达式（`REG_EXTENDED | REG_NOSUB`）。
- 如果 `regcomp` 失败，该规则会被忽略并输出警告（可见于 PHP 错误日志）。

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
[2026-12-22 12:00:00] | 12345 | 12345-1703250000123456 | 192.168.1.100 | example.com | /index.php | GET | Mozilla/5.0 | exec | ls \| grep foo | /var/www/app.php:42 | BLOCK	(.*)(;|\||&&|\$\(|`)(.*)	@index.php:12 >> handle@/var/www/app.php:38 >> exec@/var/www/app.php:42
```

共 12 个以 `|` 分隔的字段；最后一个字段包含三个以制表符分隔的值：`action`、`rule`、`backtrace`。

## 企业微信通知器

参见 [code/phpguard-notifier.py](code/phpguard-notifier.py) 和 [code/notifier.env.example](code/notifier.env.example)。

主要行为：

- 必需：`WECOM_URL_BLOCK`
- 可选：`WECOM_URL_ALLOW`（可带函数过滤）和 `WECOM_URL_LOG`
- 去重窗口（默认 300 秒）
- 批量发送（15 秒 / 30 事件）
- 限流保护（遇到 errcode 45009 时休眠 60 秒）
- 内容截断以保持在企业微信 4096 字节限制以内

## 编译与安装

### 依赖

- 需要为每个目标 PHP 版本提供 `phpize` + `php-config` + 头文件
- 支持范围：7.0 – 8.7

Ubuntu 示例：

```bash
sudo apt install php-dev
# 或多版本
sudo add-apt-repository ppa:ondrej/php
sudo apt install php8.1-dev php8.3-dev php8.5-dev php8.6-dev
# 8.7（git master）
sudo add-apt-repository ppa:shivammathur/php
sudo apt install php8.7-dev
```

### 快速单版本构建

```bash
phpize
./configure --enable-phpguard
make -j"$(nproc)"
sudo make install
```

### 多版本构建

```bash
chmod +x code/build.sh
./code/build.sh              # 所有检测到的版本
./code/build.sh 8.1 8.6      # 指定版本
```

构建完成后将 `.so` 复制到对应扩展目录并重启 PHP。

## Debian 打包

模板位于 [code/debian/](code/debian/)。推荐为每个 PHP 版本单独打包（`phpguard8.6`、`phpguard8.1` 等）。

## 性能

| 操作                          | 大约开销          | 说明 |
|-------------------------------|-------------------|------|
| 无钩子调用的请求              | 0                 | 不进入钩子 |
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
- ZTS 构建下规则数据已受互斥锁保护，但日志写入路径本身仅依赖文件锁。

## 已知限制

- 仅钩住列出的函数和 `eval()`。其他危险 API 未被覆盖。
- 参数提取使用 `zval_get_string`，复杂对象会被转换为字符串。
- 正则编译失败的规则会被忽略（仅发出警告）。
- **重载行为**：每次请求在 RINIT 中检查 `rules_file` 和 `whitelist_file` 的 mtime。若文件被重写但 mtime 不变，则不会触发重载。需要立即生效时请调用 `phpguard_reload()` 或重启工作进程。
- 回溯限制为 5 帧且忽略参数。
- **日志写入路径**：每个事件都执行 `fopen` + `flock` + `fprintf` + `fclose`。跨进程安全，但在钩子调用 QPS 极高时可能成为瓶颈。写入本身没有进程内互斥锁。
- **request_id**：现生成为 `pid-纳秒-计数器` 形式，同一进程内并发请求基本不会碰撞。
- **通知器边界情况**：内部队列有界（10 000）。队列满时事件会被丢弃，并向 stderr 输出限流警告（`[notifier] queue full — dropped N event(s) so far`）。持续过载时仍可能丢失事件。

## 设计说明

- 白名单优先于黑名单。
- 仅当规则数达到 200 时才构建哈希表。
- `request_id` 在 RINIT 中生成为 `pid-纳秒-计数器`，在 RSHUTDOWN 中释放。
- 参数和规则中的特殊字符在记录前会被转义。
- 转义后的 `zend_string` 必须在 `fprintf` **之后**释放。
- v1.1.0 将参数提取改为标准的 `ZEND_NUM_ARGS()` + `zend_get_parameters_array_ex` 路径，以提升 PHP 7.0–8.7 兼容性。
- ZTS 互斥锁保护所有规则表的修改与查找。

---

完整实现请参见上述配套源文件。
