# «IA»

These terms keep the meaning gestion-aio's `CONTEXT.md` gives them: «IA local», Model, Speech model, Team and Cargo. Its
Reader (lector), the containers that turn a file into Passages, is here «the suite's reader»: a Reader is a Bulletin's.

## Language

**«IA»**:
The suite's own app that whoever uses it opens from the menu to review documents, read Bulletins and turn
Meetings into Actas.
_Avoid_: copiloto, chat

**«Quiénes usan «IA»»** (who uses «IA»):
Nextcloud's admins (the members of its group `admin`), always, and the members of the groups of one list, `ia_groups`,
asked of Nextcloud at each request. With no list, as on a server whose installer gave none, everybody uses it; an empty
list is another thing: then only the admins do. For anyone else «IA» is closed: its page says so, its routes answer 403,
and the menu, Files and the Dashboard have nothing of it. What is theirs stays, and «IA» still notes the changes they
make to files.

**Starting lists** (listas de partida):
The two keys of the «IA» contract (gestion-aio's `CONTEXT.md` has the others) that the installer writes into «IA»'s app
config once and never again, since the centre changes them:
- `ia_groups` (array): the ids of the groups that use «IA» beside the admins:
  `["cat-jefaturas", "role-secretario-direccion"]`.
- `protected_folders` (array): the Protected folders, each by its mount point, written as the `folder` of an
  `escriba_teams` entry; at the start `["Unidades/Dirección", "Unidades/Subdirección"]`.

**«Recursos Humanos» folder** (carpeta Recursos Humanos):
The suite's team folder Unidades/Recursos Humanos, where the «Recursos Humanos» app keeps personnel records. «IA»
never reads it or anything in it, whoever can open it: it is no Source, no Automatic action's folder, no Review's
document, and none of its text is a Passage.

**Protected folder** (carpeta protegida):
A team folder, whole, that «IA» doesn't read by itself, for anybody: none of its text is a Passage, an Answer with a
source in it doesn't show, a Bulletin comes out without it, and it has no Readings and no automatic Reviews. What a person
asks for by hand of a file or folder they can open works as anywhere: a Review, where Actas are saved, an Acta anterior.
Which ones they are is the list `protected_folders`, asked at each reading; without a list, or with an empty one, none is.
Whoever is responsible for a folder protects it or allows it, in «Carpetas» of «Configuración». The «Recursos Humanos»
folder shows there as «Siempre protegida».
_Avoid_: carpeta privada, carpeta excluida

**Responsible for a folder** (quien responde por una carpeta):
A team's jefatura, for that team's folder; Dirección, for its own, for Subdirección's and for any of no team. Dirección and
Subdirección may change any. «Carpetas» shows the role («Jefatura de Farmacia», «Dirección»), never a person's name, and
lists only the team folders that the person can open: of any other it says nothing, and answers as if it weren't there.
_Avoid_: dueño, propietario

### Reviews

**Review** (revisión):
The Model's check of one document and the report it gives: errors, gaps and unclear parts, each with a suggested fix.
_Avoid_: proofreading, corrección, norm check

**Flow rule** (regla de Flujo):
An admin's Nextcloud Flow rule «Revisar con IA»: «IA» reviews the files its conditions match, like an Automatic action.
_Avoid_: acción automática, workflow

**Automatic action** (acción automática):
A rule on a folder that has «IA» review the files that arrive or change there.
_Avoid_: workflow, flujo, automation

### Bulletins

**Bulletin** (boletín):
A recurring summary that the Model writes from chosen Sources for a set of Readers.
_Avoid_: informe semanal, digest, newsletter

**Preset Bulletin** (boletín «Resumen del establecimiento»):
The weekly Bulletin `occ ia:bulletin:preset` makes once: for «Todo el personal», read as the IA account, and changed
by its Editors like any other.

**Edition** (edición):
One published run of a Bulletin: its Resumen plus each Reader's Personal list. One its Off hours couldn't finish, or
whose Run failed, is «atrasada»; the last published one stays.
_Avoid_: issue, número, informe

**Resumen** (resumen):
The part of an Edition the Model writes from its Readings, the same for every Reader, marked as written by AI.
_Avoid_: summary, digest

**Source** (fuente):
A folder, document or calendar that a Bulletin draws on. Not an Answer source.

**Reading** (lectura):
What the Model takes, once, from one version of a document: a short summary, its expiry date and the Cargos it
concerns. An Edition takes its Sources'; those of the documents in Automatic actions' folders are taken each night,
from the start of Off hours.
_Avoid_: ficha, profile, metadata

**Cargo group** (grupo de cargo):
The Nextcloud group the suite keeps for a Cargo; «IA» stores its id, and a Reading names the group by its name,
which is shown nowhere while APS-Conecta/ia#51 hides a Reading's Cargos.

**Personal list** (lista personal):
The part of an Edition built for one Reader from their own calendar, without the Model. It lists no documents for
their Cargo while a Reading's Cargos are hidden (APS-Conecta/ia#51).

**«Para ti»**:
Everyone's start page: what is ahead in the Personal lists of the Bulletins the person reads (the meetings not yet
ended), merged.

**«Documentos»**:
The page where whoever uses «IA» sees their Document list: how many documents of each Document type there are, the filters
by name, team and year, and the documents behind each number. Whoever administers «IA» corrects a document's type there. An
Editor also has in it, under «De tus boletines y acciones», the documents their Editor group watches, in its Bulletins'
Sources and its Automatic actions' folders, each with its Reading and latest Review.

**Editor group** (grupo editor):
A group whose members jointly own Bulletins and Automatic actions.

**Editor** (editor):
A member of an Editor group who uses «IA».

**Reader** (lector):
A member of a group that a Bulletin is for, who uses «IA».

**IA account** (cuenta «IA»):
The account «IA» creates, disabled for login, that a Bulletin marked to read as it reads its Sources as: a member of
«Todo el personal» only, so it reads only what every staff member can open, never a private folder.
_Avoid_: usuario de servicio, bot

### «Escriba Virtual»

**«Escriba Virtual»**:
The «IA» section where a Secretario de actas records a Meeting and gets its Acta.
_Avoid_: Actas (as a section name), transcriptor, grabadora

**Meeting** (reunión):
A gathering of staff in one room, recorded by one device.
_Avoid_: sesión, junta, call, llamada

**Acta** (acta):
The formal record of one Meeting in the classic acta format, without signatures, saved in a Destination and corrected
by people in the file itself.
_Avoid_: minuta, minutes, resumen de reunión

**Acta anterior** (previous Acta):
The Acta of the same meeting's previous session, whose Pendientes and Acuerdos the new Tabla takes up.

**Carry-over** (lo que se arrastra):
What «Nueva acta» takes from an Acta anterior: its Acta header and Destination, and the Pendientes and
Acuerdos read from its file as people corrected it, offered for the Tabla.
_Avoid_: import, copia

**Destination** (destino):
A folder, shared by everyone who can open it, where Actas are saved, in its «Actas» folder (or in itself when it is
named «Actas»); it has a name and, optionally, a team. A person sees the ones whose folder they can open and records
a Meeting only in one they can create files in; whoever manages one renames and removes it while they can open its
folder, and adds one where they manage: a team's jefatura inside its team's folder (named «<team> · <subfolder>»), the
managers of everything anywhere. Its Actas keep the folder's permissions.
A team's Destination (sector, programa, unidad or equipo) is created from the installer's contract the first time «IA»
sees the team, and a removed one stays removed; any other Destination is an «Instancia». The list says whether the caller
manages each one: those who administer «IA» and the contract's manager groups manage all, a team's jefatura its team's.
_Avoid_: carpeta de actas, ubicación

**Secretario/a de actas** (Secretary):
The person who records a Meeting and owns its Acta.
_Avoid_: owner, grabador, quien graba

**Asistentes** (attendees):
The people present at a Meeting, as the Secretario de actas writes them; those who sent apologies go under «Se
excusan».
_Avoid_: participantes, invitados

**Recording** (grabación):
The audio of one Meeting, paused parts left out, kept only until its Acta is Finalizada.
_Avoid_: audio file, archivo de audio

**Muted stretch** (tramo silenciado):
A stretch of a recording Meeting whose device sent no sound («Silenciar»); unlike a pause its time runs and counts toward
the 3 hours. The Transcript marks it «(silenciado N min)»; the Acta never mentions it.
_Avoid_: pausa

**Piece** (pieza):
One stretch of a Recording, cut on a pause and at most 30 seconds long, that the Speech model turns into text on its
own.
_Avoid_: chunk, fragmento, segmento

**Recordings account** (cuenta de grabaciones):
The account «IA» creates, disabled for login, whose home holds every Recording and Transcript and whose name every
Piece's task carries; the suite's backup skips that home.
_Avoid_: usuario de servicio, bot

**Interrumpida** (interrupted Meeting):
A Meeting whose recording was cut off and that neither its Secretario nor an admin has continued or ended yet; after
seven days its Acta is written from what was recorded.
_Avoid_: abandonada, cancelada

**Finalizada** (finished Acta):
An Acta whose Recording and Transcript are gone, by the Secretario's «Finalizar» or a day after; only its file remains.
_Avoid_: cerrada, aprobada, archivada

**Transcript** (transcripción):
The text taken from a Recording, Piece by Piece, without saying who spoke.
_Avoid_: acta, texto en bruto

### Inside an Acta

**Letterhead** (membrete):
The top of every Acta: the establishment's name and logo, taken from Nextcloud's theming. Not the Acta header.
_Avoid_: plantilla

**Acta header** (encabezado):
The Meeting's typed fields at the top of an Acta, below the Letterhead: title, Lugar, Preside, Asistentes, «Se excusan»
and the Tabla, plus the row naming the Destination.
_Avoid_: membrete, cabecera

**Tabla** (tabla):
The numbered list of a Meeting's topics.
_Avoid_: agenda, orden del día

**Desarrollo** (desarrollo):
The account of what was said under each topic of the Tabla.
_Avoid_: temas tratados, resumen

**Acuerdo** (acuerdo):
A decision the Meeting took, optionally with a responsible person and a deadline.
_Avoid_: compromiso, tarea, task

**Pendiente** (pendiente):
A topic the Meeting left open, to be taken up at the next one.
_Avoid_: tarea, to-do, acuerdo pendiente

**Observación** (observación o alerta):
An issue or compliance note the Meeting raised.
_Avoid_: alerta as a separate kind, incidente

### «Buscar en documentos»

**«Buscar en documentos»**:
The «IA» section where a person asks the suite's documents a Question and gets Passages of those they can open, and an Answer
written from them.
_Avoid_: buscador, chat

**Question** (pregunta):
What a person asks «Buscar en documentos», in their own words. It is kept with its Answer and with the files and places
of its Answer sources, never their text, for that person alone. «Buscar en» says where it is searched: in all that the person
can open («todas mis carpetas», their own files and what is shared with them too), or in the team folders they pick, of those
that «IA» uses. The page says which Protected folders, and the «Recursos Humanos» folder, that they can open were left out, the
same ones for every Question.
_Avoid_: consulta

**Count question** (pregunta de conteo):
A Question that asks how many documents of a Document type there are, if it likes of one team and of one year: «¿Cuántas actas
hay de 2026?». Rules know it, whole or not at all, and never the Model; any other is searched. It has no Answer source and no
Answer: the page says the number in the person's Document list, in the folders picked, and the number of each team, and «Ver la
lista» opens that list. It keeps what it asks for and not the number, which is counted each time it is opened.

**Topic** (tema):
A Question and those its person asks under it with «Sigue preguntando sobre este tema». Each of those is searched with its
own words and the first one's, which «Busqué» shows, in the folders picked for the first one, and has its own Answer sources
and Answer. «Nueva pregunta» opens another.
It is deleted whole 90 days after its last Question, when its person erases it, or with their account.
_Avoid_: conversación, hilo

**«Tus preguntas»**:
The page where a person finds their own Topics by the day of their last Question, opens one to go on with it, and erases one or
all of them. The start of «Buscar en documentos» offers the latest three under «Retoma una pregunta».
_Avoid_: historial

**Passage** (pasaje):
A stretch of a document's text with its place in it (an article, a page, a section): what the index holds and a
Question finds.
_Avoid_: fragmento, extracto

**Embedding model** (modelo de vectores):
The model that turns a Passage or a Question into a vector, so that a Question also finds Passages by meaning. It writes
nothing, and it is not the Model nor offered as one. While it doesn't answer, words alone find Passages.
_Avoid_: modelo semántico

**Unread file** (archivo sin leer):
A file the suite's reader could not get text from, kept by its id with the reason: it asks for a password, it is damaged,
it holds only images with no text, it is too large. It is not tried again until it changes or someone asks
(«Leer de nuevo»). Whoever administers «IA» sees the names of those they can open; the rest are a count.
_Avoid_: error, archivo fallido

**Answer source** (fuente de una respuesta):
A Passage that the Model reads to write an Answer: the best 20 that the Question finds, or as many of them as fit it whole. The
page shows the first six, whether they fit or not, and each other one that the Answer cites, with its quote, its file, its place
and its Document date. On the page it is «Fuente 1»;
elsewhere it is never called just a Source, which is a Bulletin's. «Leer aquí» shows its quote in the text around it.
_Avoid_: resultado, referencia

**Document date** (fecha del documento):
The day a document says it is of («Santiago, 12 de noviembre de 2026», «Fecha: 12-11-2026»), found by rules and never by the
Model; an acta's is its meeting's. When its text says none, or it isn't sure, it is its file's.
_Avoid_: fecha de modificación

**Document type** (tipo de documento):
What a document is, the same six in every centre: Actas (`acta`), Protocolos (`protocolo`), Instructivos y guías
(`instructivo`), Informes (`informe`), Resoluciones y oficios (`resolucion`) and Otros (`otro`). Rules find it by its name, and
by its first lines when the name says nothing; never the Model. What no rule knows is `otro`, and so is a document that only
mentions one of another type. Whoever administers «IA» can correct it, for everybody: the page then says «Corregido», and the
correction stays with the file whatever its text, its name and its folder, until someone takes it back. Here an acta is any
document that calls itself one, not only an Acta of «Escriba Virtual».
_Avoid_: categoría, clase

**Document list** (lista de documentos):
The documents of the team folders that a person can open now, each with its Document type, its team (its folder's) and its
Document date, and how many there are of each type, team and year; a count is always the length of its list. Unread files are
on it. Personal files, what is only shared with the person, Protected folders, the «Recursos Humanos» folder, the formats that «IA»
doesn't read and what still waits to be read are not. Whoever uses «IA» has it, in «Documentos», and downloads it as an
Excel file as they have it filtered. Opened from a Count question, it holds only the team folders picked for it: «Solo en 2
carpetas elegidas», until «Ver todas».
_Avoid_: inventario, catálogo

**Answer** (respuesta):
What the Model writes to a Question from its Answer sources alone, each statement with the number of its source. It shows
only while the person can open every one of them. When two disagree it follows the one with the newest Document date, and
ends with a note of what the older one said; the page then marks them «Más reciente» and «Anterior».
_Avoid_: resumen, conclusión

### Operations

**Off hours** (fuera de horario):
The nightly window in which «IA» does its unattended work. That work pauses for the suite's nightly backup, and goes
on once the Model answers after it.
_Avoid_: maintenance window, night batch

**«Configuración»**:
Where those who administer «IA» set it up and see how it is doing, at the foot of its menu: Nextcloud's admins and
the groups «IA»'s page in Nextcloud's administration is delegated to. Its tabs are «General»,
«Buscar en documentos», «Escriba Virtual» and «Estado». The rest of those who use «IA» see only the microphone of their browser
and the Destinations they can open.
_Avoid_: ajustes, settings page

**Engine** (motor):
The server of the suite that holds the Models and runs the one in use, and the embedding model. «IA» calls it only for a
Model switch, for vectors, and to know whether the Model in use is on the graphics card.
_Avoid_: backend, runtime

**Model switch** (cambio de modelo):
A Nextcloud admin's change of the Model in use for another that the server offers, in «Modelo» under «General»: the new
one is downloaded, answers a check and takes over, and then the replaced one is deleted. If a step fails, the old one
stays in use and the new one is deleted, unless the Engine held it before the switch. A switch that the suite's nightly
backup cuts goes on after it.
_Avoid_: migration, model update

**«Estado»**:
The admin's view of how «IA» is doing: whether the Model answers, the work in line, the work that failed and the
Interrumpida Meetings, without their content.
_Avoid_: dashboard, monitor
