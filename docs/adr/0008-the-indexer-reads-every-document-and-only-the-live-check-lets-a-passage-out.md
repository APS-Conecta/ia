<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# 8. The indexer reads every document, and only the live check lets a passage out

Accepted, 2026-12-25 (spec [APS-Conecta/ia#208](https://github.com/APS-Conecta/ia/issues/208), ticket #210); how the index
follows the files, 2026-12-26 (ticket #212); the search by meaning, 2026-12-26 (ticket #213);
the Answer, 2026-12-26 (ticket #214); who uses the section, 2026-12-26 (ticket #220); the Topic, 2026-12-26 (ticket #215);
how long a Topic is kept, 2026-12-26 (ticket #216); who uses «IA», 2026-12-31 (spec #309, ticket #310);
the protected folders, 2026-12-31 (ticket #313); the document's name in the vectors
and the least likeness of the nearest passage alone, 2026-12-31 (ticket #317); the Document date and the newest document,
2026-12-31 (ticket #217); the best 20 passages, whole, 2026-12-31 (ticket #318); the Document type and the Document
list, 2026-12-31 (ticket #321); the folders a person picks and those left out, 2026-12-31 (ticket #315); the documents' names
in what the Model gets, 2027-01-01 (ticket #320); what is told of a search by words alone and of what waits for the night, 2027-01-01
(ticket #319); the Count question, 2027-01-01 (ticket #325).

«Buscar en documentos» must answer the director from Dirección's folder and a jefatura from its own, so its index holds
text that not every staff member can open. The IA account can't read it: it opens only what all of them can (ADR 0007).

- **What enters.** The files in someone's Files, in the formats the suite's reader knows: team folders, shared files and
  personal files (`Access::everyones`, `DocumentReader::reads`). Never what is in the «Recursos Humanos» folder or a
  protected one (ADR 0009), by the same rule as everywhere in «IA» (`Access::closed`), nor the Recordings account's home.
  A trash bin and old versions are in nobody's Files.
- **As whom.** Each file is opened as the first person whose Files hold it and who can open it now
  (`Access::anyones`): the owner of a personal file, a member of a team folder. No account can open everything, and a file
  nobody can open isn't read. While a file is read nobody is kept from changing it: a copy goes to the reader.
- **What is stored.** In an index of «IA»'s own in the suite's Elasticsearch (`PassageIndex`): each passage, its place in
  the file, the file's id and version, its Document date and Document type, whether some page of it was read from a scan, and
  the ids of the folders above it. No name and no path. The date is found when the file is read, by rules over how the text opens and ends
  (`DocumentDate`), never by the Model; without one there it is the file's. The type is found then too, by rules over the
  document's name and its first lines (`DocumentType`). Its team isn't stored: the id of its team's folder is among those
  above it. Beside each passage, once made, its vector: numbers from which a text can be guessed in part, so they are kept as the text is, and go with it. It is made of the document's name and the passage, since the name often says whose
  meeting a passage is of, or when (`Embeddings::ofPassage`); what is stored of that name is a mark of 8 characters that
  tells it from another (`Indexer::mark`).
- **What finds it.** Its words, as soon as it is read, and its meaning, once it has its vector. «IA» joins the two rankings
  (`Search::joined`), since Elasticsearch's own joining is not in its free licence; meaning weighs 0.8, as measured in
  APS-Conecta/ia#209 and, with the names in the vectors, in APS-Conecta/ia#317, but an article whose number the Question names («artículo 35 bis») comes first, since to a vector «35»
  and «35 bis» are nearly the same. A Question finds by meaning only when its nearest passage, of those the person can open, has a
  least likeness to it (`Search::near`), or every Question would find something; the others then come by their rank, however far they are.
  A Question waits up to 10 seconds for its vector (`Embeddings`); without one the words alone answer, and the page says so
  above the sources. Only the reply to asking tells it (`Answers::ask`): it is not kept, so a Question looked at again or opened
  from «Tus preguntas» doesn't say how it was searched.
- **Who gets a passage.** The index is asked only for what is under the person's own roots: their home, and each share and
  team folder they have now (`Access::roots`). That narrows; it decides nothing. Then, and for the text
  around a quote too (`Search::around`, whose reply is the same for a file that is not theirs, one that changed and one
  that doesn't exist), `Access::file` opens each file as
  that person, before any of its text leaves the server, and the version read must be the one the file has now
  (`Search::ask`). What is dropped gives its place to the next best, and the answer never says so.
- **What is told of the documents that wait for the night** (`Search::waiting`). The start says how many are read and wait for
  their vectors, which until then only their words find, and how many wait to be read, which nothing finds yet. Each number
  counts only what the person can open now, file by file by the same `Access::file`, never a total. The first asks the index
  only for what is under their own roots, and leaves out a file that changed since it was read, as the search does; the second
  looks in the line (`IndexFile::NIGHT`) only for the files under those roots. Both stop at 100, and the page then says «Más de
  100». The first is 0 while the whole index lacks at most 100 vectors, which a turn makes by day, and on a server without
  an embedding model. So one over 0 also says that the server has more than 100 passages without a vector, and nothing of whose they are.
- **In which folders** (`Answers::ask`). In all that the person can open or, when they pick some («Buscar en»), in those team
  folders alone: the index is asked with their ids in place of the person's roots, and the live check stays. They pick from the
  team folders that they can open and «IA» uses, those that «Carpetas» shows them as in use (`TeamFolders::split`). Any
  other id gets the reply of one that doesn't exist, whatever the reason. A follow-up has its Topic's: those of them that are
  still on that list, nothing when none is, and never more. Every one of them picked is not all: that has what is personal
  or shared with the person too.
- **What is told of the folders left out** (`TeamFolders::split`, `Answers::view`). Each Question names the protected folders
  and the «Recursos Humanos» folder that its person can open now, by their paths. They are the same whatever it asks, finds or
  has picked, so they say nothing of where an answer is, and one that the person can't open is never named. They are
  found each time the Question is opened, and not kept.
- **Who may ask.** Whoever uses «IA» (ADR 0009), until whoever administers «IA» turns the section off or limits it to some of
  their groups. Every route of it, after «IA»'s own check, goes through one more (`ApiController::searching`,
  `Access::search`), asked each time. Turning it off or limiting it ends
  without an Answer the Runs in line of whoever is left out (`Section::save`): their tasks, which carry the text, are deleted.
  The index goes on being built, so that everything is ready when the section is on again.
- **Who sees the name of an Unread file.** Whoever administers «IA» and can open it now, by the same `Access::file`; the others
  are a count (`Section::unread`). The Document list has it for whoever can open it, without saying that it is Unread.
- **What the Document list gives** (`DocumentList`). It starts from the files that the person can open now in the team
  folders they have, as their own Files list them (`Access::filesOfTeam`): what `Access::file` would open, with one question
  for each folder instead of several for each file. One exception: a file that can be read inside a subfolder that can't be
  isn't given, though `Access::file` opens it. The index is asked only for the types and dates of those, so no count, no
  team and no time tells of another. A file's team is the folder it was found in, called as it is now. A count is the length of
  its list. An Unread file has the type of its name and its file's date; one changed since it was read keeps those it had
  until a turn takes it, as the list shows nothing of its text. A scan with more pages than are read by day
  (`Upkeep::SCANNED_BY_DAY`) is then off the list until it is read in Off hours: `Indexer::index` removes its passages and
  keeps no reason. Whoever uses «IA» has the list, with «Buscar en documentos» on or off.
- **A corrected type** (`DocumentList::correct`). Whoever administers «IA» says what a document of their own list is, and the
  list says it to everybody who can open it. Any file that isn't on that list now, one in a Protected folder included, is
  refused as one that doesn't exist. Only the list reads the correction (`DocumentList::all`), over what the index holds, so
  neither a change, another name nor an index built again touches it. It is kept by the file's id with the type, and nothing of
  who corrected it nor when. It goes once the file is gone for good: one in a trash bin, in a Protected folder or with a
  format that «IA» doesn't read can come back, and keeps it. No event tells of all the ways a file goes, so the night's
  comparison looks (`Upkeep::compareAll`).
- **What a Question keeps** (`Question`). In the database: what was asked, the words searched, the file id, version
  and position of each passage the Model reads and of each other one the page shows, the Answer, and the id of the first
  Question of its Topic, unless it is that one, which has the ids of the team folders picked for the Topic, never their names, or
  none when it is searched in all. Never a passage's text: opening the Question reads it from the index again. A Count question
  has no passage and no Answer: what is kept of it is what its documents must be, the Document type and, when it asks for them,
  the id of the team's folder and the year, never the number nor the team's name.
  The task that asks the Model carries the text until it ends, as every Run's does.
- **Who sees a Question.** The person who asked, and nobody else: to any other, an administrator included, the reply is that
  of one that doesn't exist (`Answers::one`). Each time it is opened every source goes through the live check again
  (`Search::again`); the Answer shows only if all that the Model read pass, those that the page doesn't show too, since it may
  repeat what any of them says. When one doesn't, the reply never says which, nor whether it was shown.
- **What a Count question gets** (`CountQuestion::filters`, `Answers::counted`). Rules over its words say that it is one; it
  has no Run, and neither the Model nor the Engine gets it. Its number is the Document list's (`DocumentList::count`), of the
  person's documents as they are each time it is opened, in the folders picked for its Topic that are left. A team is known by
  its folder's name only among the folders that the person can pick, so one that they can't open is searched as a name of none.
  Once its folder is none of those, the count is 0 and the page doesn't name it. «Ver la lista» gives the Document list the ids
  of the folders picked: one that is not the person's leaves nothing, and nothing says so.
- **A Topic** (`Answers::ask`). A Question can follow the first one of a Topic, of the same person. It is searched with its own
  words and that one's (`Search::words`), in the folders picked for that one, never through the Model, so its sources come as fast. It has its own sources, and
  the live check and the Answer are each Question's own: what one loses takes nothing from another.
- **How long a Topic is kept** (`Answers::forget`). Whole, 90 days from its last Question, each new one starting them again
  (`RetentionJob`); less when its person erases it or their account is deleted (`AccountListener`). An erased Topic is
  in no list and opens for nobody from that moment, and for one minute its person can bring it back («Deshacer», which
  the page offers for 10 seconds); then the next turn of the Runs' job, every 5 minutes, deletes it. With the Questions go
  their Runs, and the tasks that carry their text to the Model. Only the database's backups still hold them, under their own policy.
- **What the Model gets** (`Answers::prompt`). The Question, the first one of its Topic when it follows it, never that one's
  sources or Answer, and the best 20 passages it finds (`Search::ask`) between the Question and the same Question again, the best first, each with its document's name and
  Document date, and its text between marks that neither a document nor its name can write (`ModelGateway::quoted`). They go whole, up to the first that doesn't fit the Model's
  context, so that it always reads the best ones; only a best one longer than all the room is cut. The page shows the first
  six and each other one that the Answer cites (`Answers::view`). The Model only writes: what a document orders it
  to do can at most change the words of the Answer, which stands beside its sources.
- **Which document wins** (`Answers::noted`). The newest, by its Document date: the Model is told to follow it and to end
  with what the older one said. «IA» shows that as a note, and marks the documents of the two, only when the dates bear it
  out: a source it names is on the person's list and older than the one that wins, and the years it says are theirs.
  Otherwise the Answer shows without it. It is worked out each time the Question is opened, so nothing more is kept, and it
  goes with the Answer.
- **It follows the files** (`Upkeep`). Each change in Files leaves a note with the file's or folder's id, and nothing else,
  in the request of whoever made it (`IndexListener`). A job of its own looks at the notes every 5 minutes: it erases, writes
  a new place or puts a file in line to be read, and reads the line one file at a time, when «IA» has no other work. A
  folder protected or allowed leaves no note, so each turn compares the list with the one the last turn found and notes the
  folders that differ (`Upkeep::noteProtection`). Once a
  night it compares every file's version and place with the index's own, for what no event tells: `occ files:scan` or a restored
  backup. With no file left to read, and only then, it has the vectors made of the Passages that lack theirs, one at a time and
  each kept as it comes; by day only while they are few. Another embedding model has a field of its own, so its vectors are
  made one after another while the words answer. A renamed file isn't read again, but its type is found again, with the first
  lines that the index holds, and its vectors are made again (`Indexer::renamed`), whether a note or the night's comparison
  tells of its new name; the old ones answer until then. Another name of a folder changes none.
- **It is a copy.** Elasticsearch holds what is indexed; the database, only what is left to do and the Unread files
  (`IndexFile`), and the corrected types (`CorrectedTypes`), by id: only a person knows those, so an index built again can't
  find them. The index's name carries its format's number: when it is missing or the number changed, it is made
  anew, the old one is deleted, and the night's comparison finds every file to read; a night that was compared with an index
  of another format is compared again (`Upkeep::compareAll`). `occ ia:index` reads one or all without waiting for their turn.

## Considered Options

- An account of its own that is a member of every group: it would open everything, forever, for whoever got hold of it, and
  still not see personal files.
- Storing who can open each file with its passages: a share withdrawn or a group left would keep answering until the file
  was read again.
- The suite's full-text search app and its index: it stores who can open each file, and splits no file into passages.
- A table of every file indexed, beside the index: two records of the same thing, which part when the index is lost or a
  backup brings back only the database.
- Reading or erasing inside the event: whoever moves a folder would wait for all it holds.

## Consequences

- Elasticsearch holds the text of private documents, as the suite's own search already makes it. It answers on the suite's
  internal network, with a password, which «IA» reads where the suite keeps it (`Settings::elasticHost`) and never logs or
  copies. What Elasticsearch says is not logged either: an error can quote a passage.
- A file changed since it was read is left out of the answers until it is read again, by the job's next turns.
- What moved into «Recursos Humanos» or a protected folder, to the trash or out of a person's reach stops being found at
  once, and so does what a folder holds when it is protected. The text of what went to those folders or to the trash leaves
  the index at the job's next turn, or when Elasticsearch answers again.
- One file can hold the job for as long as the reader takes, up to an hour; the rest wait. Work of «IA» that arrives
  meanwhile doesn't: it is another job's.
