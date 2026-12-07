# «IA»

Aplicación de Nextcloud 34 para APS Conecta Gestión, junto al Asistente de Nextcloud: revisa documentos y escribe
boletines con el modelo local de la suite.

## Qué es

«IA» revisa los documentos que el personal le pide, o los que llegan a una carpeta con acción automática, y escribe
boletines a partir de las fuentes que elige un grupo editor. No es un chat: para conversar está el Asistente. El
modelo funciona en el servidor del establecimiento, y «IA» lee solo lo que la persona para la que trabaja puede
abrir. La interfaz está en español; todo lo demás, en inglés. Licencia AGPL-3.0-or-later.

**Estado:** en construcción. Hoy abre en «Para ti», con las reuniones, los protocolos por vencer y las últimas
ediciones de los boletines que la persona lee, y revisa documentos PDF, DOCX, ODT, TXT y MD (los largos, fuera de
horario) y, con acciones automáticas, los que llegan o cambian en una carpeta; los grupos editores preparan
boletines, cuya edición se escribe fuera de horario y llega a sus lectores; en su página de administración se eligen
los grupos editores, el fuera de horario y si «Escriba Virtual» está encendido y para qué grupos, y «Estado» muestra si
el modelo y el modelo de voz responden, el trabajo en fila, el espacio de las grabaciones y las reuniones interrumpidas, que se terminan o se borran desde ahí. «Escriba Virtual», si hay un proveedor para el modelo de voz, graba una
reunión en el navegador, con pausa y hasta 3 horas, una a la vez por persona, muestra su texto por partes, escrito
por el modelo de voz, y la termina; el modelo escribe su acta, con el encabezado que se escribió al comenzar copiado
tal cual, que queda como ODT en la carpeta «Actas» del destino elegido; cada persona guarda sus destinos, uno
predeterminado, y su página lista sus reuniones por estado. Al comenzar, el acta anterior copia su encabezado y ofrece
para la tabla sus pendientes y acuerdos, leídos del archivo corregido.
En un acta lista se escucha cada parte, se rehace el acta en un archivo nuevo o se finaliza, lo que borra la grabación
y la transcripción, como lo hace solo un día después de escrita el acta. Una reunión interrumpida se recuerda a quien
la grababa al terminar el fuera de horario y, si nadie la continúa ni la termina en 7 días, termina sola y se escribe
su acta. La especificación es
[gestion-aio#162](https://github.com/APS-Conecta/gestion-aio/issues/162), y el trabajo pendiente está en los issues
de este repositorio. «IA» se publica solo cuando pasen la revisión de privacidad
([gestion-aio#164](https://github.com/APS-Conecta/gestion-aio/issues/164)) y la prueba de calidad
([#17](https://github.com/APS-Conecta/ia/issues/17)).

## Documentos

- [`CONTEXT.md`](CONTEXT.md): el vocabulario (revisión, boletín, edición, lectura, «Para ti», reunión, acta), en inglés.
- [`docs/adr/`](docs/adr/): las decisiones.
- [`docs/legal/`](docs/legal/): los borradores de la revisión de privacidad de «IA» y «Escriba Virtual».
- [`openapi.json`](openapi.json): la API OCS, generada por `make openapi` desde el controlador, nunca a mano.
- [`CHANGELOG.md`](CHANGELOG.md): qué cambió y cuándo.
- La maqueta aprobada vive en la rama [`prototype/mockup`](https://github.com/APS-Conecta/ia/tree/prototype/mockup),
  fuera de `main`.

## Desarrollo

El arnés es el de Estadística. Con Docker, Node 24 y `make`:

- `npm ci && npm run build`: el paquete de `js/`, que no se versiona.
- `make test`: las compuertas estáticas y las pruebas de los scripts de `tools/`, en un contenedor PHP con Python y sin
  Nextcloud, después de `make style`, que revisa el estilo de cada lenguaje con su herramienta estándar (regla 13 de
  «Estándares de código»); `make format` escribe lo que esas herramientas corrigen. En CI, el trabajo `style` de
  `.github/workflows/ci.yml` llama a la revisión de estilo compartida de la organización, la del tema.
- `make deps && make instance-up`: una instancia desechable de Nextcloud 34 con PostgreSQL 18, Ollama y el modelo de
  voz en http://localhost:8093 (admin / admin), con el conector estándar apuntando al modelo y, por su dirección de
  voz, al modelo de voz, cada uno fijado por su digest. El modelo (4,6 GB) se guarda en `~/.cache/ia-ollama` y
  sobrevive a `make instance-clean`.
- `make test-seam`: primero prueba que el modelo y el modelo de voz responden por TaskProcessing; luego la batería que
  ve «IA» como la ve una persona o un operador: su API OCS y occ; después detiene Ollama a mitad de una revisión,
  reinicia Nextcloud a mitad de otra, pausa el modelo de voz a mitad de una pieza, lo detiene, prueba una revisión
  con el modelo caído y, al final, adelanta una semana el reloj del motor de trabajo, lo que termina toda reunión que
  siga abierta en la instancia. En CI, el trabajo `seam` de `.github/workflows/ci.yml` la corre en fragmentos por clase de
  prueba, cada uno en su propia instancia: `suite-1`, `suite-2`, `suite-3` y `phases`, las `testsuite` de
  `phpunit.seam.xml`, que nombran sus clases una a una; `make test` falla si una clase no está en ninguno o está en
  dos.
- `make test-browser`: la segunda costura, Chromium sin interfaz (Playwright) en la página de «IA» de esa instancia,
  con una reunión sintética como micrófono. Necesita el Chromium de Playwright (ver el objetivo en el `Makefile`).
- `make openapi`: regenera `openapi.json`.
- `make instance-clean`: borra la instancia y su base de datos.
- Una segunda instancia corre junto a la primera si cada `make` recibe otro proyecto y otro puerto, por ejemplo
  `make instance-up DEV_PROJECT=ia-dev-b DEV_PORT=8096`; las dos comparten el modelo de `~/.cache/ia-ollama`.
- `tools/reading-quality/`: la prueba de calidad de las lecturas en la suite de pruebas
  ([#17](https://github.com/APS-Conecta/ia/issues/17)). `generate.php` escribe los protocolos que le faltan a la suite y
  la clave de respuestas con la fecha de vencimiento y los cargos de cada protocolo; `compare.php` compara con esa clave
  las lecturas que muestra «Documentos» y decide la compuerta del 90 %. La cabecera de cada script dice cómo se usa.
  «IA» no muestra los cargos que nombra una lectura ([#51](https://github.com/APS-Conecta/ia/issues/51)): con
  `gemma4:e2b`, la compuerta 2 acertó los cargos de 5 de 20 protocolos ([#71](https://github.com/APS-Conecta/ia/issues/71),
  [#75](https://github.com/APS-Conecta/ia/issues/75)). La lectura los sigue pidiendo y guardando; `compare.php` rechaza
  un listado sin cargos, así que la compuerta se corre en una versión de «IA» que los muestre.
- `tools/acta-quality/`: las reuniones sintéticas de «Escriba Virtual» ([#67](https://github.com/APS-Conecta/ia/issues/67)).
  `generate.py` da voz con Piper a cinco reuniones de CESFAM con guion (consejo técnico, reunión de sector, comité de
  calidad, reunión de programa y caso clínico con pacientes ficticios) y escribe la clave con sus acuerdos y pendientes
  esperados; también escribe la reunión corta que la segunda costura graba en cada PR
  (`tests/browser/fixtures/reunion-corta.wav`, objetivo `acta-short`). Antes de una versión, el objetivo
  `acta-quality` graba las cinco por la página de «IA» en la instancia, como la segunda costura, y `compare.php` informa
  los acuerdos y pendientes encontrados frente a los esperados: es un informe, no una compuerta; la nota la pone la
  prueba de calidad de la especificación ([#53](https://github.com/APS-Conecta/ia/issues/53)). Para esa prueba con el
  personal ([#69](https://github.com/APS-Conecta/ia/issues/69)), el objetivo `acta-kit` escribe en
  `tools/acta-quality/out/` el WAV de cada reunión, la clave, el guion imprimible de cada una para quienes la actúan
  (`guion-<slug>.html`) y su hoja de revisión con los acuerdos y pendientes esperados para quien revisa su acta
  (`revision-<slug>.html`); `make acta-check ACTAS=<carpeta>` compara con la clave las actas descargadas de la suite a
  esa carpeta, cada una como `<slug>.odt`, y dice si los acuerdos y pendientes encontrados llegan al 90 % de los
  esperados. La cabecera de cada script dice cómo se usa.
