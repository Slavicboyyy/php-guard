# Makefile — builds phpguard for all detected PHP versions and provides
# install / uninstall / enable / disable / test targets.
#
# Supported PHP versions are those for which a matching phpizeX.Y binary
# is found (e.g. /usr/bin/phpize8.7).  For each version the extension
# directory is discovered via php-configX.Y --extension-dir, and the
# SAPI‑specific conf.d directories are scanned under /etc/php/<version>/.

PHP_VERSIONS := $(shell ls /usr/bin/phpize[0-9]* 2>/dev/null \
                   | sed 's|.*/phpize||' | sort -V)

EXT_NAME     := php-guard
MODS_AVAIL   := /etc/php/$(1)/mods-available
CONF_D       := /etc/php/$(1)/$(2)/conf.d
EXT_DIR      := $(shell php-config$(1) --extension-dir 2>/dev/null)

.PHONY: all clean install uninstall enable disable test \
        $(addprefix build-,$(PHP_VERSIONS)) \
        $(addprefix install-,$(PHP_VERSIONS)) \
        $(addprefix uninstall-,$(PHP_VERSIONS)) \
        $(addprefix enable-,$(PHP_VERSIONS)) \
        $(addprefix disable-,$(PHP_VERSIONS))

# ----------------------------------------------------------------------
# Build
# ----------------------------------------------------------------------
all: $(addprefix build-,$(PHP_VERSIONS))

build-%:
	@if [ ! -x /usr/bin/phpize$* ]; then \
		echo "SKIP: phpize$* not found"; exit 0; \
	fi
	@echo "=== Building PHP $* ==="
	@rm -rf build/php$*
	@mkdir -p build/php$*
	@cp phpguard.c config.m4 build/php$*/
	cd build/php$* && phpize$* && \
	./configure --with-php-config=php-config$* --enable-php-guard && \
	$(MAKE) -j$$(nproc)

clean:
	rm -rf build

# ----------------------------------------------------------------------
# Install / Uninstall
# ----------------------------------------------------------------------
install: $(addprefix install-,$(PHP_VERSIONS))

install-%: build-%
	@echo "=== Installing php-guard for PHP $* ==="
	@extdir=$$(php-config$* --extension-dir 2>/dev/null); \
	if [ -z "$$extdir" ]; then \
		echo "ERROR: cannot determine extension directory for PHP $*"; \
		exit 1; \
	fi; \
	cp build/php$*/modules/$(EXT_NAME).so "$$extdir/"; \
	echo "Copied $(EXT_NAME).so to $$extdir"; \
	mods=$$(printf '%s' "/etc/php/$*/mods-available"); \
	if [ -d "$$mods" ]; then \
		printf 'extension=%s.so\n' "$(EXT_NAME)" > "$$mods/$(EXT_NAME).ini"; \
		echo "Created $$mods/$(EXT_NAME).ini"; \
	fi; \
	for sapi in cli fpm cgi apache2; do \
		confd="/etc/php/$*/$$sapi/conf.d"; \
		if [ -d "$$confd" ]; then \
			if [ -f "$$mods/$(EXT_NAME).ini" ]; then \
				ln -sf "$$mods/$(EXT_NAME).ini" \
				       "$$confd/20-$(EXT_NAME).ini"; \
				echo "Enabled for SAPI: $$sapi ($$confd)"; \
			else \
				printf 'extension=%s.so\n' "$(EXT_NAME)" \
				       > "$$confd/20-$(EXT_NAME).ini"; \
				echo "Created ini for SAPI: $$sapi ($$confd)"; \
			fi; \
		fi; \
	done; \
	echo "Installation for PHP $* complete."

uninstall: $(addprefix uninstall-,$(PHP_VERSIONS))

uninstall-%: disable-%
	@echo "=== Uninstalling php-guard for PHP $* ==="
	@extdir=$$(php-config$* --extension-dir 2>/dev/null); \
	if [ -n "$$extdir" ] && [ -f "$$extdir/$(EXT_NAME).so" ]; then \
		rm -f "$$extdir/$(EXT_NAME).so"; \
		echo "Removed $(EXT_NAME).so from $$extdir"; \
	fi; \
	mods="/etc/php/$*/mods-available"; \
	if [ -f "$$mods/$(EXT_NAME).ini" ]; then \
		rm -f "$$mods/$(EXT_NAME).ini"; \
		echo "Removed $$mods/$(EXT_NAME).ini"; \
	fi

# ----------------------------------------------------------------------
# Enable / Disable (symlink management)
# ----------------------------------------------------------------------
enable: $(addprefix enable-,$(PHP_VERSIONS))

enable-%:
	@echo "=== Enabling php-guard for PHP $* ==="
	@mods="/etc/php/$*/mods-available"; \
	if [ ! -f "$$mods/$(EXT_NAME).ini" ]; then \
		printf 'extension=%s.so\n' "$(EXT_NAME)" \
		       > "$$mods/$(EXT_NAME).ini"; \
		echo "Created $$mods/$(EXT_NAME).ini"; \
	fi; \
	for sapi in cli fpm cgi apache2; do \
		confd="/etc/php/$*/$$sapi/conf.d"; \
		if [ -d "$$confd" ]; then \
			ln -sf "$$mods/$(EXT_NAME).ini" \
			       "$$confd/20-$(EXT_NAME).ini"; \
			echo "Enabled for SAPI: $$sapi"; \
		fi; \
	done

disable: $(addprefix disable-,$(PHP_VERSIONS))

disable-%:
	@echo "=== Disabling php-guard for PHP $* ==="
	@for sapi in cli fpm cgi apache2; do \
		link="/etc/php/$*/$$sapi/conf.d/20-$(EXT_NAME).ini"; \
		if [ -L "$$link" ]; then \
			rm -f "$$link"; \
			echo "Disabled for SAPI: $$sapi"; \
		fi; \
	done

# ----------------------------------------------------------------------
# Test
# ----------------------------------------------------------------------
test: all
	@for v in $(PHP_VERSIONS); do \
		echo "=== Testing PHP $$v ==="; \
		php=$$(php-config$$v --php-binary 2>/dev/null || echo "php$$v"); \
		for t in tests/test_*.php; do \
			if [ -f "$$t" ]; then \
				echo "Running $$t"; \
				$$php -d extension=build/php$$v/modules/$(EXT_NAME).so "$$t" || exit 1; \
			fi; \
		done; \
	done

# ----------------------------------------------------------------------
# Help
# ----------------------------------------------------------------------
help:
	@echo "Available targets:"
	@echo "  all            – build for all detected PHP versions"
	@echo "  clean          – remove build directory"
	@echo "  install        – install .so and enable for all SAPIs"
	@echo "  uninstall      – remove .so and disable for all SAPIs"
	@echo "  enable         – create symlinks to enable the extension"
	@echo "  disable        – remove symlinks to disable the extension"
	@echo "  test           – build and run PHP tests with the extension loaded"
