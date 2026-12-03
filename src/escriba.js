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
// LONGEST_MEETING of recording; the screen is kept awake while this page records.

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
/** Seconds between two tries of a Piece's upload that failed for a reason that can pass. */
const RETRY = 3

/** A Meeting's state, as the page says it. */
export const STATES = { recording: 'Grabando', paused: 'En pausa', transcribing: 'Transcribiendo', writing: 'Redactando el acta', ready: 'Acta lista', finalizada: 'Finalizada' }

/**
 * When a ready Acta's Recording and Transcript go, from now: «en 5 horas», «en 1 hora», or, once
 * its day is up, «en las próximas horas», when the daily retention job runs.
 */
export function keptFor(meeting) {
	const hours = Math.ceil((meeting.keptUntil * 1000 - Date.now()) / 3_600_000)
	if (hours > 1) {
		return `en ${hours} horas`
	}
	return hours === 1 ? 'en 1 hora' : 'en las próximas horas'
}

/** When and how a Finalizada Acta's Recording and Transcript went: by «Finalizar», or a day after by themselves. */
export function finalizedText(meeting) {
	return meeting.finalizedBy === 'retention'
		? `La grabación y la transcripción se borraron solas el ${when(meeting.finalizedAt)}, un día después de escribirse el acta.`
		: `Finalizada el ${when(meeting.finalizedAt)}: la grabación y la transcripción se borraron.`
}

/** $seconds as the page shows a time in a recording: 04:05, or 1:02:03 past an hour. */
export function clock(seconds) {
	const whole = Math.floor(seconds)
	const parts = [Math.floor(whole / 3600), Math.floor(whole / 60) % 60, whole % 60].map((part) => String(part).padStart(2, '0'))
	return whole >= 3600 ? `${Number(parts[0])}:${parts[1]}:${parts[2]}` : `${parts[1]}:${parts[2]}`
}

/** Milliseconds in $samples, rounded up so that no Piece lasts 0. */
const ms = (samples) => Math.ceil(samples * 1000 / RATE)

/** $samples as a 16-bit PCM WAV at RATE, mono. */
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
 * starts and how long it lasts, in milliseconds, and its WAV. At LONGEST_MEETING it cuts the last
 * Piece, takes no more samples and calls $onFull once.
 */
class Cutter {
	constructor(onPiece, onFull) {
		this.onPiece = onPiece
		this.onFull = onFull
		this.samples = new Float32Array(LONGEST)
		this.length = 0
		this.offset = 0
		this.sequence = 0
		this.energy = 0
		this.inFrame = 0
		this.quiet = 0
		this.loudness = 0
	}

	push(chunk) {
		for (const sample of chunk) {
			if (this.offset === LONGEST_MEETING) {
				break
			}
			this.samples[this.length++] = sample
			this.energy += sample * sample
			if (++this.inFrame === FRAME) {
				this.loudness = Math.sqrt(this.energy / FRAME)
				this.quiet = this.loudness < QUIET ? this.quiet + FRAME : 0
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
 * seconds heard, the microphone's level (0 to 1), the Pieces cut so far and those the server refused.
 */
export const recording = reactive({ meeting: null, title: '', paused: false, seconds: 0, level: 0, cut: 0, refused: 0 })

let capture = null
let cutter = null
const queue = []
let pumping = null
/** The screen's wake lock while this page records, or null. */
let awake = null

/** The browser's default microphone, as microphones() offers it. */
export const DEFAULT_MICROPHONE = { id: '', label: 'Micrófono del equipo (predeterminado)' }

/**
 * The microphones the browser offers, as { id, label }: the browser's default first, with the id
 * ''. Before the person allows the microphone, browsers give no names: those are numbered.
 */
export async function microphones() {
	const inputs = (await navigator.mediaDevices.enumerateDevices())
		.filter((device) => device.kind === 'audioinput' && !['', 'default', 'communications'].includes(device.deviceId))
	return [
		DEFAULT_MICROPHONE,
		...inputs.map((device, i) => ({ id: device.deviceId, label: device.label || `Micrófono ${i + 1}` })),
	]
}

/**
 * Opens the microphone $microphone (an id from microphones(); '' for the browser's default) and
 * the capture worklet, before the Meeting exists: a refused microphone starts no Meeting. What it
 * hears is dropped until record().
 *
 * @throws when the microphone or the worklet cannot be used
 */
export async function listen(microphone = '') {
	const stream = await navigator.mediaDevices.getUserMedia({ audio: { deviceId: microphone === '' ? undefined : { exact: microphone }, channelCount: 1, echoCancellation: false, noiseSuppression: false, autoGainControl: false } })
	const context = new AudioContext()
	try {
		await context.resume()
		await context.audioWorklet.addModule(generateFilePath('ia', '', 'js/ia-escriba-worklet.js'))
		const node = new AudioWorkletNode(context, 'ia-capture')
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

/** Lets go of the microphone without recording: the Meeting could not start. */
export function release() {
	capture.node.port.close()
	capture.stream.getTracks().forEach((track) => track.stop())
	capture.context.close()
	capture = null
}

/**
 * Records what listen() hears into the Meeting $meeting, titled $title, and keeps the screen
 * awake. At LONGEST_MEETING the Meeting ends as «Terminar reunión» ends it.
 */
export function record(meeting, title) {
	Object.assign(recording, { meeting, title, paused: false, seconds: 0, level: 0, cut: 0, refused: 0 })
	cutter = new Cutter((piece) => {
		recording.cut++
		queue.push({ meeting, ...piece })
		pumping ??= pump().finally(() => {
			pumping = null
		})
	}, async () => {
		try {
			await endMeeting(meeting)
			showInfo('La reunión llegó a 3 horas de grabación y terminó sola.')
		} catch (error) {
			showError(refusal(error) ?? 'La reunión llegó a 3 horas de grabación y no se pudo terminar. Termínala tú.')
		}
	})
	capture.node.port.onmessage = ({ data }) => {
		// What arrives once paused was heard before the pause, after its last Piece was cut.
		if (recording.paused) {
			return
		}
		cutter.push(data)
		recording.seconds = Math.floor((cutter.offset + cutter.length) / RATE)
		recording.level = Math.min(1, Math.max(0, (20 * Math.log10(cutter.loudness) + 60) / 60))
	}
	keepAwake()
}

/**
 * Pauses the recording: the capture stops, the Piece heard so far is cut and sent, and nothing is
 * heard until resume(). The pause is undone when the server refuses it. Answers the Meeting, paused.
 *
 * @throws when the capture cannot stop or the server refuses the pause
 */
export async function pause() {
	await capture.context.suspend()
	recording.paused = true
	recording.level = 0
	cutter.finish()
	try {
		return (await ocsPost(`meetings/${recording.meeting}/pause`)).meeting
	} catch (error) {
		recording.paused = false
		await capture.context.resume()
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
 * @throws when the server refuses the end
 */
export async function endMeeting(meeting) {
	if (recording.meeting === meeting) {
		await finish()
	}
	await ocsPost(`meetings/${meeting}/end`)
}

/** Stops listening, sends the last Piece, and resolves once every Piece cut is uploaded or refused. */
async function finish() {
	capture.node.port.onmessage = null
	release()
	cutter.finish()
	await pumping
	Object.assign(recording, { meeting: null, title: '', paused: false, seconds: 0, level: 0 })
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

/**
 * Uploads the waiting Pieces one at a time, in order. A refusal (a 4xx other than 429) cannot
 * pass by trying again: that Piece is dropped and counted; any other failure is tried again after
 * RETRY seconds.
 */
async function pump() {
	while (queue.length > 0) {
		const piece = queue[0]
		try {
			await axios.put(generateOcsUrl(`/apps/ia/api/v1/meetings/${piece.meeting}/pieces/${piece.sequence}`), piece.wav, {
				params: { offset: piece.offset, duration: piece.duration },
				headers: { 'Content-Type': 'audio/wav' },
			})
			queue.shift()
		} catch (error) {
			const status = error?.response?.status ?? 0
			if (status >= 400 && status < 500 && status !== 429) {
				console.error(`ia: the server refused the Piece ${piece.sequence} (${status})`)
				recording.refused++
				queue.shift()
			} else {
				await new Promise((resolve) => setTimeout(resolve, RETRY * 1000))
			}
		}
	}
}
