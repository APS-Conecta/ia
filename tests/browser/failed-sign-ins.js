// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The suite's setup and teardown (playwright.config.js): a run ends with no failed sign-in recorded.
// Nextcloud refuses every sign-in of an address with more than 10 in 30 minutes, and the whole suite
// signs in from one.

const assert = require('node:assert/strict')
const { failedSignIns } = require('./instance')

module.exports = () => {
	const start = Math.floor(Date.now() / 1000)
	return () => assert.deepEqual(failedSignIns(start), [], 'failed sign-ins recorded in this run, each as action|time|account')
}
