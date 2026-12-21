// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Revisar con IA» in Files asks «Qué más revisar (opcional)» before it asks for a manual Review
// (APS-Conecta/ia#171), and the report shows what the person wrote. The Review's own answers are
// stubbed, so the page needs no Model.

const { expect } = require('@playwright/test')
const { BASE, IA, credentials, dav, login, ocsAnswer, test } = require('./instance')

/** The Reviews' route: a Review asked for. */
const REVIEWS = /\/api\/v1\/reviews$/
/** One Review's report. */
const REVIEW = /\/api\/v1\/reviews\/\d+$/
/** The document the person reviews. */
const NAME = 'protocolo-instrucciones.txt'
/** What the person asks to check besides the usual. */
const INSTRUCTIONS = 'Comprueba que tenga fecha de vigencia y responsables.'
/** The Review the stubbed server answers with: manual, done, with INSTRUCTIONS. */
const DONE_REVIEW = { id: 7, fileId: 70, etag: 'etag-de-prueba', name: NAME, state: 'done', step: 1, steps: 1, offHours: false, offHoursWindow: null, error: null, requestedAt: 1_700_000_000, origin: 'manual', instructions: INSTRUCTIONS, findings: [] }

/** What the server says when it refuses the request. */
const REFUSAL = 'Las instrucciones no son válidas.'

test('«Revisar con IA» asks what else to check and the report shows it', async ({ page, who }) => {
	const upload = await fetch(BASE + dav(who, NAME), { method: 'PUT', headers: credentials(who), body: 'Protocolo de prueba.\n' })
	expect(upload.status, `PUT ${NAME}`).toBe(201)
	let asked = null
	let refused = false
	await page.route(REVIEWS, (route) => {
		asked = route.request().postDataJSON()
		if (refused) {
			return route.fulfill({ status: 422, ...ocsAnswer({ message: REFUSAL }) })
		}
		return route.fulfill({ status: 201, ...ocsAnswer({ review: DONE_REVIEW, start: 'now' }) })
	})
	await page.route(REVIEW, (route) => route.fulfill(ocsAnswer({ review: DONE_REVIEW })))

	await login(page, who)
	await page.goto('/apps/files/')
	const row = page.locator(`tr[data-cy-files-list-row-name="${NAME}"]`)
	const openDialog = async () => {
		await row.getByRole('button', { name: 'Acciones' }).click()
		await page.getByRole('menuitem', { name: 'Revisar con IA' }).click()
		return page.getByRole('dialog', { name: 'Revisar con IA' })
	}

	// Cancelling asks for nothing.
	let dialog = await openDialog()
	await dialog.getByRole('button', { name: 'Cancelar' }).click()
	await expect(dialog).toBeHidden()
	expect(asked).toBeNull()

	// A refusal shows its message and stays in Files.
	refused = true
	dialog = await openDialog()
	await dialog.getByRole('textbox', { name: 'Qué más revisar (opcional)' }).fill(INSTRUCTIONS)
	await dialog.getByRole('button', { name: 'Revisar' }).click()
	await expect(page.getByText(REFUSAL)).toBeVisible()
	expect(page.url()).not.toContain('#revisiones/')
	refused = false
	asked = null

	dialog = await openDialog()
	await dialog.getByRole('textbox', { name: 'Qué más revisar (opcional)' }).fill(INSTRUCTIONS)
	await dialog.getByRole('button', { name: 'Revisar' }).click()
	await expect.poll(() => asked).toEqual({ fileId: expect.any(Number), instructions: INSTRUCTIONS })

	await page.goto(IA + `#revisiones/${DONE_REVIEW.id}`)
	await expect(page.getByText(`Tus instrucciones: «${INSTRUCTIONS}»`)).toBeVisible()
})
