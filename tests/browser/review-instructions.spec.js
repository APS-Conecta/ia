// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The report of a Review shows the instructions it was asked with (APS-Conecta/ia#171): «Tus
// instrucciones» for a manual one, the origin's own line for an automatic one. The Review's own
// answers are stubbed, so the page needs no Model. «Revisar con IA» and «Revisar un documento» ask
// what else to check and send it as `instructions`.

const { expect } = require('@playwright/test')
const { BASE, IA, credentials, dav, login, ocsAnswer, test } = require('./instance')

/** The Reviews' route: a Review asked for. */
const REVIEWS = /\/api\/v1\/reviews$/
/** The file the dialog tests ask a Review of. */
const NAME = 'protocolo-instrucciones.txt'
/** What the server says when it refuses the request. */
const REFUSAL = 'Las instrucciones no son válidas.'
/** One Review's report. */
const REVIEW = /\/api\/v1\/reviews\/\d+$/
/** What the person asked to check besides the usual. */
const INSTRUCTIONS = 'Comprueba que tenga fecha de vigencia y responsables.'
/** A done Review with INSTRUCTIONS; the tests set its origin. */
const DONE_REVIEW = { id: 7, fileId: 70, etag: 'etag-de-prueba', name: NAME, state: 'done', step: 1, steps: 1, offHours: false, offHoursWindow: null, error: null, requestedAt: 1_700_000_000, instructions: INSTRUCTIONS, findings: [] }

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

/** Stubs the Reviews' route, records what it is asked and answers with a refusal while `state.refuse` is set. */
async function stubReviews(page) {
	const state = { asked: null, refuse: false }
	await page.route(REVIEWS, (route) => {
		state.asked = route.request().postDataJSON()
		if (state.refuse) {
			return route.fulfill({ status: 422, ...ocsAnswer({ message: REFUSAL }) })
		}
		return route.fulfill({ status: 201, ...ocsAnswer({ review: DONE_REVIEW, start: 'now' }) })
	})
	return state
}

const textbox = (dialog) => dialog.getByRole('textbox', { name: 'Qué más revisar (opcional)' })

test('«Revisar con IA» in Files sends what the person typed, nothing on cancel, and shows a refusal', async ({ page, who }) => {
	const upload = await fetch(BASE + dav(who, NAME), { method: 'PUT', headers: credentials(who), body: 'Protocolo de prueba.\n' })
	expect(upload.status, `PUT ${NAME}`).toBe(201)
	const state = await stubReviews(page)
	await login(page, who)
	await page.goto('/apps/files/')
	const row = page.locator(`tr[data-cy-files-list-row-name="${NAME}"]`)
	const openDialog = async () => {
		await row.getByRole('button', { name: 'Acciones' }).click()
		await page.getByRole('menuitem', { name: 'Revisar con IA' }).click()
		return page.getByRole('dialog', { name: 'Revisar con IA' })
	}

	let dialog = await openDialog()
	await dialog.getByRole('button', { name: 'Cancelar' }).click()
	await expect(dialog).toBeHidden()
	expect(state.asked).toBeNull()

	state.refuse = true
	dialog = await openDialog()
	await textbox(dialog).fill(INSTRUCTIONS)
	await dialog.getByRole('button', { name: 'Revisar' }).click()
	await expect(page.getByText(REFUSAL)).toBeVisible()
	expect(page.url()).toContain('/apps/files')

	state.refuse = false
	dialog = await openDialog()
	await textbox(dialog).fill(INSTRUCTIONS)
	await dialog.getByRole('button', { name: 'Revisar' }).click()
	await expect.poll(() => state.asked).toEqual({ fileId: expect.any(Number), instructions: INSTRUCTIONS })
})

test('«Revisar un documento» sends what the person typed', async ({ page, who }) => {
	const upload = await fetch(BASE + dav(who, NAME), { method: 'PUT', headers: credentials(who), body: 'Protocolo de prueba.\n' })
	expect(upload.status, `PUT ${NAME}`).toBe(201)
	const state = await stubReviews(page)
	await page.route(REVIEW, (route) => route.fulfill(ocsAnswer({ review: DONE_REVIEW })))
	await login(page, who)
	await page.getByRole('button', { name: 'Revisar un documento' }).click()
	const picker = page.getByRole('dialog', { name: 'Revisar un documento' })
	await picker.locator(`tr[data-filename="${NAME}"], [data-cy-files-list-row-name="${NAME}"]`).first().click()
	await picker.getByRole('button', { name: 'Revisar' }).click()
	const dialog = page.getByRole('dialog', { name: 'Revisar con IA' })
	await textbox(dialog).fill(INSTRUCTIONS)
	await dialog.getByRole('button', { name: 'Revisar' }).click()
	await expect.poll(() => state.asked).toEqual({ fileId: expect.any(Number), instructions: INSTRUCTIONS })
})
