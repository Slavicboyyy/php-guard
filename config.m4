PHP_ARG_ENABLE(guard, whether to enable php-guard support,
[  --enable-guard        Enable php-guard support])

if test "$PHP_PHPGUARD" != "no"; then
  PHP_NEW_EXTENSION(guard, guard.c, $ext_shared)
fi
