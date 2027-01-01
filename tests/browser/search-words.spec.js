// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// What «Buscar en documentos» says of how it searches (APS-Conecta/ia#319): on the start, the documents that wait for the
// night; in a question's turn, that only its words were searched. At a phone's width. The server's numbers and its
// answers are stubbed: what they count, and for whom, is the seam tests' (UpkeepTest, MeaningTest).

const { expect } = require('@playwright/test')
const { go, hold, refused } = require('./escriba')
const { fits, login, ocsAnswer, open, test } = require('./instance')

/** How many documents wait for the night. */
const WAITING = /\/api\/v1\/search\/waiting$/
/** A question, a look at one, the person's topics and one of them. */
const SEARCH = /\/api\/v1\/search$/
const QUESTIONS = /\/api\/v1\/questions\/\d+$/
const TOPICS = /\/api\/v1\/topics$/
const TOPIC = /\/api\/v1\/topics\/\d+$/
/** Longer than the page's 5 seconds between two looks. */
const LOOKED = 15_000

const QUESTION = '¿Cuántos años se conserva la ficha?'
const SOURCE = { quote: 'Cita de prueba.', fileId: 1, position: 0, etag: 'etag-de-prueba', name: 'prueba.txt', folder: '/', place: 'Párrafo 1', scanned: false, date: '2031-03-01', age: null }
/** QUESTION with one source, its answer being written, as looking at it gives it. */
const ASKED = { id: 7, question: QUESTION, searched: QUESTION, passages: [SOURCE], answer: { state: 'working', ahead: null, statements: [], note: null }, folders: null, leftOut: [] }
const WRITTEN = { ...ASKED, answer: { state: 'done', ahead: null, statements: [{ text: 'Quince años.', sources: [1], label: null }], note: null } }

/** The server's answer when $toPrepare documents wait for their vectors and $toRead to be read, or $more than those. */
const waits = (toPrepare, toRead, more = false) => ({ toPrepare: { count: toPrepare, more: more && toPrepare > 0 }, toRead: { count: toRead, more: more && toRead > 0 } })
/** What the start says of the night. */
const night = (page) => page.getByText(/ (esta|de) noche\. /)
const field = (page) => page.getByLabel('¿Qué necesitas saber?')
const turn = (page) => page.getByRole('region', { name: QUESTION, exact: true })
const byWords = (page) => turn(page).getByText('Busqué solo por las palabras que usaste. Prueba con las que usaría el documento.', { exact: true })
/** The answer, once it is written. */
const written = (page) => turn(page).getByText(/Quince años\./)

async function ask(page) {
	await field(page).fill(QUESTION)
	await page.getByRole('button', { name: 'Buscar', exact: true }).click()
}

/** Whether $first ends above where $second starts. */
async function above(first, second) {
	const [top, bottom] = [await first.boundingBox(), await second.boundingBox()]
	return top.y + top.height <= bottom.y
}

/** Waits until the page has drawn what it was just answered. */
function drawn(page) {
	return page.evaluate(() => new Promise((resolve) => {
		requestAnimationFrame(() => requestAnimationFrame(resolve))
	}))
}

test.beforeEach(({ page }) => page.setViewportSize({ width: 390, height: 844 }))

test('the start says how many documents are prepared and how many are read tonight, above «Retoma una pregunta»', async ({ page, who }) => {
	let waiting = waits(0, 0)
	await page.route(TOPICS, (route) => route.fulfill(ocsAnswer({ topics: [{ id: 7, question: QUESTION, followUps: 0, askedAt: 1_790_000_000 }] })))
	await page.route(WAITING, (route) => route.fulfill(ocsAnswer(waiting)))
	await login(page, who)
	for (const [numbers, lines] of [
		[waits(26, 12), ['26 documentos nuevos se preparan esta noche. Hasta mañana, búscalos con las palabras que usan.', '12 documentos se leen esta noche. Hasta mañana, no los encontrarás aquí.']],
		[waits(1, 1), ['1 documento nuevo se prepara esta noche. Hasta mañana, búscalo con las palabras que usa.', '1 documento se lee esta noche. Hasta mañana, no lo encontrarás aquí.']],
		[waits(100, 100, true), ['Más de 100 documentos nuevos se preparan de noche. Mientras tanto, búscalos con las palabras que usan.', 'Más de 100 documentos se leen de noche. Mientras tanto, no los encontrarás aquí.']],
		[waits(100, 0), ['100 documentos nuevos se preparan esta noche. Hasta mañana, búscalos con las palabras que usan.']],
		[waits(0, 2), ['2 documentos se leen esta noche. Hasta mañana, no los encontrarás aquí.']],
	]) {
		waiting = numbers
		await open(page, '#buscar')
		await expect(night(page)).toHaveText(lines)
		await expect(page.getByRole('heading', { name: 'Retoma una pregunta' })).toBeVisible()
		expect(await above(field(page), night(page).first()), 'below the question').toBe(true)
		expect(await above(night(page).last(), page.getByRole('heading', { name: 'Retoma una pregunta' })), 'above the topics').toBe(true)
		expect(await fits(page), lines[0]).toBe(true)
	}
})

test('with all ready the start says nothing of the night', async ({ page, who }) => {
	await login(page, who)
	const [answer] = await Promise.all([page.waitForResponse(WAITING), go(page, '#buscar')])
	expect((await answer.json()).ocs.data, 'the server\'s own answer').toEqual(waits(0, 0))
	await expect(page.getByText('1. Pregunta.', { exact: true })).toBeVisible()
	await drawn(page)
	await expect(night(page)).toHaveCount(0)
})

test('the question does not wait for the numbers, one that comes late is dropped, and nothing is said when they fail', async ({ page, who }) => {
	const late = hold()
	const answers = [
		async (route) => {
			await late.until
			await route.fulfill(ocsAnswer(waits(26, 0)))
		},
		(route) => route.fulfill(ocsAnswer(waits(0, 12))),
		(route) => route.fulfill({ status: 503, json: refused('La búsqueda de la suite no responde.') }),
	]
	await page.route(WAITING, (route) => answers.shift()(route))
	await page.route(SEARCH, (route) => route.fulfill(ocsAnswer({ ...WRITTEN, wordsOnly: false })))
	await login(page, who, '#buscar')
	await ask(page)
	await expect(turn(page)).toBeVisible()
	await page.getByRole('button', { name: 'Nueva pregunta', exact: true }).click()
	await expect(night(page)).toHaveText([/^12 documentos se leen esta noche\./])
	await Promise.all([page.waitForResponse(WAITING), late.release()])
	await drawn(page)
	await expect(night(page)).toHaveText([/^12 documentos se leen esta noche\./])

	const failed = page.waitForResponse(WAITING)
	await open(page, '#buscar')
	expect((await failed).status()).toBe(503)
	await expect(page.getByText('1. Pregunta.', { exact: true })).toBeVisible()
	await drawn(page)
	await expect(night(page)).toHaveCount(0)
	await expect(page.getByText('no responde', { exact: false })).toHaveCount(0)
})

test('a question searched by its words only says so above its sources, and still when its answer is written', async ({ page, who }) => {
	let asked = { ...ASKED, wordsOnly: true }
	await page.route(SEARCH, (route) => route.fulfill(ocsAnswer(asked)))
	await page.route(QUESTIONS, (route) => route.fulfill(ocsAnswer(WRITTEN)))
	await page.route(TOPIC, (route) => route.fulfill(ocsAnswer({ questions: [WRITTEN] })))
	await login(page, who, '#buscar')
	await ask(page)
	await expect(byWords(page)).toBeVisible()
	expect(await above(byWords(page), turn(page).getByText(SOURCE.quote, { exact: true })), 'above the sources').toBe(true)
	expect(await fits(page)).toBe(true)
	await expect(written(page)).toBeVisible({ timeout: LOOKED })
	await expect(byWords(page), 'the look at its answer does not take it away').toBeVisible()

	await test.step('with no source, above «0 resultados»', async () => {
		asked = { ...ASKED, passages: [], answer: { ...ASKED.answer, state: 'none' }, wordsOnly: true }
		await open(page, '#buscar')
		await ask(page)
		await expect(byWords(page)).toBeVisible()
		expect(await above(byWords(page), turn(page).getByText('0 resultados en tus documentos', { exact: true }))).toBe(true)
	})

	await test.step('not when its meaning was searched too, nor when it is opened again', async () => {
		asked = { ...WRITTEN, wordsOnly: false }
		await open(page, '#buscar')
		await ask(page)
		await expect(written(page)).toBeVisible()
		await expect(byWords(page)).toHaveCount(0)
		await go(page, '#buscar/7')
		await expect(written(page)).toBeVisible()
		await expect(byWords(page)).toHaveCount(0)
	})
})
