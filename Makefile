# Local dev and test for «IA»: Estadística's harness, cloned (README, «Inicio rápido de desarrollo»).
#
#   `make test`       the static gates in a bare PHP container, no Nextcloud, after `make style`.
#   `make style`      rule 13 of «Estándares de código»: each language's standard tool, as shipped.
#   `make format`     writes what those tools fix.
#   `make instance-*` a throwaway Nextcloud 34 + PostgreSQL 18 + Ollama + the Speech model +
#                     Elasticsearch + the suite's reader (compose.dev.yaml), on DEV_PORT (8093 by default).
#   `make test-seam`  seam 1 (gestion-aio#162): «IA»'s OCS API and occ against that
#                     instance, with the real Model and the real Speech model behind
#                     TaskProcessing and the standard connector, as on the suite.
#   `make test-browser` seam 2 (spec ia#53): headless Chromium against that instance, a
#                     synthetic meeting WAV as the microphone (tests/browser).
#   `make acta-quality` the five synthetic meetings through seam 2, before a release (#67).
#   `make acta-kit`   the quality check with staff's kit, and `make acta-check ACTAS=<dir>` its
#                     pass mark on a folder of Actas from the suite (#69).
#   `make search-quality` how often «IA» finds the right article, document and passage for two sets of
#                     questions, by hand (#213, #316).

IMG := ia-test
DOCKER := docker run --rm -v "$(CURDIR)":/app -w /app $(IMG)
# The instance's compose project and host port. A second instance runs beside the first when
# both are set: make instance-up DEV_PROJECT=ia-dev-b DEV_PORT=8096
DEV_PROJECT ?= ia-dev
DEV_PORT ?= 8093
# compose.dev.yaml reads DEV_PORT, scripts/openapi.sh reads DEV_PROJECT.
export DEV_PROJECT DEV_PORT
COMPOSE := docker compose -f compose.dev.yaml -p $(DEV_PROJECT)
OCC := $(COMPOSE) exec --user www-data nextcloud php occ

# The suite's Model, as gestion-aio's aps/provisionador/model.json pins it: Ollama pulls by tag
# and the harness refuses any other digest (make model-check). Move both with the suite's pin.
MODEL := gemma4:e2b
MODEL_DIGEST := sha256:b37049369adfe3d2b653af0ab301a062ca5cbe96ace6aa0d3f2559ee9b563fc2
# The embedding model of «Buscar en documentos», pinned the same way: the one measured in APS-Conecta/ia#209.
EMBEDDING_MODEL := bge-m3:latest
EMBEDDING_DIGEST := sha256:7907646426070047a77226ac3e684fbbe8410524f7b4a74d02837e43f2146bab
# The store apps, each at one version of nextcloud-releases on GitHub and that archive's SHA-256. The suite
# installs the App Store's newest: move a pin when the App Store has a newer version for Nextcloud 34.
CONNECTOR := integration_openai
CONNECTOR_VERSION := 4.5.2
CONNECTOR_SHA256 := ca08bcde90962e8f920f00db664a9cb286a3073a165099f38e742ec4c4da3717
GROUPFOLDERS_VERSION := 22.0.8
GROUPFOLDERS_SHA256 := 627c5f0f360c036d2c51ec5cec6a15b800b151338beba215e2ef76334832a01b
APP_RELEASES := https://github.com/nextcloud-releases
# What «IA local» imports for the connector on the suite (gestion-aio's local_ai.py and #167). The
# Model thinks by default, which spends max_tokens before it answers: reasoning_effort none stops it.
# The speech address sends audio to the Speech model (compose.dev.yaml), whose one model takes any
# model name, while text stays on Ollama (spec ia#53). The last two are the addresses of Elasticsearch, as
# AIO writes it, and of the suite's reader, as the «IA» contract does (gestion-aio's CONTEXT.md).
SETTINGS := {"apps": {"$(CONNECTOR)": {"url": "http://ollama:11434/v1", "default_completion_model_id": "$(MODEL)", \
	"chat_endpoint_enabled": "1", "request_timeout": "900", "max_tokens": "1000", \
	"llm_extra_params": "{\"reasoning_effort\": \"none\"}", \
	"stt_url": "http://speech:8000/v1", "default_stt_model_id": "parakeet"}, \
	"fulltextsearch_elasticsearch": {"elastic_host": "http://elastic:dev@fulltextsearch:9200"}, \
	"ia": {"reader_url": "http://reader:8000/"}}}
# AIO's TaskProcessing worker: one process, restarted when its lifetime ends. AIO's lasts 300 s;
# this one 30 s, as it reads config.php once per run and a seam test moves the server's timezone
# (SeamTestCase::timezone).
WORKER := while :; do php occ background-job:worker -t 30 'OC\TaskProcessing\SynchronousBackgroundJob'; done

# What a registry or GitHub can refuse for a moment, tried three times: $(call attempts,<what>,<command>).
attempts = for attempt in 1 2 3; do \
		$(2) && break; \
		if [ $$attempt = 3 ]; then echo "::error::$(1) failed on attempt 3"; exit 1; fi; \
		echo "$(1) failed (attempt $$attempt of 3); retrying in 60 s."; sleep 60; \
	done

# A pull for attempts to try again: only when docker prints that the registry refuses for a moment (429, 5xx) or gives
# no answer. Any other failure, as an image or a digest that no registry has, ends the recipe at once (#285).
# $(call pull,<command>).
REFUSED := : (429|5[0-9][0-9]) |EOF|timeout|deadline exceeded|connection re(set|fused)
pull = { answer=$$($(1) 2>&1) || { echo "$$answer"; echo "$$answer" | grep -qE '$(REFUSED)' || exit 1; false; }; }

# A store app from its archive, downloaded only when the cache does not hold it at the pinned SHA-256: GitHub can
# refuse a download, and Nextcloud's app:enable and app:install each download a missing app in one attempt (#280),
# so app:enable runs once the app is in custom_apps. $(call store-app,<app>,<version>,<SHA-256>).
define store-app
	$(COMPOSE) exec --user www-data nextcloud test -d custom_apps/$(1) || { \
		archive=$(HOME)/.cache/ia-apps/$(1)-$(2).tar.gz; held() { echo "$(3)  $$archive" | sha256sum --check --quiet; }; \
		held 2>/dev/null || $(call attempts,The download of $(1) $(2),curl -fsSL --create-dirs -o "$$archive" \
			$(APP_RELEASES)/$(1)/releases/download/v$(2)/$(1)-v$(2).tar.gz && held); \
		$(COMPOSE) exec -T --user www-data nextcloud tar -xz -C custom_apps < "$$archive"; }
	$(OCC) app:enable $(1)
endef

.PHONY: test style format bundles build-test-image deps instance-up instance-occ instance-down instance-logs instance-clean model-check speech-check acta-short acta-kit acta-check acta-quality search-quality test-seam test-seam-suite test-seam-phases test-browser openapi model-digest app-versions clean

# The images that Dockerfile.test names are pulled first: the build needs no registry for an image that docker holds,
# so a refused pull is tried again and a build error is not.
build-test-image:
	for image in $$(sed -nE 's/^(FROM |COPY --from=)([^ ]+).*/\2/p' Dockerfile.test); do \
		docker image inspect "$$image" >/dev/null 2>&1 || $(call attempts,The pull of $$image,$(call pull,docker pull "$$image")); \
	done
	docker build -q -f Dockerfile.test -t $(IMG) . >/dev/null

# Vendor lands through the container, so no host PHP is needed.
deps: build-test-image
	$(DOCKER) composer install --no-interaction --no-progress

test: style
	$(DOCKER) vendor/bin/phpunit --configuration phpunit.xml --testdox

# One code style per language (rule 13): JS and Vue with Nextcloud's ESLint config (eslint.config.mjs, on the host:
# npm ci first), PHP with Nextcloud's coding standard through php-cs-fixer (.php-cs-fixer.dist.php), Python with ruff
# (ruff.toml) and shell with shellcheck, the last three in the test image. Every check runs before the target fails,
# so one run names every line to change.
STYLE := status=0; \
	vendor/bin/php-cs-fixer check --diff || status=1; \
	ruff format --check --diff || status=1; \
	ruff check || status=1; \
	shellcheck scripts/*.sh || status=1; \
	exit $$status

style: deps
	npm run lint-js && node --test tests/lint/browser-specs.test.mjs; status=$$?; \
	$(DOCKER) sh -c '$(STYLE)' || status=1; \
	exit $$status

# shellcheck fixes nothing: what it finds is changed by hand.
format: deps
	-npm run lint-js -- --fix
	$(DOCKER) sh -c 'vendor/bin/php-cs-fixer fix && ruff format && ruff check --fix'

# js/ is built, not committed: the release builds it before packing. This asserts the bundle
# and its licence file exist, the failure pack-app itself cannot see. The capture worklet bundles
# no library, so it has no licence file.
BUNDLES := main.js main.js.LICENSE.txt files.js files.js.LICENSE.txt flow.js flow.js.LICENSE.txt \
	escriba-worklet.js

bundles:
	npm run build
	@for f in $(BUNDLES:%=js/ia-%); do \
		test -s "$$f" || { echo "::error::npm run build produced no $$f"; exit 1; }; \
	done

# The connector gets the settings «IA local» gives it on the suite (gestion-aio#167). The enable
# runs the app's migrations as a clinic's occ app:enable does.
instance-up:
	# With no models cached, Docker would make their folder's parent too, as root, and the store apps' archives go there.
	mkdir -p $(HOME)/.cache
	$(call attempts,The pull of the instance's images,$(call pull,$(COMPOSE) pull --policy missing))
	$(COMPOSE) up -d --wait
	# The Model, pulled only when Ollama does not hold it at the pinned digest, asked from the
	# instance's Nextcloud container (model-held, as model-check asks it at the gate): ollama pull
	# asks registry.ollama.ai for its manifest even when every blob is already present, and a
	# registry outage there fails the job with the Model cached (#83). CI restores the Model's
	# directory by that digest and instance-clean keeps it, so the blobs usually are present; the
	# suite's provisionador asks Ollama the same question before the suite pulls (local_ai.py). The
	# pull is retried before the job fails, as an outage can also meet a cold cache's pull, which
	# ollama pull resumes (gestion-aio's suite.py).
	$(COMPOSE) exec --user www-data nextcloud php custom_apps/ia/scripts/model-held.php $(MODEL) $(MODEL_DIGEST) \
		|| $(call attempts,The Model's pull,$(COMPOSE) exec ollama ollama pull $(MODEL))
	# The embedding model, the same way.
	$(COMPOSE) exec --user www-data nextcloud php custom_apps/ia/scripts/model-held.php $(EMBEDDING_MODEL) $(EMBEDDING_DIGEST) \
		|| $(call attempts,The embedding model's pull,$(COMPOSE) exec ollama ollama pull $(EMBEDDING_MODEL))
	# Docker creates custom_apps/ root-owned for this repo's bind mount, and the store apps
	# are unpacked there.
	$(COMPOSE) exec nextcloud chown www-data:www-data /var/www/html/custom_apps
	# libfaketime: a seam test runs a tick later than now, as a server would half an hour on.
	$(COMPOSE) exec nextcloud sh -c 'apt-get update -qq && apt-get install -y -qq --no-install-recommends libfaketime >/dev/null'
	$(call store-app,$(CONNECTOR),$(CONNECTOR_VERSION),$(CONNECTOR_SHA256))
	# Team folders, as on the suite: «IA» never reads the «Recursos Humanos» one.
	$(call store-app,groupfolders,$(GROUPFOLDERS_VERSION),$(GROUPFOLDERS_SHA256))
	echo '$(SETTINGS)' | $(COMPOSE) exec -T --user www-data nextcloud php occ config:import
	# The «IA» contract's embedding model (gestion-aio#375): config:import takes no array.
	$(OCC) config:app:set ia embeddings --type=array --value='{"url": "http://ollama:11434/", "model": "$(EMBEDDING_MODEL)"}'
	$(OCC) app:enable ia
	# Restart AFTER enabling: the web workers cache the route collection and the enabled apps
	# in APCu, and occ cannot invalidate it (Estadística's Makefile, farmacia d4b7e43).
	$(COMPOSE) restart nextcloud
	$(COMPOSE) up -d --wait
	$(COMPOSE) exec -d --user www-data nextcloud sh -c "$(WORKER)"
	@echo "Instance ready at http://localhost:$(DEV_PORT) (admin / admin)"

# Run any occ command:  make instance-occ CMD="app:list"
instance-occ:
	$(OCC) $(CMD)

instance-down:
	$(COMPOSE) down

# What tells why a seam shard is red, for its job's log (ci.yml, job seam): what «IA» logged from warning up, and the last
# lines of the reader, its parser and Elasticsearch. None holds a document's text: the reader and its parser print errors
# by class, and scripts/log-lines.php says what it takes of the others. A log that isn't there leaves the rest;
# Elasticsearch's lines go through the script in Nextcloud's container, so they need it running.
instance-logs:
	-$(COMPOSE) exec -T --user www-data nextcloud sh -c 'php custom_apps/ia/scripts/log-lines.php < data/nextcloud.log'
	-$(COMPOSE) logs --timestamps --tail 50 reader reader-parser
	-$(COMPOSE) logs --no-log-prefix --tail 50 fulltextsearch | $(COMPOSE) exec -T --user www-data nextcloud php custom_apps/ia/scripts/log-lines.php

# Wipe the instance including its database. The Model stays in its own directory.
instance-clean:
	$(COMPOSE) down -v

# The Model answers one core:text2text task through TaskProcessing, at the pinned digest; Ollama holds the embedding
# model at its own.
model-check:
	$(COMPOSE) exec --user www-data nextcloud php custom_apps/ia/scripts/model-held.php $(EMBEDDING_MODEL) $(EMBEDDING_DIGEST)
	$(COMPOSE) exec --user www-data nextcloud php custom_apps/ia/scripts/model-check.php $(MODEL) $(MODEL_DIGEST)

# The Speech model answers one core:audio2text task through TaskProcessing, in Spanish.
speech-check:
	$(COMPOSE) exec --user www-data nextcloud php custom_apps/ia/scripts/speech-check.php custom_apps/ia/tests/seam/fixtures/pregunta-chilena.wav

# Seam 1 in shards by test class, each on an instance of its own in CI (ci.yml, job seam): each
# shard is a testsuite of phpunit.seam.xml, which lists its classes. test-seam-suite-N: one suite
# shard, suite-N. test-seam-suite: every suite shard at once. test-seam-phases: the
# Speech model paused, so that its requests hang, first: no task of «IA» is waiting yet, so
# TaskProcessing's one worker hangs on the group's own Piece. Then the groups that need the
# instance changed between two phases: Ollama stopped mid-task and started again, Nextcloud
# restarted mid-Run, the Speech model stopped, and the Model down. Last, the group whose run
# engine ticks a week ahead, when every Meeting still open on the instance ends. test-seam runs
# every shard, on one instance.
PHPUNIT := $(COMPOSE) exec --user www-data -w /var/www/html/custom_apps/ia nextcloud \
	php vendor/bin/phpunit --configuration phpunit.seam.xml --testdox
test-seam: test-seam-suite test-seam-phases

test-seam-suite: model-check speech-check
	$(PHPUNIT) --exclude-testsuite phases

test-seam-suite-%: model-check speech-check
	$(PHPUNIT) --testsuite suite-$*

test-seam-phases: model-check speech-check
	$(COMPOSE) pause speech
	$(PHPUNIT) --group speech-stuck; status=$$?; $(COMPOSE) unpause speech; exit $$status
	$(PHPUNIT) --group ollama-stop-a
	$(COMPOSE) stop ollama
	$(COMPOSE) up -d --wait ollama
	$(PHPUNIT) --group ollama-stop-b
	$(PHPUNIT) --group restart-a
	$(COMPOSE) restart nextcloud
	$(COMPOSE) up -d --wait
	$(COMPOSE) exec -d --user www-data nextcloud sh -c "$(WORKER)"
	$(PHPUNIT) --group restart-b
	$(COMPOSE) stop speech
	$(PHPUNIT) --group speech-down; status=$$?; $(COMPOSE) up -d --wait speech; exit $$status
	$(COMPOSE) stop ollama
	$(PHPUNIT) --group model-down; status=$$?; $(COMPOSE) up -d --wait ollama; exit $$status
	$(PHPUNIT) --group forgotten

# Seam 2, after the Speech model answers: Playwright's Chromium (npx playwright install chromium)
# records through its fake microphone on the instance's page. SHARD=1/3 runs one shard of three, as CI does.
test-browser: speech-check
	npx playwright test -c tests/browser $(if $(SHARD),--shard=$(SHARD))

# tools/acta-quality/generate.py in a throwaway Python container with Piper, at the versions its
# voices were checked with (#67).
ACTA := tools/acta-quality
VOICE := docker run --rm --memory 2g --user "$$(id -u):$$(id -g)" -e HOME=/tmp -v "$(CURDIR)":/app -w /app python:3.12-slim \
	sh -c 'pip install -q --user --disable-pip-version-check --no-warn-script-location --root-user-action=ignore piper-tts==1.3.0 onnxruntime==1.32.0 && python $(ACTA)/generate.py "$$@"' generate

# Seam 2's short CI meeting, committed: written again only when its script in generate.py changes.
acta-short:
	$(VOICE) --short tests/browser/fixtures/reunion-corta.wav

# The five synthetic meetings in $(ACTA)/out: each one's WAV, the key, and its script and checker
# sheet for the quality check with staff (#69), as generate.py's header says.
acta-kit:
	$(VOICE) $(ACTA)/out

# The quality check's pass mark (#69, spec ia#53): the Actas in ACTAS, each <slug>.odt as the key
# names it, against the key acta-kit wrote. Exits 1 below the pass mark. ACTAS may be any folder:
# it is mounted read-only, and a folder that does not exist is refused.
acta-check: build-test-image
	docker run --rm -v "$(CURDIR)":/app --mount type=bind,src="$(abspath $(ACTAS))",dst=/actas,readonly -w /app $(IMG) \
		php $(ACTA)/compare.php --pass-mark $(ACTA)/out/key.json /actas

# The five synthetic meetings, each recorded through «IA»'s page as seam 2 records one, and each
# Acta's Acuerdos and Pendientes found against the key: a report, never a gate (the pass mark is
# the quality check's, make acta-check). Needs the instance (make instance-up) and Playwright's
# Chromium. A meeting whose Acta is not written still gets its line in the report, as «no Acta».
acta-quality: speech-check build-test-image acta-kit
	-ACTA_OUT=$(ACTA)/out npx playwright test -c tests/browser/acta-quality.config.js
	$(DOCKER) php $(ACTA)/compare.php $(ACTA)/out/key.json $(ACTA)/out/actas

# The search quality test on «IA»'s own ranking (tools/search-quality/IaRankingTest.php), the laws and then the
# made-up documents, on the instance: a report, never a gate. tools/search-quality/README.md says what it prints.
search-quality:
	$(PHPUNIT) tools/search-quality/IaRankingTest.php

# Regenerate openapi.json from ApiController's attributes and docblocks.
openapi:
	scripts/openapi.sh

# CI's cache key for the models' directory.
model-digest:
	@echo $(MODEL_DIGEST)-$(EMBEDDING_DIGEST)

# CI's cache key for the store apps' archives.
app-versions:
	@echo $(CONNECTOR)-$(CONNECTOR_VERSION)-groupfolders-$(GROUPFOLDERS_VERSION)

clean:
	docker rmi $(IMG) 2>/dev/null || true
