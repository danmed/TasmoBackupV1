# make help lists what there is. Settings of your own, such as TEST_REPO, go
# into Makefile.local, which git ignores.
-include Makefile.local

VERSION := $(shell sed -n 's/^version: *"\(.*\)"/\1/p' HA_addon/config.yaml)
# The image that build makes and the tests use
IMAGE ?= tasmobackup:test
# Where a release goes, Home Assistant takes it from there, and where publish-test
# goes
REPOS ?= danmed/tasmobackupv1
TEST_REPO ?=
UPSTREAM ?= https://github.com/danmed/TasmoBackupV1
FORK ?= $(shell git remote get-url origin | sed 's,\.git$$,,; s,.*[:/]\([^/]*/[^/]*\)$$,\1,')
# As docker calls them, Home Assistant says aarch64 for arm64
ARCHS ?= amd64 arm64
# For the tests outside of the image, 8.0 to 8.5
PHP ?= 8.5
TEST_IMAGE := tasmobackup-php:$(PHP)
RUN_TEST := docker run --rm -v "$(CURDIR)":/app:ro -w /app
RUN_LANG := docker run --rm --user $$(id -u):$$(id -g) -v "$(CURDIR)":/app -w /app $(TEST_IMAGE)

ha_arch = $(if $(filter arm64,$(1)),aarch64,$(1))
# $(call build,arch,names of the image,options)
define build
docker buildx build --platform linux/$(1) --pull --provenance=false \
	--build-arg BUILD_ARCH=$(call ha_arch,$(1)) \
	--build-arg BUILD_DATE=$$(date -u +%Y-%m-%dT%H:%M:%SZ) \
	--build-arg BUILD_REF=$$(git rev-parse --short HEAD) \
	--build-arg BUILD_VERSION=$(VERSION) $(foreach n,$(2),-t $(n)) $(3) .

endef
# The names of one architecture, $(call names,arch,repositories), and one name
# for all of them, $(call manifest,repository,tags)
names = $(foreach r,$(2),$(r):$(VERSION)-$(call ha_arch,$(1)))
# 2.00.00 is also 2.00, 2 and latest.
TAGS = $(VERSION) $(basename $(VERSION)) $(firstword $(subst ., ,$(VERSION))) latest
define manifest
docker buildx imagetools create $(foreach t,$(2),-t $(1):$(t)) \
	$(foreach a,$(ARCHS),$(call names,$(a),$(1)))

endef

.PHONY: help build build-all publish publish-test push-images manifest copy release \
	check-release check-master test test-live test-image test-ui test-kubernetes php-image \
	pot update-po mo

help:
	@echo 'Images'
	@echo '  build            the image for this machine, as $(IMAGE)'
	@echo '  build-all        for $(ARCHS), to see that it builds, nothing is kept'
	@echo '  publish-test     both to TEST_REPO, as $(VERSION)'
	@echo 'Releases, now $(VERSION)'
	@echo '  release          push the tag to origin, your fork, wait for the tests and'
	@echo '                   your approval, and open the pull request'
	@echo '  publish          build and push from here instead, to'
	@echo '                   $(REPOS)'
	@echo 'Tests'
	@echo '  test             the PHP tests, PHP=8.0 to 8.5 picks another version'
	@echo '  test-image       the image, in networks and with databases of its own'
	@echo '  test-ui          the pages in Chrome'
	@echo '  test-kubernetes  on a local cluster, FAMILY=ipv4, ipv6 or dual'
	@echo '  test-live        read only, with real devices'
	@echo 'Languages'
	@echo '  pot              refresh the template from the source'
	@echo '  update-po        and merge it into every language'
	@echo '  mo               compile the languages for a run without docker'

# ---- images ----------------------------------------------------------

BUILD_ARCH ?= $(shell docker version -f '{{.Server.Arch}}')

build:
	$(call build,$(BUILD_ARCH),$(IMAGE),--load)

# Another architecture than the one of this machine needs an emulator, see
# https://docs.docker.com/build/building/multi-platform/
build-all:
	$(foreach a,$(ARCHS),$(call build,$(a),$(IMAGE)-$(a),--output type=cacheonly))

# ---- releases --------------------------------------------------------

check-release:
	@[ "$${GITHUB_REF_NAME:-$(VERSION)}" = '$(VERSION)' ] || \
	    { echo "The tag is $$GITHUB_REF_NAME, but HA_addon/config.yaml has the version $(VERSION)."; exit 1; }
	@git diff --quiet HEAD || { echo 'There are changes that are not committed.'; exit 1; }
	@[ "$$(git rev-parse -q --verify 'refs/tags/$(VERSION)^{commit}')" = "$$(git rev-parse HEAD)" ] || \
	    { echo 'HEAD has no tag $(VERSION), the version in HA_addon/config.yaml.'; exit 1; }
	@grep -q '^# $(VERSION)$$' HA_addon/CHANGELOG.md || \
	    { echo 'HA_addon/CHANGELOG.md has nothing about $(VERSION).'; exit 1; }

# An older version must not become the latest one again.
check-master:
	@git fetch -q $(UPSTREAM) master
	@git merge-base --is-ancestor FETCH_HEAD HEAD || \
	    { echo 'The master branch of $(UPSTREAM) has commits that this version does not have.'; exit 1; }

# Home Assistant offers what is on the master branch of upstream, so the pull
# request comes last, when the image is there. This can be stopped and run again.
release: check-release check-master
	git push origin refs/tags/$(VERSION) HEAD:refs/heads/release-$(VERSION)
	@echo 'Try the images, then approve the production job:'
	@echo 'https://github.com/$(FORK)/actions'
	@for i in 1 2 3 4 5 6 7 8 9 10 11 12; do \
	    run=$$(gh run list -R $(FORK) -w build.yml -b $(VERSION) -c $$(git rev-parse HEAD) -L 1 \
	        --json databaseId --jq '.[].databaseId'); \
	    [ -z "$$run" ] || exec gh run watch $$run -R $(FORK) -i 30 --exit-status; \
	    sleep 5; \
	done; echo 'GitHub did not start. Are the workflows on, in the Actions tab of $(FORK)?'; exit 1
	@$(foreach r,$(REPOS),docker buildx imagetools inspect $(r):$(VERSION) > /dev/null &&) true
	gh pr create -R $(patsubst https://github.com/%,%,$(UPSTREAM)) --base master \
	    --head $(firstword $(subst /, ,$(FORK))):release-$(VERSION) --title 'Release $(VERSION)' \
	    --body 'The images are tested and on Docker Hub. Merging this offers $(VERSION) to Home Assistant. Please use "Create a merge commit", so the tag stays a part of master.'

publish: check-release check-master
	$(foreach a,$(ARCHS),$(call build,$(a),$(call names,$(a),$(REPOS)),--push))
	$(MAKE) manifest
	@echo 'Now the version can go to the master branch of upstream. Home Assistant'
	@echo 'offers it from there.'

publish-test:
	@[ -n "$(TEST_REPO)" ] || { echo 'Set TEST_REPO, in Makefile.local for example.'; exit 1; }
	$(foreach a,$(ARCHS),$(call build,$(a),$(call names,$(a),$(TEST_REPO)),--push))
	$(call manifest,$(TEST_REPO),$(VERSION))

# For the workflow, which has built and tested them as tasmobackup:<arch>.
push-images:
	$(foreach a,$(ARCHS),$(foreach n,$(call names,$(a),$(REPOS)),docker tag tasmobackup:$(a) $(n) && docker push $(n) &&)) true
	$(MAKE) manifest

manifest:
	$(foreach r,$(REPOS),$(call manifest,$(r),$(TAGS)))

# The same images under another name, make copy FROM=<repository> TO=<repository>
copy:
	$(foreach a,$(ARCHS),docker buildx imagetools create --prefer-index=false \
	    -t $(call names,$(a),$(TO)) $(call names,$(a),$(FROM)) &&) \
	docker buildx imagetools create $(foreach t,$(TAGS),-t $(TO):$(t)) $(FROM):$(VERSION)

# ---- tests -----------------------------------------------------------

php-image:
	docker build -q --build-arg PHP=$(PHP) -t $(TEST_IMAGE) - < tests/Dockerfile

test: php-image
	$(RUN_TEST) $(TEST_IMAGE) php tests/run.php

# What it asks for is in tests/test_live.php.
#   TB_LIVE_RANGE=192.0.2.1-254 make test-live
#   TB_LIVE_DEVICE=192.0.2.20,192.0.2.21 make test-live
test-live: php-image
	$(RUN_TEST) --network host -e TB_LIVE_RANGE -e TB_LIVE_DEVICE \
	    -e TB_LIVE_USER -e TB_LIVE_PASSWORD -e TB_LIVE_MIN \
	    $(TEST_IMAGE) php tests/run.php live

test-image:
	tests/image/run.sh $(IMAGE)

test-ui:
	tests/ui/run.sh $(IMAGE) $(PICTURES)

FAMILY ?= ipv4 ipv6 dual
test-kubernetes:
	for f in $(FAMILY); do tests/image/kubernetes.sh $(IMAGE) $$f || exit 1; done

# ---- languages -------------------------------------------------------

pot: php-image
	$(RUN_LANG) sh -c 'xgettext --from-code=UTF-8 --language=PHP \
	    --keyword --keyword=t --keyword=tn:1,2 --package-name=TasmoBackup \
	    --package-version=$(VERSION) \
	    --msgid-bugs-address=https://github.com/danmed/TasmoBackupV1/issues \
	    --add-comments=TRANSLATORS --sort-by-file \
	    -o locale/tasmobackup.pot *.php lib/*.php'
	@echo "strings: $$(grep -c '^msgid ' locale/tasmobackup.pot)"

update-po: pot
	$(RUN_LANG) sh -c 'for po in locale/*/LC_MESSAGES/tasmobackup.po; do \
	    msgmerge --quiet --update --backup=none $$po locale/tasmobackup.pot || exit 1; done'

mo: php-image
	$(RUN_LANG) sh -c 'for po in locale/*/LC_MESSAGES/tasmobackup.po; do \
	    msgfmt -o "$${po%.po}.mo" "$$po" || exit 1; done'
