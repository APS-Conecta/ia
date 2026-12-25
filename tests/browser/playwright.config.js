// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Seam 2 (spec ia#53, Testing Decisions): headless Chromium against the throwaway instance
// (`make instance-up`), a synthetic meeting WAV as the microphone. One worker: every test records
// in real time through the one Speech model.

const { defineConfig } = require('@playwright/test')
const { BASE } = require('./instance')

module.exports = defineConfig({
	testDir: '.',
	// Beside this file, where CI collects a failed test's trace from.
	outputDir: 'test-results',
	globalSetup: './failed-sign-ins.js',
	timeout: 5 * 60_000,
	workers: 1,
	reporter: [['list']],
	use: {
		baseURL: BASE,
		locale: 'es-CL',
		permissions: ['microphone'],
		trace: 'retain-on-failure',
	},
	projects: [{ name: 'chromium', use: { browserName: 'chromium' } }],
})
