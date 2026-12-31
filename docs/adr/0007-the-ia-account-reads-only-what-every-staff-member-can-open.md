<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# 7. The IA account reads only what every staff member can open

Accepted, 2026-12-17 (spec APS-Conecta/IntraVox#34, Implementation Decisions, ia).

A Bulletin's Run acts as its actor, the first active member of its Editor group, by id, who can open every Source
(`Bulletins::actor`) — or, when the Bulletin is marked to read as the IA account, that account: an Editor may open more
than every staff member can, so a Resumen could draw on a folder none of its Readers may read. The weekly Bulletin the
spec sets up («Resumen del establecimiento») has every staff member who uses «IA» as its Reader (ADR 0009), all of them
the day «IA» is open to all, so it is read as a dedicated account instead: the IA account, a member of «Todo el
personal» (`all-staff`) only, and so limited to what every staff member can open (ADR 0001), never a private folder.

The IA account, `ia-lectura`, is created by «IA» when it is installed or upgraded and the account is missing
(`IaAccount::run`, a repair step in `appinfo/info.xml`): disabled for login, with no quota and a password nobody
knows, like the Recordings account (ADR 0005). Where «Todo el personal» does not exist, on a Nextcloud without the
suite, the account is still made, in no group. An account already there is left as it is, never re-enabled and
never regrouped. A Bulletin's Run acts as its actor (`Bulletins::actor`); the Bulletin
`occ ia:bulletin:preset` makes reads its Sources as this account.

## Considered Options

- Keep reading as an Editor (`Bulletins::actor`): which Editor happens to be the actor would quietly decide what
  the Bulletin reads, and a private folder could be among its Sources.
- A group of its own for the account, beside «Todo el personal»: one more group for the installer to keep, for no
  limit the staff group does not already give.

## Consequences

- One more disabled account, `ia-lectura`, shows in the admin's list of accounts.
- A Bulletin marked to read as the IA account has its Run act as it (`Bulletins::actor`), and a Source the account
  cannot open fails the Run, naming it, as a missing actor does.
- `occ ia:bulletin:preset` (`BulletinPreset::execute`) finds the folders it is given in this account's Files and
  marks the Bulletin it makes to read as it; a folder the account does not see is named and nothing is made.
- The Directorio the spec adds to «Inicio» hides the account with the service-account group gestion-aio keeps
  (APS-Conecta/IntraVox#34).
