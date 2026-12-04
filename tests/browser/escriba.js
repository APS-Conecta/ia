// SPDX-License-Identifier: AGPL-3.0-or-later
//
// What «Escriba Virtual»'s browser tests share: a Secretario de actas with a fresh default Destination,
// synthetic meeting WAVs for Chromium's fake microphone, and the steps a person takes on the page.
// Chromium takes its microphone at launch, so each meeting WAV has its own spec file.

const fs = require('node:fs')
const os = require('node:os')
const path = require('node:path')
const { expect, test: base } = require('@playwright/test')
const { destination, folder, ocs, person, remove } = require('./instance')

/** The rate of the WAVs the fake microphone plays: the spoken fixture's. */
const RATE = 48_000
/** The folder of a Secretario's default Destination, made fresh in each account. */
const DESTINATION = 'Actas del equipo'
/** A look at the Meeting's Pieces (EscribaMeeting's poll). */
const LOOK = /\/api\/v1\/meetings\/\d+\?since=/
/** A Piece's upload, with its sequence number. */
const PIECE = /\/api\/v1\/meetings\/\d+\/pieces\/(\d+)\?/
/** The end of a Meeting. */
const END = /\/api\/v1\/meetings\/\d+\/end$/
/** «IA»'s Meetings: the person's list, and the start of a Meeting. */
const MEETINGS = /\/api\/v1\/meetings$/
/** What the page says when the browser refuses the microphone or the capture. */
const MICROPHONE_REFUSED = 'No se pudo usar el micrófono. Permite que esta página lo use y vuelve a intentarlo.'

/** Each test's Secretario de actas: a fresh account whose one Destination is the folder DESTINATION, removed afterwards. */
const test = base.extend({
	who: async ({}, use) => {
		const who = person()
		await destination(who, await folder(who, DESTINATION))
		await use(who)
		remove(who.uid)
	},
})

/** The 16-bit samples of $wav's data chunk. */
function samples(wav) {
	for (let at = 12; at < wav.length;) {
		const size = wav.readUInt32LE(at + 4)
		if (wav.toString('latin1', at, at + 4) === 'data') {
			return new Int16Array(wav.buffer.slice(wav.byteOffset + at + 8, wav.byteOffset + at + 8 + size))
		}
		at += 8 + size + (size % 2)
	}
	throw new Error('the WAV has no data chunk')
}

/** Seam 1's fixture as a WAV file: one Chilean Spanish question, 7.08 s, 48 kHz mono 16-bit. */
const SPOKEN_WAV = fs.readFileSync(path.join(__dirname, '..', 'seam', 'fixtures', 'pregunta-chilena.wav'))
/** The samples of SPOKEN_WAV. */
const SPOKEN = samples(SPOKEN_WAV)
const silence = (seconds) => new Int16Array(Math.round(seconds * RATE))
/** A 440 Hz tone of $seconds whose loudness (root mean square, as the page measures it) is $loudness. */
const tone = (seconds, loudness = 0.2) => Int16Array.from({ length: Math.round(seconds * RATE) }, (_, i) => Math.round(loudness * Math.SQRT2 * 0x7fff * Math.sin(2 * Math.PI * 440 * i / RATE)))

/**
 * Writes $parts one after another as a 48 kHz mono 16-bit WAV named $name, and answers Chromium's
 * launch options with it as the microphone, played once, and no prompt to allow it.
 */
function microphone(name, parts) {
	const length = parts.reduce((sum, part) => sum + part.length, 0)
	const wav = Buffer.alloc(44 + length * 2)
	wav.write('RIFF', 0, 'latin1')
	wav.writeUInt32LE(36 + length * 2, 4)
	wav.write('WAVEfmt ', 8, 'latin1')
	wav.writeUInt32LE(16, 16)
	wav.writeUInt16LE(1, 20)
	wav.writeUInt16LE(1, 22)
	wav.writeUInt32LE(RATE, 24)
	wav.writeUInt32LE(RATE * 2, 28)
	wav.writeUInt16LE(2, 32)
	wav.writeUInt16LE(16, 34)
	wav.write('data', 36, 'latin1')
	wav.writeUInt32LE(length * 2, 40)
	let at = 44
	for (const part of parts) {
		for (const sample of part) {
			at = wav.writeInt16LE(sample, at)
		}
	}
	const file = path.join(os.tmpdir(), `ia-escriba-${name}.wav`)
	fs.writeFileSync(file, wav)
	return {
		launchOptions: { args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', `--use-file-for-fake-audio-capture=${file}%noloop`] },
	}
}

/** $who's Meeting titled $title, started through the API in their folder $folderId as the page starts one: answers it. */
async function meetingStarted(who, title, folderId) {
	const started = await ocs(who, 'POST', 'meetings', { title, folder: folderId, consent: true })
	expect(started.status, JSON.stringify(started.data)).toBe(201)
	return started.data.meeting
}

/** Uploads $wav as the Piece $sequence of $who's Meeting $id, at $offset for $duration milliseconds, as the page does. */
async function piecePut(who, id, sequence, offset, duration, wav) {
	expect((await ocs(who, 'PUT', `meetings/${id}/pieces/${sequence}?offset=${offset}&duration=${duration}`, wav)).status, `the Piece ${sequence}`).toBe(201)
}

/** A held answer: `until` settles once `release()` is called. */
function hold() {
	let release = null
	const until = new Promise((resolve) => {
		release = resolve
	})
	return { until, release }
}

/** A refusal as «IA»'s OCS API answers one. */
const refused = (message) => ({ ocs: { meta: { status: 'failure', statuscode: 422, message: '' }, data: { message } } })

/** Routes $pattern to the server, and answers the page with the OCS data the server sent, as $change returns or resolves it. */
const changeAnswer = (page, pattern, change) => page.route(pattern, async (route) => {
	const response = await route.fetch()
	const json = await response.json()
	json.ocs.data = await change(json.ocs.data)
	await route.fulfill({ response, json })
})

/** The Unix time $seconds as the page writes a date and time (reviews.js when), in the browser's locale and zone. */
const shownAt = (page, seconds) => page.evaluate((at) => new Date(at * 1000).toLocaleString('es-CL', { dateStyle: 'medium', timeStyle: 'short' }), seconds)

/** What an Interrumpida Meeting's home row and «Estado» row say of when it ends by itself, at $endsBy. */
const endsAlone = async (page, endsBy) => `Se terminará sola el ${await shownAt(page, endsBy)} si nadie la continúa.`

/** The Piece uploads the page sends, in the order their answers come, with each answer's status. */
function uploads(page) {
	const sent = []
	page.on('response', (response) => {
		const piece = PIECE.exec(response.url())
		if (piece !== null && response.request().method() === 'PUT') {
			const query = new URL(response.url()).searchParams
			sent.push({ sequence: Number(piece[1]), offset: Number(query.get('offset')), duration: Number(query.get('duration')), status: response.status() })
		}
	})
	return sent
}

/** Picks the folder $name in Nextcloud's folder picker opened from «Destinos»' «Agregar destino». */
async function pick(page, name) {
	await page.getByRole('button', { name: 'Agregar destino' }).click()
	const picker = page.getByRole('dialog', { name: 'Elegir el destino' })
	await picker.getByText(name, { exact: true }).first().click()
	await picker.getByRole('button', { name: 'Elegir', exact: true }).click()
	await expect(picker).toBeHidden()
}

/**
 * From «Escriba Virtual»'s home, fills «Nueva acta» titled $title, with the default Destination and
 * the microphone named $microphone when one is given.
 */
async function fill(page, title, microphone = null) {
	await page.getByRole('link', { name: 'Nueva acta' }).or(page.getByRole('button', { name: 'Nueva acta' })).click()
	await page.getByLabel('Título o tipo de reunión').fill(title)
	await expect(page.getByText(`/${DESTINATION} (predeterminado)`)).toBeVisible()
	if (microphone !== null) {
		await page.getByRole('combobox', { name: 'Micrófono' }).click()
		// NcSelect cuts a long name in two, so the option's name is not the microphone's: its title is.
		await page.getByRole('option').getByTitle(microphone, { exact: true }).click()
	}
	await page.getByText('Informé a los asistentes que la reunión será grabada.').click()
}

/** From «Escriba Virtual»'s home, fills «Nueva acta» as fill() does and starts recording. */
async function start(page, title, microphone = null) {
	await fill(page, title, microphone)
	await page.getByRole('button', { name: 'Comenzar grabación' }).click()
	await page.waitForURL(/#escriba\/\d+$/)
	await expect(timer(page)).toBeVisible()
}

/** Sees the toast that says $text, within $timeout milliseconds, and waits until it goes. */
async function shows(page, text, timeout = 5_000) {
	const toast = page.getByText(text, { exact: true })
	await expect(toast).toBeVisible({ timeout })
	await expect(toast).toBeHidden({ timeout: 15_000 })
}

/** The id of the Meeting the page shows. */
const shown = (page) => Number(/#escriba\/(\d+)$/.exec(page.url())[1])

/** The seconds in a time as clock() shows it: mm:ss, or h:mm:ss past an hour. */
const seconds = (text) => text.split(':').reduce((total, part) => total * 60 + Number(part), 0)

/** The Pieces' sequence numbers and statuses, as uploads() saw them, each as `sequence:status`. */
const answered = (sent) => sent.map((piece) => `${piece.sequence}:${piece.status}`)

/** The way back to the recording, above every view while the page records. */
const back = (page) => page.getByRole('link', { name: /^(Grabando|En pausa) · \d/ })

/** The time the page has recorded, shown while it records. */
const timer = (page) => page.getByRole('timer', { name: 'Tiempo grabado' })

/** Asks «Terminar reunión» and confirms it. */
async function end(page) {
	await page.getByRole('button', { name: 'Terminar reunión' }).click()
	await page.getByRole('dialog', { name: '¿Terminar la reunión?' }).getByRole('button', { name: 'Terminar reunión' }).click()
}

/** Moves the page to $hash as a link does, without reloading it: a reload ends the recording. */
const go = (page, hash) => page.evaluate((to) => {
	window.location.hash = to
}, hash)

/** The Meeting's live Transcript. */
const transcript = (page) => page.getByRole('list', { name: 'Transcripción en vivo' })

module.exports = { DESTINATION, END, LOOK, MEETINGS, MICROPHONE_REFUSED, PIECE, SPOKEN, SPOKEN_WAV, answered, back, changeAnswer, end, endsAlone, expect, fill, go, hold, meetingStarted, microphone, pick, piecePut, refused, seconds, shown, shownAt, shows, silence, start, test, timer, tone, transcript, uploads }
