# php-guard — Moduł ochronny PHP

**Wersja 0.0.2-alpha**
**Autor:** Wieslaw Golec (wieslawgolec@crazysales.com.au)  
**Repozytorium:** https://github.com/wieslawgolec/php-guard  
**Repozytorium APT:** https://github.com/wieslawgolec/php-guard-apt  
**Licencja:** MIT

**php-guard** to rozszerzenie PHP, które przechwytuje zestaw niebezpiecznych funkcji oraz `eval()`, loguje każde wywołanie i opcjonalnie blokuje je według reguł opartych na POSIX Extended Regular Expressions.

Wspiera PHP 7.0–8.7 (włącznie z bieżącym git master).

## Spis treści

1. [Przegląd](#przegląd)
2. [Wspierane wersje PHP](#wspierane-wersje-php)
3. [Funkcjonalności](#funkcjonalności)
4. [Instalacja](#instalacja)
5. [Konfiguracja](#konfiguracja)
6. [Polityki katalogów](#polityki-katalogów)
7. [Format reguł i whitelisty](#format-reguł-i-whitelisty)
8. [Format logu](#format-logu)
9. [Notifier WeCom](#notifier-wecom)
10. [Wydajność](#wydajność)
11. [Uwagi dotyczące bezpieczeństwa](#uwagi-dotyczące-bezpieczeństwa)
12. [Znane ograniczenia](#znane-ograniczenia)
13. [Notatki projektowe](#notatki-projektowe)

## Przegląd

php-guard przechwytuje następujące funkcje wewnętrzne:

- `exec`, `system`, `shell_exec`, `passthru`
- `proc_open`, `popen`, `pcntl_exec`
- `putenv`, `dl`, `assert`
- `eval()` (poprzez hook `zend_compile_string`)

Każde wywołanie jest logowane. W zależności od trybu (i ewentualnej polityki katalogu) moduł może:

- **none** / **disabled** — rozszerzenie jest efektywnie wyłączone
- **log** — tylko rejestrować wywołanie
- **block_all** — blokować wszystkie podpięte funkcje (bezwarunkowo, przed regexem)
- **block_pattern** — blokować tylko wywołania pasujące do reguły (z możliwością nadpisania przez whitelistę)

Nazwa modułu to `guard`. Plik `.so` jest instalowany jako `guard.so`. Dyrektywy INI mają prefiks `guard.`. Funkcja użytkownika to `guard_reload()` (domyślnie wyłączona).

## Wspierane wersje PHP

| Zakres wersji     | Sygnatura `zend_compile_string`                          | Uwagi                                      |
|-------------------|----------------------------------------------------------|--------------------------------------------|
| 7.0 – 7.4         | `(zval *, char *)`                                       | Pełne wsparcie, świadomy ZTS               |
| 8.0 – 8.1         | `(zend_string *, const char *)`                          | Pełne wsparcie                             |
| 8.2 – 8.7 (master)| `(zend_string *, const char *, zend_compile_position)`   | Identyczna sygnatura; bez zmian w kodzie   |

Rozszerzenie jest regularnie testowane na PHP 8.6 (GA) oraz 8.7 z git master.

## Funkcjonalności

- Hookowanie wymienionych niebezpiecznych funkcji i `eval()`.
- Trzy główne tryby plus stan `none`/`disabled`.
- Polityki katalogów przez `policy.d/` (pliki INI nadpisujące tryb i allow-log per prefiks ścieżki; wygrywa najdłuższe dopasowanie).
- Rozszerzona składnia reguł/whitelisty: opcjonalne warunki `field=pattern` (`file`, `backtrace_file`, `header`, `header.<Name>`, `user_agent`), glob wildcards i wartości w cudzysłowach; warunki AND; klasyczne reguły dwutokenowe w pełni obsługiwane.
- **Dopasowanie shell-normalizowane**: dla funkcji procesowych (`exec`, `system`, `shell_exec`, `passthru`, `proc_open`, `popen`, `pcntl_exec`) reguły są dodatkowo ewaluowane wobec znormalizowanej kopii argumentów (usuwanie cudzysłowów, dekodowanie `\x`/ósemkowe i ANSI-C `$'…'`, rozwinięcie `${IFS}`/`$IFS` do spacji, zwijanie niecudzysłowowych znaków nowej linii/tabulacji).
- **Ograniczone renderowanie tablic**: argumenty tablicowe renderowane są jako `[elem1 elem2 …]` (stringi/inty inline, do 8 elementów, głębokość 1), dzięki czemu `proc_open(['/bin/sh','-c',$cmd])` i argv `pcntl_exec` są widoczne dla reguł.
- Limit linii logu na żądanie (`guard.max_log_lines_per_request`, domyślnie 1000); po przekroczeniu limitu emitowana jest jedna linia `TRUNCATED`, dalsze wywołania nie są logowane.
- Limit rozmiaru pliku logu (`guard.max_log_size`, domyślnie 104857600 = 100 MiB); zapisy są pomijane, emitowane jest jedno ostrzeżenie do czasu rotacji pliku.
- Limit długości argumentów (`guard.max_arg_length`, domyślnie 65536 = 64 KiB): ogranicza string używany do dopasowania regex i logowania; w trybach blokujących przechwycony zbyt długi argument jest blokowany syntetyczną regułą `(oversize_args)` (fail closed), a logowane przechwycenia są ucinane z jawnym znacznikiem ` ...[guard:TRUNCATED]`.
- Kontekst CLI w liniach logu (`[cli:user=…,script=…,parent=…]`) dla SAPI `cli`/`phpdbg` gdy `guard.backtrace=1`.
- `guard_reload()` zablokowane za `guard.allow_runtime_reload` (domyślnie `0`).
- Ostrzeżenia startowe gdy `ffi.enable=true`, gdy załadowane są `imap` / `mailparse` (niepokryte powierzchnie ataku — patrz Znane ograniczenia), oraz o powierzchni wstrzyknięcia argumentów sendmail przez 5. parametr `mail()`.
- `guard.empty_rules_action` (`allow` / `block` / `log`) kontroluje zachowanie przy braku użytecznych reguł (**domyślnie `block`** — fail-closed).
- Opcjonalny osobny plik logów ALLOW.
- Automatyczne przeładowanie reguł przy zmianie mtime pliku (sprawdzane w RINIT).
- Hardened loading plików reguł, whitelisty i polityk: `O_NOFOLLOW`, właściciel/grupa sprawdzane względem `guard.policy_owner` / `guard.policy_group`, odmowa world-writable i nieregularnych plików, limit 4 MiB.
- Szybka ścieżka dla małych zbiorów reguł; indeks haszowy od 200 reguł.
- Bezpieczny dostęp do reguł w buildach ZTS (chroniony muteksem).
- Dodatkowy muteks procesowy do serializacji zapisów logów.
- Ulepszone escapowanie (`\n`, `\r`, `\t`, `\\`, `|`, `\0`, `<`, `>`, `?`).
- Ostrzeżenie przy nieudanej kompilacji regexu (reguła jest ignorowana).
- Opcjonalny notifier WeCom z deduplikacją, batchowaniem, obsługą rate-limitu, etykietą źródła (`src: …`), redakcją sekretów (exfil guard) i allowlistą hostów webhooków.
- Domyślna ścieżka reguł: `/etc/php-guard/<PHP_MAJOR.MINOR>/rules.conf`
- Domyślna ścieżka whitelisty: `/etc/php-guard/<PHP_MAJOR.MINOR>/whitelist.conf`
- Domyślny katalog polityk: `/etc/php-guard/<PHP_MAJOR.MINOR>/policy.d`
- Domyślny log: `/var/log/php-<PHP_MAJOR.MINOR>-guard.log`

## Instalacja

### Repozytorium APT (zalecane)

- **URL:** https://wieslawgolec.github.io/php-guard-apt
- **Klucz:** https://wieslawgolec.github.io/php-guard-apt/KEY.gpg
- **Nazwa paczki:** `phpX.Y-guard` (np. `php8.6-guard`) — zapewnia wirtualną `php-guard`
- Wspierane Ubuntu: 22.04 (`jammy`), 24.04 (`noble`), 26.04 (`resolute`)

Paczki generowane przez `tools/package.sh` (jedna paczka binarna na wersję PHP). Brak `php-guard-common`.

#### Szybka instalacja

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

Po instalacji zrestartuj PHP-FPM. Dla polityk katalogów:

```bash
sudo mkdir -p /etc/php-guard/8.6/policy.d
sudo chown root:root /etc/php-guard/8.6/policy.d
sudo chmod 0755 /etc/php-guard/8.6/policy.d
```

**Co instaluje paczka:**

- `guard.so` w katalogu rozszerzeń PHP
- `guard.ini` (`extension=guard.so`) w `/etc/php/<wersja>/mods-available/`
- Przykładowy `rules.conf` w `/etc/php-guard/<wersja>/rules.conf`
- Domyślny `whitelist.conf` w `/etc/php-guard/<wersja>/whitelist.conf` (bez aktywnych wpisów — fail-closed)
- Snippet logrotate w `/etc/logrotate.d/php<wersja>-guard` (codziennie, zachowaj 14, kompresja; odkomentuj hook `postrotate`, jeśli używasz PHP-FPM)
- postinst włącza moduł dla wszystkich SAPI przez `phpenmod`
- prerm wyłącza go przez `phpdismod`

Domyślny tryb `log` jest bezpieczny. Dla produkcji z `block_pattern` domyślne `guard.empty_rules_action=block` jest już fail-closed. Zobacz [Uwagi dotyczące bezpieczeństwa](#uwagi-dotyczące-bezpieczeństwa).

### Budowanie ze źródeł

```bash
phpize
./configure --enable-guard
make -j"$(nproc)"
sudo make install
```

Lub użyj `build.sh`. Zainstaluj `guard.so` i włącz przez `phpenmod`.

## Konfiguracja

### php.ini

```ini
extension=guard.so

guard.log_file=/var/log/php-8.6-guard.log
guard.rules_file=/etc/php-guard/8.6/rules.conf
guard.whitelist_file=/etc/php-guard/8.6/whitelist.conf
guard.allow_log_file=
guard.policy_dir=/etc/php-guard/8.6/policy.d
guard.policy_owner=root
guard.policy_group=root
guard.mode=log
guard.backtrace=0
guard.empty_rules_action=block
guard.allow_runtime_reload=0
guard.max_log_lines_per_request=1000
guard.max_log_size=104857600
guard.max_arg_length=65536
```

Wszystkie ustawienia są `PHP_INI_SYSTEM`. Nadpisania per katalog realizowane przez polityki.

Domyślne wartości:

- `guard.log_file` → `/var/log/php-<PHP_MAJOR.MINOR>-guard.log`
- `guard.rules_file` → `/etc/php-guard/<PHP_MAJOR.MINOR>/rules.conf`
- `guard.whitelist_file` → `/etc/php-guard/<PHP_MAJOR.MINOR>/whitelist.conf`
- `guard.policy_dir` → `/etc/php-guard/<PHP_MAJOR.MINOR>/policy.d`
- `guard.policy_owner` / `guard.policy_group` → `root`
- `guard.mode` → `log`
- `guard.backtrace` → `0`
- `guard.empty_rules_action` → `block`
- `guard.allow_runtime_reload` → `0` (wyłączone)
- `guard.max_log_lines_per_request` → `1000`
- `guard.max_log_size` → `104857600` (100 MiB)
- `guard.max_arg_length` → `65536` (64 KiB)

`guard.empty_rules_action` kontroluje, co się dzieje w trybie `block_pattern`, gdy nie załadowano użytecznych reguł (**domyślnie `block`** — fail-closed):

| Wartość | Zachowanie                                   | Zalecane dla                                            |
|---------|----------------------------------------------|---------------------------------------------------------|
| `allow` | Zezwól na wywołanie (legacy; już nie domyślne) | Tylko zgodność z oryginalnym zachowaniem                |
| `block` | Zablokuj z regułą `(no_rules)`               | **Domyślne; produkcja** dla wdrożeń `block_pattern`    |
| `log`   | Zaloguj z regułą `(no_rules)` i zezwól       | Wdrożenie etapowe — obserwacja częstości pustych reguł  |

`guard.allow_runtime_reload` — jeśli `1`, `guard_reload()` przeładowuje reguły. Domyślnie `0` (ostrzeżenie + `false`). Zostaw wyłączone — plik reguł jest częścią trusted computing base.

`guard.max_log_lines_per_request` — ogranicza liczbę linii logu na żądanie. Po limicie jedna linia `TRUNCATED`, dalsze wywołania nie logowane. `0` wyłącza limit.

`guard.max_log_size` — pomija zapisy gdy plik przekroczy rozmiar (jedno ostrzeżenie). Rozszerzenie nie rotuje logów.

`guard.max_arg_length` — twardy limit (domyślnie 65536 = 64 KiB, `0` wyłącza) na string używany do dopasowania regex i logowania per wywołanie hooka. Bez niego pojedyncze wywołanie `exec()`/`eval()` z argumentem wielomegabajtowym (ograniczonym tylko przez `post_max_size` / `memory_limit`) byłoby w całości przechwycone, escapowane, skanowane regexem i zapisane jako jedna ogromna linia: amplifikacja pamięci/CPU i wektor zapełnienia dysku jednym żądaniem. Po przekroczeniu limitu:

- logowane przechwycenie jest ucinane do limitu i kończy się jawnym znacznikiem ` ...[guard:TRUNCATED]`, by odróżnić ucięte przechwycenie od pełnego;
- w trybach blokujących wywołanie jest blokowane syntetyczną regułą `(oversize_args)` — przechwycenia poza limitem nie da się wiarygodnie ewaluować, więc fail closed;
- w trybie `log` nic nie jest blokowane; logowane jest tylko ucięte przechwycenie.

## Polityki katalogów

W `guard.policy_dir` (domyślnie `/etc/php-guard/<wersja>/policy.d`). Format INI:

```ini
path=/var/www/uploads
guard.mode=block_all
guard.allow_log_file=/var/log/php-guard-uploads.log
```

- Wygrywa najdłuższy prefiks ścieżki.
- Ładowane tylko przy MINIT (zmiany wymagają przeładowania FPM).
- Sprawdzane uprawnienia właściciela/grupy (`policy_owner`/`policy_group`).
- Katalog polityk nie może leżeć wewnątrz `DOCUMENT_ROOT`.

Zalecany sposób stosowania `block_all` na niezaufanych katalogach.

## Format reguł i whitelisty

Plik reguł i plik whitelisty używają tego samego formatu. Klasyczne reguły dwutokenowe pozostają w pełni kompatybilne wstecz.

### Format klasyczny (nadal obsługiwany)

```
funkcja    wzorzec_argumentów
```

- Puste linie i linie zaczynające się od `#` są ignorowane.
- `wzorzec_argumentów` to POSIX Extended Regular Expression (`REG_EXTENDED | REG_NOSUB`).
- Wzorzec `*` (lub pusty) pasuje do wszystkiego (wildcard dla argumentów).
- Nieudany `regcomp` → ostrzeżenie, reguła ignorowana.

Przykład:

```
exec        (.*)(;|\||&&|\$\(|`)(.*)
system      (.*)(;|\||&&|\$\(|`)(.*)
eval        (base64_decode|eval|system|exec|passthru)
shell_exec  .*
```

### Format rozszerzony (warunki pól)

Po pierwszych dwóch tokenach mogą pojawić się opcjonalne warunki `field=pattern`. Wszystkie warunki w linii są **AND**.

Gramatyka:

```
funkcja  wzorzec_argumentów  [field=pattern ...]
```

- Pierwszy token: nazwa funkcji lub `*` (glob).
- Drugi token: wzorzec argumentów (POSIX ERE) lub `*` aby pominąć sprawdzenie argumentów.
- Pozostałe tokeny: opcjonalne warunki.
- Wartość dokładnie `*` jest no-op (warunek ignorowany).
- Pole, które nie jest zapisane, nie jest sprawdzane.
- `*` wewnątrz wartości to glob wildcard (pasuje do dowolnej sekwencji, w tym `/`).
- Wartości mogą być w cudzysłowach (podwójnych lub pojedynczych) aby zachować spacje i znaki specjalne.

Obsługiwane pola:

| Pole               | Znaczenie                                              |
|--------------------|--------------------------------------------------------|
| `file`             | Plik, z którego wykonano wywołanie (najbliższa ramka użytkownika) |
| `backtrace_file`   | Plik z najbliższej ramki backtrace                     |
| `header`           | Cały zserializowany blob nagłówków HTTP                |
| `header.<Name>`    | Konkretny nagłówek (nazwa case-insensitive)            |
| `user_agent`       | Pole User-Agent                                        |

Przykłady:

```
exec  (.*)  file=/var/www/upload/*
system *    backtrace_file=*/eval/*.php
exec  (.*)  header.User-Agent=*curl*  header.X-Requested-With=XMLHttpRequest
exec  *     header=*internal-proxy*
exec  "(.*)(&& |\|\| |;)(.*)"  header.User-Agent="*Mozilla*Windows*"
```

Semantyka dopasowania (dla reguł i whitelisty):

1. Dopasuj nazwę funkcji (chyba że `*`).
2. Dopasuj regex argumentów (chyba że `*`).
3. Dla każdego zapisanego warunku: jeśli wzorzec to dokładnie `*` — zignoruj; jeśli wymagane pole brakuje — brak dopasowania; w przeciwnym razie glob match (`fnmatch` bez `FNM_PATHNAME`).
4. Whitelist nadal ma pierwszeństwo przed regułami blokującymi.

Nieznane nazwy pól to błąd parsowania w czasie ładowania (literówka nie może cicho wyłączyć ograniczenia). Istniejące reguły dwutokenowe ładują się bez zmian.

Dodatkowa walidacja i ostrzeżenia w czasie ładowania:

- Linia z więcej niż 32 tokenami jest odrzucana z ostrzeżeniem w czasie ładowania.
- Niedomknięte cudzysłowy lub zbyt długie tokeny powodują zignorowanie całej linii z ostrzeżeniem.
- Token po warunkach (np. bez cudzysłowów wzorzec ze spacjami) odrzuca linię — zacytuj wzorzec.
- Znana nazwa pola w miejscu wzorca argumentów (np. `exec user_agent=*`) jest odrzucana z podpowiedzią (czy chodziło o `exec * user_agent=*`?).
- **Wpisy whitelisty oparte na kontrolowanych przez klienta warunkach `header.*` / `user_agent` emitują ostrzeżenie w czasie ładowania**: każdy request może sfałszować te nagłówki, więc taka whitelista to z definicji pełny bypass.

Nazwy w warunkach `header.<Name>` są case-insensitive; są normalizowane do małych liter z konwersją `_` na `-` (więc `header.X-Requested-With` dopasowuje zmienną serwerową `HTTP_X_REQUESTED_WITH`). Metaznaki glob w *nazwie* nagłówka są odrzucane (nigdy się nie dopasują).

Wpisy whitelisty nadpisują dopasowania blacklisty dla tej samej funkcji (również gdy obecne są warunki file/header).

### Jak argumenty są stringifikowane i dopasowywane

Reguły dopasowują **stringified** argumenty wywołania hooka:

| Typ argumentu | Reprezentacja          |
|--------------|-------------------------|
| string       | Jego bajty              |
| int          | Cyfry dziesiętne        |
| float        | Dziesiętnie (przez `serialize_precision`) |
| bool         | `true` / `false`        |
| null         | `null`                  |
| array        | Ograniczone podsumowanie: `[elem1 elem2 …]` — stringi/inty inline, do 8 elementów, głębokość 1; głębsze lub puste tablice jako `<array>` |
| object       | `<object>`              |
| reference    | `<reference>`            |

Takie ograniczone renderowanie czyni `proc_open(['/bin/sh','-c',$cmd])` i `pcntl_exec($path, $argv)` widocznymi dla reguł — elementy tablicy są częścią dopasowywanego stringu.

**Przebieg shell-normalizowany.** Dla funkcji procesowych (`exec`, `system`, `shell_exec`, `passthru`, `proc_open`, `popen`, `pcntl_exec`) reguły są ewaluowane dwukrotnie: raz wobec surowych stringified argumentów, raz wobec kopii *shell-normalizowanej*:

- pojedyncze i podwójne cudzysłowy są usuwane (`c'a't /etc/passwd` → `cat /etc/passwd`);
- sekwencje ucieczki `\x` hex, ósemkowe i ANSI-C `$'…'` są dekodowane (`$'ca\x74'` → `cat`);
- `${IFS}` i gołe `$IFS` są rozwijane do spacji (`cat${IFS}/etc/passwd` → `cat /etc/passwd`);
- niecudzysłowowe znaki nowej linii, CR i tabulacje są zwijane do spacji.

Jeśli reguła trafi surową lub znormalizowaną formę, wywołanie jest blokowane. Zamyka to klasyczne obejścia przez cudzysłowy i `${IFS}` dla tych funkcji — pozostaje jednak heurystyką best-effort, nie gwarancją (patrz Uwagi dotyczące bezpieczeństwa).

Cały stringified string argumentów (surowy i znormalizowany) jest ograniczony przez `guard.max_arg_length`.

## Format logu

```
[2026-12-24 15:00:00] | 12345 | 12345-1703250000123456 | 192.168.1.100 | example.com | /index.php | GET | Mozilla/5.0 | exec | ls \| grep foo | /var/www/app.php:42 | BLOCK\t(.*) (;|\||&&|\$\(|`)(.*)\t@index.php:12 >> handle@/var/www/app.php:38 >> exec@/var/www/app.php:42
```

12 pól `|`; ostatnie trzy wartości rozdzielone tabulatorem: `action`, `rule`, `backtrace`.

Escapowane: `\n`, `\r`, `\t`, `\\`, `|`, `\0`, `<`, `>`, `?`.

Wartości specjalne w ostatnim polu:

- `action` to jedno z `BLOCK`, `LOG`, `ALLOW`, `NONE` albo syntetyczne `TRUNCATED` (osiągnięto limit linii na żądanie).
- `rule` może być syntetyczna: `(no_rules)` (pusty ruleset w trybie `block_pattern`) lub `(oversize_args)` (przechwycenie argumentu przekroczyło `guard.max_arg_length` i wywołanie fail-closed).
- Przechwycenie ucięte przez `guard.max_arg_length` kończy się literalnym znacznikiem ` ...[guard:TRUNCATED]`.

### Kontekst CLI

Gdy `guard.backtrace=1` i SAPI to `cli` lub `phpdbg`, pole backtrace **każdego** wpisu (w tym LOG/ALLOW, które normalnie nie mają listy ramek) jest opatrzone:

```
[cli:user=root(sudo:alice),script=/var/www/cron/job.php,parent=cron]
```

- `user` — efektywny użytkownik Uniksa procesu PHP; przy uruchomieniu przez `sudo` odnotowywany jest człowiek jako `root(sudo:alice)`; nierozpoznani użytkownicy jako `uid:<numer>`.
- `script` — skrypt startowy (to, co wykonuje SAPI CLI; fallback: `$_SERVER['SCRIPT_FILENAME']`, potem `argv[0]`).
- `parent` — nazwa procesu rodzica z `/proc/<ppid>/comm` (tylko Linux; odróżnia `cron`, `bash`, `sudo`, `supervisord`, …).

Dzięki temu zdarzenia z konsoli/crona są atrybuowalne, mimo że `REMOTE_ADDR` / `HTTP_HOST` są `-` przy uruchomieniach CLI.

## Notifier WeCom

Zobacz `guard-notifier.py` i `notifier.env.example`. Notifier to osobny proces, który śledzi (tail) log guard i przekazuje zdarzenia do webhooków WeCom — nie łącz go ze ścieżką żądania PHP.

Konfiguracja (zmienne środowiskowe, patrz `notifier.env.example`):

| Zmienna | Domyślnie | Znaczenie |
|---------|-----------|-----------|
| `WECOM_URL_BLOCK` | — (wymagane) | Webhook dla zdarzeń BLOCK |
| `WECOM_URL_ALLOW` | puste | Webhook dla zdarzeń ALLOW |
| `WECOM_URL_LOG` | puste | Webhook dla zdarzeń LOG |
| `PHPGUARD_LOG` | `/var/log/php-guard.log` | Log guard do śledzenia |
| `MIN_ACTION` | `BLOCK` | Minimalny poziom akcji do przekazania (`LOG` < `ALLOW` < `BLOCK`) |
| `ALLOW_FUNC_FILTER` | puste | Lista po przecinku: tylko te funkcje generują powiadomienia ALLOW |
| `DEDUP_WINDOW` / `BATCH_WINDOW` / `BATCH_MAX` | `300` / `15` / `30` | Okno deduplikacji (s), okno batcha (s), maks. zdarzeń na batch |
| `RATE_LIMIT_PER_MIN` | `18` | Maks. wiadomości na minutę; errcode WeCom `45009` dodatkowo usypia na 60 s |
| `MAX_CONTENT` | `3800` | Maks. rozmiar wiadomości (bajty) |
| `NOTIFIER_SOURCE_LABEL` | puste | Zahardkodowana etykieta źródła `src: …`; pusta — rozwiązywana automatycznie (hostname → FQDN → `HTTP_HOST` → `REMOTE_ADDR`) |
| `NOTIFIER_EXFIL_GUARD` | `1` | Exfil guard włączony: redaguj wartości wyglądające na sekrety (`password=`, `token=`, `api_key=` itd. → `***`) i usuwaj query string URI |
| `NOTIFIER_INCLUDE_ARGS` | `0` | Dołącz `args:` do powiadomień (domyślnie pomijane przy włączonym exfil guard) |
| `NOTIFIER_INCLUDE_BACKTRACE` | `0` | Dołącz `bt:` do powiadomień |
| `NOTIFIER_INCLUDE_URI_QUERY` | `0` | Dołącz (zredagowany) query string URI |
| `NOTIFIER_ARG_MAX` / `NOTIFIER_BT_MAX` | `80` / `160` | Maks. długość pól args/backtrace w powiadomieniach |
| `NOTIFIER_ALLOWED_WEBHOOK_HOSTS` | `qyapi.weixin.qq.com` | Allowlista hostów webhooków |

Hardening wbudowany w notifier:

- **Walidacja URL webhooków przy starcie** — każdy skonfigurowany webhook musi być `https://`, bez poświadczeń, a jego host musi być na `NOTIFIER_ALLOWED_WEBHOOK_HOSTS`.
- **Etykieta źródła** — każde powiadomienie ma prefiks `src: <etykieta>`, co odróżnia agregacje z wielu serwerów.
- **Exfil guard** — treść wysyłana na zewnętrzny webhook jest domyślnie zminimalizowana: pominięte args i backtrace, usunięty query string URI, zredagowane wartości wyglądające na sekrety.
- **Escapowanie markdown** — każde pole wstawiane do wiadomości markdown WeCom jest escapowane, więc sfałszowany `User-Agent`/`REMOTE_ADDR` nie wstrzyknie markdownu do klienta WeCom admina.
- **Backpressure** — pełna kolejka wewnętrzna gubi zdarzenia z ostrzeżeniem rate-limitowanym, zamiast blokować lub rosnąć bez ograniczeń.

## Wydajność

| Operacja                          | Przybliżony koszt | Uwagi |
|-----------------------------------|-------------------|-------|
| Request bez wywołań z hooka       | ~0                | Hook nie wchodzony |
| Wywołanie przepuszczone           | 10–20 µs          | Zapis logu |
| Zablokowane + backtrace           | 30–60 µs          | Tylko gdy `backtrace=1` |
| Sprawdzenie reguł (< 200)         | 1–5 µs            | Skan liniowy |
| Sprawdzenie reguł (≥ 200)         | ~1 µs + k×regexec | Hash |

Nowe limity dodają porównanie i `fstat()` — pomijalne lokalnie.

## Uwagi dotyczące bezpieczeństwa

### php-guard nie jest sandboxem

php-guard przechwytuje **stałą listę** funkcji wewnętrznych oraz `eval()`. Loguje każde wywołanie i może niektóre zablokować. **Nie** jest sandboxem ani zamiennikiem `disable_functions`, `open_basedir` czy WAF. Nie zapobiega wykonaniu kodu ścieżkami, których nie hookuje — zdeterminowany atakujący z wykonaniem kodu PHP znajdzie obejście.

Właściwe spojrzenie: **detekcja, utrudnienie i ślad audytowy**. Podnosi koszt opportunistycznego nadużycia i ujawnia ataki. Nie jest obroną przed atakującym ukierunkowanym.

### `block_pattern` jest heurystyką, nie kontrolą

`block_pattern` dopasowuje POSIX Extended Regular Expressions do **zstringifikowanych** argumentów hookowanych funkcji. To łatwe do obejścia. Dla funkcji procesowych rozszerzenie dodatkowo dopasowuje kopię **shell-normalizowaną** argumentów (usunięte cudzysłowy, zdekodowane ucieczki, rozwinięte `${IFS}` — patrz [Format reguł i whitelisty](#format-reguł-i-whitelisty)), co pokonuje klasyczne obejścia przez cytowanie i `${IFS}` wymienione niżej. Pozostałe obejścia są nadal realne:

- **Konkatenacja stringów.** `exec("ls" . " -la /etc/passwd")` — wzorzec dopasowuje złączony string; reguła łapiąca tylko `;`, `|` lub backticki nie zadziała na łagodną komendę.
- **Dekodowanie base64.** `exec(base64_decode("..."))` — argumenty widziane przez hook to *zdekodowana* komenda. Czy reguła zadziała zależy od tego, czy zdekodowany string zawiera metaznaki powłoki.
- **Konstrukcja znakowa.** `exec(chr(105).chr(100))` — argumenty to `id`, jak wyżej.
- **Cytowanie powłoki.** `exec("c'a't /etc/passwd")` — powłoka widzi `cat`. Surowy string widziany przez PHP (`c'a't /etc/passwd`) nie trafi reguły `cat`, ale **kopia shell-normalizowana trafi** — dla siedmiu funkcji procesowych. Nieprocesowe hooki (`eval`, `putenv`, …) nie mają przebiegu normalizowanego.
- **`${IFS}`.** `exec("cat${IFS}/etc/passwd")` — analogicznie rozwinięte tylko w przebiegu normalizowanym funkcji procesowych.
- **Luki normalizacji.** Normalizator jest best-effort: dash nie obsługuje cytowania ANSI-C (dekodowanie to nad-normalizacja, ale fail-safe), konteksty cytowania wchodzą w złożone interakcje, a zmienne inne niż `${IFS}` w ogóle nie są rozwijane (`cat $HOME/x`, `cat ${HOME}/x`).

**Regexowe wykrywanie dowolnych komend powłoki nie jest rozwiązywalne.**

### Zalecana postawa

1. **`block_all` przez polityki katalogów dla ścieżek, które nie potrzebują wykonania powłoki ani `eval()`.** Katalogi uploadów, katalogi zapisywalne przez użytkownika, ścieżki generowanego kodu — `block_all`. `block_all` blokuje bezwarunkowo przed jakimkolwiek regexem, więc nie da się go obejść obfuskacją argumentów. To jedyny tryb niezawodnie odporny na obejścia.
2. **Połącz hook z `disable_functions`** w puli FPM lub konfiguracji Apache dla funkcji, które nigdy nie powinny istnieć w tej puli:

   ```ini
   php_admin_value[disable_functions] = exec,system,shell_exec,passthru,proc_open,popen,pcntl_exec,dl,putenv
   ```

   `disable_functions` działa na poziomie interpretera przed dotarciem do hooka. Jeśli funkcja jest wyłączona, hook nigdy się nie uruchomi — czego oczekujesz dla funkcji "nigdy niedostępnej". `block_pattern` to zły mechanizm do tego celu: reguły regex są zbyt słabe by wymusić "nigdy".

3. **`block_pattern` używaj tylko tam, gdzie `block_all` nie można** — zazwyczaj wspólny katalog aplikacji, gdzie aplikacja legalnie wywołuje niektóre `exec()` (np. renderer PDF). Traktuj `block_pattern` jako heurystykę i dokumentuj operatorom, że jest best-effort.

4. **Domyślne `guard.empty_rules_action = block` jest już fail-closed.** Zachowaj je w produkcyjnych pulach `block_pattern`. Jeśli plik reguł jest brakujący, nieczytelny lub wszystkie reguły nie skompilowały się, rozszerzenie blokuje zamiast po cichu zezwalać.

5. **Nie wystawiaj `guard_reload()` w produkcji.** Dyrektywa `guard.allow_runtime_reload` domyślnie `0` — zostaw tak. Wywołujący z userlandu może wyzwolić odczyty plików i blokadę mutexa w gorącej pętli. Plik reguł jest częścią trusted computing base; nie ma powodu, by pozwalać userlandowi wymuszać przeładowanie.

### Plik reguł jest częścią trusted computing base

`guard.rules_file` i `guard.whitelist_file` są `PHP_INI_SYSTEM`, co blokuje `ini_set()`. Nie blokuje to jednak atakującego z dostępem do zapisu plików przed modyfikacją zawartości. Rozszerzenie egzekwuje część tego w czasie ładowania — pliki są otwierane z `O_NOFOLLOW`, właściciel/grupa musi odpowiadać `guard.policy_owner` / `guard.policy_group` (domyślnie `root:root`), pliki world-writable i nieregularne są odrzucane, a pliki powyżej 4 MiB odrzucane. Niemniej upewnij się, że:

- Plik reguł należy do root (lub użytkownika administracyjnego).
- Plik reguł nie jest zapisywalny przez użytkownika workera PHP ani jego grupę.
- Katalog reguł nie jest zapisywalny przez nikogo poza administratorem.

Jeśli worker PHP może zapisać plik reguł, atakujący może przepisać reguły by zezwalać na wszystko, a następnie wymusić przeładowanie. (Nieczytelny, brakujący lub odrzucony plik reguł daje `rules_count=0`, wtedy przejmuje fail-closed domyślne `guard.empty_rules_action=block`.)

### Stringifikacja argumentów traci informacje

Reguły dopasowują do zstringifikowanych argumentów (patrz tabela w [Format reguł i whitelisty](#format-reguł-i-whitelisty)). Tablice renderowane są jako ograniczone podsumowania (do 8 elementów, głębokość 1), więc `proc_open(['/bin/sh','-c',$cmd])` jest widoczne dla reguł; ale struktury zagnieżdżone głębiej niż poziom 1 zwijają się do `<array>`, a **obiekty** nigdy nie są przechodzone — pojawiają się jako `<object>` niezależnie od zawartości. Reguła dopasowująca `<object>` lub zagnieżdżony `<array>` nie dopasowuje realnej wartości. To znane ograniczenie; rozszerzenie nie przechodzi rekurencyjnie głębokich struktur.

### Rotacja logów

Rozszerzenie nie rotuje `guard.log_file` ani `guard.allow_log_file`. Umieść je na ścieżce zarządzanej przez rotację (logrotate, log wyprowadzany z journald lub zamontowany wolumen logów) albo ustaw `guard.max_log_size` i rotuj zewnętrznie. Bez jednego z tych, pliki logów rosną nieograniczenie.

Paczka Ubuntu dostarcza przykładowy snippet `/etc/logrotate.d/php<wersja>-guard` (codziennie, zachowaj 14, kompresja, `delaycompress`); odkomentuj hook przeładowania `postrotate`, jeśli używasz PHP-FPM.

`guard.max_log_size` zatrzymuje zapisy gdy plik przekroczy skonfigurowany rozmiar — to zawór bezpieczeństwa, nie zamiennik rotacji. Po przekroczeniu progu rozszerzenie pomija dalsze zapisy do tej ścieżki do czasu rotacji lub obcięcia pliku.

### Limit linii logu na żądanie

`guard.max_log_lines_per_request` ogranicza liczbę linii logu guard na żądanie PHP. Po limicie emitowana jest jedna linia `TRUNCATED`, dalsze hookowane wywołania nie są logowane. Ogranicza to szkody z floodu logów w jednym żądaniu (np. pętla atakującego wywołująca `putenv()` milion razy w jednym żądaniu).

Nie zapobiega atakowi rozproszonemu otwierającemu wiele żądań, każde pod limitem. Do tego połącz z `guard.max_log_size` i zewnętrzną rotacją logów.

### Izolacja procesu notifiera WeCom

`guard-notifier.py` to osobny proces czytający log guard i przekazujący zdarzenia do webhooka WeCom. Nie jest częścią procesu workera PHP. Nie łącz notifiera ze ścieżką żądania PHP: atakujący, który wyzwoli notifier w procesie, zyska taką samą ekspozycję na rate-limit jak ścieżka logu i zwiąże opóźnienie powiadomienia z opóźnieniem żądania.

Pętla parsowania i przekazywania notifiera musi stosować własne rate-limity i deduplikację — jest to już zaimplementowane w `guard-notifier.py`, ale operatorzy zastępujący go powinni zachować tę właściwość.

### `block_all` to jedyny tryb odporny na obejścia

`block_all` zwraca 1 z `guard_check_block()` przed jakimkolwiek regexem. Nie da się go obejść obfuskacją argumentów, bo nie inspekcjonuje argumentów. Każdy inny tryb z dopasowaniem argumentów (`block_pattern`) może zostać pokonany przez atakującego kontrolującego argumenty.

Dla katalogów, gdzie aplikacja nie potrzebuje wykonania powłoki, `block_all` przez plik polityki jest ściśle silniejszy niż `block_pattern`. Preferuj zawsze gdy logika biznesowa na to pozwala.

### Injectowanie logów i CRLF

`guard_escape()` escapuje `\n`, `\r`, `\t`, `\\`, `|`, `\0`, `<`, `>` i `?` przed zapisem do logu. Zachowuje strukturę pól rozdzielonych `|` i zapobiega sfałszowaniu rekordu przez pole zawierające znak nowej linii. Parserzy downstream nie powinni traktować sekwencji ucieczki jak `\n` wewnątrz pola jako separator rekordu — to tekst literalny.

Notifier webhooka odpowiada za własne escapowanie treści jeśli przekazuje surowe linie logu. Obecny `guard-notifier.py` buduje markdown WeCom i escapuje każde wstawiane pole (backticki, gwiazdki, nawiasy kwadratowe i okrągłe), obcina i stosuje rate-limit — zweryfikuj z API WeCom, jeśli zmieniasz format wiadomości.

## Znane ograniczenia

### Niepokryte źródła wykonania

php-guard hookuje stałą listę funkcji wewnętrznych i `eval()`. Następujące znane źródła wykonania **nie** są hookowane:

- `mail()`, `mb_send_mail()`, `error_log()` — wszystkie mogą być użyte w atakach typu `LD_PRELOAD` (patrz "Łańcuch `putenv` / `LD_PRELOAD`" niżej). Rozszerzenie emituje ostrzeżenie startowe, że 5. parametr `mail()` (`additional_params`) jest wektorem wstrzyknięcia argumentów sendmail.
- `imap_open()` — RCE typu CVE-2018-19518 przez spreparowane stringi skrzynki. Ostrzeżenie startowe przy załadowaniu rozszerzenia `imap`.
- `FFI::cdef()` — użyteczne z żądania web tylko gdy `ffi.enable=true` w `php.ini`. Domyślne `preload` blokuje to. Rozszerzenie emituje ostrzeżenie startowe gdy `ffi.enable` jest `true`.
- `ReflectionFunction` — API refleksji, nie źródło wykonania samo w sobie. Eksploatowalne tylko w połączeniu z innym prymitywem.
- `create_function()` — tylko PHP 7.x; usunięte w PHP 8.0.
- `include` / `require` pliku kontrolowanego przez atakującego — to odrębna ścieżka wykonania kodu, poza zakresem rozszerzenia. `eval()` jest hookowane; `include`/`require` nie.

**Lista hooków nie może być kompletna.** Denylista funkcji wewnętrznych zawsze ma obejścia. Rozszerzenie nie twierdzi, że jest sandboxem ani kompletnym filtrem wykonania.

### Łańcuch `putenv` / `LD_PRELOAD`

`putenv()` **jest** hookowane. `mail()`, `mb_send_mail()` i `error_log()` **nie są**. Łańcuch:

1. Atakujący wywołuje `putenv("LD_PRELOAD=/path/to/evil.so")`.
2. Atakujący wywołuje `mail()` (lub `mb_send_mail()` lub `error_log(..., 1, ...)`).
3. `php_mail()` uruchamia `sendmail_path`, który dziedziczy `LD_PRELOAD` i ładuje `evil.so`, uruchamiając konstruktor atakującego poza ograniczeniami PHP.

Łańcuch jest eksploatowalny z web SAPI (FPM, Apache mod_php, CGI) gdy spełnione są trzy warunki: `putenv()` jest wywoływalne, istnieje binarka sendmail pod `sendmail_path`, a atakujący może zapisać `.so` w czytelnej ścieżce.

Ponieważ `putenv()` jest hookowane, `block_all` i `block_pattern` (z regułą łapiącą `putenv`) **łamią** łańcuch w kroku 1. Luka: reguła wzorcowa może przeoczyć wywołanie `putenv` jeśli atakujący obfuska argument. `block_all` na katalogach, gdzie `putenv` nie jest potrzebne, jest zaleceniem.

### Stringifikacja argumentów

Reguły dopasowują do zstringifikowanej reprezentacji argumentów, nie realnych wartości. Patrz tabela w [Format reguł i whitelisty](#format-reguł-i-whitelisty). Tablice renderowane są jako ograniczone podsumowania (do 8 elementów, głębokość 1) — wystarczająco dla argv `proc_open`/`pcntl_exec`, ale zagnieżdżone tablice zwijają się do `<array>`, a **obiekty** zawsze pojawiają się jako `<object>` i nie są przechodzone.

### Nieudane regexy są po cichu ignorowane

Jeśli `regcomp()` zawiedzie na linii reguły, emitowane jest ostrzeżenie i reguła jest ignorowana. Jeśli wszystkie reguły w pliku nie skompilują się, `rules_count` staje się 0 i obowiązuje `guard.empty_rules_action`. Przy domyślnym `empty_rules_action=block` jest to fail closed (blokada). Wartość legacy `allow` po cichu wyłączyłaby blokowanie. To samo dotyczy linii odrzuconych przez walidację warunków (nieznane pole, niedomknięty cudzysłów, zbędny token).

### Timing auto-reload

Reguły i whitelist są przeładowywane w `RINIT` gdy `mtime` pliku się zmieni. Istnieje okno między zapisem pliku a `RINIT` następnego żądania, gdy nowe reguły nie są jeszcze aktywne. Jest też wyścig: rozdzielczość `mtime` na niektórych systemach plików jest gruba (1 s), więc szybki cykl modify-modify może zostać pominięty. Polityki katalogów ładowane są tylko przy `MINIT` — zmiany wymagają przeładowania FPM.

### `assert()` jest legacy

`assert()` jest hookowane historycznie. Na PHP 7.2+ nie ewaluuje stringowych argumentów jako kodu domyślnie (`zend.assertions` kontroluje kompilację, a ewaluacja stringów została usunięta w PHP 7.2). Hook jest nieszkodliwy, ale nie zapewnia ochrony na nowoczesnym PHP. Nie polegaj na nim.

### Backtrace jest ograniczony

Backtrace ograniczony do 5 klatek i ignoruje argumenty. Służy do identyfikacji miejsca wywołania, nie do pełnej rekonstrukcji kryminalistycznej.

### Unikalność `request_id`

`request_id` generowane w RINIT jako `<32 cyfry hex>-<pid>-<nanosekundy>-<licznik>`; część hex to 128 losowych bitów z `/dev/urandom` (na systemach bez niego słabsza mieszanka pid/time/clock/rand). Z urandom jest unikalne między workerami i hostami w praktycznych celach. Na ścieżce fallback bez urandom traktuj `request_id` jako pomoc korelacji, nie globalnie unikalny klucz główny.

### Wydajność nowych limitów

`guard.max_log_lines_per_request` i `guard.max_log_size` dodają porównanie integer per zapis logu i jedno `fstat()` per wywołanie `guard_open_log()`. `fstat()` przy każdym zapisie jest pomijalne na lokalnych systemach plików, ale dodaje syscall per hookowane wywołanie. W trybie `log` o wysokim tempie, rozważ ustawienie `max_log_lines_per_request` nisko (np. 50) by zredukować całkowite tempo zapisów. `guard.max_arg_length` ogranicza pracę przechwycenia w najgorszym przypadku per wywołanie (stringify + escape + regex), co przy floodzie jest ważniejszym limitem.

## Notatki projektowe

- Whitelist ma pierwszeństwo przed blacklistą.
- Tabela haszowa budowana od 200 reguł.
- `request_id` generowane w RINIT jako `<hex32>-<pid>-<nanosekundy>-<licznik>` (128 losowych bitów z `/dev/urandom`) i zwalniane w RSHUTDOWN.
- Nagłówki HTTP są cache'owane per żądanie: cache budowany jest leniwie przy pierwszej ewaluacji warunku `header`/`user_agent` żądania i zwalniany w RSHUTDOWN; żądania, których reguły nie potrzebują nagłówków, nigdy go nie budują.
- Znaki specjalne escapowane przed logowaniem.
- Wywołania funkcji procesowych są dopasowywane dwukrotnie (surowy i shell-normalizowany string argumentów); oba ograniczone przez `guard.max_arg_length`.
- Muteks ZTS chroni tabelę reguł.
- Dodatkowy muteks serializuje zapisy logów.
- Moduł rejestrowany jako `"guard"`.
- `guard.rules_file`, `guard.whitelist_file` i `guard.policy_dir` to ścieżki **trusted computing base**. Nie mogą być zapisywalne przez użytkownika workera PHP. `PHP_INI_SYSTEM` blokuje `ini_set()`, ale nie blokuje dostępu do zapisu plików przez atakującego, który już ma wykonanie kodu. Loader sam egzekwuje `O_NOFOLLOW`, kontrole właściciela/grupy i world-writable oraz limit 4 MiB na tych plikach.
- `block_all` to jedyny tryb odporny na obfuskację argumentów.
- `guard_reload()` jest celowo wyłączone domyślnie (`allow_runtime_reload=0`), by userland nie mógł wyzwalać przeładowań.
- Rotacja logów to odpowiedzialność operatora; rozszerzenie nie rotuje (paczka dostarcza przykład logrotate).

---

Pełną implementację znajdziesz w plikach `guard.c`, `config.m4`, `build.sh`, `Makefile`, `tools/package.sh`, `packaging/` oraz `guard-notifier.py`.

Źródło repozytorium APT: https://github.com/wieslawgolec/php-guard-apt
