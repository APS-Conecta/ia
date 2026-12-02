<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# 3. Actas live inside «IA», not in an app of their own

Accepted, 2026-11-29 (grill for «Escriba Virtual», spec APS-Conecta/ia#53).

«Escriba Virtual» is a section of «IA», not a separate app. Turning a Meeting into an Acta is AI work end to end, and «IA»
already carries what that work needs: queued tasks through Nextcloud's AI layer, retries, recovery after a restart,
«Estado», retention and the privacy review. An app of its own would rebuild all of it, or depend on «IA» and make two
apps that must be installed and upgraded together.

## Considered Options

- Own app calling the AI layer directly: duplicates «IA»'s run engine and status page.
- Own app delegating to «IA»: two apps coupled at install and upgrade time for one feature.
