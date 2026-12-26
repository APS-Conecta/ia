import axios from '@nextcloud/axios'
import { showError, showInfo } from '@nextcloud/dialogs'
import { generateFilePath, generateOcsUrl } from '@nextcloud/router'
import { reactive } from 'vue'
import { ocsPost, refusal } from './api.js'
import { when } from './reviews.js'

// «Escriba Virtual»'s recording, in the browser (spec ia#53, Browser capture): the microphone
// through an AudioWorklet (escriba-worklet.js) at 16 kHz mono, cut into Pieces on pauses, each
// uploaded as a WAV in order. It lives in this module, not in a view, so the recording goes on
// while the person moves around «IA». A pause stops the capture; a Meeting ends by itself at
// LONGEST_MEETING of recording; the screen is kept awake while this page records. Each Piece also
// waits in the browser, sealed, until the server takes or refuses it, so a dropped connection, a
// closed tab or a session that ends loses none; and the page sends a heartbeat, without which the
// server makes the Meeting Interrumpida.

/** The Speech model's rate: every Piece is a 16 kHz mono 16-bit WAV. */
const RATE = 16_000
/** A Piece is cut on the first pause once it is this long: 10 s. */
const SHORTEST = 10 * RATE
/** A Piece is cut here, pause or not: 30 s, the longest the server takes (Meetings::MAX_DURATION). */
const LONGEST = 30 * RATE
/** The longest Recording, paused time left out: 3 hours, the most the server takes (Meetings::MAX_RECORDING). */
const LONGEST_MEETING = 3 * 3600 * RATE
/** How long a quiet stretch lasts before it is a pause: 0.5 s. */
const PAUSE = RATE / 2
/** The stretch whose loudness decides whether it is quiet: 20 ms. */
const FRAME = RATE / 50
/** The loudness (root mean square) under which a frame is quiet: about −40 dBFS. */
const QUIET = 0.01
/** The peak (−1 dBFS) at which the signal is told to saturate. */
const CLIP = 0.891
/** How long the signal stays quiet before it is «Muy bajo»: 2 s. */
const QUIET_FOR = 2 * RATE
/** How long «Muy alto: se satura» stays after the last peak: 1 s. */
const CLIP_FOR = RATE
/** Where the person's volume (percent, 0 to 200) and microphone are remembered: this browser only. */
const VOLUME_KEY = 'ia-escriba-vol'
export const MICROPHONE_KEY = 'ia-escriba-mic'
/** Seconds between two tries of a Piece's upload that failed for a reason that can pass. */
const RETRY = 3
/** Seconds between two heartbeats: the server makes Interrumpida a Meeting whose page sends none for 2 minutes (Meetings::SILENT). */
const HEARTBEAT = 30

/** What the page says when the browser refuses the microphone or the capture. */
export const MICROPHONE_REFUSED = 'No se pudo usar el micrófono. Permite que esta página lo use y vuelve a intentarlo.'

/** A Meeting's state, as the page says it. */
export const STATES = { recording: 'Grabando', paused: 'En pausa', interrupted: 'Interrumpida', transcribing: 'Transcribiendo', writing: 'Redactando el acta', ready: 'Acta lista', finalizada: 'Finalizada' }

/**
 * When a ready Acta's Recording and Transcript go, from now: «en 5 horas», «en 1 hora», or, once
 * its day is up, «en las próximas horas», when the daily retention job runs.
 *
 * @param meeting
 */
export function keptFor(meeting) {
	const hours = Math.ceil((meeting.keptUntil * 1000 - Date.now()) / 3_600_000)
	if (hours > 1) {
		return `en ${hours} horas`
	}
	return hours === 1 ? 'en 1 hora' : 'en las próximas horas'
}

/**
 * When and how a Finalizada Acta's Recording and Transcript went: by «Finalizar», or a day after by themselves.
 *
 * @param meeting
 */
export function finalizedText(meeting) {
	return meeting.finalizedBy === 'retention'
		? `La grabación y la transcripción se borraron solas el ${when(meeting.finalizedAt)}, un día después de escribirse el acta.`
		: `Finalizada el ${when(meeting.finalizedAt)}: la grabación y la transcripción se borraron.`
}

/**
 * When an Interrumpida Meeting ends by itself (its endsBy), as its home row and «Estado» say it.
 *
 * @param meeting
 */
export function endsAlone(meeting) {
	return `Se terminará sola el ${when(meeting.endsBy)} si nadie la continúa.`
}

/**
 * $seconds as the page shows a time in a recording: 04:05, or 1:02:03 past an hour.
 *
 * @param seconds
 */
export function clock(seconds) {
	const whole = Math.floor(seconds)
	const parts = [Math.floor(whole / 3600), Math.floor(whole / 60) % 60, whole % 60].map((part) => String(part).padStart(2, '0'))
	return whole >= 3600 ? `${Number(parts[0])}:${parts[1]}:${parts[2]}` : `${parts[1]}:${parts[2]}`
}

/**
 * The lines of a Transcript, live or finished: $pieces and the $muted stretches, with their marks, in recording time.
 *
 * @param pieces
 * @param muted
 */
export function transcriptLines(pieces, muted) {
	return [
		...pieces.map((piece) => ({ ...piece, key: `piece-${piece.sequence}` })),
		...muted.map((stretch) => ({ ...stretch, key: `muted-${stretch.offset}` })),
	].sort((a, b) => a.offset - b.offset)
}

/**
 * Milliseconds in $samples, rounded up so that no Piece lasts 0.
 *
 * @param samples
 */
const ms = (samples) => Math.ceil(samples * 1000 / RATE)

/**
 * $samples as a 16-bit PCM WAV at RATE, mono.
 *
 * @param samples
 */
function wav(samples) {
	const view = new DataView(new ArrayBuffer(44 + samples.length * 2))
	const text = (at, value) => [...value].forEach((char, i) => view.setUint8(at + i, char.charCodeAt(0)))
	text(0, 'RIFF')
	view.setUint32(4, 36 + samples.length * 2, true)
	text(8, 'WAVEfmt ')
	view.setUint32(16, 16, true)
	view.setUint16(20, 1, true)
	view.setUint16(22, 1, true)
	view.setUint32(24, RATE, true)
	view.setUint32(28, RATE * 2, true)
	view.setUint16(32, 2, true)
	view.setUint16(34, 16, true)
	text(36, 'data')
	view.setUint32(40, samples.length * 2, true)
	samples.forEach((sample, i) => view.setInt16(44 + i * 2, Math.max(-1, Math.min(1, sample)) * 0x7fff, true))
	return new Blob([view], { type: 'audio/wav' })
}

/**
 * Cuts the 16 kHz samples it is given into Pieces: on the first pause once a Piece lasts SHORTEST,
 * and at LONGEST, pause or not. Each Piece goes to $onPiece with its sequence number, where it
 * starts and how long it lasts, in milliseconds, and its WAV; the first one has the number $sequence
 * and starts at $offset milliseconds. At LONGEST_MEETING it cuts the last Piece, takes no more
 * samples and calls $onFull once.
 */
class Cutter {
	constructor(onPiece, onFull, { sequence, offset }) {
		this.onPiece = onPiece
		this.onFull = onFull
		this.samples = new Float32Array(LONGEST)
		this.length = 0
		this.offset = offset * RATE / 1000
		this.sequence = sequence
		this.energy = 0
		this.inFrame = 0
		this.quiet = 0
	}

	push(chunk) {
		for (const sample of chunk) {
			if (this.offset === LONGEST_MEETING) {
				break
			}
			this.samples[this.length++] = sample
			this.energy += sample * sample
			if (++this.inFrame === FRAME) {
				this.quiet = Math.sqrt(this.energy / FRAME) < QUIET ? this.quiet + FRAME : 0
				this.energy = 0
				this.inFrame = 0
				if (this.length >= SHORTEST && this.quiet >= PAUSE) {
					this.cut()
				}
			}
			if (this.length === LONGEST || this.offset + this.length === LONGEST_MEETING) {
				this.cut()
			}
		}
		this.full()
	}

	/** Lets $count muted samples go by: recording time runs on, no Piece is cut. Only between Pieces: the page cuts first. */
	skip(count) {
		this.offset = Math.min(LONGEST_MEETING, this.offset + count)
		this.full()
	}

	/** Calls $onFull once, when the Recording has reached LONGEST_MEETING. */
	full() {
		if (this.offset === LONGEST_MEETING && this.onFull !== null) {
			const onFull = this.onFull
			this.onFull = null
			onFull()
		}
	}

	/** The last Piece: whatever was heard since the previous cut. */
	finish() {
		if (this.length > 0) {
			this.cut()
		}
	}

	cut() {
		this.onPiece({
			sequence: this.sequence++,
			offset: ms(this.offset),
			duration: ms(this.length),
			wav: wav(this.samples.subarray(0, this.length)),
		})
		this.offset += this.length
		this.length = 0
	}
}

/**
 * The recording this page holds, for the views: which Meeting, its title, whether it is paused, the
 * seconds heard, whether the microphone is muted («Silenciar»), the microphone's level (0 to 1) and its word, the Pieces
 * cut so far and those the server refused, and whether Pieces wait in this browser because their upload failed.
 */
export const recording = reactive({ meeting: null, title: '', paused: false, muted: false, seconds: 0, level: 0, word: '', volume: Number(remembered(VOLUME_KEY) ?? 100), cut: 0, refused: 0, held: false, test: null })

let capture = null
let cutter = null
const queue = []
let pumping = null
/** The screen's wake lock while this page records, or null. */
let awake = null
/** The heartbeat's interval while this page records, or null. */
let heart = null
/** The store «IA» 0.3.0 and before kept the Pieces in, opened once. */
let store = null
/** The key of the person's sealed Pieces, once read from the page. */
let key = null
/** The last change of the sealed Pieces asked for: each waits for the one before. */
let changed = Promise.resolve()

/**
 * Whether a failed request was refused outright: a 4xx other than 429 and 401, which trying again
 * cannot pass. A 401 says the session ended: the same person can sign in again.
 *
 * @param error
 */
function refusedOutright(error) {
	const status = error?.response?.status ?? 0
	return status >= 400 && status < 500 && ![401, 429].includes(status)
}

/**
 * The person's Pieces that «IA» 0.3.0 or before kept in this browser (IndexedDB) and did not send, by
 * Meeting and sequence number; one store per account. shortcut: nothing is written here any more, so
 * remove it once no suite updates from 0.3.0.
 */
function pieces() {
	store ??= new Promise((resolve, reject) => {
		const opening = window.indexedDB.open(`ia-escriba-${document.head.dataset.user ?? ''}`, 1)
		opening.onupgradeneeded = () => opening.result.createObjectStore('pieces', { keyPath: ['meeting', 'sequence'] })
		opening.onsuccess = () => resolve(opening.result)
		opening.onerror = () => reject(opening.error)
	})
	return store
}

/**
 * Runs $change on the store's Pieces and resolves with what it asks for. A browser that keeps no
 * site data refuses the store, and so has no Pieces of 0.3.0 or before to send.
 *
 * @param change
 */
async function stored(change) {
	try {
		const db = await pieces()
		return await new Promise((resolve, reject) => {
			const asked = change(db.transaction('pieces', 'readwrite').objectStore('pieces'))
			asked.onsuccess = () => resolve(asked.result)
			asked.onerror = () => reject(asked.error)
		})
	} catch (error) {
		console.error('ia: this browser keeps no Pieces', error)
		return null
	}
}

/**
 * Runs $change on this browser's sealed Pieces, with the key read, once the changes asked before it
 * are over, and resolves with its answer. When a session ends Nextcloud's page deletes the browser's
 * IndexedDB, not its caches: a Piece waits there encrypted, and only its person's sessions get the
 * key (PageController), so the next person at a shared computer cannot hear it. A browser that keeps
 * no site data refuses the cache: the Pieces then wait in this page alone.
 *
 * @param change
 */
function sealed(change) {
	changed = changed.then(async () => {
		key ??= await crypto.subtle.importKey('raw', Uint8Array.from(atob(document.getElementById('ia').dataset.piecesKey), (char) => char.charCodeAt(0)), 'AES-GCM', false, ['encrypt', 'decrypt'])
		return await change(await caches.open('ia-escriba'))
	}).catch((error) => {
		console.error('ia: this browser keeps no Pieces', error)
		return null
	})
	return changed
}

/** Where $piece waits among the sealed Pieces. */
const place = (piece) => `/${piece.meeting}/${piece.sequence}`

/** Seals $wav, the Piece $piece's audio, in this browser. */
function seal({ wav, ...piece }) {
	return sealed(async (all) => {
		const iv = crypto.getRandomValues(new Uint8Array(12))
		const audio = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, await wav.arrayBuffer())
		await all.put(place(piece), new Response(new Blob([iv, audio]), { headers: { piece: JSON.stringify(piece) } }))
	})
}

/** The person's sealed Pieces, in the order they were cut; another person's do not open with this key. */
function unseal() {
	return sealed(async (all) => {
		const pieces = await Promise.all((await all.matchAll()).map(async (waiting) => {
			const bytes = await waiting.arrayBuffer()
			const wav = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: bytes.slice(0, 12) }, key, bytes.slice(12)).catch(() => null)
			return wav && { ...JSON.parse(waiting.headers.get('piece')), wav: new Blob([wav], { type: 'audio/wav' }) }
		}))
		return pieces.filter(Boolean)
	})
}

/** The Pieces an earlier page of this browser kept and did not send, before it closed: sent first. */
const kept = Promise.all([stored((all) => all.getAll()), unseal()]).then((left) => {
	queue.unshift(...left.flatMap((pieces) => pieces ?? []))
	send()
})

/** What this browser remembers under $key, or $fallback. */
export function remembered(key, fallback = null) {
	try {
		return localStorage.getItem(key) ?? fallback
	} catch {
		return fallback
	}
}

/** Remembers $value under $key in this browser, when it lets the page. */
export function remember(key, value) {
	try {
		localStorage.setItem(key, value)
	} catch (error) {
		console.error('ia: this browser keeps nothing for the page', error)
	}
}

/** Sets the microphone's volume to $percent (0 to 200): the worklet applies it before the Cutter hears the signal. */
export function setVolume(percent) {
	recording.volume = percent
	remember(VOLUME_KEY, percent)
	capture?.node.parameters.get('gain').setValueAtTime(percent / 100, capture.context.currentTime)
}

let quietFor = 0
let clipFor = 0

/** Starts the level afresh: an empty bar, and no word until a batch is heard. */
function resetLevel() {
	Object.assign(recording, { level: 0, word: '' })
	quietFor = 0
	clipFor = 0
}

/** Shows the level of $batch, the signal after the volume: its bar, and its word «Muy alto: se satura», «Muy bajo» or «Bien». */
function showLevel(batch) {
	let peak = 0
	let energy = 0
	for (const sample of batch) {
		peak = Math.max(peak, Math.abs(sample))
		energy += sample * sample
	}
	const loudness = Math.sqrt(energy / batch.length)
	quietFor = loudness < QUIET ? quietFor + batch.length : 0
	clipFor = peak >= CLIP ? CLIP_FOR : Math.max(0, clipFor - batch.length)
	recording.level = Math.min(1, Math.max(0, (20 * Math.log10(loudness) + 60) / 60))
	if (clipFor > 0) {
		recording.word = 'Muy alto: se satura'
	} else {
		recording.word = quietFor >= QUIET_FOR ? 'Muy bajo' : 'Bien'
	}
}

/** The browser's default microphone, as microphones() offers it. */
const DEFAULT_MICROPHONE = { id: '', label: 'Micrófono del equipo (predeterminado)' }

/** The microphones on offer while the browser shows none: its default one, and the one it remembers, if any. */
export function hiddenMicrophones() {
	const id = remembered(MICROPHONE_KEY, '')
	return id === '' ? [DEFAULT_MICROPHONE] : [DEFAULT_MICROPHONE, { id, label: 'Micrófono que elegiste antes' }]
}

/**
 * The microphones the browser offers, as { id, label }: the browser's default first, with the id
 * ''. One without a name is numbered. Before the person allows the microphone, browsers give no
 * ids: hiddenMicrophones() then.
 */
export async function microphones() {
	const inputs = (await navigator.mediaDevices.enumerateDevices()).filter((device) => device.kind === 'audioinput')
	if (inputs.every((device) => device.deviceId === '')) {
		return hiddenMicrophones()
	}
	return [
		DEFAULT_MICROPHONE,
		...inputs.filter((device) => !['', 'default', 'communications'].includes(device.deviceId)).map((device, i) => ({ id: device.deviceId, label: device.label || `Micrófono ${i + 1}` })),
	]
}

/**
 * Opens the microphone this browser remembers, or its default one when none is remembered or that
 * one is gone, and the capture worklet, before the Meeting exists: a refused microphone starts no
 * Meeting. What it hears is dropped until record().
 *
 * @throws when the microphone or the worklet cannot be used
 */
export async function listen() {
	const microphone = remembered(MICROPHONE_KEY, '')
	const open = (deviceId) => navigator.mediaDevices.getUserMedia({ audio: { deviceId, channelCount: 1, echoCancellation: false, noiseSuppression: false, autoGainControl: false } })
	const stream = await open(microphone === '' ? undefined : { exact: microphone }).catch((error) => {
		// No microphone has that id: it is gone.
		if (error.name === 'OverconstrainedError') {
			return open()
		}
		throw error
	})
	const context = new AudioContext()
	try {
		await context.resume()
		await context.audioWorklet.addModule(generateFilePath('ia', '', 'js/ia-escriba-worklet.js'))
		const node = new AudioWorkletNode(context, 'ia-capture', { parameterData: { gain: recording.volume / 100 } })
		const source = context.createMediaStreamSource(stream)
		source.connect(node)
		// Connected so that every browser runs it; it writes nothing.
		node.connect(context.destination)
		// The source is held here: one the page lets go of is collected while paused, and resume() then hears nothing.
		capture = { stream, context, source, node }
	} catch (error) {
		stream.getTracks().forEach((track) => track.stop())
		context.close()
		throw error
	}
}

/** Seconds «Probar» records before it plays them back. */
export const TEST_SECONDS = 5

let leaveTest = () => {}
/** Ends the «Probar» under way, if any: the person left the page. */
export const stopTest = () => leaveTest()

/**
 * «Probar»: records TEST_SECONDS of the chosen microphone at the chosen volume, showing its level, plays them back and
 * lets the microphone go, sooner when stopTest() ends it or the microphone is unplugged. Nothing is sent: the samples
 * stay in this function. recording.test says the step: 'recording', 'playing' or null.
 */
export async function testMicrophone() {
	if (capture !== null || recording.test !== null) {
		return
	}
	recording.test = 'recording'
	resetLevel()
	let unplugged
	const left = new Promise((resolve, reject) => {
		leaveTest = () => resolve(true)
		unplugged = () => reject(new Error('the microphone was unplugged'))
	})
	try {
		await listen()
		const [track] = capture.stream.getAudioTracks()
		track.onended = unplugged
		// Unplugged while listen() was under way: that event is over.
		if (track.readyState === 'ended') {
			unplugged()
		}
		const heard = []
		const gone = await Promise.race([left, new Promise((done) => {
			let length = 0
			capture.node.port.onmessage = ({ data }) => {
				heard.push(data)
				showLevel(data)
				length += data.length
				if (length >= TEST_SECONDS * RATE) {
					done(false)
				}
			}
		})])
		capture.node.port.onmessage = null
		if (gone) {
			return
		}
		recording.test = 'playing'
		const samples = new Float32Array(heard.reduce((sum, batch) => sum + batch.length, 0))
		heard.reduce((at, batch) => (samples.set(batch, at), at + batch.length), 0)
		const buffer = capture.context.createBuffer(1, samples.length, RATE)
		buffer.copyToChannel(samples, 0)
		const player = capture.context.createBufferSource()
		player.buffer = buffer
		player.connect(capture.context.destination)
		await Promise.race([left, new Promise((done) => {
			player.onended = done
			player.start()
		})])
	} catch (error) {
		console.error('ia: the microphone test failed', error)
		showError(MICROPHONE_REFUSED)
	} finally {
		if (capture !== null) {
			release()
		}
		recording.test = null
	}
}

/** Lets go of the microphone without recording: the Meeting could not start. */
export function release() {
	capture.node.port.close()
	capture.stream.getTracks().forEach((track) => track.stop())
	capture.context.close()
	capture = null
}

/**
 * Records what listen() hears into the Meeting $meeting, titled $title, from the start or, after
 * «Continuar grabación», on from its last Piece: the last of $taken, the Pieces the server holds,
 * and of those this browser still holds for it. It sends the heartbeat and keeps the screen awake.
 * At LONGEST_MEETING the Meeting ends as «Terminar reunión» ends it.
 *
 * @param meeting
 * @param title
 * @param taken
 */
export async function record(meeting, title, taken = []) {
	await kept
	const last = [...taken, ...queue.filter((piece) => piece.meeting === meeting)].reduce((latest, piece) => piece.sequence > latest.sequence ? piece : latest, { sequence: -1, offset: 0, duration: 0 })
	Object.assign(recording, { meeting, title, paused: false, muted: false, seconds: 0, cut: 0, refused: 0 })
	resetLevel()
	cutter = new Cutter((piece) => {
		recording.cut++
		const held = { meeting, ...piece }
		queue.push(held)
		seal(held)
		send()
	}, async () => {
		try {
			await endMeeting(meeting)
			showInfo('La reunión llegó a 3 horas de grabación y terminó sola.')
		} catch (error) {
			showError(refusal(error) ?? 'La reunión llegó a 3 horas de grabación y no se pudo terminar. Termínala tú.')
		}
	}, { sequence: last.sequence + 1, offset: last.offset + last.duration })
	capture.node.port.onmessage = ({ data }) => {
		// What arrives once the capture is stopped was heard before the pause, after its last Piece was
		// cut; once paused, nothing is taken until the server accepts the resume.
		if (recording.paused || capture.context.state === 'suspended') {
			return
		}
		// Muted, the clock runs on and the sound goes nowhere.
		if (recording.muted) {
			cutter.skip(data.length)
		} else {
			cutter.push(data)
			showLevel(data)
		}
		recording.seconds = Math.floor((cutter.offset + cutter.length) / RATE)
	}
	recording.seconds = Math.floor(cutter.offset / RATE)
	heart = window.setInterval(() => beat(meeting), HEARTBEAT * 1000)
	keepAwake()
}

/**
 * Sends the heartbeat of the Meeting $meeting. One the server refuses outright is for a Meeting it
 * no longer takes as recording: one it made Interrumpida while this page still records it (the
 * heartbeats did not reach it for 2 minutes) goes on as by «Continuar grabación»; when the server
 * refuses that too, this page stops recording and says why.
 *
 * @param meeting
 */
async function beat(meeting) {
	try {
		await ocsPost(`meetings/${meeting}/heartbeat`)
	} catch (error) {
		if (!refusedOutright(error)) {
			return
		}
		try {
			await ocsPost(`meetings/${meeting}/continue`)
		} catch (stop) {
			if (refusedOutright(stop) && recording.meeting === meeting) {
				await finish()
				showError(refusal(stop) ?? 'La grabación se detuvo. Vuelve a la reunión para continuarla o terminarla.')
			}
		}
	}
}

/**
 * Pauses the recording: the capture stops, the Piece heard so far is cut and sent, and nothing is
 * heard until resume(). The recording reads paused once the server accepts the pause, unless its
 * Meeting ended first; when the server refuses it, the capture starts again. Answers the Meeting,
 * paused.
 *
 * @throws when the capture cannot stop or the server refuses the pause
 */
export async function pause() {
	const asked = recording.meeting
	if (recording.muted) {
		await unmute()
	}
	await capture.context.suspend()
	recording.level = 0
	cutter.finish()
	try {
		const { meeting } = await ocsPost(`meetings/${asked}/pause`)
		// A pause answered once its Meeting ended leaves the Meeting recorded next as it is.
		if (recording.meeting === asked) {
			recording.paused = true
		}
		return meeting
	} catch (error) {
		await capture.context.resume()
		throw error
	}
}

/**
 * «Silenciar»: the Piece heard so far is cut and sent, and no sound is sent or cut until unmute(); the
 * clock runs on. The page is muted at once, the server told where in recording time; when it refuses,
 * the page sounds again. Answers the Meeting, muted.
 *
 * @throws when the server refuses the mute
 */
export async function mute() {
	const asked = recording.meeting
	cutter.finish()
	recording.muted = true
	recording.level = 0
	try {
		const { meeting } = await ocsPost(`meetings/${asked}/mute`, { offset: ms(cutter.offset) })
		return meeting
	} catch (error) {
		if (recording.meeting === asked) {
			recording.muted = false
		}
		throw error
	}
}

/**
 * «Activar sonido»: the next Piece starts where the muted stretch ends, in recording time. The page
 * sounds at once; when the server refuses, it is muted again. Answers the Meeting, recording.
 *
 * @throws when the server refuses the unmute
 */
export async function unmute() {
	const asked = recording.meeting
	const offset = ms(cutter.offset)
	recording.muted = false
	try {
		const { meeting } = await ocsPost(`meetings/${asked}/unmute`, { offset })
		return meeting
	} catch (error) {
		if (recording.meeting === asked) {
			cutter.finish()
			recording.muted = true
		}
		throw error
	}
}

/**
 * Resumes the paused recording: the next Piece starts where the last one ended, in recording time.
 * The capture stops again when the server refuses it. Answers the Meeting, recording.
 *
 * @throws when the capture cannot restart or the server refuses the resume
 */
export async function resume() {
	await capture.context.resume()
	try {
		const { meeting } = await ocsPost(`meetings/${recording.meeting}/resume`)
		recording.paused = false
		return meeting
	} catch (error) {
		await capture.context.suspend()
		throw error
	}
}

/**
 * Ends the Meeting $meeting, as «Terminar reunión»: when this page records it, it stops listening
 * and sends the last Piece first.
 *
 * @param meeting
 * @throws when the server refuses the end
 */
export async function endMeeting(meeting) {
	if (recording.meeting === meeting) {
		// The end closes a muted stretch too: this only gives it its exact end.
		if (recording.muted) {
			await unmute().catch(() => {})
		}
		await finish()
	}
	await ocsPost(`meetings/${meeting}/end`)
}

/** Stops listening and the heartbeat, sends the last Piece, and resolves once every Piece cut is uploaded or refused. */
async function finish() {
	window.clearInterval(heart)
	heart = null
	capture.node.port.onmessage = null
	release()
	cutter.finish()
	await pumping
	Object.assign(recording, { meeting: null, title: '', paused: false, muted: false, seconds: 0, level: 0, held: false })
	// Once the recording is over: a page that shows again asks for no other lock.
	awake?.release().catch(() => {})
	awake = null
}

/**
 * Asks the browser to keep the screen on, where it offers the Wake Lock API: a phone whose screen
 * locks stops recording. The browser lets the lock go when the page is hidden; it is asked again
 * when the page shows while recording.
 */
async function keepAwake() {
	try {
		awake = await navigator.wakeLock?.request('screen') ?? null
	} catch (error) {
		console.error('ia: the screen cannot be kept on', error)
	}
}

document.addEventListener('visibilitychange', () => {
	if (document.visibilityState === 'visible' && recording.meeting !== null && (awake === null || awake.released)) {
		keepAwake()
	}
})

/** Starts uploading the waiting Pieces, unless that is under way. */
function send() {
	pumping ??= pump().finally(() => {
		pumping = null
	})
}

/**
 * Uploads the waiting Pieces one at a time, in order, each one leaving this browser's store once
 * the server takes it. A refusal (refusedOutright) cannot pass by trying again: that Piece is
 * dropped and counted; any other failure holds the Pieces here (recording.held) and is tried again
 * after RETRY seconds.
 */
async function pump() {
	while (queue.length > 0) {
		const piece = queue[0]
		try {
			await axios.put(generateOcsUrl(`/apps/ia/api/v1/meetings/${piece.meeting}/pieces/${piece.sequence}`), piece.wav, {
				params: { offset: piece.offset, duration: piece.duration },
				headers: { 'Content-Type': 'audio/wav' },
			})
			recording.held = false
		} catch (error) {
			if (!refusedOutright(error)) {
				recording.held = true
				await new Promise((resolve) => setTimeout(resolve, RETRY * 1000))
				continue
			}
			console.error(`ia: the server refused the Piece ${piece.sequence} (${error.response.status})`)
			recording.refused++
		}
		queue.shift()
		await stored((all) => all.delete([piece.meeting, piece.sequence]))
		await sealed((all) => all.delete(place(piece)))
	}
}
