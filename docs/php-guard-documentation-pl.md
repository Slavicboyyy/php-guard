# php-guard — Moduł ochronny PHP

**Wersja 0.0.1-alpha** (pierwsze wydanie)  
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

Każde wywołanie jest logowane. W zależności od trybu moduł może:

- **none** / **disabled** — rozszerzenie jest efektywnie wyłączone
- **log** — tylko rejestrować wywołanie
- **block_all** — blokować wszystkie podpięte funkcje
- **block_pattern** — blokować tylko wywołania pasujące do reguły (z możliwością nadpisania przez whitelistę)

Nazwa modułu to `guard`. Plik `.so` jest instalowany jako `guard.so`. Dyrektywy INI mają prefiks `guard.`. Funkcja użytkownika to `guard_reload()`.

**Ważne:** Nadpisywanie per katalog nie odbywa się już przez `.user.ini`. Zamiast tego używany jest bezpieczny system polityk katalogów (zobacz [Polityki katalogów](#polityki-katalogów)).

## Wspierane wersje PHP

| Zakres wersji     | Sygnatura `zend_compile_string`                          | Uwagi                                      |
|-------------------|----------------------------------------------------------|--------------------------------------------|
| 7.0 – 7.4         | `(zval *, char *)`                                       | Pełne wsparcie, świadomy ZTS               |
| 8.0 – 8.1         | `(zend_string *, const char *)`                          | Pełne wsparcie                             |
| 8.2 – 8.7 (master)| `(zend_string *, const char *, zend_compile_position)`   | Identyczna sygnatura; bez zmian w kodzie   |

Rozszerzenie jest regularnie testowane na PHP 8.6 (GA) oraz 8.7 z git master.

## Funkcjonalności

- Hookowanie wymienionych niebezpiecznych funkcji i `eval()`.
- Tryby: `log`, `block_all`, `block_pattern` oraz `none`/`disabled`.
- Bezpieczny system polityk katalogów (`guard.policy_dir`) do nadpisywania trybu i pliku allow-log dla prefiksów ścieżek.
- Pliki polityk są walidowane pod kątem właściciela, grupy i uprawnień (odrzucane są pliki world-writable, z niewłaściwym właścicielem/grupą lub wewnątrz DOCUMENT_ROOT).
- Konfigurowalne zachowanie gdy `block_pattern` nie ma używalnych reguł (`guard.empty_rules_action`: allow / block / log).
- Opcjonalny osobny plik logów ALLOW.
- Opcjonalny ograniczony backtrace (5 klatek, bez argumentów) przy zdarzeniach BLOCK.
- Automatyczne przeładowanie reguł przy zmianie mtime pliku (sprawdzane w RINIT).
- Ręczne przeładowanie przez `guard_reload()`.
- Szybka ścieżka dla małych zbiorów reguł; indeks haszowy od 200 reguł.
- Bezpieczny dostęp do reguł w buildach ZTS (chroniony muteksem).
- Dodatkowy muteks procesowy do serializacji zapisów logów.
- Stabilne pobieranie argumentów i rozszerzone escape’owanie (w tym null bytes).
- Ostrzeżenie przy nieudanej kompilacji regexu.
- Opcjonalny notifier WeCom z deduplikacją, batchowaniem i obsługą rate-limitu.
- Wersjonowane domyślne ścieżki: `/etc/php-guard/<major.minor>/...` oraz `/var/log/php-<major.minor>-guard.log`.

## Instalacja

### Repozytorium APT (zalecane)

Oficjalne paczki Debian są publikowane w podpisanym repozytorium APT hostowanym na GitHub Pages.

- **URL repozytorium:** https://wieslawgolec.github.io/php-guard-apt
- **Klucz podpisujący:** https://wieslawgolec.github.io/php-guard-apt/KEY.gpg
- **Nazwa paczki:** `phpX.Y-guard` (np. `php8.6-guard`) — zapewnia wirtualną paczkę `php-guard`
- **Wspierane wydania Ubuntu:** 22.04 (`jammy`), 24.04 (`noble`), 26.04 (`resolute`)

Paczki są generowane przez `tools/package.sh` (jedna paczka binarna na wersję PHP). Nie ma paczki `php-guard-common`.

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
sudo apt-get install php8.6-guard
```

**Co instaluje paczka** (z `tools/package.sh`):

- `guard.so` do katalogu rozszerzeń PHP
- `guard.ini` (`extension=guard.so`) do `/etc/php/<wersja>/mods-available/`
- Przykładowy `rules.conf` do `/etc/php-guard/<wersja>/rules.conf`
- postinst włącza moduł dla wszystkich SAPI przez `phpenmod`
- prerm wyłącza go przez `phpdismod`

Po instalacji zrestartuj PHP-FPM. Utwórz katalog polityk jeśli planujesz go używać:

```bash
sudo mkdir -p /etc/php-guard/8.6/policy.d
sudo chown root:root /etc/php-guard/8.6/policy.d
sudo chmod 0755 /etc/php-guard/8.6/policy.d
```

### Budowanie ze źródeł

```bash
phpize
./configure --enable-guard
make -j"$(nproc)"
sudo make install
```

Lub wielowersyjnie przez `build.sh`.

## Konfiguracja

Wszystkie główne ustawienia są `PHP_INI_SYSTEM`.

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

`guard.empty_rules_action` kontroluje zachowanie w trybie `block_pattern` gdy nie ma używalnych reguł: `allow` (domyślnie), `block` lub `log`.

## Polityki katalogów

Nadpisywanie per prefiks ścieżki odbywa się przez pliki drop-in w `guard.policy_dir` (domyślnie `/etc/php-guard/<major.minor>/policy.d`).

Każdy plik `*.conf` ma format INI:

```ini
path = /var/www/html/upload
guard.mode = block_all
guard.allow_log_file = /var/log/php-guard-upload-allow.log
```

- `path` musi być ścieżką absolutną (kanonizowaną przez `realpath`).
- Dopasowanie: najdłuższy prefiks.
- Akceptowane są tylko pliki należące do `guard.policy_owner` / `guard.policy_group` (domyślnie root).
- Pliki world-writable są odrzucane.
- Pliki polityk ani katalog polityk nie mogą znajdować się wewnątrz `DOCUMENT_ROOT`.

Przykład:

```bash
sudo tee /etc/php-guard/8.6/policy.d/10-upload.conf <<EOF
path = /var/www/html/upload
guard.mode = block_all
EOF
sudo chown root:root /etc/php-guard/8.6/policy.d/10-upload.conf
sudo chmod 0640 /etc/php-guard/8.6/policy.d/10-upload.conf
```

Polityki są ładowane przy MINIT. Po zmianach zrestartuj PHP-FPM.

## Format reguł i whitelisty

Oba pliki używają tego samego formatu: jedna reguła na linię, `funkcja<TAB|spacja>wzorzec`.

- Puste linie i linie zaczynające się od `#` są ignorowane.
- Wzorzec `*` lub pusty wzorzec dopasowuje wszystko.
- Wzorce to POSIX Extended Regular Expressions.
- Nieudany `regcomp` powoduje zignorowanie reguły i ostrzeżenie.

Przykład:

```
exec        (.*)(;|\||&&|\$\(|`)(.*)
system      (.*)(;|\||&&|\$\(|`)(.*)
eval        (base64_decode|eval|system|exec|passthru)
shell_exec  .*
```

Wpisy na whiteliście mają pierwszeństwo.

## Format logu

```
[2026-12-24 14:00:00] | 12345 | 12345-1703250000123456 | 192.168.1.100 | example.com | /index.php | GET | Mozilla/5.0 | exec | ls \| grep foo | /var/www/app.php:42 | BLOCK	(.*)(;|\||&&|\$\(|`)(.*)	@index.php:12 >> handle@/var/www/app.php:38 >> exec@/var/www/app.php:42
```

12 pól rozdzielonych `|`; ostatnie pole zawiera trzy wartości rozdzielone tabulatorem: `action`, `rule`, `backtrace`.

## Notifier WeCom

Zobacz `guard-notifier.py` oraz `notifier.env.example`.

## Wydajność

Liczby są praktycznie identyczne od PHP 7.0 do 8.7. Zapisy logów są chronione muteksem procesowym + `flock`.

## Uwagi dotyczące bezpieczeństwa

- Rozszerzenie działa wewnątrz procesu PHP i widzi wszystkie argumenty funkcji.
- Pliki logów mogą zawierać wrażliwe dane — ogranicz uprawnienia.
- Tryb `block_all` jest najsilniejszy; używaj go (przez pliki polityk) w katalogach z niezaufanym kodem.
- Reguły regex działają na stringowej reprezentacji argumentów — to warstwa defense-in-depth.
- Polityki katalogów są celowo ograniczone (właściciel, grupa, uprawnienia, lokalizacja poza DOCUMENT_ROOT), aby uniemożliwić niezaufanym użytkownikom osłabienie ochrony.
- Notifier WeCom wysyła fragmenty logów na zewnątrz — używaj dedykowanych webhooków.

## Znane ograniczenia

- Hookowane są tylko wymienione funkcje i `eval()`.
- Ekstrakcja argumentów używa konwersji na string.
- Nieudane regexy są ignorowane po ostrzeżeniu.
- Auto-reload sprawdza mtime reguł/whitelisty w RINIT. Polityki są ładowane tylko przy MINIT.
- Backtrace ograniczony do 5 klatek, bez argumentów.
- `request_id` generowane jako `pid-nanosekundy-licznik`.

## Notatki projektowe

- Whitelist ma pierwszeństwo przed blacklistą.
- Tabela haszowa budowana jest od 200 reguł.
- Polityki katalogów używają dopasowania najdłuższego prefiksu po kanonizacji `realpath`.
- Ładowanie polityk kończy się niepowodzeniem (fail-closed) przy błędach rozwiązywania właściciela/grupy.
- Moduł jest rejestrowany jako `"guard"`.

---

Pełną implementację znajdziesz w plikach `guard.c`, `config.m4`, `build.sh`, `Makefile`, `tools/package.sh`, `packaging/` oraz `guard-notifier.py` w repozytorium.

Źródło repozytorium APT i klucza: https://github.com/wieslawgolec/php-guard-apt
