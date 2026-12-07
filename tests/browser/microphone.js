// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Chromium's fake microphone, which it takes at launch: for the spec files (escriba.js) and for the
// projects of the Acta quality check's configuration (acta-quality.config.js).

/** Chromium's launch options with the WAV $file as the microphone, played once, and no prompt to allow it. */
function played(file) {
	return {
		launchOptions: { args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', `--use-file-for-fake-audio-capture=${file}%noloop`] },
	}
}

module.exports = { played }
