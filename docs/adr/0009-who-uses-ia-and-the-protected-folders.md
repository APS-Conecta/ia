<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# 9. Who uses «IA», and the protected folders

Accepted, 2026-12-31 (spec [APS-Conecta/ia#309](https://github.com/APS-Conecta/ia/issues/309)): who uses «IA» (ticket #310);
the protected folders (ticket #313); who changes them (ticket #314).

The owner wants «IA» limited, for the time being, to those who run the centre, and wants them to open it to others by
themselves, without a release and without a Nextcloud admin. The owner also wants whoever is responsible for a team folder to
decide whether «IA» reads it.

## Who uses «IA»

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

## The protected folders

- **Which.** The team folders of a list in «IA»'s own app config, `protected_folders` (`ProtectedFolders::all`), which the
  installer writes once. No list, or an empty one, means none.
- **What it stops.** All that «IA» reads by itself, for anybody, the director included: the index and the search, the
  Answers kept, Bulletins and the Editions already published, Readings, and the Reviews of Automatic actions and Flow rules.
- **What it doesn't.** What a person asks for by hand of one file or folder they can open: a Review, where an Acta is saved,
  and the Acta anterior of a new one.
- **One rule.** `Access`, where every reading asks for its file, applies it beside the «Recursos Humanos» folder's
  (`Access::closed`). A caller that serves what a person asks for by hand says so (`$byHand`); one that says nothing is
  refused, so new code can't read a protected folder by leaving something out.
- **Who changes it.** A team's jefatura, as the contract's `escriba_teams` names it, its team's folder; Dirección and
  Subdirección (`Settings::isManager`), any, the ones of no team included. A Nextcloud admin sees the folders and changes
  none. «Carpetas» (`TeamFolders`) lists the team folders the person can open, each with who is responsible by role; one
  they can't open is answered as one that isn't there, before anything is said of who may change it.
- **One folder in each request.** The page never sends the list: `ProtectedFolders::change` reads it, changes that one folder
  and writes it, one change at a time, so two people who change two folders at once both get theirs, and what the person
  can't open stays on the list untold. With the last folder allowed the list stays, empty: the installer writes
  one only where there is none.
- **By its mount point,** whole and exact, as some member's Files have it: «Unidades/Dirección» isn't «Unidades/Dirección
  Técnica», and a file shared out of it is still in it.
- **At once.** The list is asked at each reading, so the next search, Answer or Edition is already without the folder; its
  Passages and vectors are erased at the index job's next turn (ADR 0008). Allowed again, its files get in line, and what
  was hidden shows again.
- **Not gone.** A Bulletin keeps a protected Source in its set-up and comes out without it, and its Editors aren't told that
  it is missing (`EditionRun::survey`). An automatic Review in line fails with the reason; a Reading in line just ends.
- **Naming nobody's folder.** Whoever picks something of a protected folder as a Source or for an Automatic action is told
  that «IA» doesn't read it by itself, never that a protected folder holds it: they may have it only as a share.

## Considered Options

- Nextcloud's own limit of an app to groups: rejected. It also stops the app's listeners in the requests of everybody else, so
  the search would miss the files they change, and only a Nextcloud admin can change it.
- A check in each route: rejected. A new route could forget it.
- Nobody but the admins while there is no list: rejected. An update would close «IA» on every server whose installer gives
  none.
- A rule for the index and the search alone: rejected. A Bulletin or an Automatic action would still tell what the folder
  says.
- Protecting what a person asks for by hand too: rejected. Dirección would lose its own Reviews and Actas.
- Those who administer «IA» changing any folder, as they do the Destinations: rejected. Every jefatura administers «IA», so
  each could open the others' folders.

## Consequences

- The menu entry is not in `appinfo/info.xml`: Nextcloud would give it to everybody.
- A group deleted in Nextcloud stays in the list and lets nobody in.
- A team folder that gets another name isn't protected under it until the list has that name, and one that takes a name of the
  list is.
- An Editor who changes a Bulletin with a protected Source has to take the Source out, or wait until it is allowed.
