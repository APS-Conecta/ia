# SPDX-License-Identifier: AGPL-3.0-or-later
"""The Acta quality check's generator (APS-Conecta/ia#67, spec ia#53's Testing Decisions).

Five scripted CESFAM meetings, voiced by synthetic Spanish voices (Piper): a Consejo técnico, a
reunión de sector, a comité de calidad, a program meeting and a clinical case meeting with fictional
patients. Each is a WAV for Chromium's fake microphone, and the key, key.json, lists each one's
expected Acuerdos (what was decided, its responsible person and its deadline) and Pendientes, as
compare.php reads them. Every person and patient in them is fictional.

For the quality check with staff (APS-Conecta/ia#69), each meeting also gets two printable pages
in Spanish: its script, guion-<slug>.html, for the staff who act it out (its title, its cast as the
Secretario de actas types the Asistentes, «Nombre — Cargo», and its lines in order with their
speaker, and none of the key), and its checker sheet, revision-<slug>.html, for the person who checks
its Acta (its expected Acuerdos and Pendientes, each with a box to tick).

The short CI meeting is the sixth: about 32 s, the microphone of seam 2's spoken test on every PR
(tests/browser/escriba-spoken.spec.js). It is committed, so it is written again only when its script
changes: Piper's voices are not deterministic, and each run gives slightly different audio.

Usage (the Makefile runs the first two, with Piper installed: make acta-short, make acta-kit):
  python3 generate.py <out-dir>         the five meetings, <out-dir>/<slug>.wav, <out-dir>/key.json and
                                        their pages
  python3 generate.py --short <file>    the short CI meeting, as <file>
  python3 generate.py --pages <out-dir> the pages alone, which need no Piper

The voices come from rhasspy/piper-voices at REVISION, checked against their SHA-256, and are kept
in voices/ beside this script.
"""

import hashlib
import html
import json
import sys
import unicodedata
import urllib.request
import wave
from pathlib import Path

HERE = Path(__file__).resolve().parent
VOICES = HERE / "voices"
REVISION = "9642c3d66c983be64ac78d7c95eaa30aee17f638"
# Each voice: its path in rhasspy/piper-voices, and the SHA-256 of its model and its config. The
# licence each model card gives its dataset: daniela CC-BY-SA-4.0, claude Apache-2.0, davefx CC0,
# ald the Unlicense.
VOICE = {
    "daniela": (
        "es/es_AR/daniela/high/es_AR-daniela-high",
        "7ceb1fc0dab349418c5b54a639ae9ee595212d7c9ea422220d8419163d5cc985",
        "aedbf69647e1d754c62ecf8e0366ca5f16af3e768e3c6b5329af6eb6bde3852b",
    ),
    "claude": (
        "es/es_MX/claude/high/es_MX-claude-high",
        "3ef40a71ea63852cd8ab7e6fa7d2ecdcfa67a0b47c9c48e3f10e02ee02083ea0",
        "1afc81f703c0e4cb3b4d7c0dca096b8b54a98806807f0170cf5eb5557723c12d",
    ),
    "davefx": (
        "es/es_ES/davefx/medium/es_ES-davefx-medium",
        "d2c9224e122321aac3c33343957fff4d0f465226cb74c66b0f520ca3f8c0dd07",
        "7d82d069eccca0f87963bd23c33166fe1ef6d24a6b231543931bfe692397f256",
    ),
    "ald": (
        "es/es_MX/ald/medium/es_MX-ald-medium",
        "6ca4b9bc22b3fa19792c212822186fa0f34cb73c1bdced6be83e4038aa946e10",
        "94bd0137c7736b2b13ec5c04943e4a0a121b2793ad4bf20c64d625365839edc9",
    ),
}
# The rate of every pinned voice (its .onnx.json), and so of the WAVs.
RATE = 22050
# Silence before a meeting, between two lines, between two sentences of a line, and at its end, in
# seconds. The page cuts a Piece on a pause of 0.5 s once it lasts 10 s (src/escriba.js): the
# silence between two lines is such a pause, the one between two sentences is not.
START, TURN, SENTENCE, END = 1.0, 1.0, 0.3, 3.0

DAYS = {
    5: "cinco",
    9: "nueve",
    10: "diez",
    11: "once",
    12: "doce",
    15: "quince",
    16: "dieciséis",
    17: "diecisiete",
    18: "dieciocho",
    19: "diecinueve",
    20: "veinte",
    22: "veintidós",
    31: "treinta y uno",
}
MONTHS = {12: "diciembre", 1: "enero"}


def acuerdo(about, responsible, day, month):
    """An expected Acuerdo: a word stem of what was decided, the responsible's surname, and the
    deadline in the ways an Acta may write it («15 de diciembre», «quince de diciembre», «15/12»)."""
    return {
        "about": about,
        "responsible": responsible,
        "deadline": [
            f"{day} de {MONTHS[month]}",
            f"{DAYS[day]} de {MONTHS[month]}",
            f"{day}/{month}",
            f"{day:02d}/{month:02d}",
        ],
    }


def pendiente(*about):
    """An expected Pendiente: the word stems any of which names it."""
    return {"about": list(about)}


MEETINGS = [
    {
        "slug": "consejo-tecnico",
        "title": "Consejo técnico",
        "people": {
            "Carolina Fuentes": ("daniela", "Directora"),
            "Jorge Muñoz": ("davefx", "Jefe de SOME"),
            "Paula Herrera": ("claude", "Enfermera coordinadora"),
            "Rodrigo Tapia": ("ald", "Médico jefe de sector"),
        },
        "lines": [
            (
                "Carolina Fuentes",
                "Buenos días a todos. Comenzamos el consejo técnico de diciembre. Tenemos tres temas: la campaña de invierno, el horario extendido y las agendas de morbilidad.",
            ),
            (
                "Paula Herrera",
                "Sobre la campaña de invierno, llevamos un sesenta por ciento de cobertura en mayores de sesenta y cinco años. Nos faltan los sectores rurales.",
            ),
            (
                "Carolina Fuentes",
                "Entonces acordamos un vacunatorio móvil en las juntas de vecinos rurales. Lo coordina Paula Herrera, con plazo el 15 de diciembre.",
            ),
            ("Paula Herrera", "De acuerdo, yo lo coordino."),
            (
                "Jorge Muñoz",
                "Sobre el horario extendido, en diciembre atenderemos hasta las ocho de la tarde. La comunidad todavía no lo sabe.",
            ),
            (
                "Carolina Fuentes",
                "Acordamos que Jorge Muñoz publica el horario extendido en el diario mural y en la radio comunitaria, a más tardar el 12 de diciembre.",
            ),
            (
                "Rodrigo Tapia",
                "En morbilidad tenemos tres semanas de espera. Propongo revisar las agendas para liberar cupos de la tarde.",
            ),
            (
                "Carolina Fuentes",
                "Bien. Rodrigo Tapia revisa las agendas de morbilidad y propone los cupos nuevos, con plazo el 19 de diciembre.",
            ),
            (
                "Jorge Muñoz",
                "Un tema más: la técnico de farmacia sale con licencia y todavía no tenemos reemplazo.",
            ),
            (
                "Carolina Fuentes",
                "El reemplazo de farmacia queda pendiente para la próxima reunión. También queda pendiente la compra del segundo refrigerador de vacunas, que espera la respuesta del Servicio de Salud.",
            ),
            ("Carolina Fuentes", "Gracias a todos. Se levanta la sesión."),
        ],
        "acuerdos": [
            acuerdo(["vacun"], ["herrera"], 15, 12),
            acuerdo(["horario"], ["munoz"], 12, 12),
            acuerdo(["agenda", "cupo"], ["tapia"], 19, 12),
        ],
        "pendientes": [pendiente("farmacia", "reemplazo"), pendiente("refrigerador")],
    },
    {
        "slug": "reunion-de-sector",
        "title": "Reunión de sector",
        "people": {
            "Daniela Contreras": ("claude", "Jefa del sector Verde"),
            "Felipe Araya": ("davefx", "Médico"),
            "Valentina Reyes": ("daniela", "Matrona"),
            "Marco Silva": ("ald", "Técnico en enfermería"),
        },
        "lines": [
            (
                "Daniela Contreras",
                "Hola a todos. Partimos la reunión del sector Verde. Revisamos gestantes, pacientes postrados y la charla de diabetes.",
            ),
            (
                "Valentina Reyes",
                "Tenemos cuatro gestantes del sector sin control desde octubre. Hay que citarlas antes de fin de año.",
            ),
            (
                "Daniela Contreras",
                "Queda acordado: Valentina Reyes cita a las gestantes sin control, con plazo el 20 de diciembre.",
            ),
            (
                "Marco Silva",
                "El tarjetero de pacientes postrados está desactualizado. Hay dos fallecidos y tres ingresos nuevos.",
            ),
            (
                "Daniela Contreras",
                "Acordamos que Marco Silva actualiza el tarjetero de postrados para programar las visitas domiciliarias, a más tardar el 10 de diciembre.",
            ),
            (
                "Felipe Araya",
                "La junta de vecinos nos pidió una charla sobre diabetes. Yo puedo hacerla.",
            ),
            (
                "Daniela Contreras",
                "Perfecto. Felipe Araya hace la charla de diabetes en la sede vecinal el 18 de diciembre.",
            ),
            (
                "Marco Silva",
                "Seguimos sin vehículo para las visitas domiciliarias de los jueves.",
            ),
            (
                "Daniela Contreras",
                "La movilización para las visitas de los jueves queda pendiente; la vemos con la dirección. También queda pendiente el rescate de los inasistentes al control cardiovascular, para enero.",
            ),
            ("Daniela Contreras", "Eso es todo por hoy. Gracias."),
        ],
        "acuerdos": [
            acuerdo(["gestante"], ["reyes"], 20, 12),
            acuerdo(["postrad", "tarjetero"], ["silva"], 10, 12),
            acuerdo(["diabet", "charla"], ["araya"], 18, 12),
        ],
        "pendientes": [
            pendiente("vehiculo", "movilizacion"),
            pendiente("inasist", "cardiovascular"),
        ],
    },
    {
        "slug": "comite-de-calidad",
        "title": "Comité de calidad",
        "people": {
            "Ignacio Vega": ("ald", "Encargado de calidad"),
            "Camila Navarro": ("daniela", "Enfermera de IAAS"),
            "Tomás Bravo": ("davefx", "Químico farmacéutico"),
            "Francisca Morales": ("claude", "Odontóloga"),
        },
        "lines": [
            (
                "Ignacio Vega",
                "Buenas tardes. Iniciamos el comité de calidad. Hoy vemos higiene de manos, el carro de paro, esterilización y los indicadores.",
            ),
            (
                "Camila Navarro",
                "La última pauta de higiene de manos dio un setenta por ciento de cumplimiento. Hay que supervisar todas las salas otra vez.",
            ),
            (
                "Ignacio Vega",
                "Acordamos que Camila Navarro aplica la pauta de higiene de manos en todas las salas, con plazo el 31 de diciembre.",
            ),
            (
                "Tomás Bravo",
                "En el carro de paro encontré dos medicamentos por vencer.",
            ),
            (
                "Ignacio Vega",
                "Tomás Bravo revisa los vencimientos del carro de paro y del botiquín de urgencia, con plazo el 11 de diciembre.",
            ),
            (
                "Francisca Morales",
                "El protocolo de esterilización del box dental es de hace cuatro años. Lo puedo actualizar.",
            ),
            (
                "Ignacio Vega",
                "Acordado: Francisca Morales actualiza el protocolo de esterilización del box dental, a más tardar el 22 de diciembre. Y yo envío el informe de indicadores al Servicio de Salud el 5 de enero.",
            ),
            (
                "Camila Navarro",
                "Falta la autoevaluación del registro de eventos adversos para la acreditación.",
            ),
            (
                "Ignacio Vega",
                "Eso queda pendiente para la reunión de enero. Gracias a todos.",
            ),
        ],
        "acuerdos": [
            acuerdo(["manos"], ["navarro"], 31, 12),
            acuerdo(["venc", "carro"], ["bravo"], 11, 12),
            acuerdo(["esteriliz"], ["morales"], 22, 12),
            acuerdo(["indicador", "informe"], ["vega"], 5, 1),
        ],
        "pendientes": [pendiente("evento", "adverso")],
    },
    {
        "slug": "programa-cardiovascular",
        "title": "Reunión del Programa de Salud Cardiovascular",
        "people": {
            "Sofía Pizarro": ("claude", "Encargada del programa"),
            "Andrés Castillo": ("ald", "Médico"),
            "Javiera Espinoza": ("daniela", "Nutricionista"),
            "Matías Rojas": ("davefx", "Enfermero"),
        },
        "lines": [
            (
                "Sofía Pizarro",
                "Hola. Empezamos la reunión del Programa de Salud Cardiovascular. Revisamos talleres, rescates y la meta de compensación.",
            ),
            (
                "Javiera Espinoza",
                "Quiero hacer un taller de alimentación saludable para los hipertensos del programa.",
            ),
            (
                "Sofía Pizarro",
                "Acordamos que Javiera Espinoza organiza el taller de alimentación saludable para hipertensos, con plazo el 17 de diciembre.",
            ),
            (
                "Matías Rojas",
                "Hay veintiocho diabéticos con hemoglobina glicosilada sobre nueve que no vienen a control.",
            ),
            (
                "Sofía Pizarro",
                "Matías Rojas los rescata por teléfono y les da hora, a más tardar el 16 de diciembre.",
            ),
            (
                "Andrés Castillo",
                "Yo puedo revisar cómo vamos con la meta de compensación en el corte de noviembre.",
            ),
            (
                "Sofía Pizarro",
                "Bien, Andrés Castillo revisa la meta de compensación del corte de noviembre, con plazo el 9 de diciembre.",
            ),
            (
                "Matías Rojas",
                "Para el examen de pie diabético no nos han llegado los monofilamentos.",
            ),
            (
                "Sofía Pizarro",
                "Los monofilamentos quedan pendientes hasta que responda bodega. También queda pendiente la capacitación en el registro del REM, para enero. Nos vemos.",
            ),
        ],
        "acuerdos": [
            acuerdo(["taller", "aliment"], ["espinoza"], 17, 12),
            acuerdo(["rescat", "glicosil", "hemoglobina"], ["rojas"], 16, 12),
            acuerdo(["compensa", "meta"], ["castillo"], 9, 12),
        ],
        "pendientes": [pendiente("monofilamento"), pendiente("rem", "capacita")],
    },
    {
        "slug": "caso-clinico",
        "title": "Reunión de caso clínico",
        "people": {
            "Gabriela Soto": ("daniela", "Médica"),
            "Cristián Díaz": ("davefx", "Psicólogo"),
            "Lorena Fuentealba": ("claude", "Asistente social"),
            "Pablo Riquelme": ("ald", "Kinesiólogo"),
        },
        "lines": [
            (
                "Gabriela Soto",
                "Buenas tardes. Presento el caso de doña Rosa Valenzuela, de setenta y ocho años, con secuela de accidente cerebrovascular, postrada desde septiembre. La cuida su esposo, don Hernán Cifuentes.",
            ),
            (
                "Gabriela Soto",
                "Doña Rosa tiene caídas a repetición. Voy a derivarla a geriatría con interconsulta, con plazo el 10 de diciembre.",
            ),
            (
                "Lorena Fuentealba",
                "Don Hernán está solo con ella. Hace falta una visita domiciliaria y una evaluación sociofamiliar.",
            ),
            (
                "Gabriela Soto",
                "Acordamos que Lorena Fuentealba hace la visita domiciliaria y la evaluación sociofamiliar, a más tardar el 11 de diciembre.",
            ),
            (
                "Cristián Díaz",
                "Don Hernán muestra sobrecarga del cuidador. Lo cito a control de salud mental.",
            ),
            (
                "Gabriela Soto",
                "Cristián Díaz cita a don Hernán a salud mental, con plazo el 12 de diciembre.",
            ),
            (
                "Pablo Riquelme",
                "Doña Rosa necesita rehabilitación motora. Puedo ir a su casa dos veces por semana.",
            ),
            (
                "Gabriela Soto",
                "Pablo Riquelme inicia la rehabilitación motora en domicilio el 15 de diciembre.",
            ),
            ("Lorena Fuentealba", "Faltan una silla de ruedas y un cojín antiescaras."),
            (
                "Gabriela Soto",
                "Las ayudas técnicas quedan pendientes, en espera del programa. El caso vuelve a la próxima reunión con el informe social. Gracias.",
            ),
        ],
        "acuerdos": [
            acuerdo(["geriatr", "interconsulta"], ["soto"], 10, 12),
            acuerdo(["visita", "sociofamiliar"], ["fuentealba"], 11, 12),
            acuerdo(["salud mental", "cuidador"], ["diaz"], 12, 12),
            acuerdo(["rehabilit"], ["riquelme"], 15, 12),
        ],
        "pendientes": [
            pendiente("silla", "ayudas tecnicas", "antiescara"),
            pendiente("informe social"),
        ],
    },
]

# The short CI meeting: two voices whose datasets are in the public domain (davefx CC0, ald the Unlicense).
SHORT = {
    "people": {
        "Jorge Muñoz": ("davefx", "Jefe de SOME"),
        "Felipe Araya": ("ald", "Médico"),
    },
    "lines": [
        (
            "Jorge Muñoz",
            "Buenos días. Revisamos la entrega de leche del Programa de Alimentación Complementaria. Este mes llegaron cuatrocientos kilos.",
        ),
        (
            "Felipe Araya",
            "La bodega de alimentos está desordenada y no cabe todo. Hay que reordenarla.",
        ),
        (
            "Jorge Muñoz",
            "Acordamos que Felipe Araya reordena la bodega de alimentos antes del 12 de diciembre.",
        ),
        (
            "Felipe Araya",
            "De acuerdo. El nuevo horario de entrega queda pendiente para la próxima reunión. Gracias.",
        ),
    ],
}


def fetched(name):
    """The model and config paths of the voice $name, downloaded once into VOICES and checked."""
    path, *digests = VOICE[name]
    VOICES.mkdir(exist_ok=True)
    files = []
    for suffix, digest in zip((".onnx", ".onnx.json"), digests):
        file = VOICES / (Path(path).name + suffix)
        if not file.exists() or hashlib.sha256(file.read_bytes()).hexdigest() != digest:
            data = urllib.request.urlopen(
                f"https://huggingface.co/rhasspy/piper-voices/resolve/{REVISION}/{path}{suffix}"
            ).read()
            if hashlib.sha256(data).hexdigest() != digest:
                sys.exit(
                    f"generate.py: the voice {name}{suffix} does not match its SHA-256"
                )
            file.write_bytes(data)
        files.append(file)
    return files


def silence(seconds):
    return bytes(2 * round(seconds * RATE))


def voiced(meeting, voices):
    """The 16-bit samples of $meeting's lines, each in its speaker's voice: START before them, TURN
    between two lines, SENTENCE between two sentences of a line and END after them."""
    lines = [
        silence(SENTENCE).join(
            chunk.audio_int16_bytes
            for chunk in voices[meeting["people"][speaker][0]].synthesize(text)
        )
        for speaker, text in meeting["lines"]
    ]
    return silence(START) + silence(TURN).join(lines) + silence(END)


def write(file, samples):
    """$samples as a mono 16-bit WAV at RATE in $file; answers its length in seconds."""
    file.parent.mkdir(parents=True, exist_ok=True)
    with wave.open(str(file), "wb") as out:
        out.setnchannels(1)
        out.setsampwidth(2)
        out.setframerate(RATE)
        out.writeframes(samples)
    return round(len(samples) / 2 / RATE, 1)


# A printable page: its title and its body, HTML.
PAGE = """<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>{title}</title>
<style>body {{ max-width: 42em; margin: auto; line-height: 1.5 }} table {{ border-collapse: collapse }} th, td {{ border: 1px solid; padding: 0.3em 0.6em; text-align: left }}</style>
</head>
<body>
{body}
</body>
</html>
"""


def plain(text):
    """$text in lower case and without accents, as the key writes a responsible."""
    return (
        unicodedata.normalize("NFKD", text).encode("ascii", "ignore").decode().lower()
    )


def cast(meeting, words):
    """The people of $meeting's cast one of whose names is one of $words, an Acuerdo's responsible in the key."""
    return ", ".join(
        name for name in meeting["people"] if set(words) & set(plain(name).split())
    )


def attendees(meeting):
    """$meeting's Asistentes as the Secretario de actas types them, «Nombre — Cargo»."""
    return [f"{name} — {cargo}" for name, (_, cargo) in meeting["people"].items()]


def pages(meetings, out):
    """Writes each of $meetings' script and checker sheet in $out."""
    out.mkdir(parents=True, exist_ok=True)
    e = html.escape
    for meeting in meetings:
        title = e(meeting["title"])
        people = "\n".join(f"<li>{e(person)}</li>" for person in attendees(meeting))
        lines = "\n".join(
            f"<li><strong>{e(speaker)}:</strong> {e(text)}</li>"
            for speaker, text in meeting["lines"]
        )
        (out / f"guion-{meeting['slug']}.html").write_text(
            PAGE.format(
                title=f"Guion: {title}",
                body=f"""<h1>{title}</h1>
<p>Guion de una reunión ficticia para la prueba de calidad de «Escriba Virtual». Cada persona lee sus líneas en orden, con naturalidad. El Secretario de actas escribe el título en «Título o tipo de reunión» y el reparto en «Asistentes», una persona por línea.</p>
<h2>Reparto</h2>
<ul>
{people}
</ul>
<h2>Diálogo</h2>
<ol>
{lines}
</ol>""",
            ),
            encoding="utf-8",
        )
        box = "<td>☐</td>"
        acuerdos = "\n".join(
            f"<tr>{box}<td>{e(' / '.join(item['about']))}</td><td>{e(cast(meeting, item['responsible']))}</td><td>{e(item['deadline'][0])}</td></tr>"
            for item in meeting["acuerdos"]
        )
        pendientes = "\n".join(
            f"<tr>{box}<td>{e(' / '.join(item['about']))}</td></tr>"
            for item in meeting["pendientes"]
        )
        (out / f"revision-{meeting['slug']}.html").write_text(
            PAGE.format(
                title=f"Revisión: {title}",
                body=f"""<h1>Revisión del acta: {title}</h1>
<p>Marca cada acuerdo que el acta trae en la tabla de «ACUERDOS Y COMPROMISOS» con el mismo responsable y el mismo plazo, y cada pendiente que trae bajo «PENDIENTES». En «Tema», cada palabra clave es el comienzo de una palabra que nombra el tema; basta una.</p>
<h2>Acuerdos esperados</h2>
<table>
<tr><th></th><th>Tema (palabras clave)</th><th>Responsable</th><th>Plazo</th></tr>
{acuerdos}
</table>
<h2>Pendientes esperados</h2>
<table>
<tr><th></th><th>Tema (palabras clave)</th></tr>
{pendientes}
</table>
<p>Marcados: ____ de {len(meeting["acuerdos"]) + len(meeting["pendientes"])}</p>""",
            ),
            encoding="utf-8",
        )


def main(args):
    if len(args) == 2 and args[0] == "--pages":
        pages(MEETINGS, Path(args[1]))
        return
    if len(args) == 2 and args[0] == "--short":
        meetings, out = [SHORT], None
    elif len(args) == 1 and not args[0].startswith("-"):
        meetings, out = MEETINGS, Path(args[0])
    else:
        sys.exit(
            "usage: generate.py <out-dir> | generate.py --short <file> | generate.py --pages <out-dir>"
        )
    # Only the voices need Piper.
    from piper import PiperVoice

    voices = {
        name: PiperVoice.load(str(fetched(name)[0]))
        for name in sorted(
            {voice for m in meetings for voice, _ in m["people"].values()}
        )
    }
    if out is None:
        print(f"{args[1]}: {write(Path(args[1]), voiced(SHORT, voices))} s")
        return
    key = []
    for meeting in meetings:
        seconds = write(out / f"{meeting['slug']}.wav", voiced(meeting, voices))
        print(f"{meeting['slug']}.wav: {seconds} s")
        key.append(
            {
                "slug": meeting["slug"],
                "title": meeting["title"],
                "seconds": seconds,
                "asistentes": attendees(meeting),
                "acuerdos": meeting["acuerdos"],
                "pendientes": meeting["pendientes"],
            }
        )
    (out / "key.json").write_text(
        json.dumps({"meetings": key}, ensure_ascii=False, indent=1) + "\n",
        encoding="utf-8",
    )
    pages(meetings, out)


if __name__ == "__main__":
    main(sys.argv[1:])
