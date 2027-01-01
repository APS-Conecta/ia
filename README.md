# «IA»

«IA»: revisa documentos y escribe boletines con el modelo local de la suite.

[![Estado de CI](https://github.com/APS-Conecta/ia/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/APS-Conecta/ia/actions/workflows/ci.yml)
[![Última versión](https://img.shields.io/github/v/release/APS-Conecta/ia)](https://github.com/APS-Conecta/ia/releases/latest)
[![Licencia AGPL-3.0-or-later](https://img.shields.io/badge/licencia-AGPL--3.0--or--later-blue)](LICENSE)

![Captura de pantalla de «IA»](https://aps-conecta.github.io/documentation/_images/ia.png)

## Qué hace

- Revisa los documentos PDF, DOCX, ODT, TXT y MD que una persona le pide, o los que llegan o cambian en la carpeta de una acción automática, y señala errores, faltas y partes poco claras. Un documento de más de 10 páginas, o que llega por una acción automática, se revisa fuera de horario. Como fuente de un boletín o en la carpeta de una acción automática, lee también las páginas de IntraVox: su título y el texto de sus bloques de texto, título, noticias y enlaces.
- Los grupos editores arman boletines a partir de fuentes —carpetas, documentos y calendarios—; el modelo escribe sus ediciones fuera de horario, y estas llegan a sus lectores sin aprobación previa ([ADR 0002](docs/adr/0002-editions-publish-without-approval.md)). «Para ti», la página de inicio, reúne lo que viene en las listas personales de los boletines que la persona lee.
- «Escriba Virtual» graba en el navegador una reunión de hasta 3 horas, con pausas; el modelo de voz la pasa a texto por piezas de hasta 30 segundos, y el modelo escribe su acta como ODT en la carpeta «Actas» del destino elegido. La grabación y la transcripción se borran cuando se finaliza el acta, o un día después de escrita.
- «Buscar en documentos» recibe una pregunta y muestra las fuentes que la responden: la cita, el archivo, el lugar y la fecha. «Leer aquí» muestra el texto que la rodea y «Abrir archivo» abre el documento. Al lado, el modelo escribe una respuesta en la que cada afirmación lleva el número de su fuente. Se puede buscar en todas las carpetas propias o solo en las de equipo que se elijan, y la página dice qué carpetas protegidas quedaron fuera. Se puede seguir preguntando sobre el mismo tema. «Tus preguntas» guarda las de cada persona, solo para ella, hasta que las borra o por 90 días desde la última de cada tema. Aparece donde la suite tiene su lector y Elasticsearch.
- «IA» la usan los administradores de Nextcloud y los miembros de los grupos de su lista (`ia_groups`); en un servidor sin lista, todo el personal. Dirección, Subdirección y los administradores de Nextcloud la cambian en «Configuración». A los demás no les aparece en el menú, en Archivos ni en el Dashboard ([ADR 0009](docs/adr/0009-who-uses-ia-and-the-protected-folders.md)).
- «IA» pide sus respuestas al modelo por TaskProcessing y el conector estándar, y lee solo lo que puede abrir la persona para la que trabaja, salvo la carpeta Recursos Humanos, que no lee nunca, y las carpetas protegidas (`protected_folders`), que no lee por su cuenta ([ADR 0001](docs/adr/0001-the-ai-reads-what-the-person-can-open-without-read-records.md)). Para las búsquedas en los documentos lee en un índice los de todas las personas, menos los de esas carpetas, y cada una recibe solo pasajes de lo que puede abrir en ese momento ([ADR 0008](docs/adr/0008-the-indexer-reads-every-document-and-only-the-live-check-lets-a-passage-out.md)).
- En «Configuración», dentro de «IA», quienes la administran eligen los grupos editores, el fuera de horario (por omisión, de 22:00 a 06:00), si «Escriba Virtual» y «Buscar en documentos» están encendidos y para qué grupos, y las carpetas donde se guardan las actas; los administradores de Nextcloud cambian ahí el modelo por otro de los que el servidor ofrece; «IA» llama directamente al servidor del modelo solo para ese cambio, para saber si el modelo usa la tarjeta gráfica y para los vectores de «Buscar en documentos» ([ADR 0006](docs/adr/0006-ia-is-the-suite-s-ai-home.md)); «Buscar en documentos» muestra cuántos documentos están listos y cuáles no se pudieron leer, y los pone otra vez en la fila; «Estado» muestra si el modelo y el modelo de voz responden, el trabajo en fila, los trabajos fallidos, que se reintentan desde ahí, y las reuniones interrumpidas.

## Estructura

```text
.github/            CI y publicación de versiones (GitHub Actions)
appinfo/            manifiesto de la aplicación (info.xml)
docs/               decisiones (ADR), borradores de la revisión de privacidad y guías para agentes
img/                íconos de la aplicación
lib/                servidor en PHP: revisiones, lecturas, boletines, «Escriba Virtual», «Estado» y API OCS
scripts/            comprobaciones del modelo y del modelo de voz, y generador de openapi.json
src/                interfaz en Vue
templates/          plantillas PHP de la página y de la administración
tests/              compuertas estáticas, pruebas de tools/, primera costura (API OCS y occ) y segunda (navegador)
tools/              pruebas de calidad de las lecturas, de las actas y de la búsqueda
AGENTS.md           reglas para agentes, en inglés
CHANGELOG.md        registro de cambios
CONTEXT.md          vocabulario del dominio, en inglés
Makefile            compuertas, instancia de desarrollo y paquetes
NOVEDADES.md        novedades de cada versión, en español
compose.dev.yaml    instancia desechable: Nextcloud 34, PostgreSQL 18, Ollama, el modelo de voz, Elasticsearch y el lector de la suite
openapi.json        contrato de la API OCS, generado desde el controlador
phpunit.seam.xml    clases de la primera costura, repartidas en los fragmentos de CI
```

## Requisitos

- Nextcloud 34 y PHP 8.2 a 8.5, que declara `appinfo/info.xml`.
- Un proveedor de generación de texto (`core:text2text`) en la inteligencia artificial de Nextcloud: el conector estándar `integration_openai` apuntando al modelo. En una instalación nueva, la suite marca `gemma4:e2b`, y quien instala puede elegir otro de los modelos que ofrece para ese servidor. La instancia de desarrollo usa `gemma4:e2b`, que el `Makefile` fija en `MODEL` y `MODEL_DIGEST`.
- Para «Escriba Virtual», además, un proveedor de voz a texto (`core:audio2text`): el mismo conector, con su dirección de voz apuntando al modelo de voz.
- Para buscar en los documentos, además, el Elasticsearch de la suite, cuya dirección «IA» toma de `fulltextsearch_elasticsearch`, y su lector de documentos, en la clave `reader_url` de «IA». «IA» lee por sí sola los documentos nuevos y los que cambian; `occ ia:index` los lee todos sin esperar su turno, `occ ia:index <id>`, uno, y `occ ia:index --unread` muestra los que no se pudieron leer, con su motivo. Cada persona encuentra solo lo que puede abrir ([ADR 0008](docs/adr/0008-the-indexer-reads-every-document-and-only-the-live-check-lets-a-passage-out.md)).
- Para desarrollar: Docker con Compose, GNU Make, curl, Node.js 20, 22 o 24 con npm (`engines` de `package.json`) y, para la segunda costura, el Chromium de Playwright 1.65.1 (`package-lock.json`).

## Instalación

**En la suite:** [gestion-aio](https://github.com/APS-Conecta/gestion-aio) instala «IA» cuando se enciende «IA local» en el paso «Revisar» de su instalación, junto con el modelo y el conector estándar.

**En un Nextcloud 34 existente**, desde la última versión firmada:

```bash
base=https://github.com/APS-Conecta/ia/releases/latest/download
curl -fsSL -O "$base/ia.tar.gz" -O "$base/info.xml" -O "$base/SHA256SUMS" -O "$base/SHA256SUMS.minisig"
curl -fsSL -O https://raw.githubusercontent.com/APS-Conecta/gestion-aio/main/aps/provisionador/apps.pub
signify-openbsd -V -p apps.pub -m SHA256SUMS -x SHA256SUMS.minisig
sha256sum -c SHA256SUMS
nc=/var/www/nextcloud    # la carpeta de Nextcloud
sudo tar -xzf ia.tar.gz -C "$nc/apps"
sudo chown -R www-data:www-data "$nc/apps/ia"
sudo -u www-data php "$nc/occ" app:enable ia
sudo systemctl restart apache2    # o el servicio PHP-FPM que sirva Nextcloud
```

El reinicio es necesario donde APCu es la caché local: los procesos web guardan ahí las rutas y las aplicaciones habilitadas, y `occ` no puede vaciarla. La guía de administración de «IA» (sección «Documentación») da los valores del conector y del modelo, y el comando de la lista de cargos.

## Inicio rápido de desarrollo

1. Clona el repositorio y entra en él: `git clone https://github.com/APS-Conecta/ia.git && cd ia`.
2. Instala las dependencias de JavaScript: `npm ci`.
3. Revisa el estilo de JavaScript: `npm run lint-js`.
4. Compila los paquetes de `js/` y comprueba que existen: `make bundles`.
5. Revisa el estilo de cada lenguaje y corre las compuertas estáticas en un contenedor PHP sin Nextcloud: `make test`.
6. Levanta la instancia desechable en `http://localhost:8093` (`admin` / `admin`), con el modelo y el modelo de voz: `make deps && make instance-up`.
7. Corre la primera costura, la API OCS y `occ` con el modelo real: `make test-seam`.
8. Instala el Chromium de Playwright: `npx playwright install chromium`.
9. Corre la segunda costura, la página de «IA» en el navegador: `make test-browser`.
10. Regenera `openapi.json` y comprueba que no cambia: `make openapi && git diff --exit-code openapi.json`.
11. Elimina la instancia y su base de datos; el modelo queda en `~/.cache/ia-ollama`, y los archivos de `integration_openai` y `groupfolders`, en `~/.cache/ia-apps`: `make instance-clean`.

## Publicación de versiones

1. Fija la versión nueva, por ejemplo `0.2.0`, en `appinfo/info.xml` y en `package.json`:

   ```bash
   sed -i 's|<version>[^<]*</version>|<version>0.2.0</version>|' appinfo/info.xml
   npm version 0.2.0 --no-git-tag-version
   ```

2. Regenera `openapi.json` con la instancia levantada: `make openapi`.
3. Reúne las notas de `changelog.d/` en una sección `[0.2.0]` de `CHANGELOG.md` con la fecha, agrupadas por su título (`### Added`, `### Changed`, `### Fixed` o `### Removed`), borra esos archivos, escribe en `NOVEDADES.md` la sección `## 0.2.0 - AAAA-MM-DD` con lo que nota una persona (sin ella, `release.yml` falla), y fusiona el cambio en `main` por pull request.
4. Crea y sube la etiqueta:

   ```bash
   git tag -a v0.2.0 -m '«IA» 0.2.0'
   git push origin v0.2.0
   ```

5. Aprueba la ejecución que espera en el entorno `release`. `.github/workflows/release.yml` comprueba que la etiqueta sea `v` más la versión de `info.xml`, firma `SHA256SUMS` y publica `ia.tar.gz`, `info.xml`, `SHA256SUMS` y `SHA256SUMS.minisig`.

## Documentación

- [Referencia para desarrollo](https://aps-conecta.github.io/documentation/desarrollo/ia.html): el diseño, las decisiones, los comandos `occ`, los ajustes y las rutas.
- [Guía de uso de «IA»](https://aps-conecta.github.io/documentation/usuario/ia.html) y [de «Escriba Virtual»](https://aps-conecta.github.io/documentation/usuario/escriba-virtual.html).
- [Guía de administración de «IA»](https://aps-conecta.github.io/documentation/administracion/ia/ia.html) y [de «Escriba Virtual»](https://aps-conecta.github.io/documentation/administracion/ia/escriba-virtual.html).
- [Novedades](https://aps-conecta.github.io/documentation/proyecto/novedades/ia.html): los cambios que ve una persona usuaria o administradora.
- La maqueta que guía la interfaz vive en la rama [`prototype/mockup`](https://github.com/APS-Conecta/ia/tree/prototype/mockup), fuera de `main`.

## Licencia

AGPL-3.0-or-later, en [`LICENSE`](LICENSE). El [aviso legal](https://aps-conecta.github.io/documentation/aviso.html) del sitio reúne las licencias de la organización y de sus componentes.
