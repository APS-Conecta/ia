// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The Acta quality check's run at seam 2 (APS-Conecta/ia#67, make acta-quality): seam 2's
// configuration, with acta-quality.js as its only test and one project per synthetic meeting in
// $ACTA_OUT/key.json, each with that meeting's WAV as Chromium's microphone.

const { defineConfig } = require('@playwright/test')
const fs = require('node:fs')
const path = require('node:path')
const { played } = require('./microphone')
const seam = require('./playwright.config')

/** Where tools/acta-quality/generate.py wrote the meetings and their key. */
const OUT = path.resolve(process.env.ACTA_OUT ?? path.join(__dirname, '..', '..', 'tools', 'acta-quality', 'out'))
const { meetings } = JSON.parse(fs.readFileSync(path.join(OUT, 'key.json'), 'utf8'))

module.exports = defineConfig({
	...seam,
	testMatch: 'acta-quality.js',
	// A whole meeting in real time, then the Model's Acta on the build box's CPU.
	timeout: 60 * 60_000,
	projects: meetings.map((meeting) => ({
		name: meeting.slug,
		metadata: { meeting, out: OUT },
		use: { browserName: 'chromium', ...played(path.join(OUT, `${meeting.slug}.wav`)) },
	})),
})
