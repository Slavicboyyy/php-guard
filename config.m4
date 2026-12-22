PHP_ARG_ENABLE(php-guard, whether to enable php-guard support,
[  --enable-php-guard        Enable php-guard support])

if test "$PHP_PHPGUARD" != "no"; then
  PHP_NEW_EXTENSION(php-guard, guard.c, $ext_shared)
fi
