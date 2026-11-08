VERSION ?= 0.3.0
RELICAL_RESTIC ?= $(CURDIR)/.tools/restic
RELICAL_REST_SERVER ?= $(CURDIR)/.tools/rest-server
.PHONY: tools test contract integration e2e e2e-archive build plesk-ext whmcs-test whmcs-module

# The core's dependencies are vendored (core/vendor/): every go command
# below passes -mod=vendor, so it reads them from the tree and needs neither
# the network nor a module cache.

tools:
	tools/fetch.sh

test:
	cd core && go vet -mod=vendor ./... && go test -mod=vendor -count=1 ./...

# The 0.3.0 contract fixtures (docs/contract/0.3.0.md) against the core's
# structs; -v lists the fixtures still waiting for theirs.
contract:
	cd core && go test -tags contract -count=1 -v ./internal/contract/

integration:
	cd core && RELICAL_RESTIC=$(RELICAL_RESTIC) RELICAL_REST_SERVER=$(RELICAL_REST_SERVER) \
		go test -mod=vendor -tags integration -count=1 ./...

# The pinned restic is fetched (tools/fetch.sh) when e2e uses the default
# RELICAL_RESTIC and .tools/ does not have it yet, as in a fresh checkout.
$(CURDIR)/.tools/restic:
	tools/fetch.sh

e2e: $(filter $(CURDIR)/.tools/restic,$(RELICAL_RESTIC))
	RELICAL_RESTIC=$(RELICAL_RESTIC) core/tests/e2e/restore-dovecot.sh

# Email archiving end to end on Dovecot 2.3 (plan 9.3,
# core/tests/e2e/README.md): part A, no removal, prints E2E ARCHIVE A
# PASS; part B, removal, then prints E2E ARCHIVE B PASS.
e2e-archive: $(filter $(CURDIR)/.tools/restic,$(RELICAL_RESTIC))
	RELICAL_RESTIC=$(RELICAL_RESTIC) core/tests/e2e/archive-dovecot.sh

build:
	cd core && CGO_ENABLED=0 go build -mod=vendor -trimpath -ldflags "-s -w -X main.version=$(VERSION)" \
		-o ../dist/relical ./cmd/relical

# The Plesk extension package (dist/relical-$(VERSION).zip). build-panel.sh
# builds the core and the extension from `git archive` of one commit
# (BUILD_REF, default HEAD), never from the working tree: commit first.
plesk-ext:
	build/build-panel.sh plesk $(VERSION)

# Relical for WHMCS (billing/whmcs/): composer installs its development tools
# from composer.lock (fetching them once; the shipped modules need none),
# then both PHPUnit suites and PHPStan at level 6. `make test` stays Go only.
# The suites need PHP with pdo_sqlite; tools/test-php runs them in a local
# PHP image when the PHP on the PATH lacks it. The release suite drives
# tools/release.sh, which needs git, tar and zip and no database, so it
# runs on the PHP on the PATH (the PHP image has neither git nor zip).
WHMCS_DIR := billing/whmcs

whmcs-test:
	cd $(WHMCS_DIR) && composer install --no-interaction --no-progress --quiet
	cd $(WHMCS_DIR) && tools/test-php vendor/bin/phpunit --testsuite unit
	cd $(WHMCS_DIR) && tools/test-php vendor/bin/phpunit --testsuite module
	cd $(WHMCS_DIR) && php vendor/bin/phpunit --testsuite release
	cd $(WHMCS_DIR) && vendor/bin/phpstan analyse --no-progress --memory-limit=1G

# The Relical for WHMCS package (dist/relical-for-whmcs-$(WHMCS_VERSION).zip
# and its .sha256), built by tools/release.sh from `git archive` of tag
# whmcs-v$(WHMCS_VERSION), never from the working tree. WHMCS_VERSION
# defaults to Module::VERSION; the tag must exist and the tree be clean.
WHMCS_VERSION ?= $(shell sed -n "s/.*public const VERSION = '\([^']*\)'.*/\1/p" $(WHMCS_DIR)/modules/servers/relical/lib/Support/Module.php)

whmcs-module:
	$(WHMCS_DIR)/tools/release.sh $(WHMCS_VERSION)
