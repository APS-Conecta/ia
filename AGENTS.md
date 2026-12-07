# AGENTS.md — «IA»

Nextcloud 34 app for APS Conecta Gestión, next to Nextcloud's Assistant: it reviews documents and writes Bulletins
with the suite's local Model. The spec is APS-Conecta/gestion-aio#162; its tickets live in this repo.

## Working rules

- **Standards:** the org's code rules are the docs site's [«Estándares de código»](https://aps-conecta.github.io/documentation/desarrollo/estandares-de-codigo.html) page.
- **Names:** code is English, but a domain term keeps the meaning and spelling `CONTEXT.md` gives it (Review,
  Bulletin, Edition, Reading, «Para ti»). Never rename a table, column, route, controller action (an OpenAPI
  operation id) or API field once it ships.
- **One path to the Model:** «IA» reaches it only through TaskProcessing and the standard connector, never by calling
  the model server (gestion-aio ADR 0005). Never `runTask` inside a web request.
- **Tests at two seams** (gestion-aio#162 and spec ia#53, Testing Decisions). Seam 1, `tests/seam/`, reaches the app
  only through its OCS API and occ, against the throwaway instance with the real Model and Speech model. Seam 2,
  `tests/browser/`, is headless Chromium (Playwright) on «IA»'s page in the same kind of instance, a synthetic
  meeting WAV as the microphone: it acts as a person does and may assert what the page shows and the requests it
  sends; a server answer or browser API it needs outside the instance's control is stubbed in the test
  (`page.route`, `page.evaluate`). Neither asserts the Model's or the Speech model's wording beyond «not empty».
  CI runs all of both on every PR (`ci.yml`'s `seam` and `browser` jobs). `seam` runs in shards, each on an
  instance of its own: the testsuites of `phpunit.seam.xml` (`suite-1`, `suite-2`, `suite-3`, `phases`), which list
  their classes. A new seam class must go into one shard, as that file's header says; `MetadataTest` fails on a class in
  no shard or in two. `tests/unit/` holds the static gates,
  nothing else, and `tests/tools/` tests the scripts in `tools/` through their command line. A PR names the seam
  its test lives at; a test at any other seam is a review finding.
- **Gate before opening a PR**, what `ci.yml` and `release.yml` run: `npm ci`; `npm run lint-js`; `make bundles`;
  `make test`; `make deps && make instance-up && make test-seam`; `make test-browser`; `make openapi` with no drift in
  `openapi.json`; then `make instance-clean`. A step you could not run is named in the PR, never reported as passed.
- **`src/` changed → `npm run build`**: `js/` is build output, ignored. Never commit `js/`, `*.js.map` or
  `node_modules/`.
- **Never edit by hand** `package-lock.json`, `composer.lock`, the dependency lists in `package.json` and
  `composer.json` outside a ticket that names the dependency, or `openapi.json` (generated from `ApiController` by
  `make openapi`; MetadataTest and CI fail on drift).
- **Strings:** what a person reads (templates, pages, messages) is Spanish, written as literals, in tú as the mockup
  writes it; this app uses no `t()` / `$l->t()`, like its siblings. Code, comments, commits and PR text are English.
- **Theme only:** `src/` reads Nextcloud's CSS variables and never writes a colour or a font; the suite's theme gives
  the APS palette, Fraunces and Nunito Sans (the org's shared style check, `ci.yml`'s job `style`, enforces it).
- **Code style:** one per language, each language's standard tool as shipped (rule 13 of «Estándares de código»):
  `make style`, the first step of `make test`, checks it, and `make format` writes what the tools fix. Vendored
  code (`lib/Vendor/`) stays out.
- **One ticket per PR**, and it contains every change its description claims.
- **The Model pin** (`MODEL`, `MODEL_DIGEST` in the Makefile) and the Ollama and Speech model images in
  `compose.dev.yaml` follow the suite's pins in gestion-aio; move them only when the suite moves.

## Agent skills

### Issue tracker

GitHub Issues on `APS-Conecta/ia`, via the `gh` CLI. See `docs/agents/issue-tracker.md`.

### Triage labels

Canonical vocabulary, unmodified: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. All
five exist on the repo. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context: [`CONTEXT.md`](CONTEXT.md) for the vocabulary, [`docs/adr/`](docs/adr/) for the decisions. See
`docs/agents/domain.md`. The decision records:

- [0001](docs/adr/0001-the-ai-reads-what-the-person-can-open-without-read-records.md): the AI reads what the person
  can open, without read records.
- [0002](docs/adr/0002-editions-publish-without-approval.md): Editions publish without approval.
- [0003](docs/adr/0003-actas-live-inside-ia.md): Actas live inside «IA», not in an app of their own.
- [0004](docs/adr/0004-actas-are-corrected-in-the-file.md): Actas are written once into the file and corrected there.
- [0005](docs/adr/0005-recordings-stay-out-of-backups.md): Recordings and Transcripts stay out of backups.
- [0006](docs/adr/0006-ia-is-the-suite-s-ai-home.md): «IA» is the suite's AI home.
