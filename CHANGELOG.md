# Changelog

All notable changes to `APS-Conecta/ia` are recorded here.

Format: [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/).
Versioning: [Semantic Versioning 2.0.0](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.5.1] - 2027-01-02

### Fixed

- «Buscar en documentos» muestra la respuesta también cuando el modelo nombra su fuente por el nombre del documento, con su fecha o sin ella, y no por su número. Si dos documentos se llaman igual y no dice la fecha, lleva las dos fuentes (#358).

## [0.5.0] - 2027-01-01

### Added

- Cuando dos documentos dicen cosas distintas, vale el más nuevo: la respuesta lo sigue y termina con lo que decía el anterior, y las fuentes llevan «Más reciente» y «Anterior». La fecha de cada fuente es la que dice el documento («Santiago, 12 de noviembre de 2026», «Fecha: 12-11-2026»); si no dice ninguna, es la de su archivo (#217).
- «IA» puede ser solo para algunos grupos, y siempre para los administradores de Nextcloud: la lista está en `ia_groups` y, mientras el servidor no tenga una, la usa todo el personal. A quien no tiene acceso, «IA» no le aparece en el menú, en Archivos ni en el Dashboard, y su página le dice quién puede abrirla (#310).
- «Configuración» › «General» muestra «Quiénes usan «IA»». Dirección, Subdirección y los administradores de Nextcloud agregan y quitan grupos, con «Deshacer»; las demás personas que administran «IA» solo ven la lista. En un servidor sin lista, el primer grupo la empieza, y la página lo pregunta antes. Ninguna lista puede dejar a Dirección o Subdirección sin «IA» (#312).
- Una carpeta de equipo puede estar protegida: «IA» no la lee por su cuenta para nadie, ni siquiera para la dirección. Sus documentos dejan de aparecer en «Buscar en documentos», en los boletines y en las acciones automáticas, y las respuestas y ediciones que los usaron no se muestran mientras siga protegida. Pedir una revisión a mano y guardar actas en ella funciona igual que siempre. La lista está en `protected_folders` (#313).
- «Configuración» › «Buscar en documentos» muestra «Carpetas»: las carpetas de equipo que puedes abrir, las que «IA» usa y las protegidas, y quién responde por cada una. La jefatura de un equipo protege o permite la carpeta de su equipo; Dirección y Subdirección, cualquiera, con «Deshacer». Recursos Humanos aparece siempre protegida (#314).
- En «Buscar en documentos» eliges en qué carpetas de equipo buscar, con «Buscar en: todas mis carpetas». Lo que preguntas después sobre el mismo tema se busca en las mismas. Junto a las fuentes, y cuando hay 0 resultados, la página dice qué carpetas protegidas que puedes abrir quedaron fuera (#315).
- `make search-quality` also asks 112 questions on 100 made-up documents, 64 of them on their actas: how often the right document and the right passage are first, among the first 6 and among the first 20, for words, for meaning and for both (#316).
- «Buscar en documentos» te dice cuando buscó solo por las palabras que usaste, porque el motor no respondió a tiempo o tu servidor no tiene un modelo de vectores. En el inicio ves cuántos de los documentos que puedes abrir se preparan esta noche, y hasta mañana se encuentran solo por las palabras que usan, y cuántos se leen esta noche y todavía no se encuentran (#319).
- «IA» sabe de qué tipo es cada documento de las carpetas de equipo (acta, protocolo, instructivo o guía, informe, resolución u oficio, u otro), de qué equipo y de qué fecha. Su API le da a cada persona la lista de los que puede abrir y cuántos hay por tipo, equipo y año, sin las carpetas protegidas. El tipo sale del nombre del archivo o, si no lo dice, de sus primeras líneas (#321).
- «Documentos» es para todos los que usan «IA»: cuántos documentos de cada tipo hay en las carpetas de equipo que puedes abrir, con filtros por nombre, equipo y año, y la lista detrás de cada número. Si una carpeta protegida que puedes abrir quedó sin contar, la página lo dice. Si eres editor, los documentos que siguen tus boletines y acciones automáticas están en la misma página, en «De tus boletines y acciones» (#322).
- Si administras «IA», puedes corregir en «Documentos» el tipo de un documento, con «Deshacer». La corrección vale para todos, dice «Corregido» y se mantiene aunque el archivo cambie de contenido, de nombre o de carpeta (#323).
- En «Documentos», «Descargar Excel» te da la lista como la tienes filtrada, completa: nombre, tipo, equipo, carpeta y fecha de cada documento (#324).
- En «Buscar en documentos», «¿cuántas actas hay de 2026?» te da la cifra contada, por equipo, con «Ver la lista»: es la misma de «Documentos» y no la escribe el modelo. Vale para actas, protocolos, instructivos y guías, informes, y resoluciones y oficios, de un equipo o de un año si lo dices, y en las carpetas que elegiste. Se cuenta de nuevo cada vez que abres la pregunta (#325).

### Changed

- Al actualizar, «IA» lee de nuevo todos los documentos durante algunas noches. Mientras tanto, «Buscar en documentos» responde por palabras, y los documentos que faltan por leer no están en la búsqueda, en las cifras, en «Documentos» ni en su Excel (#217, #317).
- Los boletines llegan solo a quienes usan «IA»: a los demás no se les avisa de una edición, y «Llega a N personas» no los cuenta. Si después se les abre «IA», los reciben sin cambiar nada en el boletín. A los editores sin acceso tampoco les llegan los avisos de sus boletines (#311).
- Quien no tiene acceso a «IA» no ve ninguno de sus avisos, tampoco los de revisiones y actas. Si vuelve a tenerlo, los encuentra (#311).
- «Buscar en documentos» y «Escriba Virtual» sin grupos elegidos son para todos los que usan «IA», y su configuración lo dice así (#312).
- Si el Secretario de actas pierde el acceso a «IA» mientras graba una reunión, esta queda interrumpida, con lo que alcanzó a grabarse, y la encuentra si lo recupera (#312).
- «Buscar en documentos» encuentra más con otras palabras: cada pasaje se busca también por el nombre de su documento, y si le cambias el nombre a un archivo, lo encuentras por el nuevo. El nombre no se guarda en el índice. Una pregunta espera hasta 10 segundos, y no 2, para buscar por significado (#317).
- El modelo lee los 20 mejores pasajes de los documentos, y no 6, para responder tu pregunta: enteros, o tantos como le quepan. La página muestra los seis primeros y cualquier otro que la respuesta cite. La respuesta se ve solo mientras puedas abrir todo lo que el modelo leyó (#318).
- La respuesta empieza con una oración que responde tu pregunta. Los detalles, cuando los hay, vienen después, con sus fuentes y, a veces, una etiqueta («Cuándo», «Quién», «Cómo»); lo que no tiene una fuente válida y los detalles que repiten lo ya dicho no se muestran. El modelo también recibe el nombre del documento de cada fuente, así distingue el acta de abril de la de octubre (#320).
- Las preguntas de «Buscar en documentos» se responden primero: van antes que las revisiones, y las revisiones antes que los boletines y las lecturas de la noche. Lo que el modelo ya está escribiendo no se corta (#326).
- Si en la tarjeta gráfica del servidor no caben los dos modelos, «Buscar en documentos» busca por significado con el procesador y deja la tarjeta para el modelo que escribe (#327).

### Fixed

- Al cambiar de modelo, el anterior también deja libre la memoria del servidor, y no solo el disco (#328).

## [0.4.0] - 2026-12-27

### Added

- En «Configuración» › «General» › «Modelo», los administradores de Nextcloud cambian el modelo de «IA» por otro de los que el servidor ofrece: se descarga con su avance a la vista, se comprueba que responda y recién entonces reemplaza al anterior, que se borra. Si algo falla, sigue en uso el de antes y la página dice por qué (#134).
- Si el modelo en uso sale de la lista de modelos aprobados, sigue respondiendo; «Modelo» lo dice y los administradores reciben un aviso (#134).
- «IA» starts no Run from 20 minutes before the suite's nightly backup to 20 minutes after it, its Off-hours Runs go on once the Model answers again, and an attempt the backup cut is not counted as a failure (#135).
- «IA» reads IntraVox pages: their title and the text of their text, heading, news and link blocks, so a Bulletin with «Avisos» among its sources reads its avisos (#148).
- Los editores de un boletín eligen el largo de su resumen (breve, normal o detallado) y pueden agregar instrucciones en la pestaña «Redacción»; las reglas de «IA» siempre mandan sobre ellas (#149).
- A failed Edition tells its Bulletin's Editors and the administrators why, and the «Boletines» widget marks the Bulletin «Edición atrasada» until the next good Edition (#150).
- `occ ia:bulletin:preset <editor-group> <source>...` makes «Resumen del establecimiento» once: a weekly Bulletin for «Todo el personal», written from Sunday night, that reads its Sources as the «IA» account (#152).
- `tools/search-quality/` measures «Buscar en documentos»' search by hand: how often the right article is the first passage and among the first 6 for words, for meaning and for both, over 36 questions on 6 laws (#209).
- «IA» puede leer los documentos de la suite, escaneos incluidos, y buscar en ellos con una pregunta: `occ ia:index` arma el índice y la API responde hasta 6 pasajes con su cita, archivo, carpeta, lugar y fecha, sin que cuenten los acentos ni las terminaciones. Cada persona recibe solo pasajes de lo que puede abrir en ese momento, y nadie, de la carpeta Recursos Humanos (#210).
- «Buscar en documentos», en el menú de «IA» después de «Para ti»: escribes una pregunta y ves las fuentes, cada una con su cita, archivo, lugar y fecha, y marcada «Escaneado» si viene de un escaneo. «Leer aquí» muestra el texto que rodea la cita y «Abrir archivo» abre el documento. Aparece donde la suite tiene su lector y Elasticsearch (#211).
- «IA» lee por sí sola los documentos nuevos y los que cambian, de a uno y detrás de todo su otro trabajo; los escaneos de más de 5 páginas y la primera lectura completa esperan el fuera de horario. Lo que se borra o pasa a la carpeta Recursos Humanos deja las respuestas al instante y su texto sale del índice a los pocos minutos; una vez por noche «IA» compara todos los archivos con el índice (#212).
- `occ ia:index --unread` muestra los archivos que no se pudieron leer, con su motivo: pide contraseña, archivo dañado, solo imágenes sin texto o demasiado grande (#212).
- «Buscar en documentos» también busca por significado: una pregunta encuentra el pasaje que la responde aunque no comparta con él ninguna palabra. Cada documento se encuentra por sus palabras apenas se lee; sus vectores se hacen después, detrás de todo el otro trabajo de «IA» y casi siempre fuera de horario. Si el motor no responde a tiempo, la búsqueda usa solo las palabras (#213).
- «Buscar en documentos» responde: al lado de las fuentes, «IA» escribe una respuesta breve en la que cada afirmación lleva el número de su fuente. Las fuentes salen de inmediato y se leen mientras la respuesta espera su turno. La pregunta y su respuesta se guardan solo para quien preguntó, sin el texto de los documentos, y la respuesta se muestra mientras esa persona pueda abrir todas sus fuentes (#214).
- «Buscar en documentos» permite seguir preguntando sobre el mismo tema, sin repetirlo: «¿Y quién puede pedir una copia?» se busca con sus palabras y las de la primera pregunta, y «Busqué» las muestra. Cada pregunta queda debajo de la anterior, con sus propias fuentes y su propia respuesta, y «Nueva pregunta» empieza otro tema (#215).
- «Tus preguntas», bajo «Buscar en documentos» en el menú, reúne por día las preguntas que hace cada persona: con un clic retoma una, y borra una o todas, con «Deshacer». Son privadas, nadie más las ve, y se borran a los 90 días de la última pregunta de cada tema o al eliminar la cuenta. La página de inicio de la sección ofrece las tres últimas en «Retoma una pregunta» (#216).
- «Configuración» tiene la pestaña «Buscar en documentos», para quienes administran «IA»: la activan o la apagan, para todo el personal o para algunos grupos, y ven cuántos documentos están listos, cuántos esperan esta noche, cuántos son nuevos y cuántos no se pudieron leer. «Ver por revisar» muestra el motivo de cada uno, con el nombre solo de los que esa persona puede abrir, y «Leer de nuevo» los pone otra vez en la fila (#220).
- Si el servidor tiene una tarjeta gráfica y el modelo en uso corre en el procesador, «Configuración» › «General» › «Modelo» lo dice: las respuestas tardan más de lo que podrían y hay que revisar el controlador de la tarjeta (#250).

### Changed

- «Configuración», al pie del menú de «IA», reúne «General» y «Estado» para quienes administran «IA»; la página de administración de Nextcloud solo lleva ahí (#218).
- «Escriba Virtual» se configura en una pestaña propia de «Configuración»: quién lo usa, el micrófono de este equipo, dónde se guardan las actas y su membrete. El resto del personal ve ahí solo su micrófono y las carpetas que puede abrir (#219).
- Quienes administran «IA» administran todos los destinos de actas cuya carpeta pueden abrir (#219).

### Fixed

- The Interrumpida Meeting and Piece tests wait until the worker has handed an answer to «IA», so `files:scan` never meets the lock of the text it stores (#157).
- A Review's report keeps a finding the Model writes over two lines (#190).
- En el teléfono, los avisos de «IA» se ven enteros: antes quedaban fuera de la pantalla mientras el menú no se había abierto (#216).
- Un destino solo lo quita quien puede abrir su carpeta (#219).
- The «Equipo» filter of «Escriba Virtual» lines up with the page, and «Volumen del micrófono» sits below «Micrófono» (#227).
- «Estado» fits a phone's screen, and each term sits clear of its value (#234).
- The browser tests close their pages before they remove the account, so a run records no failed sign-in and Nextcloud stops answering 429; the suite checks it at its end (#235).
- A long name without spaces breaks inside its value in «Estado», so the page fits a phone (#238).
- «Escriba Virtual» no longer loses the Pieces still waiting in the browser when the session ends (the account disabled, the session closed elsewhere, «Cerrar sesión» in another tab): they wait there encrypted, and are sent when the same person opens «IA» in that browser again. Another person who signs in there cannot read them. In Edge, Firefox and Safari, anyone's «Cerrar sesión» in that browser deletes them (#241).
- A Review's report keeps the Faltas the Model finds: the prompt asks for a Falta's whole line, with what is missing and what to add (#243).
- The instructions of a Review, an Automatic action or a Flow rule, a Bulletin's name and a typed Tabla reach the Model without the marks that divide its prompt; long instructions keep their lines, and everything is stored and shown as typed (#247).
- Si un cambio de modelo falla, «IA» borra del servidor el modelo que ese cambio descargó; uno que ya estaba no se toca. Cuando el disco se llena, la página dice cuándo se borra lo que alcanzó a bajar (#251).
- Si el respaldo nocturno de la suite corta un cambio de modelo o la transcripción de una reunión, «IA» los retoma cuando termina el respaldo, en vez de darlos por fallidos (#254).
- Una revisión que se consulta justo cuando termina o vuelve a empezar ya no aparece como lista sin sus hallazgos (#259).
- El nombre de un documento o de un grupo de cargo llega al modelo sin las marcas que dividen su instrucción, y el grupo se sigue reconociendo en la respuesta (#261).
- The browser test of «Redacción» makes its account's first request, in which Nextcloud copies the example files, before the wait that is only for the settings (#269).
- The browser tests remove an account once the server is done with the requests its pages had sent, so a late one no longer counts as a failed sign-in (#277).
- El nombre largo y sin espacios de un trabajo que falló o de una reunión interrumpida se corta dentro de su bloque en «Estado», y la página cabe en un teléfono (#270).
- The app's package leaves out `changelog.d/`, which only the releases read (#278).
- `make instance-up` survives a refused download of the connector or Team folders: each is pinned by version and SHA-256, kept in a cache, and tried up to three times (#280).
- A Review keeps the last finding, often a Falta, of an answer that the Model ended without its closing line (#284).
- `make deps` and `make instance-up` survive a registry that refuses an image for a moment: the images are pulled first, up to three times; an image or a digest that does not exist, or a build error, still fails at once (#285).
- «Probar» shows the level's bar and word («Muy bajo», «Bien» or «Muy alto: se satura») while it records, in «Nueva acta» and in «Configuración», and closes the microphone at once when the person leaves the page; the tab «Transcripción» of a ready Acta shows the muted stretches at their time; «Continuar grabación» records with the microphone this browser remembers, or with its default one when that one is gone (#292).
- «Escriba Virtual» keeps the remembered microphone chosen, as «Micrófono que elegiste antes», while the browser hides its devices, and records with it; a microphone unplugged during «Probar» ends the test with a message, and «Probar» and «Comenzar grabación» work again (#296).
- Sin resultados, «Buscar en documentos» dice que «IA» puede no haber leído todavía todos los documentos, y en «Configuración», junto a la cuenta de los que están listos, que los que ya estaban en la suite se suman la primera noche (#301).

## [0.3.0] - 2026-12-22

### Added

- «Escriba Virtual» has «Volumen del micrófono» (0 to 200 %) and a live word for the level (#161).
- A Bulletin can read its Sources as the «IA» account (#147).
- A manual Review takes instructions (#171).
- The «Revisar con IA» dialog asks «Qué más revisar (opcional)» (#174).
- «IA» keeps a Meeting's muted stretches and marks them in the Transcript (#163).
- «Silenciar» on the recording screen mutes the microphone (#164).
- Destinations are shared and listed by folder access (#165).
- «Probar» records 5 seconds and plays them back (#162).
- Managers add, rename and remove Destinations (#167).
- The acta's header names its team (#168).
- «Nueva acta» picks a team Destination, and the acta list filters by team (#170).
- A team's Destination comes from the installer's contract, with its kind and whether the caller manages it (#166).
- «Configuración» replaces «Destinos»: the Destinations by kind, «Cambiar nombre» and «Quitar destino» for whoever manages one, and «Este equipo» with the microphone and volume (#169).

### Changed

- The Destination tests and the browser specs share one Destinations route pattern, and the Destination rename, actions menu and Files refusal steps wait for what they act on (#192, #196, #200, #203); CONTEXT.md names the Acta header so «encabezado» has one meaning (#191).

### Fixed

- The Destinations list says whether the caller may add one (#188).
- A manual Review request with new instructions restarts the Review (#175).

## [0.2.0] - 2026-12-19

### Added

- The «Boletines» Dashboard widget's items show «Escrito por IA · » and the Resumen's first sentence as
  their subtitle (#151), cut at the first sentence end — at the last whole word before 160 characters with «…»
  when it has none within — and, for an Edition without a Resumen, «Escrito por IA · Edición del <date>».
- The «IA» account (#146): a repair step creates it, disabled for login with no quota, when «IA» is installed or
  upgraded and the account is missing; it is a member of «Todo el personal» only, so the weekly Bulletin can read
  its Sources as it and read only what every staff member can open (ADR 0007). An account already there is left as
  it is.

### Changed

- The reading-quality fixtures follow the Farmacia Cargo split (#133): the answer key names the pharmacists
  «Químico/a Farmacéutico/a», the jefatura's supplies protocol «Jefe/a de Farmacia (Director/a Técnico/a)», and the
  seam suite's Cargo list the suite's names.
- «IA» stops presenting itself as sitting beside Nextcloud's Assistant, which the suite no longer has (#132): the app
  description, the README, CONTEXT.md, AGENTS.md, the package and OpenAPI descriptions and the admin page's
  Off-hours text no longer mention it, and the test harness runs without it.

### Fixed

- «Escriba Virtual» shows a Meeting «En pausa» only once the server accepts its pause (#126): until the answer comes,
  the Meeting's view and the way back above every view read «Grabando» and «Pausar» waits, and a pause the server
  refuses never shows «En pausa».
- The staff notice draft (`docs/legal/notice-draft.md`) and the README's numbered steps speak in «tú» (#140), and CI
  runs the org's voice check over the paths `.github/workflows/aps-voice-check.yml` names.

## [0.1.1] - 2026-12-08

### Added

- The kit for the Acta quality check with staff (#69): `make acta-kit` writes, beside each synthetic meeting's WAV and
  the key, a script to act it out (`guion-<slug>.html`) and a checker sheet with its expected Acuerdos and Pendientes
  (`revision-<slug>.html`); `make acta-check ACTAS=<dir>` reads a folder of Actas from the suite against the key and
  passes when the Acuerdos and Pendientes found reach 90 % of those expected.
- One code style per language (#114): `make style`, the first step of `make test`, checks JS and Vue with Nextcloud's
  ESLint config, PHP with php-cs-fixer, Python with ruff and shell with shellcheck; `make format` writes what they fix,
  and `.git-blame-ignore-revs` names the one reformat for `git blame` to skip.

### Fixed

- «Documentos»' «Revisión» tab marks a Review's findings «Escrito por IA», as a Review's report does (#124).

## [0.1.0] - 2026-12-06

### Added

- «IA» in the suite menu, opening on «Para ti».
- Reviews of short TXT and MD documents (#2): «Revisar un documento» picks a file, and the report in «Revisiones»
  lists its errors, gaps and unclear parts, each with where it is and a fix, marked «Escrito por IA». The requester
  is notified when it is ready, sees it only while they can open the file, and can review the current version
  again. The document is never changed.
- The «IA» admin page (#3): the admin picks the Editor groups and Off hours (22:00–06:00 by default, in the server's
  timezone), and can delegate the page to a group under Administration privileges. «IA» tells each person which
  Editor groups they belong to, and «Para editores» shows in the navigation only to Editors.
- The run engine (#6): a Review of a document over about 10 pages waits for Off hours, shows its progress (step i of
  n) and notifies the requester when ready. A tick every 5 minutes asks at most one Off-hours step at a time, stops
  between steps when Off hours end, retries a failed or lost task, cancels one stuck past the request timeout plus 5
  minutes, and fails a Run with its last error after 3 attempts. A second request for the same file is the same
  Review. Its state lives in the database, so a restart or a stopped Model resumes from the last finished step.
- PDF, DOCX and ODT (#4): a PDF with text is read through smalot/pdfparser 2.13.1, vendored under a prefix so it never
  meets Assistant's copy; DOCX and ODT through PHP's zip and XML readers. Each finding names its page (PDF) or section
  (DOCX, ODT, MD), and a file's own page count decides whether it waits for Off hours. A scan, a password-protected or
  a damaged file is turned down plainly, and the Model is asked nothing. «Revisar un documento» offers only PDF, DOCX,
  ODT, TXT and MD files, by their extension (#36).
- Bulletin set-up (#7): an Editor group's members create, change and delete its Bulletins in a sidebar (tabs Fuentes,
  Horario, Lectores): Sources are folders, documents and calendars the whole Editor group can open (one it can't is
  refused, naming who), Readers are Nextcloud groups, and the schedule is daily, weekly or monthly on a day, or «cuando
  cambien sus fuentes». A preview counts the Readers and names those left out; «Boletines» lists the Bulletins each
  person edits or reads, and a Bulletin's page says when its first Edition is due.
- The first Edition (#10): on its date, in the Off hours before it, a Bulletin's Run reads its Sources as a member of
  the Editor group who can open them all. The Model takes a Reading of each document once per version (a summary, an
  expiry date kept only if the text says it, and Cargos only from the establishment's list) and writes the Resumen
  from the Readings, in context-sized rounds. The Edition is published whole, marked «Escrito por IA», with
  «Documentos nuevos y cambiados» since the previous one, «Protocolos por vencer» within 30 days (and those with no
  date found) and «Fuentes que no se pudieron leer»; a Reading's summary shows, marked, in its dialog (#27). Readers
  are notified and see it on the Bulletin's page only while they can open every file it read that is still there;
  each document opens its Reading and the file. Deleting a file deletes its Reading.
- Automatic actions (#9): an Editor group puts a rule on a folder the whole group can open, with optional instructions,
  in «Acciones automáticas» under «Para editores». Every file added to it, changed in it, moved or copied into it is
  reviewed in Off hours, once, on its latest version, with those instructions, as whoever added or changed it (failing
  that, a member of the Editor group who can open it); they are notified. Anyone who can open the file reads its
  automatic report, which «Revisiones» lists with their own; each file keeps only its latest one. Deleting an action
  asks for no new Reviews and keeps the reports.
- The Personal list, «Para ti» and the «Boletines» widget (#12): opening an Edition, each Reader sees their own part,
  computed then and never stored: the timed events in their calendars during the Edition's period. «Para ti» merges
  what is ahead in these lists (#28: the meetings not yet ended) from the latest Edition of each Bulletin the person
  reads, with the protocols about to expire and those Editions, and says they come from their calendar, not from the
  Model.
  The Dashboard shows the latest Editions each person can see. «IA» reads the Cargo list from its app config as the
  Cargo groups' ids; a Reading keeps the ids it names.
- Missed dates, late Editions and «cuando cambien sus fuentes» (#13): after missed dates the next Off hours write one
  Edition, for the latest date due, and none opens while another is being written or before the night after the last
  one was published. An Edition still unpublished once the Off hours of its date are over is «atrasada»: its Editors
  are told once, it continues the next night from its last finished step, and it shows «atrasada» once published;
  meanwhile its Editors see step i of n. They are told once when a Source is gone and once per version when a
  document Source can't be read. A Bulletin that comes «cuando cambien sus fuentes» gets an Edition only after a
  folder's or document's etag or a calendar's sync token changed from what its Editions are up to. Each Edition keeps
  its period for the Personal list's meetings: to the next date due, or, «cuando cambien sus fuentes», to the next
  Edition's date and a week on while it is the latest.
- «Estado» (#8), at the top of the «IA» admin page: whether the Model answers, the work in line by kind, the last Run
  that ended well and the failed Runs with their last error, each with «Reintentar», which puts it back in line from
  its last finished step (not an Edition a newer one has passed). A Run with nobody to act as shows there and tells
  nobody. Each tick checks the Model through TaskProcessing with a one-word probe, every 30 minutes while it answers
  and every tick while it doesn't; a probe waiting in the queue is no failed check. Once it has been down 30 minutes
  from the first failed check, the admins get one notification and a Nextcloud setup check warns; the time the server
  is stopped, as for the nightly backup, doesn't count. That check also reports whether a provider takes
  core:text2text. Admins and the admin page's delegated group find «Estado» at the foot of «IA»'s navigation.
- «Revisar con IA» in Files (#5): a file's menu offers it for one file «IA» reads (PDF with text, DOCX, ODT, TXT, MD)
  that the person can open, not for folders, other types or the trash. It starts the same Review as «Revisar un
  documento», with the same «Revisión lista» notification, and a toast says whether it runs now or in Off hours, or
  is ready already, and links to it with «Ver en «IA»».
- Correct or withdraw an Edition (#14): any Editor of the Bulletin's group corrects its Resumen, and its Readers see
  «Corregida por» and who, next to «Escrito por IA». Withdrawing takes the Edition at once from its Readers' pages,
  «Para ti» and the «Boletines» widget; its notification's link then says its Editors withdrew it, and its Editors
  still see it, with «Deshacer», which brings it back. Anyone else is forbidden.
- Retention (#16): a daily job deletes reports 90 days after they were asked for and Editions 12 months after their
  date, each with its Run and notifications, and «IA»'s ended TaskProcessing tasks that nothing waits for.
- The Flow rule «Revisar con IA» (#11): an admin who wants Flow's richer conditions adds it in Flujo with their own
  instructions. A file event it matches puts the file's automatic Review in line for Off hours, as an Automatic
  action would, acting as whoever set the event off; with no session it fails into «Estado» and nobody is told.
  Editors see the rules, read-only, in «Acciones automáticas».
- «Documentos» for Editors (#15), under «Para editores»: the documents their Editor group watches (its Bulletins'
  Sources and its Automatic actions' folders) that the Editor can open now, each with its Reading's status and expiry
  date and its latest Review's findings. Filters: Todos, Nuevos y cambiados (in the last 7 days), Por vencer (within
  30 days, or read without a date) and Con hallazgos. A document's sidebar shows its Reading, its latest Review or
  «Revisar ahora», and the Bulletins it appears in.
- Readings of the documents only an Automatic action watches (#42): once a night, at the start of Off hours, «IA»
  sweeps every action's folder and reads, in Off hours, each document with no Reading of its current version, as
  an active member of the action's Editor group who can open it; a scan or a file it can't read is marked without
  the Model. «Documentos» shows their Reading, and «Estado» counts the Readings in line and names a failed one by
  its action.
- What «IA» builds from a Reading's Cargos ships hidden (#51): no Edition, «Para ti» or «Documentos» shows the Cargos
  a Reading names, the Personal list and «Para ti» list no documents for the reader's Cargo, and «Documentos» has no
  Cargo filter or count (its API refuses `filter=cargo`). Release gate 2 on `gemma4:e2b` names Cargos right in 5 of
  20 protocols, against 20 of 20 expiry dates (#71, #75). The Reading still asks for the Cargos and stores them, and
  the gate's `compare.php` refuses a «Documentos» listing that shows none.
- «IA» never reads the «Recursos Humanos» folder (#32), the suite's team folder Unidades/Recursos Humanos, or
  anything in it, whoever can open it, a share included: choosing it or what it holds as a Bulletin's Source, an
  Automatic action's folder or a document to review is refused with the reason, and a folder above it never brings
  its documents into an Edition, a Reading, an automatic Review or «Documentos».
- «Escriba Virtual»'s first step (#55): API v1 starts a Meeting (a title, a folder its Secretario de actas can open
  and their consent), takes its Pieces as WAV uploads (one per sequence number, up to 30 seconds and 2 MiB each) and
  gives the Meeting back with each Piece's text, written by the Speech model through TaskProcessing; anyone but its
  Secretario gets 404. A Piece's audio and text are files in the home of the Recordings account, which «IA» creates
  disabled for login, never in the database (ADR 0005); its task carries that account and is deleted once the text is
  stored. An upload whose task cannot be scheduled leaves no Piece, so the same sequence number is taken again, and an
  answer a Piece could not take is taken at the run engine's next tick. A folder in the «Recursos Humanos» folder is
  refused for a Meeting too. The dev instance runs the Speech
  model pinned beside the Model, and `make speech-check` proves it answers through TaskProcessing.
- Recording in the browser (#56): «Escriba Virtual» shows in the navigation while a provider takes the Speech model's
  tasks. «Nueva acta» takes the title, a Destination from Nextcloud's folder picker and the consent before «Comenzar
  grabación»; the page captures the microphone through an AudioWorklet at 16 kHz mono, cuts a Piece on the first pause
  from 10 seconds and at 30 seconds at the latest, and uploads the Pieces in order, sending again one that failed and
  dropping one the server refuses. The recording view shows the time, the sound level and each Piece's text as it
  arrives, the newest as «procesando…», and says the text runs behind from two Pieces waiting. «Terminar reunión»
  asks first, sends the last Piece and moves the Meeting to transcribing; the home lists the person's Meetings by
  state. API v1 lists a person's Meetings and ends one. Seam 2, headless Chromium with a synthetic meeting as the
  microphone, runs in CI next to seam 1.
- The Acta lands in the folder (#57): once a Meeting has ended and every Piece is settled, a Run of the new kind
  «acta» starts at once, with the run engine's recovery, three attempts and stuck-task rules. The Model reads the
  Transcript in chunks that fit its context and merges their notes in rounds into the Acta's topics with their
  Desarrollo, the Acuerdos with their responsible person and deadline, the Pendientes, the Observaciones and the next
  Meeting; a Transcript with no text is written without the Model. The Acta is an ODT written with PHP's zip and XML
  in the classic format: the letterhead with the theming name and logo, «ACTA DE REUNIÓN — <TÍTULO>», Fecha and
  Horario in the server's time zone, the Secretario de actas, the headings «ASISTENTES», «TABLA», «DESARROLLO»,
  «ACUERDOS Y COMPROMISOS» (a N° / Acuerdo / Responsable / Plazo table), «PENDIENTES», «OBSERVACIONES Y ALERTAS» and
  «PRÓXIMA REUNIÓN», the closing line and «Borrador redactado con IA a partir de la grabación; revisado por …», with
  no number or signatures. It is saved as the Secretario in the Meeting's folder as «Acta <Título> <AAAA-MM-DD>.odt»,
  « (2)», « (3)» on a clash; the Meeting is ready with its ready time, and the notification «El acta está lista»
  links the file. A folder that is gone fails the Run into «Estado», which counts Actas in line. The Meeting's page
  shows Transcribiendo → Redactando el acta → Guardada en <carpeta>, and the home lists ready Actas apart.
- The typed header in the Acta (#58): «Nueva acta» takes Lugar, Preside, Asistentes and «Se excusan» (one person per
  line, «Nombre — Cargo») and an optional Tabla (one topic per line); API v1's start takes them as `place`,
  `presides`, `attendees`, `excused` and `tabla`, refusing Lugar or Preside over 200 characters and the others over
  4000. The Acta copies them as typed: «Lugar» and «Preside» lines, the Asistentes as a Nombre / Cargo table split on
  « — » (a line without it is all name), the «Se excusan» line, and a typed Tabla numbered, each item heading the
  Desarrollo of the Model's topic in its place; the Model is told the typed Tabla's items and never the other fields.
  An empty field leaves its line out.
- Pause, limits and phones (#61): «Pausar» sends the Piece heard so far and stops the capture until «Reanudar»; the
  paused time is neither recorded nor counted, and the Acta's Horario still runs from start to end. A person records
  one Meeting at a time: API v1 refuses a second start with 409 and the running Meeting's id, and «Nueva acta» links
  to it. The page ends a Meeting at 3 hours of recording as «Terminar reunión» does, and API v1 refuses a Piece that
  ends past 3 hours. While the page records, a link above every view of «IA» leads back to the recording. «Nueva
  acta» offers the browser's microphones; the page keeps the screen on through the Wake Lock API where the browser
  offers it, and at a phone's width says that a locked screen stops recording. API v1 pauses and resumes a Meeting.
- Interrumpida Meetings (#62): each Piece waits in the browser (IndexedDB) until the server takes or refuses it, and
  goes in order once the connection is back, while the page says «Sin conexión: guardando en este equipo»; a Piece a
  closed tab kept is sent when «IA» opens again in that browser. The recording page sends a heartbeat every 30
  seconds, and the run engine's tick makes a recording or paused Meeting with none for 2 minutes Interrumpida, its
  Pieces kept. «Continuar grabación» records on into the same Meeting from its last Piece, refused with 409 while its
  Secretario de actas records or has paused another; a page whose Meeting turned Interrumpida while it still recorded
  continues it by itself, and stops, saying why, when that is refused. «Terminar y escribir el acta» ends an
  Interrumpida Meeting at its page's last heartbeat and writes its Acta. API v1 takes the heartbeat and «Continuar
  grabación».
- «Escriba Virtual» in the «IA» admin page (#64): a switch, on by default, and the groups it is limited to (none: all
  staff), saved through API v1; a read-only preview of the Letterhead from theming with «Cambiar en Diseño», and the
  fixed keep time and language. While it is off for a person, «IA»'s navigation leaves it out and its Meeting routes
  answer 403. A setup check warns while it is on and no provider takes the Speech model's `core:audio2text` tasks.
- Destinations (#59): «Destinos» lists a person's Destinations; they add a folder they can create files in with
  Nextcloud's folder picker (the first one is the default), make another the default and remove one, whose Actas
  stay. API v1 lists, adds, makes default and removes them; anyone else's is 404, and a folder in the «Recursos
  Humanos» folder is refused. «Nueva acta» offers the person's Destinations with the default chosen and links
  «Administrar destinos». An Acta is saved in the Destination itself when it is named «Actas», otherwise in its
  «Actas» folder, made when missing; a Destination that is gone, or that its Secretario can no longer create files
  in, fails the Run with the reason in «Estado», and the Secretario is told «No se pudo guardar el acta».
- «Estado» for «Escriba Virtual» (#65): Health probes the Speech model with a second of silence through TaskProcessing
  (every 30 minutes while it answers, every tick while it is down), and the admins are notified once after 30 minutes
  down; «Estado» shows it as «Modelo de voz», never naming the engine. «Trabajo pendiente» counts the Pieces being
  transcribed, and «Grabaciones» shows the space the Recordings take and what is free on their disk, outside the
  backups. A Meeting can't start under 1 GB free, and the admins are notified once each time it falls under 5 GB. A
  Piece uploaded while no provider takes `core:audio2text` is answered 503 in Spanish, so the browser sends it again.
  While no provider takes `core:audio2text` or «Escriba Virtual» is off, Health neither probes the Speech model nor
  marks it down.
- Listen, «Rehacer acta» and «Finalizar» (#63): a ready or Finalizada Acta opens in a sidebar from «Escriba Virtual»'s
  home, with «Abrir en Euro-Office», its file's folder and name, and the Meeting's date and times. While it is ready,
  the sidebar says how many hours are left before its Recording and Transcript go, its Transcript tab plays each
  Piece's audio from the Recordings account's home (API v1 `GET meetings/{id}/pieces/{sequence}`, the Secretario's
  alone; «IA»'s page allows `blob:` media for it), «Rehacer acta» has the Model write the Acta again from the kept Transcript into a new file beside the old
  one, which stays as it is (one that fails leaves the Meeting ready with its last Acta), and «Finalizar», confirmed, deletes the Meeting's folder of audio and text, skipping the
  trash bin, and its Pieces: the Meeting is Finalizada. The daily retention job finalizes every Meeting whose Acta has
  been ready for a day; the home's «Finalizadas» say when, and whether by «Finalizar» or by themselves.
- The Acta anterior carries its Pendientes and Acuerdos (#60): «Nueva acta»'s «Acta anterior» picker lists the person's
  Actas that have a file; choosing one copies its Meeting's title, Lugar, Preside, Asistentes and Destination (when it
  is one of the person's Destinations) into the form, and offers for the Tabla each line under «PENDIENTES» («Pendiente:
  …») and each row of «ACUERDOS Y COMPROMISOS» («Seguimiento del acuerdo N: …»), read from the file as people corrected
  it (ADR 0004); «Agregar a la Tabla» adds one as its last line. A heading the file no longer has offers nothing and the
  form says why. API v1's Carry-over answers it, refusing a Meeting with no Acta file the person can open, one that
  can't be read and one in the «Recursos Humanos» folder. An ODT's table row reads as one line, its cells apart by a
  tab.
- Forgotten Interrumpida Meetings (#66): the Secretario de actas is notified «Tu reunión quedó interrumpida» once per
  cut, at the first tick after Off hours end following it. «Estado» lists every Interrumpida Meeting without its
  content (Secretario, title, when it was cut and how long ago, how much was recorded, and when it ends by itself),
  flags the ones cut over a day ago, and lets an admin «Terminar y escribir el acta» or, confirmed, «Borrar
  grabación» for good (API v1 `POST admin/meetings/{id}/end`, `DELETE admin/meetings/{id}`). Seven days after the cut
  nobody acted on, the Meeting ends at its cut and its Acta is written; the 1-day rule then finalizes it. Its home row
  and its «Estado» row say «Se terminará sola el <fecha> si nadie la continúa».

### Fixed

- A Reading of a DOCX reads its page headers before the body (#71): a protocol that states its expiry date only in its
  page header gets that date, and the page header's text counts toward the document's pages.
- A Reading names a document's Cargos by the establishment's list, for whom its scope («Alcance») says it applies to
  (#71): a scope written in plural common nouns maps to the list's names, and the document's signers are not counted.
- A model whose last answer is later than now, as after a clock gone back, is probed at once (#65).
