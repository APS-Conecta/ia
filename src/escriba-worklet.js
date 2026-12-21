/* global AudioWorkletProcessor, registerProcessor, sampleRate */

// «Escriba Virtual»'s capture, on the audio thread: the microphone's channels mixed to mono and
// brought down to the Speech model's 16 kHz, each output sample the mean of the input samples it
// stands for, times the volume (the parameter `gain`, 0 to 2), posted to the page in batches of 100 ms.
// Its output stays silent.

/** The Speech model's rate, as escriba.js's RATE. */
const RATE = 16_000
/** Samples posted together: 100 ms. */
const BATCH = RATE / 10

class IaCapture extends AudioWorkletProcessor {
	static get parameterDescriptors() {
		return [{ name: 'gain', defaultValue: 1, minValue: 0, maxValue: 2, automationRate: 'k-rate' }]
	}

	constructor() {
		super()
		this.step = sampleRate / RATE
		this.position = 0
		this.sum = 0
		this.count = 0
		this.batch = new Float32Array(BATCH)
		this.filled = 0
	}

	process([channels], _outputs, { gain: [gain] }) {
		const length = channels?.[0]?.length ?? 0
		for (let i = 0; i < length; i++) {
			let mono = 0
			for (const channel of channels) {
				mono += channel[i]
			}
			this.sum += mono / channels.length * gain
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
