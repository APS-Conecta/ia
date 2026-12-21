// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The report of a Review shows the instructions it was asked with (APS-Conecta/ia#171): «Tus
// instrucciones» for a manual one, the origin's own line for an automatic one. The Review's own
// answers are stubbed, so the page needs no Model.

const { expect } = require('@playwright/test')
const { IA, login, ocsAnswer, test } = require('./instance')

/** One Review's report. */
const REVIEW = /\/api\/v1\/reviews\/\d+$/
/** What the person asked to check besides the usual. */
const INSTRUCTIONS = 'Comprueba que tenga fecha de vigencia y responsables.'
/** A done Review with INSTRUCTIONS; the tests set its origin. */
const DONE_REVIEW = { id: 7, fileId: 70, etag: 'etag-de-prueba', name: 'protocolo-instrucciones.txt', state: 'done', step: 1, steps: 1, offHours: false, offHoursWindow: null, error: null, requestedAt: 1_700_000_000, instructions: INSTRUCTIONS, findings: [] }

for (const [origin, line] of [
	['manual', `Tus instrucciones: «${INSTRUCTIONS}»`],
	['flow', `La regla de Flujo pidió revisar además: «${INSTRUCTIONS}»`],
]) {
	test(`the report of a ${origin} Review shows its instructions line`, async ({ page, who }) => {
		await page.route(REVIEW, (route) => route.fulfill(ocsAnswer({ review: { ...DONE_REVIEW, origin } })))
		await login(page, who)
		await page.goto(IA + `#revisiones/${DONE_REVIEW.id}`)
		await expect(page.getByText(line)).toBeVisible()
	})
}
