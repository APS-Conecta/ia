<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# 6. «IA» is the suite's AI home

Accepted, 2026-12-07 (owner's grill, spec [APS-Conecta/ia#110](https://github.com/APS-Conecta/ia/issues/110)).

«IA» holds Reviews, Bulletins and «Escriba Virtual» (ADR 0003). Four rules say where the suite's AI work lives:

- **A new AI feature is a section of «IA».** It adds only the feature and reuses «IA»'s plumbing: Model access
  (`ModelGateway`, the only caller of TaskProcessing), the run engine (`Runs::tick`, which moves each kind of Run
  through its `Kind`) with its retries (`Run::retry`), Off hours (`Settings::isOffHours`), «Estado»'s entries
  (`Kind::about`, listed by `Estado::view`) and the retention job (`RetentionJob`).
- **An app that needs only a short AI answer asks Nextcloud's AI layer itself**, as Estadística's nota does, without
  depending on «IA». It then works with any provider the admin sets.
- **The installer holds the machinery underneath.** Apps hold what staff use. gestion-aio holds the model server
  («IA local»'s Ollama) and the Model pin
  ([gestion-aio ADR 0001](https://github.com/APS-Conecta/gestion-aio/blob/4c30d69c54e23aaa99c49e05ee88406100473a12/docs/adr/0001-the-suite-ai-runs-ollama-in-the-suite-with-one-pinned-model.md),
  [0002](https://github.com/APS-Conecta/gestion-aio/blob/4c30d69c54e23aaa99c49e05ee88406100473a12/docs/adr/0002-the-suite-ai-s-model-is-gemma4-e2b.md))
  and the Speech model container
  ([0004](https://github.com/APS-Conecta/gestion-aio/blob/4c30d69c54e23aaa99c49e05ee88406100473a12/docs/adr/0004-speech-to-text-runs-parakeet-in-its-own-container.md)),
  and a suite app must reach the Model and the Speech model only through Nextcloud's AI layer
  ([0005](https://github.com/APS-Conecta/gestion-aio/blob/4c30d69c54e23aaa99c49e05ee88406100473a12/docs/adr/0005-our-apps-reach-the-model-only-through-nextclouds-ai-layer.md)
  for the Model,
  [0004](https://github.com/APS-Conecta/gestion-aio/blob/4c30d69c54e23aaa99c49e05ee88406100473a12/docs/adr/0004-speech-to-text-runs-parakeet-in-its-own-container.md)
  for the Speech model). Two exceptions. The first, amended 2026-12-25 (APS-Conecta/ia#134) with the installer's ADRs
  [0005](https://github.com/APS-Conecta/gestion-aio/blob/4e5d1260fda1ca387bb6fa7ee6022fc60188c594/docs/adr/0005-our-apps-reach-the-model-only-through-nextclouds-ai-layer.md)
  and [0006](https://github.com/APS-Conecta/gestion-aio/blob/4e5d1260fda1ca387bb6fa7ee6022fc60188c594/docs/adr/0006-the-suite-ai-serves-a-model-of-the-release-s-list-fitted-to-each-server.md):
  «Modelo» in «Configuración» manages Models on the Engine itself (`Engine`). It downloads one, checks that it
  answers one fixed word, points the standard connector at it and deletes the one it replaced, or the one it downloaded
  when the switch fails (APS-Conecta/ia#251). On a server whose contract names a graphics card (`gpu_vendor`), it also
  asks the Engine whether the Model in use is loaded with nothing on the card (APS-Conecta/ia#250). The second, amended 2026-12-26 (APS-Conecta/ia#213) with the installer's
  APS-Conecta/gestion-aio#375: «Buscar en documentos» asks the Engine for the vectors of its Passages and of each
  Question (`Embeddings`), at the address and of the embedding model that the installer's contract gives (`embeddings`),
  because Nextcloud 34's AI layer has no task that gives a vector. The embedding model writes nothing. All that the Model
  writes still goes through Nextcloud's AI layer.
- **Buscador Documental stays outside the suite**, archived in its own repo. «IA» reuses one part of it, amended
  2026-12-25 (APS-Conecta/ia#210): its worker, which turns a file into passages, scans included. It runs as the suite's
  reader, an image gestion-aio builds and pins (gestion-aio#ADR-0008), with no database, queue or vectors, and «Buscar en
  documentos» asks it over HTTP (`DocumentReader`). «IA»'s privacy review covers «IA» alone and is its release gate 1 (APS-Conecta/gestion-aio#164).

Every «IA» section follows the org's
[«Estándares de código»](https://aps-conecta.github.io/documentation/desarrollo/estandares-de-codigo.html), rules 1
(language), 2 (KISS), 3 (YAGNI), 4 (DRY) and 5 (SOLID) among them.

## Considered Options

- One repo for Buscador Documental and «IA»: rejected. They share no code and run two stacks: Buscador reads scans and
  computes meaning vectors in Python and calls a model server directly, while «IA» asks the Model in PHP through
  Nextcloud's AI layer. And Buscador stays outside the suite.
- Separate AI apps sharing a library: rejected. Each app would repeat its menu entry, its settings and its privacy
  review.
- Moving the AI services (the model server, the Model pin and the Speech model container) into this repo: rejected.
  An app cannot run containers, and the installer pins them in its signed release.

## Consequences

- A Nextcloud admin changes the Model in «Configuración» › «General» › «Modelo», among those the installer's contract
  offers for the server, and points it at another machine in Nextcloud's AI settings, both with no app release. While
  it points at another machine, «Modelo» offers no switch.
- Only a Suite release moves the model server, the Model pin or the Speech model container (gestion-aio ADR 0001,
  0004); «IA»'s own pins follow the suite's (`AGENTS.md`).
