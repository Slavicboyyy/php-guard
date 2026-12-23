# php-guard — Moduł ochronny PHP

**Wersja 1.1.2**  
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
   - [Repozytorium APT (zalecane)](#repozytorium-apt-zalecane)
   - [Budowanie ze źródeł](#budowanie-ze-źródeł)
5. [Konfiguracja](#konfiguracja)
6. [Format reguł i whitelisty](#format-reguł-i-whitelisty)
7. [Format logu](#format-logu)
8. [Notifier WeCom](#notifier-wecom)
9. [Wydajność](#wydajność)
10. [Uwagi dotyczące bezpieczeństwa](#uwagi-dotyczące-bezpieczeństwa)
11. [Znane ograniczenia](#znane-ograniczenia)
12. [Notatki projektowe](#notatki-projektowe)

## Przegląd

php-guard przechwytuje następujące funkcje wewnętrzne:

- `exec`, `system`, `shell_exec`, `passthru`
- `proc_open`, `popen`, `pcntl_exec`
- `putenv`, `dl`, `assert`
- `eval()` (poprzez hook `zend_compile_string`)

Każde wywołanie jest logowane. W zależności od trybu moduł może:

- **none** / **disabled** — rozszerzenie jest efektywnie wyłączone
- **log** — tylko rejestrować wywołanie
- **block_all** — blokować wszystkie podpięte funkcje
- **block_pattern** — blokować tylko wywołania pasujące do reguły (z możliwością nadpisania przez whitelistę)

Nazwa modułu to `guard`. Plik `.so` jest instalowany jako `guard.so`. Dyrektywy INI mają prefiks `guard.`. Funkcja użytkownika to `guard_reload()`.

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
- Nadpisywanie trybu per katalog przez `.user.ini` (`PHP_INI_PERDIR` dla `guard.mode` i `guard.allow_log_file`).
- Opcjonalny osobny plik logów ALLOW.
- Opcjonalny ograniczony backtrace (5 klatek, bez argumentów) przy zdarzeniach BLOCK.
- Automatyczne przeładowanie reguł przy zmianie mtime pliku (sprawdzane w RINIT).
- Ręczne przeładowanie przez `guard_reload()`.
- Szybka ścieżka dla małych zbiorów reguł; indeks haszowy od 200 reguł.
- Bezpieczny dostęp do reguł w buildach ZTS (chroniony muteksem).
- Dodatkowy muteks procesowy do serializacji zapisów logów.
- Stabilne pobieranie argumentów.
- Ostrzeżenie przy nieudanej kompilacji regexu (reguła jest ignorowana).
- Opcjonalny notifier WeCom z deduplikacją, batchowaniem i obsługą rate-limitu.
- Domyślna ścieżka reguł zawiera wersję PHP: `/etc/php-guard/<PHP_VERSION>/rules.conf`.
- Domyślny log: `/var/log/php-guard.log`.

## Instalacja

### Repozytorium APT (zalecane)

Oficjalne paczki Debian są publikowane w podpisanym repozytorium APT hostowanym na GitHub Pages.

- **URL repozytorium:** https://wieslawgolec.github.io/php-guard-apt
- **Klucz podpisujący:** https://wieslawgolec.github.io/php-guard-apt/KEY.gpg
- **Nazwa paczki:** `phpX.Y-guard` (np. `php8.6-guard`) — zapewnia wirtualną paczkę `php-guard`
- **Wspierane wydania Ubuntu:** 22.04 (`jammy`), 24.04 (`noble`), 26.04 (`resolute`)

Paczki są generowane przez `tools/package.sh` (jedna paczka binarna na wersję PHP). Nie ma paczki `php-guard-common` ani metapaczki — każda paczka jest samodzielna.

#### Szybka instalacja (one-liner)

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
# Zainstaluj paczkę pasującą do Twojej wersji PHP (przykład dla 8.6)
sudo apt-get install php8.6-guard
# lub, jeśli wirtualna php-guard rozwiąże się poprawnie:
# sudo apt-get install php-guard
```

#### Instalacja ręczna

```bash
sudo mkdir -p /usr/share/keyrings
curl -fsSL https://wieslawgolec.github.io/php-guard-apt/KEY.gpg \
  | sudo gpg --dearmor -o /usr/share/keyrings/php-guard.gpg
sudo chmod 0644 /usr/share/keyrings/php-guard.gpg

echo "deb [signed-by=/usr/share/keyrings/php-guard.gpg arch=$(dpkg --print-architecture)] https://wieslawgolec.github.io/php-guard-apt noble main" \
  | sudo tee /etc/apt/sources.list.d/php-guard.list > /dev/null

sudo apt-get update
sudo apt-get install php8.6-guard   # dostosuj wersję
```

Aby sprawdzić nazwę kodową:

```bash
. /etc/os-release && echo "$VERSION_CODENAME"
```

Weryfikacja:

```bash
apt-cache policy php8.6-guard
```

**Co instaluje paczka** (z `tools/package.sh`):

- `guard.so` do katalogu rozszerzeń PHP
- `guard.ini` (`extension=guard.so`) do `/etc/php/<wersja>/mods-available/`
- Przykładowy `rules.conf` do `/etc/php-guard/<wersja>/rules.conf`
- postinst włącza moduł dla wszystkich SAPI przez `phpenmod`
- prerm wyłącza go przez `phpdismod`

Po instalacji zrestartuj PHP-FPM lub serwer WWW.

### Budowanie ze źródeł

Wymagania:

- `phpize` + `php-config` + nagłówki dla każdej wersji PHP
- Zakres: 7.0 – 8.7

Na Ubuntu:

```bash
sudo apt install php-dev
sudo add-apt-repository ppa:ondrej/php
sudo apt install php8.1-dev php8.3-dev php8.5-dev php8.6-dev
sudo add-apt-repository ppa:shivammathur/php
sudo apt install php8.7-dev
```

#### Szybka ścieżka — jedna wersja

```bash
phpize
./configure --enable-guard
make -j"$(nproc)"
sudo make install
```

#### Budowanie wielowersyjne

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

Można też użyć celów z `Makefile`.

## Konfiguracja

### php.ini (system)

```ini
extension=guard.so

guard.log_file=/var/log/php-guard.log
guard.rules_file=/etc/php-guard/8.6/rules.conf
guard.whitelist_file=
guard.allow_log_file=
guard.mode=log
guard.backtrace=0
```

`guard.mode` i `guard.allow_log_file` są `PHP_INI_PERDIR`. Pozostałe ustawienia są `PHP_INI_SYSTEM`.

### Przykłady .user.ini

```ini
; /var/www/html/upload/.user.ini
guard.mode=block_all

; /var/www/html/app/.user.ini
guard.mode=block_pattern
guard.allow_log_file=/var/log/php-guard-allow-app.log
```

## Format reguł i whitelisty

Oba pliki używają tego samego formatu: jedna reguła na linię, `funkcja<TAB|spacja>wzorzec`.

- Puste linie i linie zaczynające się od `#` są ignorowane.
- Wzorzec `*` lub pusty wzorzec dopasowuje wszystko (wildcard).
- Wzorce to POSIX Extended Regular Expressions (`REG_EXTENDED | REG_NOSUB`).
- Jeśli `regcomp` się nie powiedzie, reguła jest ignorowana i emitowane jest ostrzeżenie.

Przykład `rules.conf`:

```
exec        (.*)(;|\||&&|\$\(|`)(.*)
system      (.*)(;|\||&&|\$\(|`)(.*)
eval        (base64_decode|eval|system|exec|passthru)
shell_exec  .*
```

Wpisy na whiteliście mają pierwszeństwo przed blacklistą.

## Format logu

```
[2026-12-23 16:00:00] | 12345 | 12345-1703250000123456 | 192.168.1.100 | example.com | /index.php | GET | Mozilla/5.0 | exec | ls \| grep foo | /var/www/app.php:42 | BLOCK	(.*)(;|\||&&|\$\(|`)(.*)	@index.php:12 >> handle@/var/www/app.php:38 >> exec@/var/www/app.php:42
```

12 pól rozdzielonych `|`; ostatnie pole zawiera trzy wartości rozdzielone tabulatorem: `action`, `rule`, `backtrace`.

## Notifier WeCom

Zobacz `guard-notifier.py` oraz `notifier.env.example`.

Kluczowe zachowanie:

- Wymagane: `WECOM_URL_BLOCK`
- Opcjonalne: `WECOM_URL_ALLOW` (z filtrem funkcji) i `WECOM_URL_LOG`
- Okno deduplikacji (domyślnie 300 s)
- Batchowanie (15 s / 30 zdarzeń)
- Ochrona przed rate-limitem (60 s snu przy errcode 45009)
- Obcinanie treści do limitu WeCom (4096 bajtów)
- Wewnętrzna kolejka ograniczona do 10 000 zdarzeń

## Wydajność

| Operacja                          | Przybliżony koszt | Uwagi |
|-----------------------------------|-------------------|-------|
| Request bez wywołań z hooka       | ~0                | Hook nie jest wchodzony |
| Wywołanie przepuszczone (tylko log) | 10–20 µs        | Zapis głównego logu |
| Wywołanie zablokowane + backtrace | 30–60 µs          | Tylko gdy `backtrace=1` |
| Sprawdzenie reguł (< 200)         | 1–5 µs            | Skan liniowy |
| Sprawdzenie reguł (≥ 200)         | ~1 µs + k×regexec | Lookup haszowy |

Liczby są praktycznie identyczne od PHP 7.0 do 8.7.

## Uwagi dotyczące bezpieczeństwa

- Rozszerzenie działa wewnątrz procesu PHP i widzi wszystkie argumenty funkcji.
- Pliki logów mogą zawierać wrażliwe dane — ogranicz uprawnienia.
- Tryb `block_all` jest najsilniejszy; używaj go w katalogach z niezaufanym kodem.
- Reguły regex działają na stringowej reprezentacji argumentów — to warstwa defense-in-depth, nie pełny sandbox.
- Notifier WeCom wysyła fragmenty logów na zewnątrz — używaj dedykowanych webhooków.
- W buildach ZTS dane reguł są chronione muteksem; zapisy logów dodatkowym muteksem + `flock`.

## Znane ograniczenia

- Hookowane są tylko wymienione funkcje i `eval()`. Inne niebezpieczne API nie są objęte.
- Ekstrakcja argumentów używa konwersji na string — złożone obiekty są rzutowane na string.
- Nieudane regexy są ignorowane po ostrzeżeniu.
- **Zachowanie przeładowania**: W RINIT sprawdzany jest mtime zarówno `rules_file`, jak i `whitelist_file`. Plik nadpisany z identycznym mtime nie wywoła przeładowania. Dla natychmiastowego efektu użyj `guard_reload()` lub zrestartuj workery.
- Backtrace ograniczony do 5 klatek, bez argumentów.
- **Ścieżka zapisu logu**: Każde zdarzenie wykonuje `fopen` + `flock` + `fprintf` + `fclose` pod muteksem procesowym. Bezpieczne między procesami, ale przy bardzo wysokim QPS wywołań z hooka może stać się wąskim gardłem.
- **request_id**: Generowane jako `pid-nanosekundy-licznik`. Kolizje w tym samym procesie są praktycznie wyeliminowane.
- **Przypadki brzegowe notifiera**: Wewnętrzna kolejka ma ograniczony rozmiar (10 000). Przy przepełnieniu zdarzenia są odrzucane.

## Notatki projektowe

- Whitelist ma pierwszeństwo przed blacklistą.
- Tabela haszowa budowana jest dopiero od 200 reguł.
- `request_id` generowane w RINIT jako `pid-nanosekundy-licznik`, zwalniane w RSHUTDOWN.
- Znaki specjalne w argumentach i regułach są escape’owane przed logowaniem.
- Muteks ZTS chroni wszystkie modyfikacje i odczyty tabeli reguł.
- Dodatkowy muteks zawsze serializuje zapisy logów w ramach procesu.
- Moduł jest rejestrowany jako `"guard"`.

---

Pełną implementację znajdziesz w plikach `guard.c`, `config.m4`, `build.sh`, `Makefile`, `tools/package.sh`, `packaging/` oraz `guard-notifier.py` w repozytorium.

Źródło repozytorium APT i klucza: https://github.com/wieslawgolec/php-guard-apt
