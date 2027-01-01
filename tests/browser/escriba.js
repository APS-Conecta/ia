// SPDX-License-Identifier: AGPL-3.0-or-later
//
// What «Escriba Virtual»'s browser tests share: a Secretario de actas with a fresh Destination,
// synthetic meeting WAVs for Chromium's fake microphone, and the steps a person takes on the page.
// Chromium takes its microphone at launch, so each meeting WAV has its own spec file (or, in the
// Acta quality check, its own project).

const { expect } = require('@playwright/test')
const fs = require('node:fs')
const os = require('node:os')
const path = require('node:path')
const { destination, folder, ocs, test: shared } = require('./instance')
const { played } = require('./microphone')

/** The rate of the WAVs microphone() writes from tone() and silence(). */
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
/** What the page says while Pieces wait in this browser because their upload failed. */
const OFFLINE = 'Sin conexión: guardando en este equipo'
/** What the page says when the browser refuses the microphone or the capture. */
const MICROPHONE_REFUSED = 'No se pudo usar el micrófono. Permite que esta página lo use y vuelve a intentarlo.'

/** Each test's Secretario de actas: the shared `who`, whose one Destination is the folder DESTINATION. */
const test = shared.extend({
	who: async ({ who }, use) => {
		await destination(who, await folder(who, DESTINATION))
		await use(who)
	},
})

/** Seam 1's fixture as a WAV file: one Chilean Spanish question, 7.08 s, 48 kHz mono 16-bit. */
const SPOKEN_WAV = fs.readFileSync(path.join(__dirname, '..', 'seam', 'fixtures', 'pregunta-chilena.wav'))
const silence = (seconds) => new Int16Array(Math.round(seconds * RATE))
/** A 440 Hz tone of $seconds whose loudness (root mean square, as the page measures it) is $loudness. */
const tone = (seconds, loudness = 0.2) => Int16Array.from({ length: Math.round(seconds * RATE) }, (_, i) => Math.round(loudness * Math.SQRT2 * 0x7fff * Math.sin(2 * Math.PI * 440 * i / RATE)))

/** Writes $parts one after another as a 48 kHz mono 16-bit WAV named $name, and answers played() with it. */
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
	return played(file)
}

/** $who's Meeting titled $title, started through the API in their folder $folderId as the page starts one: answers it. */
async function meetingStarted(who, title, folderId) {
	await destination(who, folderId)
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
function changeAnswer(page, pattern, change) {
	return page.route(pattern, async (route) => {
		const response = await route.fetch()
		const json = await response.json()
		json.ocs.data = await change(json.ocs.data)
		await route.fulfill({ response, json })
	})
}

/** Has the page take its person for an Editor, as the server would say it. */
const asEditor = (page) => changeAnswer(page, /\/api\/v1\/me$/, (data) => ({ ...data, editorGroups: [{ id: 'editores', name: 'Editores' }] }))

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

/** Picks the folder $name in Nextcloud's folder picker opened from «Configuración»' «Agregar destino». */
async function pick(page, name) {
	await page.getByRole('button', { name: 'Agregar destino' }).click()
	const picker = page.getByRole('dialog', { name: 'Elegir el destino' })
	await picker.getByText(name, { exact: true }).first().click()
	await picker.getByRole('button', { name: 'Elegir', exact: true }).click()
	await expect(picker).toBeHidden()
}

/**
 * From «Escriba Virtual»'s home, fills «Nueva acta» titled $title, with its first Destination and
 * the microphone named $microphone when one is given.
 */
async function fill(page, title, microphone = null) {
	await page.getByRole('link', { name: 'Nueva acta' }).or(page.getByRole('button', { name: 'Nueva acta' })).click()
	await page.getByLabel('Título o tipo de reunión').fill(title)
	await expect(page.getByText(`/${DESTINATION}`, { exact: true })).toBeVisible()
	if (microphone !== null) {
		await page.getByRole('combobox', { name: 'Micrófono' }).click()
		// NcSelect cuts a long name in two, so the option's name is not the microphone's: its title is.
		await page.getByRole('option').getByTitle(microphone, { exact: true }).click()
	}
	await page.getByText('Informé a los asistentes que la reunión será grabada.', { exact: true }).click()
}

/** From «Escriba Virtual»'s home, fills «Nueva acta» as fill() does and starts recording. */
async function start(page, title, microphone = null) {
	await fill(page, title, microphone)
	await begin(page)
}

/** The whole NcSelect whose combobox is named $name: its label and its field. */
const select = (page, name) => page.locator('.v-select').filter({ has: page.getByRole('combobox', { name }) })

/** The time the page has recorded, shown while it records. */
const timer = (page) => page.getByRole('timer', { name: 'Tiempo grabado' })

/** Presses «Comenzar grabación» on a filled «Nueva acta» and waits until the page records. */
async function begin(page) {
	await page.getByRole('button', { name: 'Comenzar grabación' }).click()
	await page.waitForURL(/#escriba\/\d+$/)
	await expect(timer(page)).toBeVisible()
}

/** Asks $who's Meeting $id until $done holds for it, or fails after $timeout milliseconds; answers the Meeting. */
async function settled(who, id, done, timeout) {
	let meeting = null
	await expect.poll(async () => {
		meeting = (await ocs(who, 'GET', `meetings/${id}`)).data.meeting
		return done(meeting)
	}, { timeout, intervals: [2_000] }).toBe(true)
	return meeting
}

/** Sees the toast that says $text, within $timeout milliseconds, and waits until it goes. */
async function shows(page, text, timeout = 5_000) {
	const toast = page.getByText(text, { exact: true })
	await expect(toast).toBeVisible({ timeout })
	await expect(toast).toBeHidden({ timeout: 15_000 })
}

/** Opens the actions menu of $button, unless it is open, and answers the menu once it is. */
async function openMenu(button) {
	// A removal the server refuses leaves the Destination and its menu open (aria-expanded true, one visible «Quitar destino», measured in ia#196): a click on the button would shut it.
	if ((await button.getAttribute('aria-expanded')) !== 'true') {
		await button.click()
	}
	await expect(button).toHaveAttribute('aria-expanded', 'true')
	return button.page().locator(`[id="${await button.getAttribute('aria-controls')}"]`)
}

/** Opens the actions menu of $button and asks $action in it. */
async function act(button, action) {
	await (await openMenu(button)).getByRole('menuitem', { name: action }).click()
}

/** The entries of the actions menu of $button, once it is open. */
async function menuItems(button) {
	return (await openMenu(button)).getByRole('menuitem')
}

/** Makes the browser refuse the microphone, each time counted in window.iaRefused, keeping the real getUserMedia in window.getUserMedia. */
function refuseMicrophone(page) {
	return page.evaluate(() => {
		window.getUserMedia = navigator.mediaDevices.getUserMedia
		window.iaRefused = 0
		navigator.mediaDevices.getUserMedia = () => {
			window.iaRefused++
			return Promise.reject(new DOMException('Permission denied', 'NotAllowedError'))
		}
	})
}

/** Gives the page its microphone back after refuseMicrophone(). */
function allowMicrophone(page) {
	return page.evaluate(() => {
		navigator.mediaDevices.getUserMedia = window.getUserMedia
	})
}

/**
 * Keeps what the page asks the browser's microphone for, from its next load on: in window.iaAsked the id of each
 * microphone asked for (null for the default one), in window.iaStreams each stream opened.
 */
function watchMicrophone(page) {
	return page.addInitScript(() => {
		window.iaAsked = []
		window.iaStreams = []
		const ask = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices)
		navigator.mediaDevices.getUserMedia = async (constraints) => {
			window.iaAsked.push(constraints.audio.deviceId?.exact ?? null)
			const stream = await ask(constraints)
			window.iaStreams.push(stream)
			return stream
		}
	})
}

/** The ids of the microphones the page has asked for, as watchMicrophone() keeps them. */
const asked = (page) => page.evaluate(() => window.iaAsked)

/** How many of the streams watchMicrophone() keeps are open. */
const listening = (page) => page.evaluate(() => window.iaStreams.filter((stream) => stream.active).length)

/** The microphones the browser offers besides its default one, as { id, label }. */
function inputs(page) {
	return page.evaluate(async () => (await navigator.mediaDevices.enumerateDevices())
		.filter((device) => device.kind === 'audioinput' && !['', 'default', 'communications'].includes(device.deviceId))
		.map((device) => ({ id: device.deviceId, label: device.label })))
}

/** The bar of the microphone's level. */
const meter = (page) => page.getByRole('meter', { name: 'Nivel de sonido' })

/** The id of the Meeting the page shows. */
const shown = (page) => Number(/#escriba\/(\d+)$/.exec(page.url())[1])

/** The seconds in a time as clock() shows it: mm:ss, or h:mm:ss past an hour. */
const seconds = (text) => text.split(':').reduce((total, part) => total * 60 + Number(part), 0)

/** The Pieces' sequence numbers and statuses, as uploads() saw them, each as `sequence:status`. */
const answered = (sent) => sent.map((piece) => `${piece.sequence}:${piece.status}`)

/** The way back to the recording, above every view while the page records. */
const back = (page) => page.getByRole('link', { name: /^(Grabando|En pausa) · \d/ })

/** Asks «Terminar reunión» and confirms it. */
async function end(page) {
	await page.getByRole('button', { name: 'Terminar reunión' }).click()
	await page.getByRole('dialog', { name: '¿Terminar la reunión?' }).getByRole('button', { name: 'Terminar reunión' }).click()
}

/** Moves the page to $hash as a link does, without reloading it: a reload ends the recording. */
function go(page, hash) {
	return page.evaluate((to) => {
		window.location.hash = to
	}, hash)
}

/** The toast a change of the recording (pause, resume, mute, unmute) that failed shows. */
const SWITCH_FAILED = 'No se pudo cambiar la grabación. Vuelve a intentarlo en un momento.'

/** The Destinations' routes: the list and an addition. */
const DESTINATIONS = /\/api\/v1\/destinations$/

/** The Meeting's live Transcript. */
const transcript = (page) => page.getByRole('list', { name: 'Transcripción en vivo' })

module.exports = { DESTINATION, DESTINATIONS, END, LOOK, MEETINGS, MICROPHONE_REFUSED, OFFLINE, PIECE, SPOKEN_WAV, SWITCH_FAILED, act, answered, asEditor, asked, back, begin, changeAnswer, end, endsAlone, expect, fill, go, hold, inputs, listening, meetingStarted, menuItems, meter, microphone, pick, piecePut, played, refuseMicrophone, allowMicrophone, refused, seconds, select, settled, shown, shownAt, shows, silence, start, test, timer, tone, transcript, uploads, watchMicrophone }
