PHP_ARG_ENABLE(phpguard, whether to enable phpguard support,
[  --enable-phpguard        Enable phpguard support])

if test "$PHP_PHPGUARD" != "no"; then
  PHP_NEW_EXTENSION(phpguard, phpguard.c, $ext_shared)
fi
