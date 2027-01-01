<!-- aps-agent-rules: start f55540fc5da9596de29fe4dbb6eaa3faaa0cceb9; generated, edit in APS-Conecta/.github -->
<!-- SPDX-FileCopyrightText: 2026 APS Conecta -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# AGENTS.md: APS-Conecta/ia

These shared rules are written once in APS-Conecta/.github. The rules of this repo alone sit under "This repo", below the block.

- Language: code, identifiers, comments, tests, commits, PRs and issues are English. Text a person reads is Spanish (es-CL) in «tú». Domain terms keep the spelling `CONTEXT.md` gives them.
- Names: a shipped table, column, route, operation id or API field is never renamed; anything else is renamed only in code the change already touches.
- Change: the smallest change that fixes the root cause. DRY, KISS, YAGNI, SOLID.
- Gate: before a PR, run what CI runs (the "This repo" section lists the commands). A step not run is named in the PR, never reported as passed. Never weaken a gate; fix the input.
- Never hand-edit lockfiles, generated files, or dependency lists outside a ticket that names the dependency.
- One ticket per PR, holding every change its description claims; under 50 added lines of hand-written source (deleted lines don't count; generated output, upstream syncs and text-only rewrites excluded). A text-only rewrite changes only text a person reads (strings, prose and the tests that assert that text), never logic, names or structure.
- Commits and PR titles: English Conventional Commits; trailer `Assisted-by: <agent>:<model>`; author = the identity of `main`'s commits; no `Signed-off-by`; never force-push `main`.
- New files carry SPDX headers (`2026 APS Conecta`, `AGPL-3.0-or-later`).
- Secrets never appear on a command line or in a log.
- Security work starts with the repo's threat model when it has one.
- Cross-repo citations: `APS-Conecta/<repo>#N` and `<repo>#ADR-NNNN`.
- Agent skills: issues on GitHub (`APS-Conecta/ia`) through `gh`, see `docs/agents/issue-tracker.md`; canonical triage labels, see `docs/agents/triage-labels.md`; `CONTEXT.md` plus `docs/adr/`, see `docs/agents/domain.md`.
- `docs/agents/` and `.github/workflows/aps-agent-rules.yml` are rendered with this block from APS-Conecta/.github: edit them there.
<!-- aps-agent-rules: end -->

## This repo

- **Standards:** the org's code rules are the docs site's [«Estándares de código»](https://aps-conecta.github.io/documentation/desarrollo/estandares-de-codigo.html) page.
- **One path to the Model:** «IA» reaches it only through TaskProcessing and the standard connector, never by calling
  the model server (gestion-aio#ADR-0005), but for `Engine`, with which the Model switch downloads, checks and deletes
  Models and «Modelo» learns whether the one in use is on the graphics card, and `Embeddings`, which asks it for the vectors of «Buscar en documentos» and never for text (ADR 0006). Never `runTask` inside a web request.
- **Tests at two seams** (APS-Conecta/gestion-aio#162 and spec ia#53, Testing Decisions). Seam 1, `tests/seam/`, reaches the app
  only through its OCS API and occ, against the throwaway instance with the real Model and Speech model. The
  Engine outcomes that the harness's own can't be made to give (a full disk, a stop half-way, a vector that never comes) come from the
  stand-in `tests/seam/fixtures/engine.php`. The classes of `IndexTestCase` take what the Model writes from it too, but
  for AnswersTest's one test of the real Model. A suite's reader that takes its time on demand comes from
  `tests/seam/fixtures/reader.php`, which can also pass each document on to the harness's own reader and count them.
  AnswersTest, SearchTest, UpkeepTest, MeaningTest, DocumentListTest and ProtectedFoldersTest also ask Elasticsearch itself, for what must
  not be in the index.
  Seam 2, `tests/browser/`, is headless Chromium (Playwright) on «IA»'s page in the same kind of instance, a synthetic
  meeting WAV as the microphone: it acts as a person does and may assert what the page shows and the requests it sends;
  a server answer or browser API it needs outside the instance's control is stubbed in the test (`page.route`,
  `page.evaluate`). Neither asserts the Model's or the Speech model's wording beyond «not empty».
  CI runs all of both on every PR (`ci.yml`'s `seam` and `browser` jobs). `seam` runs in shards, each on an
  instance of its own: the testsuites of `phpunit.seam.xml` (`suite-1` to `suite-6`, `phases`), which list
  their classes. A new seam class must go into one shard, as that file's header says; `MetadataTest` fails on a class in
  no shard or in two. `browser` runs in shards too: Playwright deals the spec files, each file whole, so a spec file must
  pass on a fresh instance and after any other. `tests/unit/` holds the static gates
  and the rules that find a Document date (`DocumentDateTest`), a Document type (`DocumentTypeTest`) and a Count question (`CountQuestionTest`), over texts alone, nothing else, and `tests/tools/` tests the scripts in `tools/` through their command line, and the Makefile's
  `instance-up` and `deps` when a download or an image is refused, and its `instance-logs`. A PR names the seam
  its test lives at; a test at any other seam is a review finding.
- **Gate before opening a PR**, what `ci.yml`, `release.yml`, `aps-agent-rules.yml` and `aps-voice-check.yml` run:
  `npm ci`; `npm run lint-js`; `make bundles`; `make test`; the org's shared style check at the commit the `style` job
  of `.github/workflows/ci.yml` pins; the org's agent rules check at the commit `.github/workflows/aps-agent-rules.yml`
  pins; the org's voice check at the commit and over the paths `.github/workflows/aps-voice-check.yml` names;
  `make deps && make instance-up && make test-seam`; `make test-browser`; `make openapi` with no drift in
  `openapi.json`; then `make instance-clean`.
- **`src/` changed → `npm run build`**: `js/` is build output, ignored. Never commit `js/`, `*.js.map` or
  `node_modules/`.
- **Never edit by hand** `openapi.json` (generated from `ApiController` by `make openapi`; MetadataTest and CI fail
  on drift).
- **Strings:** what a person reads (templates, pages, messages) is written as literals; this app uses no `t()` /
  `$l->t()`.
- **Theme only:** `src/` reads Nextcloud's CSS variables and never writes a colour or a font; the suite's theme gives
  the APS palette, Fraunces and Nunito Sans (the org's shared style check, `ci.yml`'s job `style`, enforces it).
- **Code style:** one per language, each language's standard tool as shipped (rule 13 of «Estándares de código»):
  `make style`, the first step of `make test`, checks it, and `make format` writes what the tools fix. Vendored
  code (`lib/Vendor/`) stays out.
- **The Model pin** (`MODEL`, `MODEL_DIGEST` in the Makefile), the embedding model's (`EMBEDDING_MODEL`, `EMBEDDING_DIGEST`) and the Ollama, Speech model, Elasticsearch and
  reader images in `compose.dev.yaml` follow the suite's pins in gestion-aio; move them only when the suite moves.
- **The store apps' pins** (`CONNECTOR_VERSION`, `GROUPFOLDERS_VERSION` and their `_SHA256` in the Makefile) follow the
  App Store's newest version for Nextcloud 34, which the suite installs.
