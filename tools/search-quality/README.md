<!-- SPDX-FileCopyrightText: 2026 APS Conecta -->
<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->

# Calidad de la búsqueda

Mide cuántas veces «Buscar en documentos» encuentra lo correcto. Informa: no bloquea ningún PR ni ninguna versión. Córrela a mano cuando cambie el orden de los pasajes o el modelo de vectores.

## Cómo se usa

Necesitas la instancia desechable, con su motor (`README.md` de la raíz, «Inicio rápido de desarrollo»):

```sh
make deps && make instance-up
make search-quality
make instance-clean
```

`make search-quality` imprime dos tablas, primero la de las leyes y después la de los documentos. Hace los vectores de todos los pasajes, así que sin tarjeta gráfica tarda. Las mediciones quedan en el contenedor de Nextcloud, en `/tmp/ia-search-quality.json` y `/tmp/ia-search-quality-documents.json`.

## Qué pregunta

- **Las leyes** (`laws.json`, `questions.json`): 36 preguntas sobre los artículos de 6 leyes. `staff` son preguntas del personal y `exact`, las que nombran el número de un artículo.
- **Los documentos** (`documents.json`, `documents-questions.json`): 112 preguntas sobre 100 documentos en 800 pasajes. 64 son sobre las actas (`actas`), cada una con su respuesta (`answer`) y las palabras exactas del pasaje que responde (`quotes`). Las otras 48 (`rest`) dicen solo qué documento responde.

- **Las que ningún documento inventado responde** (`unanswered-questions.json`): 20 de otros temas (`other matters`), como «clave del wifi», y 20 propias de un centro de salud (`health centre`). Se hacen con las leyes y con los documentos.

Los documentos son inventados: el centro, las personas, las fechas y las cifras. No hay datos de ninguna persona real.

El final de cada grupo dice cómo está hecha la pregunta: `own words`, con las palabras de quien pregunta y no las del documento; `clear`, diciendo de qué reunión se trata; `by name`, por el nombre del documento.

## Qué significa cada número

Cada fila es una forma de buscar:

- `words`: solo por palabras.
- `meaning`: solo por significado, con los vectores. El de un pasaje se hace con el nombre de su documento y su texto. La tabla de los documentos sigue la regla de «IA» (`Search::near`): si el pasaje más cercano no se parece lo suficiente a la pregunta (`Search::LIKENESS`), no hay ninguno.
- `both`: las dos juntas, unidas por el propio código de «IA» (`Search::joined`) y con su peso. Si ese código cambia, la tabla lo sigue. En la tabla de las leyes esta fila es `«IA»`: lo que la app responde de verdad.
- `weight 0` a `weight 1`, solo en la tabla de los documentos: `both` con otros pesos del significado. 0 es solo palabras; 1, solo significado.

Cada columna es algo que se busca: el documento correcto (`document`) o el pasaje correcto (`passage`). Así se lee `actas, passage 12 / 30 / 45 of 64`, un ejemplo inventado, de 64 preguntas:

- en 12, el pasaje correcto es el primero;
- en 30, está entre los 6 primeros, los que recibe el modelo;
- en 45, está entre los 20 primeros, los que recibirá con APS-Conecta/ia#318.

El documento correcto cuenta desde el primero de sus pasajes, aunque no sea el que responde. Las leyes tienen dos números, el primero y los 6 primeros. Una diferencia de una o dos preguntas es ruido.

Después vienen las preguntas que ningún documento inventado responde. Mientras menos encuentren algo por significado, mejor. Cada grupo tiene dos cuentas, con los pasajes que suman entre paréntesis:

- `asked of each passage`: si cada pasaje tuviera que llegar al parecido mínimo;
- `of the nearest alone, as «IA»`: lo que hace la app, que se lo pide solo al más cercano.

La última cifra es el parecido más alto de un pasaje con una pregunta del grupo.

Al final hay una línea por pregunta con el lugar de lo correcto en cada forma de buscar: `3/8` es el documento en el lugar 3 y el pasaje en el 8, y `-` es que no apareció. Se imprimen números de pregunta, nunca un texto.

## Qué se comprueba

Antes de medir los documentos, y otra vez al imprimir la tabla, cada pregunta tiene que nombrar un documento y un pasaje que existan, y cada cita tiene que estar en su pasaje. Si algo no calza, no hay tabla y se dice qué pregunta es. La CI comprueba lo mismo, sin motor (`tests/tools/SearchQualityTest.php`).

## Los otros archivos

`run.php` mide solo las leyes, sin Nextcloud, con los servidores de `compose.yaml`. `score.php` imprime la tabla de una medición ya guardada. `fetch.php`, `models.php` y `capacity.php` dicen en su encabezado qué hacen.
