<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# 9. Who uses «IA», and the protected folders

Accepted, 2026-12-31 (spec [APS-Conecta/ia#309](https://github.com/APS-Conecta/ia/issues/309)): who uses «IA» (ticket #310).
The rule of the protected folders comes with ticket #313.

The owner wants «IA» limited, for the time being, to those who run the centre, and wants them to open it to others by
themselves, without a release and without a Nextcloud admin.

- **Who.** A list of group ids in «IA»'s own app config, `ia_groups` (`Settings::iaGroups`), which the installer writes once,
  and Nextcloud's `admin` group, always (`Access::uses`). No list means everybody, so a server whose installer gave none
  goes on as it was; an empty list means the admins alone. Being delegated «IA»'s administration page gives no access.
- **When.** At each request, from the groups Nextcloud gives then. «IA» keeps no copy of a group's members.
- **One door.** `AccessMiddleware`, which Nextcloud runs before every route of every controller of the app, asks
  `Access::uses`: an API route answers 403 with the reason, and the page answers 403 with a text that says «IA» is closed to
  the person and who opens it, naming nobody. No route is excepted. The setup checks, the background jobs and `occ` have no
  person and go through no route of «IA».
- **Nothing leads to it.** The menu entry (`NavigationListener`), «Revisar con IA» in Files (`FilesScriptListener`) and the
  «Boletines» widget (`BulletinsWidget::isEnabled`) ask the same `Access::uses` and are there only for whoever uses «IA».
- **«IA» goes on for everybody's files.** `IndexListener` notes the changes of whoever makes them, with access or without
  (ADR 0008), so the search reads what all the staff save.
- **Nothing is erased.** Whoever loses access finds their Questions again if they get it back, within the time each thing
  is kept.

## Considered Options

- Nextcloud's own limit of an app to groups: rejected. It also stops the app's listeners in the requests of everybody else, so
  the search would miss the files they change, and only a Nextcloud admin can change it.
- A check in each route: rejected. A new route could forget it.
- Nobody but the admins while there is no list: rejected. An update would close «IA» on every server whose installer gives
  none.

## Consequences

- The menu entry is not in `appinfo/info.xml`: Nextcloud would give it to everybody.
- A group deleted in Nextcloud stays in the list and lets nobody in.
