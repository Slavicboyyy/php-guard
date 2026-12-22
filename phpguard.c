#ifdef HAVE_CONFIG_H
#include "config.h"
#endif

#include "php.h"
#include "php_ini.h"
#include "ext/standard/info.h"
#include "zend_compile.h"
#include "zend_extensions.h"
#include "zend_builtin_functions.h"
#include "zend_smart_str.h"
#include <sys/file.h>
#include <sys/stat.h>
#include <sys/time.h>
#include <time.h>
#include <regex.h>
#include <unistd.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <pthread.h>
#include <stdatomic.h>

#define PHPGUARD_VERSION "1.1.2"

#define PHPGUARD_MODE_NONE          0   /* extension effectively disabled */
#define PHPGUARD_MODE_DISABLED      PHPGUARD_MODE_NONE
#define PHPGUARD_MODE_LOG           1
#define PHPGUARD_MODE_BLOCK_ALL     2
#define PHPGUARD_MODE_BLOCK_PATTERN 3

#ifdef ZTS
# if PHP_VERSION_ID < 80000
ZEND_TSRMLS_CACHE_DEFINE()
# endif
#endif

/* Mutex for protecting shared rule data in ZTS builds */
#ifdef ZTS
static pthread_mutex_t phpguard_mutex = PTHREAD_MUTEX_INITIALIZER;
#define PHPGUARD_LOCK()   pthread_mutex_lock(&phpguard_mutex)
#define PHPGUARD_UNLOCK() pthread_mutex_unlock(&phpguard_mutex)
#else
#define PHPGUARD_LOCK()
#define PHPGUARD_UNLOCK()
#endif

/* Always-available mutex for serializing log writes within a process (safe on all PHP 7.0–8.7 builds) */
static pthread_mutex_t phpguard_log_mutex = PTHREAD_MUTEX_INITIALIZER;
#define PHPGUARD_LOG_LOCK()   pthread_mutex_lock(&phpguard_log_mutex)
#define PHPGUARD_LOG_UNLOCK() pthread_mutex_unlock(&phpguard_log_mutex)

#if PHP_VERSION_ID < 80000
#ifndef RETURN_THROWS
#define RETURN_THROWS() return
#endif
#ifndef ZEND_PARSE_PARAMETERS_NONE
#define ZEND_PARSE_PARAMETERS_NONE() \
    do { \
        if (zend_parse_parameters_none() == FAILURE) { \
            return; \
        } \
    } while (0)
#endif
typedef zend_op_array *(*phpguard_compile_string_t)(zval *, char *);
#elif PHP_VERSION_ID < 80200
typedef zend_op_array *(*phpguard_compile_string_t)(zend_string *, const char *);
#else
typedef zend_op_array *(*phpguard_compile_string_t)(zend_string *, const char *,
                                                     zend_compile_position);
#endif

static phpguard_compile_string_t orig_compile_string = NULL;

/* Per-process request counter for unique request_id (safe under ZTS via atomic) */
static atomic_ullong phpguard_request_counter = 0;

typedef struct {
    char *function_name;
    char *pattern;
    regex_t regex;
    int    regex_ok;
    int    is_wildcard;
} phpguard_rule;

static phpguard_rule *rules       = NULL;
static int            rules_count = 0;
static int            rules_cap   = 0;

static phpguard_rule *whitelist       = NULL;
static int            whitelist_count = 0;
static int            whitelist_cap   = 0;

typedef struct {
    int *indices;
    int  count;
    int  cap;
} rule_indices;

static HashTable by_func_hash;
static zend_bool by_func_hash_valid = 0;

#define PHPGUARD_HASH_THRESHOLD 200

ZEND_BEGIN_MODULE_GLOBALS(phpguard)
    char        *log_file;
    char        *allow_log_file;
    char        *rules_file;
    char        *whitelist_file;
    zend_long    mode;
    zend_bool    backtrace;
    zend_string *request_id;
ZEND_END_MODULE_GLOBALS(phpguard)

ZEND_DECLARE_MODULE_GLOBALS(phpguard)
#define PHPGUARD_G(v) ZEND_MODULE_GLOBALS_ACCESSOR(phpguard, v)

PHP_GINIT_FUNCTION(phpguard)
{
    phpguard_globals->log_file       = "/var/log/phpguard.log";
    phpguard_globals->allow_log_file = "";
    phpguard_globals->rules_file     = "/etc/phpguard/rules.conf";
    phpguard_globals->whitelist_file = "";
    phpguard_globals->mode           = PHPGUARD_MODE_NONE;
    phpguard_globals->backtrace      = 0;
    phpguard_globals->request_id     = NULL;
}

/* Forward declaration required because the function is used in PHP_INI_BEGIN below */
static PHP_INI_MH(OnUpdateMode);

PHP_INI_BEGIN()
    STD_PHP_INI_ENTRY("phpguard.log_file", "/var/log/phpguard.log",
                      PHP_INI_SYSTEM, OnUpdateString,
                      log_file, zend_phpguard_globals, phpguard_globals)
    STD_PHP_INI_ENTRY("phpguard.allow_log_file", "",
                      PHP_INI_PERDIR, OnUpdateString,
                      allow_log_file, zend_phpguard_globals, phpguard_globals)
    STD_PHP_INI_ENTRY("phpguard.rules_file", "/etc/phpguard/rules.conf",
                      PHP_INI_SYSTEM, OnUpdateString,
                      rules_file, zend_phpguard_globals, phpguard_globals)
    STD_PHP_INI_ENTRY("phpguard.whitelist_file", "",
                      PHP_INI_SYSTEM, OnUpdateString,
                      whitelist_file, zend_phpguard_globals, phpguard_globals)
    PHP_INI_ENTRY("phpguard.mode", "log", PHP_INI_PERDIR, OnUpdateMode)
    STD_PHP_INI_ENTRY("phpguard.backtrace", "0",
                      PHP_INI_SYSTEM, OnUpdateBool,
                      backtrace, zend_phpguard_globals, phpguard_globals)
PHP_INI_END()

static zend_string *phpguard_escape(const char *s, size_t len)
{
    smart_str out = {0};
    for (size_t i = 0; i < len; i++) {
        char c = s[i];
        switch (c) {
            case '\n': smart_str_appendl(&out, "\\n", 2); break;
            case '\r': smart_str_appendl(&out, "\\r", 2); break;
            case '\t': smart_str_appendl(&out, "\\t", 2); break;
            case '\\': smart_str_appendl(&out, "\\\\", 2); break;
            case '|':  smart_str_appendl(&out, "\\|", 2); break;
            default:   smart_str_appendc(&out, c); break;
        }
    }
    smart_str_0(&out);
    return out.s ? out.s : ZSTR_EMPTY_ALLOC();
}

static void phpguard_free_rules(void)
{
    for (int i = 0; i < rules_count; i++) {
        if (rules[i].regex_ok && !rules[i].is_wildcard)
            regfree(&rules[i].regex);
        free(rules[i].function_name);
        free(rules[i].pattern);
    }
    free(rules);
    rules = NULL; rules_count = 0; rules_cap = 0;

    for (int i = 0; i < whitelist_count; i++) {
        if (whitelist[i].regex_ok && !whitelist[i].is_wildcard)
            regfree(&whitelist[i].regex);
        free(whitelist[i].function_name);
        free(whitelist[i].pattern);
    }
    free(whitelist);
    whitelist = NULL; whitelist_count = 0; whitelist_cap = 0;

    if (by_func_hash_valid) {
        zend_hash_destroy(&by_func_hash);
        by_func_hash_valid = 0;
    }
}

static void phpguard_load_file(const char *path,
                               phpguard_rule **arr, int *cnt, int *cap)
{
    if (!path || !*path) return;
    FILE *fp = fopen(path, "r");
    if (!fp) return;

    char line[4096];
    int lineno = 0;
    while (fgets(line, sizeof(line), fp)) {
        lineno++;
        size_t len = strlen(line);
        while (len > 0 && (line[len-1] == '\n' || line[len-1] == '\r'))
            line[--len] = 0;
        if (len == 0 || line[0] == '#') continue;

        char *sep = strchr(line, '\t');
        if (!sep) sep = strchr(line, ' ');
        if (!sep) continue;
        *sep = 0;
        char *func = line;
        char *pat  = sep + 1;
        while (*pat == ' ' || *pat == '\t') pat++;
        if (!*func) continue;

        if (*cnt >= *cap) {
            *cap = *cap ? *cap * 2 : 64;
            *arr = realloc(*arr, sizeof(phpguard_rule) * (*cap));
        }
        phpguard_rule *r = &(*arr)[(*cnt)++];
        memset(r, 0, sizeof(*r));
        r->function_name = strdup(func);
        r->pattern       = strdup(pat);
        if (*pat == 0 || strcmp(pat, "*") == 0) {
            r->is_wildcard = 1; r->regex_ok = 1;
        } else if (regcomp(&r->regex, pat, REG_EXTENDED | REG_NOSUB) == 0) {
            r->regex_ok = 1;
        } else {
            r->regex_ok = 0;
            php_error_docref(NULL, E_WARNING,
                "phpguard: failed to compile regex on line %d of %s: function='%s' pattern='%s'",
                lineno, path, func, pat);
        }
    }
    fclose(fp);
}

static void phpguard_build_hash(void)
{
    if (rules_count < PHPGUARD_HASH_THRESHOLD) return;
    zend_hash_init(&by_func_hash, rules_count * 2, NULL, NULL, 0);
    for (int i = 0; i < rules_count; i++) {
        const char *fn = rules[i].function_name;
        size_t fnlen = strlen(fn);
        rule_indices *ri = zend_hash_str_find_ptr(&by_func_hash, fn, fnlen);
        if (!ri) {
            ri = calloc(1, sizeof(rule_indices));
            zend_hash_str_add_ptr(&by_func_hash, fn, fnlen, ri);
        }
        if (ri->count >= ri->cap) {
            ri->cap = ri->cap ? ri->cap * 2 : 4;
            ri->indices = realloc(ri->indices, sizeof(int) * ri->cap);
        }
        ri->indices[ri->count++] = i;
    }
    by_func_hash_valid = 1;
}

static void phpguard_load_rules(void)
{
    PHPGUARD_LOCK();
    phpguard_free_rules();
    phpguard_load_file(PHPGUARD_G(rules_file),     &rules,     &rules_count,     &rules_cap);
    phpguard_load_file(PHPGUARD_G(whitelist_file), &whitelist, &whitelist_count, &whitelist_cap);
    phpguard_build_hash();
    PHPGUARD_UNLOCK();
}

static int phpguard_whitelist_allows(const char *func_name, const char *args_str)
{
    for (int i = 0; i < whitelist_count; i++) {
        if (strcmp(whitelist[i].function_name, func_name) != 0) continue;
        if (!whitelist[i].regex_ok) continue;
        if (whitelist[i].is_wildcard ||
            regexec(&whitelist[i].regex, args_str, 0, NULL, 0) == 0)
            return 1;
    }
    return 0;
}

static int phpguard_check_block(const char *func_name, const char *args_str,
                                const char **matched_rule)
{
    if (matched_rule) *matched_rule = "";
    zend_long mode = PHPGUARD_G(mode);

    /* none / disabled — completely skip all checking and logging decisions */
    if (mode == PHPGUARD_MODE_NONE) return 0;

    if (mode == PHPGUARD_MODE_LOG) return 0;
    if (mode == PHPGUARD_MODE_BLOCK_ALL) {
        if (matched_rule) *matched_rule = "(block_all)";
        return 1;
    }

    PHPGUARD_LOCK();
    if (phpguard_whitelist_allows(func_name, args_str)) {
        if (matched_rule) *matched_rule = "(whitelist)";
        PHPGUARD_UNLOCK();
        return 0;
    }

    int blocked = 0;
    if (by_func_hash_valid) {
        rule_indices *ri = zend_hash_str_find_ptr(&by_func_hash,
                                                  func_name, strlen(func_name));
        if (ri) {
            for (int i = 0; i < ri->count; i++) {
                int idx = ri->indices[i];
                if (idx < 0 || idx >= rules_count) continue;
                phpguard_rule *r = &rules[idx];
                if (!r->regex_ok) continue;
                if (r->is_wildcard ||
                    regexec(&r->regex, args_str, 0, NULL, 0) == 0) {
                    if (matched_rule) *matched_rule = r->pattern;
                    blocked = 1;
                    break;
                }
            }
        }
    } else {
        for (int i = 0; i < rules_count; i++) {
            if (strcmp(rules[i].function_name, func_name) != 0) continue;
            if (!rules[i].regex_ok) continue;
            if (rules[i].is_wildcard ||
                regexec(&rules[i].regex, args_str, 0, NULL, 0) == 0) {
                if (matched_rule) *matched_rule = rules[i].pattern;
                blocked = 1;
                break;
            }
        }
    }
    PHPGUARD_UNLOCK();
    return blocked;
}

static void phpguard_format_backtrace(smart_str *out)
{
    zval bt;
    zend_fetch_debug_backtrace(&bt, 0, DEBUG_BACKTRACE_IGNORE_ARGS, 5);
    if (Z_TYPE(bt) != IS_ARRAY) { zval_ptr_dtor(&bt); return; }

    int i = 0;
    zval *frame;
    ZEND_HASH_FOREACH_VAL(Z_ARRVAL(bt), frame) {
        if (i > 0) smart_str_appendl(out, " >> ", 4);
        if (Z_TYPE_P(frame) == IS_ARRAY) {
            zval *f  = zend_hash_str_find(Z_ARRVAL_P(frame), "function", sizeof("function")-1);
            zval *fl = zend_hash_str_find(Z_ARRVAL_P(frame), "file", sizeof("file")-1);
            zval *ln = zend_hash_str_find(Z_ARRVAL_P(frame), "line", sizeof("line")-1);
            if (f && Z_TYPE_P(f) == IS_STRING) smart_str_append(out, Z_STR_P(f));
            smart_str_appendc(out, '@');
            if (fl && Z_TYPE_P(fl) == IS_STRING) smart_str_append(out, Z_STR_P(fl));
            if (ln && Z_TYPE_P(ln) == IS_LONG) {
                smart_str_appendc(out, ':');
                smart_str_append_long(out, Z_LVAL_P(ln));
            }
        }
        i++;
    } ZEND_HASH_FOREACH_END();
    zval_ptr_dtor(&bt);
}

static zend_string *get_server_var(const char *key)
{
    zval *server = &PG(http_globals)[TRACK_VARS_SERVER];
    if (Z_TYPE_P(server) != IS_ARRAY) return NULL;
    zval *val = zend_hash_str_find(Z_ARRVAL_P(server), key, strlen(key));
    if (!val || Z_TYPE_P(val) != IS_STRING) return NULL;
    return Z_STR_P(val);
}

static void ensure_server_loaded(void)
{
    zend_string *k = zend_string_init("_SERVER", sizeof("_SERVER") - 1, 0);
    zend_is_auto_global(k);
    zend_string_release(k);
}

static void phpguard_write_log(
    const char *path,
    const char *action,
    const char *rule,
    const char *func_name,
    const char *args_str,
    zend_execute_data *execute_data,
    const char *alt_file,
    uint32_t alt_line
)
{
    if (!path || !*path) {
        return;
    }

    ensure_server_loaded();

    zend_string *ip   = get_server_var("REMOTE_ADDR");
    zend_string *host = get_server_var("HTTP_HOST");
    zend_string *uri  = get_server_var("REQUEST_URI");
    zend_string *meth = get_server_var("REQUEST_METHOD");
    zend_string *ua   = get_server_var("HTTP_USER_AGENT");

    const char *file = alt_file ? alt_file : "(unknown)";
    uint32_t line    = alt_line;

    /* Walk up to the nearest USER frame so that file/line are valid even
     * when the hooked function is an internal function (shell_exec, exec,
     * system, ...).  Only access op_array.* on ZEND_USER_FUNCTION frames;
     * zend_function is a union and internal_function has different fields
     * at the op_array.filename offset. */
    {
        zend_execute_data *ex = execute_data;
        while (ex) {
            if (ex->func && ex->func->type == ZEND_USER_FUNCTION &&
                ex->func->op_array.filename) {
                file = ZSTR_VAL(ex->func->op_array.filename);
                if (ex->opline) {
                    line = ex->opline->lineno;
                }
                break;
            }
            ex = ex->prev_execute_data;
        }
    }

    zend_string *esc      = phpguard_escape(args_str, strlen(args_str));
    zend_string *rule_esc = phpguard_escape(rule ? rule : "",
                                            rule ? strlen(rule) : 0);

    smart_str bt = {0};
    if (PHPGUARD_G(backtrace) && action && strcmp(action, "BLOCK") == 0) {
        phpguard_format_backtrace(&bt);
        smart_str_0(&bt);
    }

    time_t now = time(NULL);
    struct tm tm_buf;
    localtime_r(&now, &tm_buf);
    char tb[64];
    strftime(tb, sizeof(tb), "%Y-%m-%d %H:%M:%S", &tm_buf);

    /* Hold a reference to request_id for the duration of fprintf so it
     * cannot be released by shutdown paths while the line is being built. */
    zend_string *reqid_z = PHPGUARD_G(request_id);
    if (reqid_z) {
        zend_string_addref(reqid_z);
    }
    const char *reqid = (reqid_z && ZSTR_VAL(reqid_z)) ? ZSTR_VAL(reqid_z) : "-";

    pid_t pid = getpid();
    FILE *fp = fopen(path, "a");
    if (fp) {
        PHPGUARD_LOG_LOCK();
        flock(fileno(fp), LOCK_EX);

        fprintf(fp,
            "[%s] | %d | %s | %s | %s | %s | %s | %s | %s | %s | %s:%u | %s\t%s\t%s\n",
            tb,
            (int)pid,
            reqid,
            ip   ? ZSTR_VAL(ip)   : "-",
            host ? ZSTR_VAL(host) : "-",
            uri  ? ZSTR_VAL(uri)  : "-",
            meth ? ZSTR_VAL(meth) : "-",
            ua   ? ZSTR_VAL(ua)   : "-",
            (func_name && *func_name) ? func_name : "-",
            ZSTR_VAL(esc),
            file,
            line,
            (action && *action) ? action : "-",
            ZSTR_VAL(rule_esc),
            (bt.s && ZSTR_VAL(bt.s)) ? ZSTR_VAL(bt.s) : ""
        );

        flock(fileno(fp), LOCK_UN);
        PHPGUARD_LOG_UNLOCK();
        fclose(fp);
    }

    zend_string_release(esc);
    zend_string_release(rule_esc);
    if (bt.s) {
        zend_string_release(bt.s);
    }
    if (reqid_z) {
        zend_string_release(reqid_z);
    }
}

static const char *phpguard_action_for(int block)
{
    if (PHPGUARD_G(mode) == PHPGUARD_MODE_NONE) return "NONE";
    if (block) return "BLOCK";
    if (PHPGUARD_G(mode) == PHPGUARD_MODE_LOG) return "LOG";
    return "ALLOW";
}

typedef void (*zif_handler)(INTERNAL_FUNCTION_PARAMETERS);
static zif_handler  orig_handlers[10];
static const char  *hooked_names[10];

static zend_string *phpguard_build_args_str(zend_execute_data *execute_data)
{
    smart_str buf = {0};
    uint32_t argc = ZEND_CALL_NUM_ARGS(execute_data);

    for (uint32_t i = 0; i < argc; i++) {
        if (i > 0) {
            smart_str_appendl(&buf, ", ", 2);
        }

        zval *arg = ZEND_CALL_ARG(execute_data, i + 1);
        ZVAL_DEREF(arg);

        switch (Z_TYPE_P(arg)) {
            case IS_STRING:
                smart_str_append(&buf, Z_STR_P(arg));
                break;
            case IS_LONG:
                smart_str_append_long(&buf, Z_LVAL_P(arg));
                break;
            case IS_DOUBLE:
                smart_str_append_double(&buf, Z_DVAL_P(arg),
                                        (int) PG(serialize_precision), 1);
                break;
            case IS_TRUE:
                smart_str_appendl(&buf, "true", 4);
                break;
            case IS_FALSE:
                smart_str_appendl(&buf, "false", 5);
                break;
            case IS_NULL:
                smart_str_appendl(&buf, "null", 4);
                break;
            case IS_ARRAY:
                smart_str_appendl(&buf, "<array>", 7);
                break;
            case IS_OBJECT:
                smart_str_appendl(&buf, "<object>", 8);
                break;
            case IS_REFERENCE:
                smart_str_appendl(&buf, "<reference>", 11);
                break;
            default:
                smart_str_appendl(&buf, "<value>", 7);
                break;
        }
    }

    smart_str_0(&buf);
    return buf.s ? buf.s : ZSTR_EMPTY_ALLOC();
}

static void phpguard_hook_generic(
    INTERNAL_FUNCTION_PARAMETERS,
    const char *func_name,
    zif_handler orig_handler
)
{
    /* ---------------------------------------------------------------
     * NONE / DISABLED: run the original handler untouched, no logging.
     * --------------------------------------------------------------- */
    if (PHPGUARD_G(mode) == PHPGUARD_MODE_DISABLED ||
        PHPGUARD_G(mode) == PHPGUARD_MODE_NONE) {
        orig_handler(INTERNAL_FUNCTION_PARAM_PASSTHRU);
        return;
    }

    /* ---------------------------------------------------------------
     * Build args_str safely.
     *
     * The previous code used zval_get_string() on each argument, which
     * in PHP 7.4/8.x emits "Array to string conversion" for IS_ARRAY
     * and "Object of class ... could not be converted to string" for
     * IS_OBJECT.  We switch on the type instead and never ask PHP to
     * coerce an array or object into a string.
     * --------------------------------------------------------------- */
    smart_str args = {0};
    uint32_t argc = ZEND_CALL_NUM_ARGS(execute_data);

    for (uint32_t i = 0; i < argc; i++) {
        if (i > 0) {
            smart_str_appendl(&args, ", ", 2);
        }

        zval *arg = ZEND_CALL_ARG(execute_data, i + 1);
        ZVAL_DEREF(arg);

        switch (Z_TYPE_P(arg)) {
            case IS_STRING:
                smart_str_append(&args, Z_STR_P(arg));
                break;
            case IS_LONG:
                smart_str_append_long(&args, Z_LVAL_P(arg));
                break;
            case IS_DOUBLE:
                smart_str_append_double(&args, Z_DVAL_P(arg),
                                        (int) PG(serialize_precision), 1);
                break;
            case IS_TRUE:
                smart_str_appendl(&args, "true", 4);
                break;
            case IS_FALSE:
                smart_str_appendl(&args, "false", 5);
                break;
            case IS_NULL:
                smart_str_appendl(&args, "null", 4);
                break;
            case IS_ARRAY:
                smart_str_appendl(&args, "<array>", 7);
                break;
            case IS_OBJECT:
                smart_str_appendl(&args, "<object>", 8);
                break;
            case IS_REFERENCE:
                smart_str_appendl(&args, "<reference>", 11);
                break;
            default:
                smart_str_appendl(&args, "<value>", 7);
                break;
        }
    }

    smart_str_0(&args);
    const char *args_str = args.s ? ZSTR_VAL(args.s) : "";

    /* ---------------------------------------------------------------
     * Evaluate the rule engine.
     *
     * phpguard_check_block() returns 1 if the call must be blocked,
     * 0 otherwise.  The out-parameter `rule` points at the matching
     * rule text (a static or rules-owned string, never owned by the
     * caller), or "" when nothing matched.
     * --------------------------------------------------------------- */
    const char *rule = "";
    int block = phpguard_check_block(func_name, args_str, &rule);

    /* LOG mode never blocks, regardless of rule match. */
    if (PHPGUARD_G(mode) == PHPGUARD_MODE_LOG) {
        block = 0;
    }

    const char *action = block ? "BLOCK" : "LOG";

    /* Main log line — always written to log_file. */
    phpguard_write_log(PHPGUARD_G(log_file), action, rule,
                       func_name, args_str, execute_data, NULL, 0);

    /* In block_pattern mode, a non-blocked call that matched a rule was
     * whitelisted; log it to allow_log_file as well. */
    if (!block && rule && *rule &&
        PHPGUARD_G(mode) == PHPGUARD_MODE_BLOCK_PATTERN &&
        PHPGUARD_G(allow_log_file) && *PHPGUARD_G(allow_log_file)) {
        phpguard_write_log(PHPGUARD_G(allow_log_file), "ALLOW", rule,
                           func_name, args_str, execute_data, NULL, 0);
    }

    /* Release args_str's owning zend_string before either branching.
     * Neither branch reads args_str after this point. */
    if (args.s) {
        zend_string_release(args.s);
    }

    /* ---------------------------------------------------------------
     * Blocked path — log already emitted above, now throw and return.
     * --------------------------------------------------------------- */
    if (block) {
        zend_throw_error(NULL,
            "phpguard: %s() blocked by rule '%s'",
            func_name, (rule && *rule) ? rule : "(block)");
        RETURN_THROWS();
    }

    /* ---------------------------------------------------------------
     * Allowed path — invoke the original handler.
     * --------------------------------------------------------------- */
    orig_handler(INTERNAL_FUNCTION_PARAM_PASSTHRU);
}

#define DEFINE_HOOK(name, idx) \
    static void hook_##name(INTERNAL_FUNCTION_PARAMETERS) { \
        phpguard_hook_generic(INTERNAL_FUNCTION_PARAM_PASSTHRU, \
                              #name, orig_handlers[idx]); \
    }

DEFINE_HOOK(exec,        0)
DEFINE_HOOK(system,      1)
DEFINE_HOOK(shell_exec,  2)
DEFINE_HOOK(passthru,    3)
DEFINE_HOOK(proc_open,   4)
DEFINE_HOOK(popen,       5)
DEFINE_HOOK(pcntl_exec,  6)
DEFINE_HOOK(putenv,      7)
DEFINE_HOOK(dl,          8)
DEFINE_HOOK(assert,      9)

#if PHP_VERSION_ID < 80000
static zend_op_array *phpguard_compile_string(zval *source_string, char *filename)
{
    if (PHPGUARD_G(mode) == PHPGUARD_MODE_NONE) {
        return orig_compile_string(source_string, filename);
    }

    zend_string *str = zval_get_string(source_string);
    const char  *src = str ? ZSTR_VAL(str) : "";
    const char  *fname = filename ? filename : "(eval)";

    const char *rule = "";
    int block = phpguard_check_block("eval", src, &rule);
    const char *action = phpguard_action_for(block);

    phpguard_write_log(PHPGUARD_G(log_file), action, rule,
                       "eval", src, NULL, fname, 0);

    if (!block && PHPGUARD_G(mode) != PHPGUARD_MODE_LOG &&
        PHPGUARD_G(allow_log_file) && *PHPGUARD_G(allow_log_file)) {
        phpguard_write_log(PHPGUARD_G(allow_log_file), "ALLOW", rule,
                           "eval", src, NULL, fname, 0);
    }
    if (str) zend_string_release(str);

    if (block) {
        zend_throw_error(NULL,
            "Security policy: eval() is blocked by phpguard");
        return NULL;
    }
    return orig_compile_string(source_string, filename);
}
#elif PHP_VERSION_ID < 80200
static zend_op_array *phpguard_compile_string(zend_string *source_string,
                                               const char *filename)
{
    if (PHPGUARD_G(mode) == PHPGUARD_MODE_NONE) {
        return orig_compile_string(source_string, filename);
    }

    const char *src   = ZSTR_VAL(source_string);
    const char *fname = filename ? filename : "(eval)";

    const char *rule = "";
    int block = phpguard_check_block("eval", src, &rule);
    const char *action = phpguard_action_for(block);

    phpguard_write_log(PHPGUARD_G(log_file), action, rule,
                       "eval", src, NULL, fname, 0);

    if (!block && PHPGUARD_G(mode) != PHPGUARD_MODE_LOG &&
        PHPGUARD_G(allow_log_file) && *PHPGUARD_G(allow_log_file)) {
        phpguard_write_log(PHPGUARD_G(allow_log_file), "ALLOW", rule,
                           "eval", src, NULL, fname, 0);
    }

    if (block) {
        zend_throw_error(NULL,
            "Security policy: eval() is blocked by phpguard");
        return NULL;
    }
    return orig_compile_string(source_string, filename);
}
#else
static zend_op_array *phpguard_compile_string(zend_string *source_string,
                                               const char *filename,
                                               zend_compile_position position)
{
    if (PHPGUARD_G(mode) == PHPGUARD_MODE_NONE) {
        return orig_compile_string(source_string, filename, position);
    }

    const char *src   = ZSTR_VAL(source_string);
    const char *fname = filename ? filename : "(eval)";

    const char *rule = "";
    int block = phpguard_check_block("eval", src, &rule);
    const char *action = phpguard_action_for(block);

    phpguard_write_log(PHPGUARD_G(log_file), action, rule,
                       "eval", src, NULL, fname, 0);

    if (!block && PHPGUARD_G(mode) != PHPGUARD_MODE_LOG &&
        PHPGUARD_G(allow_log_file) && *PHPGUARD_G(allow_log_file)) {
        phpguard_write_log(PHPGUARD_G(allow_log_file), "ALLOW", rule,
                           "eval", src, NULL, fname, 0);
    }

    if (block) {
        zend_throw_error(NULL,
            "Security policy: eval() is blocked by phpguard");
        return NULL;
    }
    return orig_compile_string(source_string, filename, position);
}
#endif

ZEND_BEGIN_ARG_INFO_EX(arginfo_phpguard_reload, 0, 0, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(phpguard_reload)
{
    ZEND_PARSE_PARAMETERS_NONE();
    phpguard_load_rules();
    RETURN_TRUE;
}

static const zend_function_entry phpguard_functions[] = {
    PHP_FE(phpguard_reload, arginfo_phpguard_reload)
    PHP_FE_END
};

static PHP_INI_MH(OnUpdateMode)
{
    PHPGUARD_G(mode) = PHPGUARD_MODE_NONE;
    if (new_value) {
        const char *v = ZSTR_VAL(new_value);
        if (strcasecmp(v, "block_all") == 0)
            PHPGUARD_G(mode) = PHPGUARD_MODE_BLOCK_ALL;
        else if (strcasecmp(v, "block_pattern") == 0)
            PHPGUARD_G(mode) = PHPGUARD_MODE_BLOCK_PATTERN;
        else if (strcasecmp(v, "log") == 0)
            PHPGUARD_G(mode) = PHPGUARD_MODE_LOG;
    }

    return SUCCESS;
}

PHP_MINIT_FUNCTION(phpguard)
{
    REGISTER_INI_ENTRIES();
    phpguard_load_rules();

    const char *names[10] = {
        "exec","system","shell_exec","passthru","proc_open",
        "popen","pcntl_exec","putenv","dl","assert"
    };
    zif_handler hooks[10] = {
        hook_exec, hook_system, hook_shell_exec, hook_passthru, hook_proc_open,
        hook_popen, hook_pcntl_exec, hook_putenv, hook_dl, hook_assert
    };
    for (int i = 0; i < 10; i++) {
        zend_function *func = zend_hash_str_find_ptr(
            CG(function_table), names[i], strlen(names[i]));
        if (func && func->type == ZEND_INTERNAL_FUNCTION) {
            orig_handlers[i] = func->internal_function.handler;
            hooked_names[i]  = names[i];
            func->internal_function.handler = hooks[i];
        }
    }

    orig_compile_string = zend_compile_string;
    zend_compile_string = phpguard_compile_string;
    return SUCCESS;
}

PHP_MSHUTDOWN_FUNCTION(phpguard)
{
    const char *names[10] = {
        "exec","system","shell_exec","passthru","proc_open",
        "popen","pcntl_exec","putenv","dl","assert"
    };
    for (int i = 0; i < 10; i++) {
        zend_function *func = zend_hash_str_find_ptr(
            CG(function_table), names[i], strlen(names[i]));
        if (func && func->type == ZEND_INTERNAL_FUNCTION && orig_handlers[i])
            func->internal_function.handler = orig_handlers[i];
    }
    if (orig_compile_string) zend_compile_string = orig_compile_string;
    phpguard_free_rules();
    UNREGISTER_INI_ENTRIES();
    return SUCCESS;
}

PHP_RINIT_FUNCTION(phpguard)
{
#if defined(ZTS) && PHP_VERSION_ID < 80000
    ZEND_TSRMLS_CACHE_UPDATE();
#endif

    /* request_id = pid-nanoseconds-counter (unique even under microsecond concurrency) */
    struct timespec ts;
    clock_gettime(CLOCK_REALTIME, &ts);
    unsigned long long ns = (unsigned long long)ts.tv_sec * 1000000000ULL + ts.tv_nsec;
    unsigned long long cnt = atomic_fetch_add(&phpguard_request_counter, 1);

    char buf[96];
    int n = snprintf(buf, sizeof(buf), "%d-%llu-%llu",
                     (int)getpid(), ns, cnt);
    if (PHPGUARD_G(request_id)) zend_string_release(PHPGUARD_G(request_id));
    PHPGUARD_G(request_id) = zend_string_init(buf, n > 0 ? n : 0, 0);

    /* Auto-reload when rules or whitelist file mtime changes */
    static time_t last_rules_mtime = 0;
    static time_t last_whitelist_mtime = 0;
    struct stat st;
    int need_reload = 0;

    const char *rules_path = PHPGUARD_G(rules_file);
    if (rules_path && *rules_path && stat(rules_path, &st) == 0) {
        if (st.st_mtime != last_rules_mtime) {
            need_reload = 1;
            last_rules_mtime = st.st_mtime;
        }
    }

    const char *wl_path = PHPGUARD_G(whitelist_file);
    if (wl_path && *wl_path && stat(wl_path, &st) == 0) {
        if (st.st_mtime != last_whitelist_mtime) {
            need_reload = 1;
            last_whitelist_mtime = st.st_mtime;
        }
    }

    if (need_reload) {
        phpguard_load_rules();
    }
    return SUCCESS;
}

PHP_RSHUTDOWN_FUNCTION(phpguard)
{
    if (PHPGUARD_G(request_id)) {
        zend_string_release(PHPGUARD_G(request_id));
        PHPGUARD_G(request_id) = NULL;
    }
    return SUCCESS;
}

zend_module_entry phpguard_module_entry = {
    STANDARD_MODULE_HEADER,
    "phpguard",
    phpguard_functions,
    PHP_MINIT(phpguard),
    PHP_MSHUTDOWN(phpguard),
    PHP_RINIT(phpguard),
    PHP_RSHUTDOWN(phpguard),
    NULL,
    PHPGUARD_VERSION,
    PHP_MODULE_GLOBALS(phpguard),
    PHP_GINIT(phpguard),
    NULL,
    NULL,
    STANDARD_MODULE_PROPERTIES_EX
};

#ifdef COMPILE_DL_PHPGUARD
ZEND_GET_MODULE(phpguard)
#endif