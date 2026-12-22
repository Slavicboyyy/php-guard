# Makefile — detects phpizeX.Y and builds in isolated directories
PHP_VERSIONS := $(shell ls /usr/bin/phpize[0-9]* 2>/dev/null | sed 's|.*/phpize||' | sort -V)

.PHONY: all clean install $(addprefix build-,$(PHP_VERSIONS))

all: $(addprefix build-,$(PHP_VERSIONS))

build-%:
	@if [ ! -x /usr/bin/phpize$* ]; then echo "SKIP: phpize$*"; exit 0; fi
	@echo "=== PHP $* ==="
	@rm -rf build/php$*
	@mkdir -p build/php$*
	@cp phpguard.c config.m4 build/php$*/
	cd build/php$* && phpize$* && \
	    ./configure --with-php-config=php-config$* --enable-phpguard && \
	    $(MAKE) -j$$(nproc)

clean:
	rm -rf build
