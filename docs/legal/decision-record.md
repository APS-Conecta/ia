# Decision record (to be completed by the owners; keep the signed copy outside the repository)

**«IA»** (APS-Conecta/gestion-aio#164)

| Decision | Choice | Decided by | Date | Reference (document id, minute, ticket) |
|---|---|---|---|---|
| Legal basis and lawfulness of reading documents with health data (Ley 21.719, Ley 20.584) | _ | counsel | _ | _ |
| Folders and apps with patient data: read by «IA» or kept out | _ (owner's choice: read) | counsel and the establishment | _ | _ |
| The index of «Buscar en documentos»: the text of everybody's documents, personal files included | _ (design's choice: every document in someone's Files, whether or not anybody asks and whether or not its owner uses «IA»; limited by the live check before a passage gets out, the protected folders and «Recursos Humanos» out of it, and a passage erased when its file goes; a personal file has only the live check) | counsel and the establishment | _ | _ |
| The list of «Documentos» and its Excel file: the names of the documents in one list | _ (design's choice: everyone who uses «IA» lists and downloads the name, type, team, folder and date of the documents of the team folders they can open; personal files, files only shared with them, the protected folders and «Recursos Humanos» out of it; «IA» keeps no copy of the file) | counsel and the establishment | _ | _ |
| Who uses «IA», and which folders it doesn't read by itself | _ (owner's choice: at the start, the jefaturas, the director and the subdirector among them, Dirección's secretary and the administrators; Dirección's and Subdirección's folders protected, «Recursos Humanos» always out) | establishment | _ | _ |
| No read or view log | _ (owner's choice: none) | counsel | _ | _ |
| Editions published without prior approval | _ (owner's choice: no approval) | counsel and the establishment | _ | _ |
| Retention: reports, Editions, Readings, a failed Run's progress, corrected types, questions and index of «Buscar en documentos», backups | _ (proposed: 90 days after a report was last asked for; 12 months after an Edition's date; until a newer version of the document is read or the document is deleted; until «Reintentar» or until its report, Edition or document goes; a corrected type, until it is taken back or the night after its file is gone for good; 90 days after the last question on their Topic, or until the person erases them or their account is deleted; a document's text in the index, until a newer version is read or the document is deleted or goes into a folder that «IA» doesn't read, and an index of an older format, until the first document is read after the update; backups per the establishment's policy, by default up to about six months) | counsel | _ | _ |
| Reading each Reader's calendars for the Personal list, without storing them | _ | counsel | _ | _ |
| A tag that keeps a file or folder out of «IA» | _ (proposed: none) | counsel and the establishment | _ | _ |
| Connector pointed away from the suite server? conditions | _ (default: suite server only) | establishment | _ | _ |
| DPIA part for «IA» approved, owner | _ | data protection owner | _ | _ |
| «IA» staff notice approved | _ | counsel and the establishment | _ | _ |

**«Escriba Virtual»** (APS-Conecta/ia#68, the section of «IA» that records Meetings; same review, APS-Conecta/gestion-aio#164)

| Decision | Choice | Decided by | Date | Reference (document id, minute, ticket) |
|---|---|---|---|---|
| Legal basis and lawfulness of recording Meetings and turning them into text to write their Actas (Ley 21.719, Ley 20.584) | _ | counsel | _ | _ |
| Recordings and Transcripts: purpose | _ (design's choice: only to write and rewrite the Meeting's Acta, which its Secretario de actas checks by hearing the Pieces and reading the Transcript) | counsel | _ | _ |
| Recordings and Transcripts: who can reach them | _ (design's choice: through «IA», the Secretario de actas alone; «Estado», for an admin or a member of a group the «IA» admin page is delegated to, shows a cut-off Meeting's Secretario de actas, title and times and can end it or delete its Recording; the files belong to the Recordings account, disabled for login) | counsel and the establishment | _ | _ |
| Recordings and Transcripts: retention | _ (design's choice: deleted by «Finalizar», or by the daily retention job's first run a day or more after the Acta is saved; an Interrumpida Meeting has its Acta written after 7 days; a Meeting whose Acta failed keeps them until «Reintentar» saves it) | counsel | _ | _ |
| Recordings and Transcripts: outside backups | _ (design's choice: the nightly backup skips the Recordings account's home; a disk lost before the Acta is written loses that Meeting; Transcript text and the Model's notes are in the database, which the nightly backup copies, while a Piece or an Acta is processed, and an Acta's Run that fails after its last attempt keeps them until «Reintentar») | counsel and the establishment | _ | _ |
| Actas: folder permissions | _ (design's choice: saved in the «Actas» folder of the Secretario's Destination; whoever can open it reads and corrects the Acta; «IA» adds no permission) | establishment | _ | _ |
| Actas: clinical content, a clinical case meeting included | _ (design's choice: recorded like any Meeting; nothing detects or removes patient data) | counsel and the establishment | _ | _ |
| The consent step | _ (design's choice: the Secretario de actas confirms «Informé a los asistentes que la reunión será grabada.» before recording starts; the others present are not asked) | counsel | _ | _ |
| The local Speech model | _ (design's choice: in its own container in the suite, reached only through Nextcloud's AI layer) | establishment | _ | _ |
| No-logs rule | _ (design's choice: no audio, Transcript or Acta text in any log) | establishment | _ | _ |
| DPIA part for «Escriba Virtual» approved, owner | _ | data protection owner | _ | _ |
| «Escriba Virtual» staff notice approved | _ | counsel and the establishment | _ | _ |
