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

#define PHPGUARD_MODE_LOG           0
#define PHPGUARD_MODE_BLOCK_ALL     1
#define PHPGUARD_MODE_BLOCK_PATTERN 2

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
    phpguard_globals->mode           = PHPGUARD_MODE_LOG;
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
