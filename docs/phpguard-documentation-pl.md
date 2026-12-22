# phpguard — Moduł ochronny PHP

**Wersja 1.1.1**  
**Autor:** Wieslaw Golec (wieslawgolec@crazysales.com.au)

phpguard to rozszerzenie PHP, które przechwytuje zestaw niebezpiecznych funkcji oraz `eval()`, loguje każde wywołanie i opcjonalnie blokuje je według reguł opartych na POSIX Extended Regular Expressions. Wspiera PHP 7.0–8.7 (włącznie z bieżącym git master).

## Spis treści

1. [Przegląd](#przegląd)
2. [Wspierane wersje PHP](#wspierane-wersje-php)
3. [Funkcjonalności](#funkcjonalności)
4. [Kod źródłowy](#kod-źródłowy)
5. [Konfiguracja](#konfiguracja)
6. [Format reguł i whitelisty](#format-reguł-i-whitelisty)
7. [Format logu](#format-logu)
8. [Notifier WeCom](#notifier-wecom)
9. [Budowanie i instalacja](#budowanie-i-instalacja)
10. [Paczka .deb](#paczka-deb)
11. [Wydajność](#wydajność)
12. [Uwagi dotyczące bezpieczeństwa](#uwagi-dotyczące-bezpieczeństwa)
13. [Znane ograniczenia](#znane-ograniczenia)
14. [Notatki projektowe](#notatki-projektowe)

## Przegląd

phpguard przechwytuje następujące funkcje wewnętrzne:

- `exec`, `system`, `shell_exec`, `passthru`
- `proc_open`, `popen`, `pcntl_exec`
- `putenv`, `dl`, `assert`
- `eval()` (poprzez hook `zend_compile_string`)

Każde wywołanie jest logowane. W zależności od trybu moduł może:

- **log** — tylko rejestrować wywołanie
- **block_all** — blokować wszystkie podpięte funkcje
- **block_pattern** — blokować tylko wywołania pasujące do reguły (z możliwością nadpisania przez whitelistę)

## Wspierane wersje PHP

| Zakres wersji     | Sygnatura `zend_compile_string`            | Uwagi                          |
|-------------------|--------------------------------------------|--------------------------------|
| 7.0 – 7.4         | `(zval *, char *)`                         | Pełne wsparcie, świadomy ZTS   |
| 8.0 – 8.1         | `(zend_string *, const char *)`            | Pełne wsparcie                 |
| 8.2 – 8.7 (master)| `(zend_string *, const char *, zend_compile_position)` | Identyczna sygnatura           |

Rozszerzenie jest testowane na 8.6 (aktualne GA) oraz 8.7 z git master (przez shivammathur/php-ubuntu).

## Funkcjonalności

- Nadpisywanie trybu per katalog przez `.user.ini` (`PHP_INI_PERDIR`)
- Opcjonalny osobny plik logów ALLOW
- Opcjonalny ograniczony backtrace przy zdarzeniach BLOCK
- Automatyczne przeładowanie reguł przy zmianie pliku (sprawdzane w RINIT)
- Ręczne przeładowanie przez `phpguard_reload()`
- Szybka ścieżka dla małych zbiorów reguł; indeks haszowy od 200 reguł
- Bezpieczny dostęp do reguł w buildach ZTS (chroniony muteksem)
- Stabilne pobieranie argumentów przez `ZEND_NUM_ARGS()` + `zend_get_parameters_array_ex`
- Ostrzeżenie przy nieudanej kompilacji regexu (reguła jest ignorowana)
- Notifier WeCom z deduplikacją, batchowaniem i obsługą rate-limitu

## Kod źródłowy

Cały kod źródłowy znajduje się w plikach towarzyszących:

| Plik | Opis |
|------|------|
| [code/phpguard.c](code/phpguard.c) | Pełny kod C rozszerzenia (v1.1.0) |
| [code/config.m4](code/config.m4) | Konfiguracja Autotools |
| [code/phpguard-notifier.py](code/phpguard-notifier.py) | Demon notifiera WeCom |
| [code/build.sh](code/build.sh) | Skrypt budowania wielowersyjnego |
| [code/Makefile](code/Makefile) | Alternatywny Makefile wielowersyjny |
| [code/notifier.env.example](code/notifier.env.example) | Przykładowy plik środowiska notifiera |
| [code/debian/](code/debian/) | Szablony pakietu Debian |

## Konfiguracja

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

### Przykłady .user.ini

```ini
; /var/www/html/upload/.user.ini
phpguard.mode=block_all

; /var/www/html/app/.user.ini
phpguard.mode=block_pattern
phpguard.allow_log_file=/var/log/phpguard-allow-app.log
```

`mode` i `allow_log_file` są `PHP_INI_PERDIR`. Pozostałe ustawienia są `PHP_INI_SYSTEM`.

## Format reguł i whitelisty

Oba pliki używają tego samego formatu: jedna reguła na linię, `funkcja<TAB|spacja>wzorzec`.

- Puste linie i linie zaczynające się od `#` są ignorowane.
- Wzorzec `*` lub pusty wzorzec dopasowuje wszystko (wildcard).
- Wzorce to POSIX Extended Regular Expressions (`REG_EXTENDED | REG_NOSUB`).
- Jeśli `regcomp` się nie powiedzie, reguła jest ignorowana i emitowane jest ostrzeżenie (widoczne w logu błędów PHP).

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
[2026-12-22 12:00:00] | 12345 | 12345-1703250000123456 | 192.168.1.100 | example.com | /index.php | GET | Mozilla/5.0 | exec | ls \| grep foo | /var/www/app.php:42 | BLOCK	(.*)(;|\||&&|\$\(|`)(.*)	@index.php:12 >> handle@/var/www/app.php:38 >> exec@/var/www/app.php:42
```

12 pól rozdzielonych `|`; ostatnie pole zawiera trzy wartości rozdzielone tabulatorem: `action`, `rule`, `backtrace`.

## Notifier WeCom

Zobacz [code/phpguard-notifier.py](code/phpguard-notifier.py) oraz [code/notifier.env.example](code/notifier.env.example).

Kluczowe zachowanie:

- Wymagane: `WECOM_URL_BLOCK`
- Opcjonalne: `WECOM_URL_ALLOW` (z filtrem funkcji) i `WECOM_URL_LOG`
- Okno deduplikacji (domyślnie 300 s)
- Batchowanie (15 s / 30 zdarzeń)
- Ochrona przed rate-limitem (60 s snu przy errcode 45009)
- Obcinanie treści do limitu WeCom (4096 bajtów)

## Budowanie i instalacja

### Wymagania

- `phpize` + `php-config` + nagłówki dla każdej wersji PHP, dla której budujesz
- Zakres: 7.0 – 8.7

Na Ubuntu:

```bash
sudo apt install php-dev
# lub wiele wersji
sudo add-apt-repository ppa:ondrej/php
sudo apt install php8.1-dev php8.3-dev php8.5-dev php8.6-dev
# dla 8.7 (git master)
sudo add-apt-repository ppa:shivammathur/php
sudo apt install php8.7-dev
```

### Szybka ścieżka — jedna wersja

```bash
phpize
./configure --enable-phpguard
make -j"$(nproc)"
sudo make install
```

### Budowanie wielowersyjne

```bash
chmod +x code/build.sh
./code/build.sh              # wszystkie wykryte wersje
./code/build.sh 8.1 8.6      # wybrane wersje
```

Po zbudowaniu skopiuj `.so` do katalogu rozszerzeń i zrestartuj PHP-FPM.

## Paczka .deb

Szablony znajdują się w [code/debian/](code/debian/). Zalecane jest osobne paczka na wersję PHP (`phpguard8.6`, `phpguard8.1` itd.).

## Wydajność

| Operacja                          | Przybliżony koszt | Uwagi |
|-----------------------------------|-------------------|-------|
| Request bez wywołań z hooka       | 0                 | Hook nie jest wchodzony |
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
- W buildach ZTS dane reguł są chronione muteksem; sama ścieżka logowania opiera się na `flock`.

## Znane ograniczenia

- Hookowane są tylko wymienione funkcje i `eval()`. Inne niebezpieczne API nie są objęte.
- Ekstrakcja argumentów używa `zval_get_string` — złożone obiekty są rzutowane na string.
- Nieudane regexy są ignorowane po ostrzeżeniu.
- **Zachowanie przeładowania**: W RINIT sprawdzany jest mtime zarówno `rules_file`, jak i `whitelist_file`. Plik nadpisany z identycznym mtime nie wywoła przeładowania. Dla natychmiastowego efektu użyj `phpguard_reload()` lub zrestartuj workery.
- Backtrace ograniczony do 5 klatek, bez argumentów.
- **Ścieżka zapisu logu**: Każde zdarzenie wykonuje `fopen` + `flock` + `fprintf` + `fclose`. Bezpieczne między procesami, ale przy bardzo wysokim QPS wywołań z hooka może stać się wąskim gardłem. Sam zapis nie jest chroniony muteksem wewnątrz procesu.
- **request_id**: Generowane jako `pid-nanosekundy-licznik`. Kolizje w tym samym procesie są praktycznie wyeliminowane.
- **Przypadki brzegowe notifiera**: Wewnętrzna kolejka ma ograniczony rozmiar (10 000). Przy przepełnieniu zdarzenia są odrzucane, a na stderr pojawia się ograniczone ostrzeżenie (`[notifier] queue full — dropped N event(s) so far`). Przy ciągłym przeciążeniu część zdarzeń może zostać utracona.

## Notatki projektowe

- Whitelist ma pierwszeństwo przed blacklistą.
- Tabela haszowa budowana jest dopiero od 200 reguł.
- `request_id` generowane w RINIT jako `pid-nanosekundy-licznik`, zwalniane w RSHUTDOWN.
- Znaki specjalne w argumentach i regułach są escape’owane przed logowaniem.
- `zend_string_release` buforów escape’owanych musi nastąpić **po** `fprintf`.
- W v1.1.0 ekstrakcja argumentów została zmieniona na standardową ścieżkę `ZEND_NUM_ARGS()` + `zend_get_parameters_array_ex` dla lepszej kompatybilności PHP 7.0–8.7.
- Muteks ZTS chroni wszystkie modyfikacje i odczyty tabeli reguł.

---

Pełną implementację znajdziesz w plikach źródłowych wymienionych powyżej.
