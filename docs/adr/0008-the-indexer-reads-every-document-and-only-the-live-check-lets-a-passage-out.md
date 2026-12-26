<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# 8. The indexer reads every document, and only the live check lets a passage out

Accepted, 2026-12-25 (spec [APS-Conecta/ia#208](https://github.com/APS-Conecta/ia/issues/208), ticket #210).

«Buscar en documentos» must answer the director from Dirección's folder and a jefatura from its own, so its index holds
text that not every staff member can open. The IA account can't read it: it opens only what all of them can (ADR 0007).

- **What enters.** The files in someone's Files, in the formats the suite's reader knows: team folders, shared files and
  personal files (`Access::everyones`, `DocumentReader::reads`). Never what is in the «Recursos Humanos» folder, by the
  same rule as everywhere in «IA» (`Access::inRecursosHumanos`), nor the Recordings account's home. A trash bin and old
  versions are in nobody's Files.
- **As whom.** Each file is opened as the first person whose Files hold it and who can open it now
  (`Access::anyones`): the owner of a personal file, a member of a team folder. No account can open everything, and a file
  nobody can open isn't read. While a file is read nobody is kept from changing it: a copy goes to the reader.
- **What is stored.** In an index of «IA»'s own in the suite's Elasticsearch (`PassageIndex`): each passage, its place in
  the file, the file's id, version and date, whether some page of it was read from a scan, and the ids of the folders above
  it. No name and no path.
- **Who gets a passage.** The index is asked only for what is under the person's own roots: their home, and each share and
  team folder they have now (`Access::roots`). That narrows; it decides nothing. Then, and for the text
  around a quote too (`Search::around`, whose reply is the same for a file that is not theirs, one that changed and one
  that doesn't exist), `Access::file` opens each file as
  that person, before any of its text leaves the server, and the version read must be the one the file has now
  (`Search::ask`). What is dropped gives its place to the next best, and the answer never says so.
- **It is a copy.** `occ ia:index` reads one file or all of them. The index's name carries its format's number: when it is
  missing or the number changed, the command makes it anew and deletes the old one.

## Considered Options

- An account of its own that is a member of every group: it would open everything, forever, for whoever got hold of it, and
  still not see personal files.
- Storing who can open each file with its passages: a share withdrawn or a group left would keep answering until the file
  was read again.
- The suite's full-text search app and its index: it stores who can open each file, and splits no file into passages.

## Consequences

- Elasticsearch holds the text of private documents, as the suite's own search already makes it. It answers on the suite's
  internal network, with a password, which «IA» reads where the suite keeps it (`Settings::elasticHost`) and never logs or
  copies. What Elasticsearch says is not logged either: an error can quote a passage.
- A file changed since it was read is left out of the answers until it is read again.
- What moved into «Recursos Humanos», to the trash or out of a person's reach stops being found at once; its text leaves
  the index when the file, or all of them, are read again.
