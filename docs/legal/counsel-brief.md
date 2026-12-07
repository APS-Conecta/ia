# Brief for counsel (draft)

It covers «IA», then «Escriba Virtual», the section of «IA» that records Meetings.

## «IA»

### What it is
«IA» is a Nextcloud app of the suite, APS Conecta Gestión, built (APS-Conecta/ia at 9722329; spec: APS-Conecta/gestion-aio#162). It uses a language model (the Model) that runs on the establishment's own server for two things. It reviews documents: it lists errors, gaps and unclear wording with suggested fixes, and never changes the document. And it writes recurring Bulletins that summarise the documents a group of staff (Editors) chose, for other groups (Readers), with each Reader's own meetings listed from their calendars.

### What it does with personal data
- **Reads** whatever the person it works for can open in Nextcloud, files with patient data included, except the «Recursos Humanos» folder and anything in it, which it reads for nobody: the document a person asks it to review; files added, changed, moved or copied into a folder with an Automatic action, as the person who did it or, failing that, an Editor who can open the file; files an administrator's Flow rule «Revisar con IA» matches, as the person whose action set the rule off; each night, the documents in Automatic actions' folders, as an Editor who can open them; a Bulletin's documents, as an Editor who can open all its Sources; a Reader's own calendars, to list their meetings. A Bulletin's calendar Source is only checked for access and for changes; its events are not read.
- **Stores** Review reports, which quote the document, for 90 days after they were last asked for. For each document in a Bulletin's Sources or an Automatic action's folder, one Reading of the version last read: a short summary, the expiry date and the job roles (Cargos) the document concerns, until a newer version is read or the document is deleted; no view shows the Cargos. Each Edition of a Bulletin, with its Resumen (the part the Model writes) and the names and versions of the files read, is kept 12 months after its date. While a job (a Run) works, what it has written so far sits in its row of the database; a Run that fails after its last attempt keeps it until an administrator, or a member of a group the «IA» admin page is delegated to, retries it («Reintentar»), or until its report, Edition or document is deleted. The Model's input and output pass through Nextcloud's task table and are deleted as soon as the result is stored or the ask fails, and a daily job deletes any left over. The notifications of a report or an Edition, which name its file or Bulletin, are deleted with it.
- **Shows** what it stores only as each request's own check allows, live: a person's own Review, to them alone while they can open the file; an automatic Review, to anyone who can open the file; an Edition, to the Editors and Readers of its Bulletin who can open every file it read that is still in someone's Files; the «Documentos» table, to Editors, for the files they can open. An administrator, or a member of a group the «IA» admin page is delegated to, chooses the Editor groups and sees «Estado», which names each Run's Bulletin, Automatic action or Flow rule and a failed Run's error. The DPIA (section 3) names each check and the test that proves it.
- **Keeps no read or view log.** Reports and Editions name the file versions they used, but nothing records the Model's reads or who viewed a report or an Edition, so «IA» cannot answer "who looked at this data". Nextcloud's permissions, checked live on every read and every view, are the only limit, with two differences: «IA» never reads the «Recursos Humanos» folder, and an Edition stops checking a file it read once that file is deleted, so every Editor and Reader of its Bulletin then sees the Edition, whose Resumen the Model wrote from that file's Reading too.
- **Publishes without prior approval.** An Edition reaches its Readers as soon as it is complete, marked «Escrito por IA», and Editors can correct or withdraw it. Release gate 2, a quality test, compared the Model's expiry dates and Cargos for 20 protocols with an answer key: with the suite's Model, the expiry dates were right for all 20 and the Cargos for 5, so «IA» shows the expiry dates and the Resumen and hides the Cargos.
- **Does not send text out of the server.** The Model runs in the suite, and «IA» reaches it only through Nextcloud's TaskProcessing and the standard connector, which the suite's installer points at the suite's own Model server. An administrator could point the connector at another server. The one exception is the quality test: it reads 20 protocols, 14 from the suite used for testing and 6 written for the test, wherever it runs; its runs read them on that testing suite, on «IA»'s development host and on a rented GPU server.
- **Backups**: the suite's nightly backup copies the database, with everything above in it. Under the backup's default retention, which the establishment can change, its archives keep a row deleted from the database for up to about six months.

### Questions about «IA»
1. Is it lawful under Ley 21.719 and Ley 20.584 for a local Model to read documents with health data that the person can already open, in order to review them and to summarise them for groups of staff? On what legal basis? Should folders or apps with patient data (Farmacia, Epidemiología) be kept out?
2. Is it acceptable to keep no read or view log, or must reads and views be recorded?
3. May Editions be published without a person approving each one, given the marking, the correction and withdrawal, and the quality test?
4. Is the retention right: reports 90 days, Editions 12 months, a document's Reading until a newer version is read or the document is deleted, a failed Run's progress until it is retried, backups up to about six months?
5. May «IA» read each Reader's calendars to list their meetings, without storing them?
6. What must the staff notice say, and must staff be able to keep a document or folder out of «IA»?
7. Who is the DPIA owner for «IA»?

### Options we can implement either way
Keep folders or apps with patient data out; record each read and view in the audit log; require an Editor's approval before an Edition is published; shorter retention; a tag that keeps a file or folder out of «IA»; Reviews only, without Bulletins; the Resumen hidden, keeping the parts built from data.

## «Escriba Virtual»

### What it is
«Escriba Virtual» is a section of «IA», already built (APS-Conecta/ia at d9b20e3). A member of staff, as Secretario de actas, records a Meeting held in one room with one device's browser. The suite's Speech model turns the audio into text (the Transcript), and «IA»'s Model writes the Meeting's minutes (the Acta) from that text: a document saved in a folder the Secretario de actas chose (the Destination), which people then correct in the file.

### What it does with personal data
- **Records** the Meeting's audio (the Recording), paused parts left out, up to 3 hours, and turns it into text without saying who spoke. The people present, and anyone they speak of, patients included, can be in it. Nothing detects or removes patient data, so a clinical case meeting's Recording, Transcript and Acta hold whatever was said about patients.
- **Asks the Secretario de actas, not the others in the room.** Recording does not start until the Secretario de actas ticks «Informé a los asistentes que la reunión será grabada.» «IA» shows nothing to the others present, collects no consent from them, lets no one object and keeps no record of who was told.
- **Stores** the Recording and the Transcript as files in the home of an account «IA» creates for them, disabled for login (`ia-grabaciones`), not in the database; the suite's nightly backup skips that home. Through «IA», only the Secretario de actas can hear the Recording or read the Transcript. An administrator or a member of a group the «IA» admin page is delegated to sees, for a Meeting whose recording was cut off, its Secretario de actas, title and times, not its content, and can end it (its Acta is written) or delete its Recording.
- **Deletes** the Recording and the Transcript when the Secretario de actas finalizes the Acta («Finalizar»), or at the daily retention job's first run a day or more after the Acta was last saved, so they stay at least a day unless the Acta is finalized first; asking for the Acta again («Rehacer acta») starts that day again. A Meeting cut off and left alone has its Acta written after 7 days. A Meeting whose Acta could not be saved keeps them until a retry by an administrator or a member of a group the «IA» admin page is delegated to saves it.
- **Saves the Acta** in the «Actas» folder of the Destination. Whoever can open that folder can read and correct the Acta; «IA» adds no permission. The Acta then is an ordinary file, kept in versions, the trash bin and backups, and ends «Borrador redactado con IA a partir de la grabación; revisado por …» with the Secretario's name.
- **Does not send audio or text out of the server.** The Speech model runs in its own container in the suite, and «IA» reaches it and the Model only through Nextcloud's AI layer. An administrator could point either at another server.
- **Writes no audio, Transcript or Acta text in Nextcloud's logs.** While an Acta is written, parts of the Transcript and the Model's notes pass through the database, which the nightly backup copies.

### Questions about «Escriba Virtual»
1. Is it lawful under Ley 21.719 and Ley 20.584 to record staff Meetings and turn them into text with a local Speech model in order to write their Actas? On what legal basis?
2. Is the Secretario's confirmation that the people present were told enough, or must each person consent, be able to object, or be recorded as told? What must they be told before recording starts?
3. May Meetings where patients are discussed, a clinical case meeting among them, be recorded? If so, under which conditions; if not, how should the establishment keep them out?
4. Is the retention right: the Recording and the Transcript until «Finalizar» or the first daily run a day after the Acta, up to 7 days more for a Meeting cut off, and until it is saved for an Acta that failed; the Acta as any other document of the establishment?
5. Is it acceptable that the Recordings stay out of backups, so a disk lost before the Acta is written loses that Meeting?
6. Should the Secretario de actas be the only person who can hear the Recording and read the Transcript through «IA», and must the end or deletion of a cut-off Meeting by an admin or a member of a group the «IA» admin page is delegated to be recorded?
7. What must the «Escriba Virtual» staff notice say, and where must it be shown?
8. Is the DPIA owner the same as for «IA»?

### Options we can implement either way
«Escriba Virtual» off, or limited to some groups (an existing setting); a script on the recording page for the Secretario de actas to read aloud; a record of the confirmation; a shorter time before the Recording and the Transcript are deleted, or a limit for a Meeting whose Acta failed; Destinations limited to chosen folders; a rule that keeps clinical case meetings out.
