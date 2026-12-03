/* global AudioWorkletProcessor, registerProcessor, sampleRate, currentTime */

// «Escriba Virtual»'s capture, on the audio thread: the microphone's channels mixed to mono and
// brought down to the Speech model's 16 kHz, each output sample the mean of the input samples it
// stands for, posted to the page in batches of 100 ms. Its output stays silent.

/** The Speech model's rate, as escriba.js's RATE. */
const RATE = 16_000
/** Samples posted together: 100 ms. */
const BATCH = RATE / 10

class IaCapture extends AudioWorkletProcessor {
	constructor() {
		super()
		this.step = sampleRate / RATE
		this.position = 0
		this.sum = 0
		this.count = 0
		this.batch = new Float32Array(BATCH)
		this.filled = 0
	}

	process([channels]) {
		const length = channels?.[0]?.length ?? 0
		// TEMPORARY probe (ia#61): calls and empty inputs, posted every 0.5 s of context time.
		this.probe ??= { calls: 0, empty: 0, channels: -1, at: 0 }
		this.probe.calls++
		this.probe.empty += length === 0 ? 1 : 0
		this.probe.channels = channels?.length ?? -1
		if (currentTime - this.probe.at >= 0.5) {
			this.port.postMessage({ probe: this.probe })
			this.probe = { calls: 0, empty: 0, channels: -1, at: currentTime }
		}
		for (let i = 0; i < length; i++) {
			let mono = 0
			for (const channel of channels) {
				mono += channel[i]
			}
			this.sum += mono / channels.length
			this.count++
			this.position++
			if (this.position >= this.step) {
				this.batch[this.filled++] = this.sum / this.count
				this.sum = 0
				this.count = 0
				this.position -= this.step
				if (this.filled === BATCH) {
					this.port.postMessage(this.batch)
					this.batch = new Float32Array(BATCH)
					this.filled = 0
				}
			}
		}
		return true
	}
}

registerProcessor('ia-capture', IaCapture)
