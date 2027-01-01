<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# 1. The AI reads what the person can open, without read records

Accepted, 2026-11-18 (grill for the «IA» app).

«IA» lets the Model read whatever the person it works for can open, patient-data apps (Farmacia, Epidemiología)
included. It keeps no read or view log: Reviews and Editions name the file versions they used, but nothing records
who looked at what. Nextcloud's own permissions, checked live, are the only limit, but for the «Recursos Humanos»
folder, which «IA» never reads (recursos-humanos ADR 0004), and the protected folders, which it doesn't read by itself
(ADR 0009). For «Buscar en documentos» it also reads every document in anyone's Files, personal files included, into an
index, whether or not anybody asks (ADR 0008): there the live check decides which passages get out, not what is read.
The Model runs on the suite server, so no data leaves the establishment.

## Considered Options

- Keep patient-data apps out until each is reviewed (the 2026-11-09 suite-AI rule): rejected; the owner chose access
  from day one.
- Record every read in Nextcloud's audit log: rejected, keeping the suite's rule that only confirmed writes are
  audited.
- Read only folders the admin allows: rejected, because permissions already say who may see what. Every folder is read
  unless whoever is responsible for it protects it.

## Consequences

- Patient data may appear in Reviews and Editions, under the same live checks.
- «IA» can't answer "who looked at this data".
- Chile's Ley 21.719 treats health data as sensitive from 15 October 2027, the date in its first transitory article as
  changed by Ley 21.855 (Diario Oficial, 23 November 2026, publication 2907953); counsel confirms it on the official
  text (`docs/legal/counsel-brief.md`). So «IA» has a privacy review of its own (ADR 0006).
