// SPDX-License-Identifier: AGPL-3.0-or-later
//
// A Review's report, a Review's findings in «Documentos»' «Revisión» tab, an Edition's Resumen and a
// Reading's summary are marked «Escrito por IA» (APS-Conecta/ia#117, APS-Conecta/ia#124). Each server
// answer is stubbed, so the page shows a finished Review, a watched document and a published Edition
// without asking the Model.

const { expect } = require('@playwright/test')
const { asEditor } = require('./escriba')
const { DOCUMENTS, login, ocsAnswer, test } = require('./instance')

/** One Review's report. */
const REVIEW = /\/api\/v1\/reviews\/\d+$/
/** One watched document, in «Documentos»' sidebar. */
const DOCUMENT = /\/api\/v1\/documents\/\d+$/
/** One Bulletin. */
const BULLETIN = /\/api\/v1\/bulletins\/\d+$/
/** A Bulletin's Editions. */
const EDITIONS = /\/api\/v1\/bulletins\/\d+\/editions$/
/** One Edition. */
const EDITION = /\/api\/v1\/editions\/\d+$/
/** The marking on what the Model writes. */
const MARKING = 'Escrito por IA'
/** What a document's Reading says once it is gone. */
const GONE = 'Su lectura ya no está: el documento cambió o se eliminó después de esta edición.'

/** A manual Review, done, with one finding. */
const DONE_REVIEW = { id: 7, fileId: 70, etag: 'etag-de-prueba', name: 'protocolo-curaciones.txt', state: 'done', step: 1, steps: 1, offHours: false, offHoursWindow: null, error: null, requestedAt: 1_700_000_000, origin: 'manual', instructions: '', findings: [{ kind: 'unclear', where: 'Párrafo 2', quote: 'cada 3 a 5 días', text: 'No dice quién cambia el apósito.', fix: 'Nombra a quien lo cambia.' }] }
/** DONE_REVIEW's document, read, as «Documentos» lists it. */
const WATCHED = { fileId: DONE_REVIEW.fileId, name: DONE_REVIEW.name, folder: 'Protocolos', status: 'read', expires: null, review: { id: DONE_REVIEW.id, findings: DONE_REVIEW.findings.length }, modifiedAt: 1_700_000_000 }
/** A Bulletin, as its Reader gets it. */
const READ_BULLETIN = { id: 5, name: 'Boletín de prueba', role: 'reader', schedule: { kind: 'daily', day: 0 }, editorGroup: { id: 'editores', name: 'Editores de prueba' }, writing: null, due: null, readers: [], sources: [] }
/** A new document with its Reading. */
const READ_DOCUMENT = { fileId: 80, name: 'protocolo-visitas.txt', new: true, status: 'read', summary: 'Texto de la lectura de prueba.', readAt: 1_700_000_000, expires: null }
/** READ_BULLETIN's one Edition, published, with READ_DOCUMENT among the new and changed ones. */
const PUBLISHED_EDITION = { id: 9, date: '2031-03-01', late: false, withdrawn: false, bulletin: { id: READ_BULLETIN.id, name: READ_BULLETIN.name }, resumen: 'Resumen de la edición de prueba.', correctedBy: null, personal: { meetings: [] }, changed: [READ_DOCUMENT], expiring: [], undated: [], unreadable: [] }

/** Opens READ_BULLETIN's page as $who, which shows $edition. */
async function openEdition(page, who, edition = PUBLISHED_EDITION) {
	await page.route(BULLETIN, (route) => route.fulfill(ocsAnswer({ bulletin: READ_BULLETIN })))
	await page.route(EDITIONS, (route) => route.fulfill(ocsAnswer({ editions: [{ id: PUBLISHED_EDITION.id, date: PUBLISHED_EDITION.date, late: false, withdrawn: false }] })))
	await page.route(EDITION, (route) => route.fulfill(ocsAnswer({ edition })))
	await login(page, who, `#boletines/${READ_BULLETIN.id}`)
}

test('a Review\'s report is marked «Escrito por IA»', async ({ page, who }) => {
	await page.route(REVIEW, (route) => route.fulfill(ocsAnswer({ review: DONE_REVIEW })))
	await login(page, who, `#revisiones/${DONE_REVIEW.id}`)

	await expect(page.getByText(DONE_REVIEW.findings[0].text, { exact: true })).toBeVisible()
	await expect(page.getByText(MARKING, { exact: true })).toBeVisible()
})

test('an Edition\'s Resumen is marked «Escrito por IA»', async ({ page, who }) => {
	await openEdition(page, who)

	await expect(page.getByText(PUBLISHED_EDITION.resumen, { exact: true })).toBeVisible()
	await expect(page.getByText(MARKING, { exact: true })).toBeVisible()
})

test('a Reading\'s summary is marked «Escrito por IA»', async ({ page, who }) => {
	await openEdition(page, who)

	await page.getByText(READ_DOCUMENT.name, { exact: true }).click()
	const reading = page.getByRole('dialog', { name: READ_DOCUMENT.name })
	await expect(reading.getByText(READ_DOCUMENT.summary, { exact: true })).toBeVisible()
	await expect(reading.getByText(MARKING, { exact: true })).toBeVisible()
})

/** Opens the dialog of an Edition's document with no summary, read at $readAt. */
async function openUnsummarised(page, who, readAt) {
	await openEdition(page, who, { ...PUBLISHED_EDITION, changed: [{ ...READ_DOCUMENT, summary: null, readAt }] })
	await page.getByText(READ_DOCUMENT.name, { exact: true }).click()
	return page.getByRole('dialog', { name: READ_DOCUMENT.name })
}

test('an empty Reading says the page has no text to read', async ({ page, who }) => {
	const reading = await openUnsummarised(page, who, READ_DOCUMENT.readAt)

	await expect(reading.getByText('Esta página no tiene texto que leer.', { exact: true })).toBeVisible()
	await expect(reading.getByText(GONE, { exact: true })).toHaveCount(0)
	await expect(reading.getByText(MARKING, { exact: true })).toHaveCount(0)
})

test('a Reading that is gone says so', async ({ page, who }) => {
	const reading = await openUnsummarised(page, who, null)

	await expect(reading.getByText(GONE, { exact: true })).toBeVisible()
})

test('a Review\'s findings in «Documentos»\' «Revisión» tab are marked «Escrito por IA»', async ({ page, who }) => {
	await page.route(DOCUMENTS, (route) => route.fulfill(ocsAnswer({ documents: [WATCHED], counts: { all: 1, changed: 0, expiring: 0, findings: 1 } })))
	await page.route(DOCUMENT, (route) => route.fulfill(ocsAnswer({ document: { ...WATCHED, summary: READ_DOCUMENT.summary, readAt: READ_DOCUMENT.readAt, latestReview: DONE_REVIEW, appearsIn: [] } })))
	await asEditor(page)
	await login(page, who, '#documentos/vigilados')

	await page.getByText(WATCHED.name, { exact: true }).click()
	await page.getByRole('tab', { name: 'Revisión' }).click()
	const revision = page.getByRole('tabpanel', { name: 'Revisión' })
	await expect(revision.getByText(DONE_REVIEW.findings[0].text, { exact: true })).toBeVisible()
	await expect(revision.getByText(/^Pedida el /)).toBeVisible()
	await expect(revision.getByText(MARKING, { exact: true })).toBeVisible()
})
