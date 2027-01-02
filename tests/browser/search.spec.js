// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Buscar en documentos» (APS-Conecta/ia#211): a person asks, reads each source's quote in its text with «Leer aquí»
// and opens its file, with the mouse and with the keyboard alone at a phone's width. The documents are the person's own,
// read by the instance's reader into its Elasticsearch. The Model writes nothing here: the nightly backup is always near,
// and what an Answer says is stubbed (APS-Conecta/ia#214).

const { expect } = require('@playwright/test')
const { randomBytes } = require('node:crypto')
const { changeAnswer, go, hold, refused, shows } = require('./escriba')
const { fileId, fits, login, notice, occ, ocsAnswer, open, put, removeTeamFolders, SEARCH, sidebar, teamFolders, test, TOPIC, undo } = require('./instance')

/** The answer about who the person is. */
const ME = /\/api\/v1\/me$/
/** The team folders the person can pick. */
const FOLDERS = /\/api\/v1\/search\/folders$/
/** A look at a question. */
const QUESTIONS = /\/api\/v1\/questions\/\d+$/
/** All of the person's topics, and what brings back those erased. */
const TOPICS = /\/api\/v1\/topics$/
const RESTORE = /\/api\/v1\/topics\/restore$/
/** The text around a quote. */
const TEXT = /\/api\/v1\/passages\/\d+\/\d+\?etag=/
/** Nine short articles: the fifth is the one asked for. */
const LAW = Array.from({ length: 9 }, (_, i) => `Artículo ${i + 1}.- ${i === 4 ? 'La ficha clínica se conserva quince años.' : `Norma general ${i + 1}.`}`).join('\n')
const QUOTE = 'Artículo 5.- La ficha clínica se conserva quince años.'
/** A question that shares its words with LAW's fifth article alone. */
const QUESTION = '¿Cuántos años se conserva la ficha?'
const FOLLOW_UP = '¿Y quién puede pedir una copia?'
/** An Answer source as the server gives one, for a stub. */
const SOURCE = { quote: 'Cita de prueba.', fileId: 1, position: 0, etag: 'etag-de-prueba', name: 'prueba.txt', folder: '/', place: 'Párrafo 1', scanned: false, date: '2031-03-01' }

/** A stub's Answer that is still in line, after two others. */
const WAITING = { state: 'waiting', ahead: 2, statements: [] }
/** A question with two Answer sources and $answer, as the server gives it, for a stub; $where says the folders picked and those left out. */
const asked = (answer, passages = [1, 2].map((id) => ({ ...SOURCE, fileId: id, name: `prueba-${id}.txt` })), id = 7, where = {}) => ocsAnswer({ id, question: QUESTION, searched: QUESTION, passages, answer: { ahead: null, ...answer, statements: (answer.statements ?? []).map((one) => ({ label: null, ...one })) }, folders: null, leftOut: [], ...where })
/** Longer than the page's 5 seconds between two looks. */
const LOOKED = 15_000

test.beforeAll(() => occ(['config:app:set', 'ia', 'backup_time', '--type=string', `--value=${new Date().toISOString().slice(11, 16)}`]))
test.afterAll(() => occ(['config:app:delete', 'ia', 'backup_time']))

/** Puts $content at $who's file $name and reads it into the index; its file id. */
async function indexed(who, name, content) {
	await put(who, name, content)
	const id = await fileId(who, name)
	occ(['ia:index', String(id)])
	return id
}

const answer = (page) => page.getByRole('region', { name: 'Respuesta', exact: true })
const field = (page) => page.getByLabel('¿Qué necesitas saber?')
const next = (page) => page.getByLabel('Sigue preguntando sobre este tema')
const failure = (page) => page.getByText('No se pudo buscar. Espera un momento y vuelve a intentarlo.', { exact: true })
const sources = (page) => page.getByRole('region', { name: 'Dónde lo dice' }).getByRole('listitem')
const reads = (page, number) => page.getByRole('button', { name: `Leer aquí: Fuente ${number}`, exact: true })
const opens = (page, number) => page.getByRole('link', { name: `Abrir archivo: Fuente ${number}`, exact: true })

/** Asks $question as a person does, the first of a Topic or, given the $input under its answers, a follow-up. */
async function ask(page, question, input = field(page)) {
	await input.fill(question)
	await page.getByRole('button', { name: 'Buscar', exact: true }).click()
}

/** Asks as ask() does, and waits for the server's own answer: the first question also waits while the Engine loads the embedding model, longer than an expect does. */
async function askServer(page, question, input = field(page)) {
	await Promise.all([page.waitForResponse(SEARCH), ask(page, question, input)])
}

/** The part of the page that holds a question of a topic with its answer. */
const turn = (page, question) => page.getByRole('region', { name: question, exact: true })
/** The person's topics under $heading: a day of «Tus preguntas», or the start's «Retoma una pregunta». */
const topics = (page, heading) => page.getByRole('list', { name: heading, exact: true }).getByRole('listitem')
const erase = (page, question) => page.getByRole('button', { name: `Borrar: ${question}`, exact: true })
/** Where a person without topics is told so. */
const noTopics = (page) => page.getByText('Aquí verás tus preguntas', { exact: true })

/** The team folder at $path as the page names it. */
const named = (path) => path.replace('/', ' / ')
/** The button that says where a question is searched, and opens the list to pick from. */
const where = (page, name = /^Buscar en: /) => page.getByRole('button', { name, exact: true })
/** What is said of the folders left out. */
const leftOut = (page) => page.getByText(/^No se buscó en /)
const seeFolders = (page) => page.getByRole('link', { name: 'Ver carpetas', exact: true })

const startOver = (page) => page.getByRole('button', { name: 'Nueva pregunta', exact: true }).click()

/** Presses Tab until $target has the focus, at most $limit times. */
async function tabTo(page, target, limit = 25) {
	for (let pressed = 0; pressed < limit; pressed++) {
		if (await target.evaluate((element) => element === document.activeElement)) {
			return
		}
		await page.keyboard.press('Tab')
	}
	await expect(target).toBeFocused()
}

/** The texts and controls under $selector that cover one another, as pairs; fails when there are none to look at. */
function covered(page, selector) {
	return page.evaluate((selector) => {
		const parts = [...document.querySelectorAll(selector)].flatMap((root) => [...root.querySelectorAll('a, button, input, label, strong, blockquote, .ia-hint, .nc-chip')])
			.filter((part) => part.getClientRects().length > 0)
		if (parts.length === 0) {
			throw new Error(`nothing to look at under ${selector}`)
		}
		const over = (a, b) => Math.min(a.right, b.right) - Math.max(a.left, b.left) > 1 && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 1
		return parts.flatMap((a, i) => parts.slice(i + 1).filter((b) => !a.contains(b) && !b.contains(a) && over(a.getBoundingClientRect(), b.getBoundingClientRect())).map((b) => `${a.textContent.trim()} / ${b.textContent.trim()}`))
	}, selector)
}

test('a question shows its sources, «Leer aquí» marks the quote in its text and «Abrir archivo» opens the file', async ({ page, who }) => {
	const id = await indexed(who, 'reglamento.txt', LAW)
	const urls = []
	page.on('request', (request) => urls.push(request.url()))
	await login(page, who)

	await test.step('the menu leads to the start, after «Para ti»', async () => {
		const entry = page.getByRole('link', { name: 'Buscar en documentos', exact: true })
		await entry.click()
		expect(await page.getByRole('navigation', { name: 'IA' }).getByRole('link').evaluateAll((links) => links.slice(0, 2).map((link) => link.getAttribute('href')))).toEqual(['#', '#buscar'])
		await expect(page.getByRole('heading', { name: 'Buscar en documentos', level: 2 })).toBeVisible()
		await expect(page.locator('main').getByRole('listitem')).toHaveText([
			/1\. Pregunta\.\s*Con tus palabras\./,
			/2\. Lee la fuente\.\s*Verás la cita exacta\./,
			/3\. Abre el archivo\.\s*Confirma la respuesta\./,
		])
	})

	await test.step('each source says where it is said', async () => {
		await askServer(page, QUESTION)
		await expect(sources(page)).toHaveCount(1)
		await expect(page.getByText('Pulsa Abrir archivo para ver el documento completo.', { exact: true })).toBeVisible()
		const source = sources(page).first()
		for (const text of ['Fuente 1', 'reglamento.txt', QUOTE]) {
			await expect(source.getByText(text, { exact: true })).toBeVisible()
		}
		await expect(source.getByText(/^Artículo 5 · \d{1,2} de [a-z]+ de \d{4}$/)).toBeVisible()
		await expect(source.getByText('Escaneado', { exact: true })).toHaveCount(0)
		await expect(page.getByText('1. Pregunta.', { exact: true })).toHaveCount(0)
		await expect(answer(page).getByText('Lee las fuentes mientras tanto.', { exact: true })).toBeVisible()
		await expect(answer(page).getByRole('status')).toHaveText('En fila')
	})

	await test.step('«Leer aquí» shows the text around the quote, which is marked, and Escape closes it', async () => {
		await reads(page, 1).click()
		const text = sidebar(page, 'reglamento.txt')
		await expect(text.getByRole('mark')).toHaveText(QUOTE)
		await expect(text.getByText(/^Artículo 3\.- Norma general 3\.\s+Artículo 4\.- Norma general 4\.\s+Artículo 5\.- .*años\.\s+Artículo 6\.- Norma general 6\.\s+Artículo 7\.- Norma general 7\.$/)).toBeVisible()
		// From anywhere on the page, not only from inside the panel.
		await next(page).focus()
		await page.keyboard.press('Escape')
		await expect(text).toHaveCount(0)
		await expect(sources(page)).toHaveCount(1)
	})

	await test.step('«Abrir archivo» opens that file, and the question stays', async () => {
		const [file] = await Promise.all([page.context().waitForEvent('page'), opens(page, 1).click()])
		await file.waitForURL(new RegExp(`/apps/files/files/${id}\\?.*openfile=true`))
		await expect(file.getByRole('dialog', { name: 'reglamento.txt' })).toBeVisible({ timeout: 30_000 })
		await file.close()
		await expect(page.getByRole('heading', { name: QUESTION, exact: true })).toBeVisible()
		await expect(sources(page)).toHaveCount(1)
	})
	expect(urls.filter((url) => SEARCH.test(url))).toHaveLength(1)
	expect(urls.filter((url) => /conserva|ficha/i.test(url)), 'no address holds the question or the quote').toEqual([])
})

test('the whole path works with the keyboard alone at 390 px, where nothing overlaps nor scrolls sideways', async ({ page, who }) => {
	const long = 'protocolo_'.repeat(6) + 'urgencia.txt'
	// The quote starts more than a screen down the text around it.
	const above = [3, 4].map((n) => `Artículo ${n}.- ${'Norma general. '.repeat(80)}\n`).join('')
	await indexed(who, long, `${above}${QUOTE} ${'Rige_'.repeat(30)} desde hoy.`)
	await indexed(who, 'otra pauta.txt', 'La ficha se guarda.')
	await page.setViewportSize({ width: 390, height: 844 })
	await login(page, who, '#buscar')
	await expect(field(page)).toBeVisible()
	const neat = async (what) => {
		expect(await fits(page), `${what} fits`).toBe(true)
		expect(await covered(page, 'main'), what).toEqual([])
	}
	await neat('the start')

	await tabTo(page, field(page))
	await page.keyboard.type(QUESTION)
	await Promise.all([page.waitForResponse(SEARCH), page.keyboard.press('Enter')])
	await expect(sources(page)).toHaveCount(2)
	await neat('the sources')

	for (const [number, name] of [[1, long], [2, 'otra pauta.txt']]) {
		await tabTo(page, reads(page, number))
		await page.keyboard.press('Enter')
		await expect(sidebar(page, name).getByRole('heading', { name })).toBeFocused()
		await expect(sidebar(page, name).getByRole('mark')).toBeInViewport()
		expect(await fits(page, 'aside')).toBe(true)
		await page.keyboard.press('Escape')
		await expect(sidebar(page, name)).toHaveCount(0)
		await expect(reads(page, number)).toBeFocused()
	}
	await tabTo(page, opens(page, 2))
	const [file] = await Promise.all([page.context().waitForEvent('page'), page.keyboard.press('Enter')])
	await file.waitForURL(/\/apps\/files\/files\/\d+\?.*openfile=true/)
	await file.close()
})

test('at 1280 px the panel stands beside the sources, and moves from one to another', async ({ page, who }) => {
	await indexed(who, 'reglamento.txt', LAW)
	await indexed(who, 'otra pauta.txt', 'La ficha se guarda.')
	await login(page, who, '#buscar')
	await askServer(page, QUESTION)
	await expect(sources(page)).toHaveCount(2)
	await reads(page, 1).press('Enter')
	await expect(sidebar(page, 'reglamento.txt').getByRole('mark')).toBeVisible()
	expect(await covered(page, 'main')).toEqual([])
	expect(await page.evaluate(() => document.querySelector('main').getBoundingClientRect().right <= document.querySelector('aside').getBoundingClientRect().left + 1), 'the panel is beside the page').toBe(true)

	// With the first one's text open, the second one's takes its place, and its button gets the focus back.
	await reads(page, 2).press('Enter')
	const second = sidebar(page, 'otra pauta.txt')
	await expect(second.getByRole('mark')).toHaveText('La ficha se guarda.')
	await expect(second.getByRole('heading', { name: 'otra pauta.txt' })).toBeFocused()
	await page.keyboard.press('Escape')
	await expect(reads(page, 2)).toBeFocused()

	// Another question closes it.
	await reads(page, 1).click()
	await expect(sidebar(page, 'reglamento.txt').getByRole('mark')).toBeVisible()
	await askServer(page, 'norma', next(page))
	await expect(sidebar(page, 'reglamento.txt')).toHaveCount(0)
})

test('what a document says is shown as text, never as markup', async ({ page, who }) => {
	const html = '<b>Pauta</b> de <img src="x" onerror="window.escaped = true"> vacunación {{ 7 * 7 }}'
	await indexed(who, 'pagina.txt', html)
	await login(page, who, '#buscar')
	await askServer(page, 'vacunación')
	await expect(sources(page).getByText(html, { exact: true })).toBeVisible()
	await reads(page, 1).click()
	await expect(sidebar(page, 'pagina.txt').getByRole('mark')).toHaveText(html)
	await expect(page.locator('main img, aside img')).toHaveCount(0)
	expect(await page.evaluate(() => window.escaped)).toBeUndefined()
})

test('a source read from a scan is marked «Escaneado»', async ({ page, who }) => {
	await page.setContent('<p style="font: 48px sans-serif">El comité aprueba la compra de un ecógrafo portátil.</p>')
	await indexed(who, 'acta.png', await page.screenshot())
	await login(page, who, '#buscar')
	await askServer(page, '¿Aprueba el comité la compra?')
	await expect(sources(page).getByText('Escaneado', { exact: true })).toBeVisible()
})

test('a question with no match, or that the server refuses, says so', async ({ page, who }) => {
	await indexed(who, 'reglamento.txt', LAW)
	await login(page, who, '#buscar')

	await askServer(page, 'xilófono')
	await expect(page.getByText('0 resultados en tus documentos', { exact: true })).toBeVisible()
	for (const [width, height] of [[390, 844], [1366, 768]]) {
		await page.setViewportSize({ width, height })
		await expect(page.getByText('Prueba con otras palabras. Puede que «IA» todavía no haya leído todos los documentos.', { exact: true })).toBeVisible()
		expect(await fits(page), `no result at ${width} px`).toBe(true)
	}
	await expect(sources(page)).toHaveCount(0)

	await startOver(page)
	await askServer(page, ' ')
	await expect(page.getByText('Escribe tu pregunta.', { exact: true })).toBeVisible()

	await page.route(SEARCH, (route) => route.fulfill({ status: 500, body: '' }))
	await ask(page, QUESTION)
	await expect(failure(page)).toBeVisible()
	await page.unroute(SEARCH)
	await askServer(page, QUESTION)
	await expect(sources(page)).toHaveCount(1)
})

test('«Leer aquí» says when the file changed, and when its text does not load', async ({ page, who }) => {
	await indexed(who, 'reglamento.txt', LAW)
	await login(page, who, '#buscar')
	await askServer(page, QUESTION)
	await expect(sources(page)).toHaveCount(1)
	await page.route(TEXT, (route) => route.fulfill({ status: 500, body: '' }))
	await reads(page, 1).click()
	const text = sidebar(page, 'reglamento.txt')
	await expect(text.getByText('No se pudo cargar el texto. Vuelve a intentarlo en un momento.', { exact: true })).toBeVisible()
	await page.keyboard.press('Escape')
	await expect(text).toHaveCount(0)
	await page.unroute(TEXT)

	await put(who, 'reglamento.txt', 'Derogado.')
	await reads(page, 1).click()
	await expect(text.getByText('Este texto cambió o ya no puedes abrirlo. Busca de nuevo.', { exact: true })).toBeVisible()
	await expect(text.getByRole('mark')).toHaveCount(0)
	// The panel goes with its section.
	await go(page, '#')
	await expect(text).toHaveCount(0)
})

test('the page waits with a named spinner, and only the last thing asked shows', async ({ page, who }) => {
	const first = hold()
	const asks = { primera: first.until }
	const named = (question) => [1, 2].map((id) => ({ ...SOURCE, fileId: id, name: `${question}-${id}.txt` }))
	await page.route(SEARCH, async (route) => {
		const { question } = route.request().postDataJSON()
		await asks[question]
		await route.fulfill(asked({ state: 'failed' }, named(question)))
	})
	const slow = hold()
	await page.route(TEXT, async (route) => {
		const id = Number(/passages\/(\d+)/.exec(route.request().url())[1])
		await (id === 1 ? slow.until : null)
		await (id === 1 ? route.fulfill({ status: 404, json: refused('Llegó tarde.') }) : route.fulfill(ocsAnswer({ before: '', quote: `Texto ${id}.`, after: '' })))
	})
	await login(page, who, '#buscar')

	await ask(page, 'primera')
	await expect(page.getByRole('img', { name: 'Buscando', exact: true })).toBeVisible()
	await ask(page, 'segunda')
	await expect(sources(page).getByText('segunda-1.txt', { exact: true })).toBeVisible()
	let late = page.waitForResponse(SEARCH)
	first.release()
	await (await late).finished()
	await expect(sources(page)).toHaveCount(2)
	await expect(sources(page).getByText('segunda-1.txt', { exact: true })).toBeVisible()

	await reads(page, 1).click()
	await expect(page.getByRole('img', { name: 'Cargando el texto', exact: true })).toBeVisible()
	await reads(page, 2).click()
	await expect(page.getByRole('mark')).toHaveText('Texto 2.')
	late = page.waitForResponse(TEXT)
	slow.release()
	await (await late).finished()
	await expect(page.getByRole('mark')).toHaveText('Texto 2.')
	await expect(page.getByText('Llegó tarde.', { exact: true })).toHaveCount(0)

	const failed = hold()
	await page.unroute(SEARCH)
	await page.route(SEARCH, async (route) => {
		const early = route.request().postDataJSON().question === 'tercera'
		await (early ? failed.until : null)
		await route.fulfill(early ? { status: 404, json: refused('Llegó tarde.') } : { status: 500, body: '' })
	})
	await startOver(page)
	await ask(page, 'tercera')
	await expect(page.getByRole('img', { name: 'Buscando', exact: true })).toBeVisible()
	await ask(page, 'cuarta')
	await expect(failure(page)).toBeVisible()
	late = page.waitForResponse(SEARCH)
	failed.release()
	await (await late).finished()
	await expect(failure(page)).toBeVisible()
	await expect(page.getByText('Llegó tarde.', { exact: true })).toHaveCount(0)

	// The first one's look answers once its Topic has left the page: it is not looked at any more.
	const looked = hold()
	const looks = []
	await page.unroute(SEARCH)
	await page.route(SEARCH, (route) => {
		const { question } = route.request().postDataJSON()
		return route.fulfill(asked(WAITING, named(question), question === 'quinta' ? 7 : 8))
	})
	await page.route(QUESTIONS, async (route) => {
		const id = Number(route.request().url().split('/').pop())
		looks.push(id)
		if (id === 7) {
			await looked.until
			return route.fulfill(asked({ ...WAITING, ahead: 9 }, named('quinta')))
		}
		// Two looks, so that one more at the first question would have come.
		const written = looks.filter((one) => one === 8).length > 1
		return route.fulfill(asked(written ? { state: 'done', statements: [{ text: 'Lo último que se preguntó.', sources: [1] }] } : WAITING, named('sexta'), 8))
	})
	const look = page.waitForRequest(QUESTIONS, { timeout: LOOKED })
	await ask(page, 'quinta')
	await look
	await startOver(page)
	await ask(page, 'sexta')
	await expect(sources(page).getByText(/^sexta-[12]\.txt$/)).toHaveCount(2)
	late = page.waitForResponse(/\/questions\/7$/)
	looked.release()
	await (await late).finished()
	await expect(answer(page).getByText('Lo último que se preguntó.', { exact: false })).toBeVisible({ timeout: 2 * LOOKED })
	await expect(sources(page).getByText(/^sexta-[12]\.txt$/)).toHaveCount(2)
	expect(looks.filter((id) => id === 7)).toHaveLength(1)
})

test('the sources show first, the place in line changes, and the answer is written and copied', async ({ page, who, context }) => {
	await context.grantPermissions(['clipboard-read', 'clipboard-write'])
	let now = WAITING
	await page.route(SEARCH, (route) => route.fulfill(asked(now)))
	await page.route(QUESTIONS, (route) => route.fulfill(asked(now)))
	await page.route(TEXT, (route) => route.fulfill(ocsAnswer({ before: '', quote: 'Texto de la fuente.', after: '' })))
	await login(page, who, '#buscar')
	await ask(page, QUESTION)
	await expect(sources(page)).toHaveCount(2)
	const line = answer(page).getByRole('status')
	await expect(line).toHaveText('En fila: 2 antes')
	await reads(page, 1).click()
	await expect(sidebar(page, 'prueba-1.txt')).toBeVisible()
	now = { ...WAITING, ahead: 1 }
	await expect(line).toHaveText('En fila: 1 antes', { timeout: LOOKED })
	now = { state: 'working' }
	await expect(line).toHaveText('Escribiendo…', { timeout: LOOKED })
	await expect(sidebar(page, 'prueba-1.txt'), 'the text a person reads stays open meanwhile').toBeVisible()

	now = { state: 'done', statements: [{ text: 'Se conserva <b>quince</b> años.', sources: [1, 2] }, { text: ' Desde la última atención.', sources: [1] }, { text: '\nLo dice la ley.', sources: [] }] }
	await expect(answer(page).getByText('Escrito por IA', { exact: true })).toBeVisible({ timeout: LOOKED })
	await expect(answer(page).getByText('Verifica la fuente.', { exact: true })).toBeVisible()
	await expect(answer(page).getByText(/Se conserva <b>quince<\/b> años\..*Desde la última atención\..*Lo dice la ley\./s)).toBeVisible()
	await expect(answer(page).getByRole('button')).toHaveText(['Fuente 1', 'Fuente 2', 'Fuente 1', 'Copiar'])
	await expect(answer(page).getByText(/%/)).toHaveCount(0)
	await answer(page).getByRole('button', { name: 'Fuente 2', exact: true }).click()
	await expect(sidebar(page, 'prueba-2.txt').getByRole('mark')).toHaveText('Texto de la fuente.')
	await page.keyboard.press('Escape')

	const copy = answer(page).getByRole('button', { name: 'Copiar', exact: true })
	await copy.click()
	await shows(page, 'Respuesta copiada.')
	expect(await page.evaluate(() => navigator.clipboard.readText())).toBe('Se conserva <b>quince</b> años. Desde la última atención.\nLo dice la ley.')
	await page.evaluate(() => {
		navigator.clipboard.writeText = () => Promise.reject(new Error('not allowed'))
	})
	await copy.click()
	await shows(page, 'Selecciona el texto y cópialo.')
})

test('the answer is one sentence and then its details, each with its label and its sources', async ({ page, who, context }) => {
	await context.grantPermissions(['clipboard-read', 'clipboard-write'])
	const statements = [
		{ text: 'Hasta el día 20 de cada mes.', sources: [1], label: null },
		{ text: 'Se entrega con el pedido del mes siguiente.', sources: [1, 2], label: 'Si llega después' },
		{ text: 'La jefatura puede marcarlo como urgente.', sources: [2], label: 'Excepción' },
		{ text: 'El formulario se pide en la bodega de insumos del centro, en el primer piso.', sources: [1], label: '' },
	]
	const note = { text: 'Vale el documento de 2026. El de 2023 decía «día 25».', sources: [2], label: null }
	let now = asked({ state: 'done', statements, note })
	await page.route(SEARCH, (route) => route.fulfill(now))
	await page.route(TEXT, (route) => route.fulfill(ocsAnswer({ before: '', quote: 'Texto de la fuente.', after: '' })))
	await page.setViewportSize({ width: 320, height: 640 })
	await login(page, who, '#buscar')
	await ask(page, QUESTION)
	const [labels, details] = ['term', 'definition'].map((role) => answer(page).getByRole(role))
	await expect(labels).toHaveText(['Si llega después', 'Excepción'])
	await expect(details).toHaveText([/^Se entrega con el pedido del mes siguiente\.\s*Fuente 1\s*Fuente 2$/, /^La jefatura puede marcarlo como urgente\.\s*Fuente 2$/, /^El formulario se pide en la bodega de insumos del centro, en el primer piso\.\s*Fuente 1$/])
	await expect(answer(page).getByRole('button')).toHaveText(['Fuente 1', 'Fuente 1', 'Fuente 2', 'Fuente 2', 'Fuente 1', 'Fuente 2', 'Copiar'])
	const sentence = answer(page).getByText(statements[0].text, { exact: false })
	const boxes = () => Promise.all([sentence, labels.first(), details.first(), details.last(), answer(page).getByText(note.text, { exact: false })].map((part) => part.boundingBox()))
	const size = (part) => part.evaluate((element) => parseFloat(getComputedStyle(element).fontSize))

	await test.step('at 320 px each label goes above its text', async () => {
		const [first, label, detail, unlabelled, last] = await boxes()
		expect(first.y + first.height).toBeLessThanOrEqual(label.y)
		expect(label.y + label.height).toBeLessThanOrEqual(detail.y)
		expect(detail.y + detail.height).toBeLessThanOrEqual(unlabelled.y)
		expect(unlabelled.y + unlabelled.height).toBeLessThanOrEqual(last.y)
		expect([unlabelled.x, unlabelled.width]).toEqual([label.x, label.width])
		expect(await size(sentence)).toBeGreaterThan(await size(details.first()))
		expect(await fits(page)).toBe(true)
		expect(await covered(page, 'main')).toEqual([])
	})

	await test.step('on a wide page it goes beside it, and a detail without one takes the whole line', async () => {
		await page.setViewportSize({ width: 1366, height: 768 })
		const [, label, detail, unlabelled] = await boxes()
		expect(label.x + label.width).toBeLessThanOrEqual(detail.x)
		expect(detail.y).toBe(label.y)
		expect(unlabelled.x).toBe(label.x)
		expect(unlabelled.x + unlabelled.width).toBeCloseTo(detail.x + detail.width, 0)
	})

	await test.step('each source of a detail is read from it', async () => {
		await details.first().getByRole('button', { name: 'Fuente 2', exact: true }).click()
		await expect(sidebar(page, 'prueba-2.txt').getByRole('mark')).toHaveText('Texto de la fuente.')
		await page.keyboard.press('Escape')
	})

	await test.step('it is copied in the same order', async () => {
		await answer(page).getByRole('button', { name: 'Copiar', exact: true }).click()
		await shows(page, 'Respuesta copiada.')
		expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(`${statements[0].text}\n- Si llega después: ${statements[1].text}\n- Excepción: ${statements[2].text}\n- ${statements[3].text}\n${note.text}`)
	})

	await test.step('one sentence alone is as large as one with details, and several sentences or lines are not', async () => {
		const large = await size(sentence)
		const sizeOf = async (statements) => {
			now = asked({ state: 'done', statements })
			await startOver(page)
			await ask(page, QUESTION)
			const shown = answer(page).getByText(statements.at(-1).text.trim(), { exact: false })
			await expect(shown).toBeVisible()
			await expect(details).toHaveCount(0)
			return size(shown)
		}
		expect(await sizeOf([{ text: 'Abre de lunes a viernes.\nA las 8:30 y a las 14:00.', sources: [1] }])).toBeLessThan(large)
		expect(await sizeOf([{ text: 'Son quince años.', sources: [1] }, { text: ' La pide el titular.', sources: [2] }])).toBeLessThan(large)
		expect(await sizeOf([{ text: 'Hasta el día 20 de cada mes.', sources: [1] }])).toBe(large)
	})
})

test('a source that only the answer names joins the first six when it is written', async ({ page, who }) => {
	const passages = Array.from({ length: 7 }, (_, index) => ({ ...SOURCE, fileId: index + 1, name: `prueba-${index + 1}.txt` }))
	await page.route(SEARCH, (route) => route.fulfill(asked(WAITING, passages.slice(0, 6))))
	await page.route(QUESTIONS, (route) => route.fulfill(asked({ state: 'done', statements: [{ text: 'Se conserva quince años.', sources: [7] }] }, passages)))
	await page.route(TEXT, (route) => route.fulfill(ocsAnswer({ before: '', quote: 'Texto de la fuente.', after: '' })))
	await login(page, who, '#buscar')
	await ask(page, QUESTION)
	await expect(sources(page)).toHaveCount(6)
	await answer(page).getByRole('button', { name: 'Fuente 7', exact: true }).click({ timeout: LOOKED })
	await expect(sidebar(page, 'prueba-7.txt').getByRole('mark')).toHaveText('Texto de la fuente.')
	await expect(sources(page)).toHaveCount(7)
})

test('an older source that says otherwise is told in a note, and the two are marked', async ({ page, who, context }) => {
	await context.grantPermissions(['clipboard-read', 'clipboard-write'])
	const passages = ['newest', 'older', null].map((age, index) => ({ ...SOURCE, fileId: index + 1, name: `prueba-${index + 1}.txt`, age }))
	const statements = [{ text: 'Hasta el día 20.', sources: [1] }]
	const note = { text: 'Vale el documento de 2026. El de 2023 decía «día 25».', sources: [2] }
	let now = asked({ state: 'done', statements, note }, passages)
	await page.route(SEARCH, (route) => route.fulfill(now))
	await page.route(TEXT, (route) => route.fulfill(ocsAnswer({ before: '', quote: 'Texto de la fuente.', after: '' })))
	await page.setViewportSize({ width: 390, height: 844 })
	await login(page, who, '#buscar')
	await ask(page, QUESTION)
	await expect(sources(page)).toHaveCount(3)
	const marks = (number) => sources(page).filter({ hasText: `Fuente ${number}` }).getByText(/^(Más reciente|Anterior)$/)
	await expect(marks(1)).toHaveText(['Más reciente'])
	await expect(marks(2)).toHaveText(['Anterior'])
	await expect(marks(3)).toHaveCount(0)
	const shown = answer(page).getByText(note.text, { exact: false })
	await expect(shown).toBeVisible()
	await expect(answer(page).getByRole('button')).toHaveText(['Fuente 1', 'Fuente 2', 'Copiar'])
	expect(await fits(page)).toBe(true)
	expect(await covered(page, 'main')).toEqual([])
	await answer(page).getByRole('button', { name: 'Fuente 2', exact: true }).click()
	await expect(sidebar(page, 'prueba-2.txt').getByRole('mark')).toHaveText('Texto de la fuente.')
	await page.keyboard.press('Escape')
	await answer(page).getByRole('button', { name: 'Copiar', exact: true }).click()
	await shows(page, 'Respuesta copiada.')
	expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(`Hasta el día 20.\n${note.text}`)

	await test.step('a note is an answer by itself', async () => {
		now = asked({ state: 'done', note }, passages)
		await startOver(page)
		await ask(page, QUESTION)
		await expect(shown).toBeVisible()
		await expect(answer(page).getByText('Revisa las fuentes', { exact: true })).toHaveCount(0)
	})

	await test.step('without one there is no mark', async () => {
		now = asked({ state: 'done', statements, note: null })
		await startOver(page)
		await ask(page, QUESTION)
		await expect(answer(page).getByText('Hasta el día 20.', { exact: false })).toBeVisible()
		await expect(sources(page)).toHaveCount(2)
		await expect(sources(page).getByText(/^(Más reciente|Anterior)$/)).toHaveCount(0)
		await expect(shown).toHaveCount(0)
	})
})

test('an answer that is not there says why, and its sources stay', async ({ page, who }) => {
	let now = { state: 'done' }
	await page.route(SEARCH, (route) => route.fulfill(asked(now)))
	await login(page, who, '#buscar')
	for (const [state, says] of [
		['done', '«IA» no encontró en ellas la respuesta.'],
		['failed', 'No se pudo escribir la respuesta. Lee las fuentes, o pregunta de nuevo más tarde.'],
		['gone', 'Una de sus fuentes cambió o ya no puedes abrirla. Pregunta de nuevo para tener una respuesta.'],
	]) {
		now = { state }
		await ask(page, QUESTION)
		await expect(answer(page).getByText(says, { exact: false })).toBeVisible()
		await expect(sources(page)).toHaveCount(2)
		await expect(answer(page).getByRole('button')).toHaveCount(0)
		await expect(answer(page).getByText('Revisa las fuentes', { exact: true })).toHaveCount(state === 'done' ? 1 : 0)
		await startOver(page)
	}

	await test.step('a look that fails is tried again', async () => {
		now = WAITING
		let fails = true
		await page.route(QUESTIONS, (route) => fails ? route.fulfill({ status: 500, body: '' }) : route.fulfill(asked(now)))
		await ask(page, QUESTION)
		const lost = answer(page).getByText('No se pudo consultar si ya está lista. Se vuelve a intentar.', { exact: true })
		await expect(lost).toBeVisible({ timeout: LOOKED })
		await expect(answer(page).getByRole('status')).toHaveText('En fila: 2 antes')
		fails = false
		await expect(lost).toHaveCount(0, { timeout: LOOKED })
	})

	await test.step('a source that can no longer be opened goes, with the panel that showed it', async () => {
		await reads(page, 1).click()
		await expect(sidebar(page, 'prueba-1.txt')).toBeVisible()
		await page.unroute(QUESTIONS)
		await page.route(QUESTIONS, (route) => route.fulfill(asked({ state: 'gone' }, [])))
		await expect(page.getByText('0 resultados en tus documentos', { exact: true })).toBeVisible({ timeout: LOOKED })
		await expect(sidebar(page, 'prueba-1.txt')).toHaveCount(0)
	})

	await test.step('it goes with the panel too when another one takes its place among the six', async () => {
		const named = (ids) => ids.map((id) => ({ ...SOURCE, fileId: id, name: `prueba-${id}.txt` }))
		let reply = asked(WAITING, named([1, 2, 3, 4, 5, 6]))
		for (const path of [SEARCH, QUESTIONS]) {
			await page.unroute(path)
			await page.route(path, (route) => route.fulfill(reply))
		}
		await startOver(page)
		await ask(page, QUESTION)
		await reads(page, 1).click()
		await expect(sidebar(page, 'prueba-1.txt')).toBeVisible()
		reply = asked({ state: 'gone' }, named([7, 2, 3, 4, 5, 6]))
		await expect(answer(page).getByText('Una de sus fuentes cambió o ya no puedes abrirla.', { exact: false })).toBeVisible({ timeout: LOOKED })
		await expect(sources(page)).toHaveCount(6)
		await expect(sidebar(page, 'prueba-1.txt')).toHaveCount(0)
		await expect(page.locator('.ia-sources__selected')).toHaveCount(0)
	})
})

test('a follow-up stands under its topic, says what was searched and comes into view, and «Nueva pregunta» starts clean', async ({ page, who }) => {
	// Six sources, more than a screen of them.
	await indexed(who, 'reglamento.txt', Array.from({ length: 6 }, (_, i) => `Artículo ${i + 1}.- La ficha se conserva. ${'Norma general. '.repeat(40)}`).join('\n'))
	const searched = page.getByText(/Busqué: /)
	await login(page, who, '#buscar')
	await askServer(page, QUESTION)
	await expect(sources(page)).toHaveCount(6)
	await expect(turn(page, QUESTION)).toBeFocused()
	await expect(page.getByRole('heading', { name: 'Buscar en documentos', level: 2 })).toBeInViewport()
	await expect(searched).toHaveCount(0)

	await askServer(page, FOLLOW_UP, next(page))
	await expect(turn(page, FOLLOW_UP)).toBeFocused()
	await expect(turn(page, FOLLOW_UP).getByText(`Busqué: ${FOLLOW_UP} ${QUESTION}`, { exact: true })).toBeInViewport()
	await expect(turn(page, FOLLOW_UP).getByText('Fuente 1', { exact: true })).toBeInViewport()
	await expect(searched).toHaveCount(1)
	await expect(page.getByRole('heading', { level: 3 })).toHaveText([QUESTION, FOLLOW_UP])
	await expect(next(page)).toHaveValue('')
	expect(await fits(page)).toBe(true)
	expect(await covered(page, 'main')).toEqual([])

	await reads(turn(page, FOLLOW_UP), 2).click()
	await expect(sidebar(page, 'reglamento.txt')).toBeVisible()
	await expect(page.locator('.ia-sources__selected'), 'not the second one of the first question too').toHaveCount(1)

	await startOver(page)
	await expect(field(page)).toBeFocused()
	await expect(field(page)).toHaveValue('')
	await expect(sidebar(page, 'reglamento.txt')).toHaveCount(0)
	await expect(turn(page, QUESTION)).toHaveCount(0)
	await expect(page.getByText('1. Pregunta.', { exact: true })).toBeVisible()
	await askServer(page, FOLLOW_UP)
	await expect(page.getByText('0 resultados en tus documentos', { exact: true })).toBeVisible()
	await expect(searched, 'it has nothing of the topic before').toHaveCount(0)
})

test('each question of a topic waits for its own answer, and what is typed meanwhile stays', async ({ page, who }) => {
	const answers = { 7: WAITING, 8: WAITING }
	const named = (id) => [{ ...SOURCE, name: `fuente-de-${id}.txt` }]
	const lists = { 7: named(7), 8: [...named(8), ...named(8)] }
	let held = Promise.resolve()
	let fails = false
	await page.route(SEARCH, async (route) => {
		const { topic } = route.request().postDataJSON()
		await held
		const id = topic === 7 ? 8 : 7
		await route.fulfill(fails ? { status: 500, body: '' } : asked(WAITING, lists[id], id))
	})
	await page.route(QUESTIONS, (route) => {
		const id = Number(route.request().url().split('/').pop())
		return route.fulfill(asked(answers[id], lists[id], id))
	})
	await page.route(TEXT, (route) => route.fulfill(ocsAnswer({ before: '', quote: 'Texto de la fuente.', after: '' })))
	await login(page, who, '#buscar')
	await ask(page, 'primera')
	await expect(answer(page)).toHaveCount(1)

	await test.step('a follow-up that fails stays written, and the topic stays', async () => {
		fails = true
		await ask(page, 'segunda', next(page))
		await expect(failure(page)).toBeVisible()
		await expect(next(page)).toHaveValue('segunda')
		await expect(answer(page)).toHaveCount(1)
		fails = false
	})

	await test.step('whoever writes the next one meanwhile goes on writing', async () => {
		const slow = hold()
		held = slow.until
		await ask(page, 'segunda', next(page))
		await next(page).fill('tercera')
		slow.release()
		await expect(answer(page)).toHaveCount(2)
		await expect(next(page)).toHaveValue('tercera')
		await expect(next(page)).toBeFocused()
	})

	await test.step('a source that one question loses leaves open the panel on another question\'s source', async () => {
		const of = (id) => sources(page).filter({ hasText: `fuente-de-${id}.txt` })
		await expect(of(8)).toHaveCount(2)
		await reads(of(7), 1).click()
		await expect(sidebar(page, 'fuente-de-7.txt')).toBeVisible()
		lists[8] = named(8)
		await expect(of(8)).toHaveCount(1, { timeout: LOOKED })
		await expect(sidebar(page, 'fuente-de-7.txt')).toBeVisible()
	})

	await test.step('both answers are written', async () => {
		for (const id of [7, 8]) {
			answers[id] = { state: 'done', statements: [{ text: `Lo que dice la respuesta ${id}.`, sources: [1] }] }
		}
		await expect(answer(page).getByText(/Lo que dice la respuesta [78]\./)).toHaveText([/respuesta 7/, /respuesta 8/], { timeout: LOOKED })
	})

	await test.step('a follow-up still searched when a new question starts is dropped', async () => {
		const slow = hold()
		held = slow.until
		await ask(page, 'tercera', next(page))
		await startOver(page)
		const late = page.waitForResponse(SEARCH)
		slow.release()
		await (await late).finished()
		await expect(page.getByText('1. Pregunta.', { exact: true })).toBeVisible()
		await expect(answer(page)).toHaveCount(0)
	})
})

test('«Ir a la respuesta» leads to it on a phone, and on a wide screen it stands beside the sources', async ({ page, who }) => {
	const long = Array.from({ length: 6 }, (_, id) => ({ ...SOURCE, fileId: id, quote: 'Cita de prueba. '.repeat(40) }))
	await page.route(SEARCH, (route) => route.fulfill(asked({ state: 'done', statements: [{ text: 'Quince años.', sources: [1] }] }, long)))
	const go = page.getByRole('button', { name: 'Ir a la respuesta', exact: true })
	const title = answer(page).getByRole('heading', { name: 'Respuesta' })
	await page.setViewportSize({ width: 390, height: 844 })
	await login(page, who, '#buscar')
	await ask(page, QUESTION)
	await expect(sources(page)).toHaveCount(6)
	await expect(title).not.toBeInViewport()
	expect(await fits(page)).toBe(true)
	expect(await covered(page, 'main')).toEqual([])
	await go.press('Enter')
	await expect(title).toBeInViewport()
	await expect(answer(page)).toBeFocused()

	await page.setViewportSize({ width: 1366, height: 768 })
	await expect(go).toBeHidden()
	// Both in one look: the menu opens on the wide screen meanwhile, and the page scrolls with it.
	await expect.poll(() => page.getByRole('region', { name: 'Dónde lo dice' }).or(answer(page)).evaluateAll((parts) => {
		const [left, right] = parts.map((part) => part.getBoundingClientRect())
		return { beside: left.right <= right.left, lower: right.top - left.top }
	})).toEqual({ beside: true, lower: 0 })
})

test('the menu has no «Buscar en documentos» where the suite lacks its reader or Elasticsearch', async ({ page, who }) => {
	await changeAnswer(page, ME, (data) => ({ ...data, search: false, editorGroups: [{ id: 'editores', name: 'Editores' }] }))
	await login(page, who)
	// «Documentos» comes from the same answer.
	await expect(page.getByRole('link', { name: 'Documentos', exact: true })).toBeVisible()
	await expect(page.locator('a[href="#buscar"]')).toHaveCount(0)
	await page.unroute(ME)
	await open(page)
	await expect(page.locator('a[href="#buscar"]')).toBeVisible()
})

test('«Tus preguntas» opens each topic whole and erases it, and «Deshacer» brings back one or all of them', async ({ page, who }) => {
	await indexed(who, 'reglamento.txt', LAW)
	await login(page, who, '#buscar')
	await askServer(page, QUESTION)
	await expect(sources(page)).toHaveCount(1)
	await askServer(page, FOLLOW_UP, next(page))
	await expect(turn(page, FOLLOW_UP)).toBeFocused()
	for (const question of ['xilófono', 'marimba', 'celesta']) {
		await startOver(page)
		await askServer(page, question)
		await expect(turn(page, question)).toBeVisible()
	}

	await test.step('the start offers the latest three', async () => {
		await startOver(page)
		await expect(topics(page, 'Retoma una pregunta')).toHaveText([/^celesta\s*Hoy$/, /^marimba\s*Hoy$/, /^xilófono\s*Hoy$/])
		await topics(page, 'Retoma una pregunta').getByRole('link', { name: 'marimba' }).click()
		await expect(turn(page, 'marimba')).toBeFocused()
		await expect(topics(page, 'Retoma una pregunta')).toHaveCount(0)
	})

	const all = [/^celesta$/, /^marimba$/, /^xilófono$/, new RegExp(`^${QUESTION.replace('?', '\\?')}\\s*Y 1 más\\s*$`)]
	await test.step('the menu leads to all of them, under «Buscar en documentos»', async () => {
		await page.getByRole('navigation', { name: 'IA' }).getByRole('link', { name: 'Tus preguntas', exact: true }).click()
		await expect(page.getByRole('heading', { name: 'Tus preguntas', level: 2 })).toBeVisible()
		expect(await page.getByRole('navigation', { name: 'IA' }).getByRole('link').evaluateAll((links) => links.slice(1, 3).map((link) => link.getAttribute('href')))).toEqual(['#buscar', '#buscar/preguntas'])
		await expect(page.getByText('Son privadas y se borran a los 90 días.', { exact: false })).toBeVisible()
		await expect(topics(page, 'Hoy')).toHaveText(all)
	})

	await test.step('one is erased and brought back', async () => {
		await erase(page, 'marimba').click()
		await expect(notice(page, 'Pregunta borrada.')).toBeVisible()
		await expect(topics(page, 'Hoy')).toHaveText(all.toSpliced(1, 1))
		await undo(page).click()
		await expect(topics(page, 'Hoy')).toHaveText(all)
	})

	await test.step('so are all of them', async () => {
		await page.getByRole('button', { name: 'Borrar todas', exact: true }).click()
		await expect(notice(page, 'Preguntas borradas.')).toBeVisible()
		await expect(noTopics(page)).toBeVisible()
		await expect(page.getByRole('button', { name: 'Borrar todas', exact: true })).toHaveCount(0)
		await undo(page).click()
		await expect(topics(page, 'Hoy')).toHaveText(all)
	})

	await test.step('one that is not brought back stays erased', async () => {
		await erase(page, 'celesta').click()
		await expect(notice(page, 'Pregunta borrada.')).toBeVisible()
		await expect(notice(page, 'Pregunta borrada.')).toBeHidden({ timeout: 15_000 })
		await open(page, '#buscar/preguntas')
		await expect(topics(page, 'Hoy')).toHaveText(all.slice(1))
	})

	await test.step('a topic opens whole, and goes on', async () => {
		await topics(page, 'Hoy').getByRole('link', { name: QUESTION }).click()
		await expect(page).toHaveURL(/#buscar\/\d+$/)
		await expect(turn(page, QUESTION)).toBeFocused()
		await expect(page.getByRole('heading', { level: 3 })).toHaveText([QUESTION, FOLLOW_UP])
		await expect(turn(page, QUESTION).getByText(QUOTE, { exact: true })).toBeVisible()
		await askServer(page, '¿Y desde cuándo?', next(page))
		await expect(turn(page, '¿Y desde cuándo?').getByText(`Busqué: ¿Y desde cuándo? ${QUESTION}`, { exact: true })).toBeVisible()
		await startOver(page)
		await expect(page).toHaveURL(/#buscar$/)
		await expect(field(page)).toBeFocused()
		await expect(turn(page, QUESTION)).toHaveCount(0)
		await expect(topics(page, 'Retoma una pregunta').first()).toHaveText(new RegExp(`^${QUESTION.replace('?', '\\?')}\\s*Hoy$`))
	})
})

test('«Tus preguntas» groups them by day and works with the keyboard alone at 390 px, where nothing overlaps', async ({ page, who }) => {
	const daysAgo = (days) => new Date(new Date().setHours(12, 0, 0, 0) - days * 86_400_000).getTime() / 1000
	const long = 'protocolo_'.repeat(20)
	let left = [
		{ id: 4, question: 'de hoy', followUps: 0, askedAt: daysAgo(0) },
		{ id: 3, question: long, followUps: 2, askedAt: daysAgo(1) },
		{ id: 2, question: 'también de ayer', followUps: 0, askedAt: daysAgo(1) },
		{ id: 1, question: 'antigua', followUps: 0, askedAt: new Date(2026, 2, 1, 12).getTime() / 1000 },
	]
	await page.route(TOPICS, (route) => route.fulfill(ocsAnswer({ topics: left })))
	await page.route(TOPIC, (route) => {
		const id = Number(route.request().url().split('/').pop())
		left = left.filter((topic) => topic.id !== id)
		return route.fulfill(ocsAnswer({ erased: [id] }))
	})
	await page.setViewportSize({ width: 390, height: 844 })
	await login(page, who, '#buscar')
	await expect(topics(page, 'Retoma una pregunta')).toHaveCount(3)
	expect(await fits(page), 'the start fits').toBe(true)
	expect(await covered(page, 'main'), 'the start').toEqual([])

	await go(page, '#buscar/preguntas')
	await expect(page.getByRole('heading', { level: 3 })).toHaveText(['Hoy', 'Ayer', '1 de marzo de 2026'])
	await expect(topics(page, 'Ayer')).toHaveCount(2)
	expect(await fits(page), 'the list fits').toBe(true)
	expect(await covered(page, 'main'), 'the list').toEqual([])

	await tabTo(page, erase(page, 'de hoy'))
	await page.keyboard.press('Enter')
	await expect(topics(page, 'Hoy')).toHaveCount(0)
	await expect(page.getByRole('heading', { name: 'Tus preguntas', level: 2 }), 'the focus is not lost with the button').toBeFocused()
	await expect(undo(page)).toBeInViewport({ ratio: 1 })
})

test('what the server refuses about the topics is said, and the list shows what is left', async ({ page, who }) => {
	const refuse = (message = null) => (route) => route.fulfill(message === null ? { status: 500, body: '' } : { status: 404, json: refused(message) })
	const gone = 'Esta pregunta ya no está. Pregunta de nuevo.'
	await page.route(TOPICS, refuse())
	await login(page, who, '#buscar')
	await expect(page.getByText('1. Pregunta.', { exact: true })).toBeVisible()
	await expect(page.getByRole('heading', { name: 'Retoma una pregunta' })).toHaveCount(0)
	await go(page, '#buscar/preguntas')
	await expect(page.getByText('No se pudieron cargar tus preguntas. Vuelve a intentarlo en un momento.', { exact: true })).toBeVisible()
	await expect(noTopics(page)).toHaveCount(0)
	await page.unroute(TOPICS)

	await open(page, '#buscar/preguntas')
	await expect(noTopics(page)).toBeVisible()
	await page.getByRole('link', { name: 'Hacer una pregunta', exact: true }).click()
	await askServer(page, 'xilófono')
	await expect(turn(page, 'xilófono')).toBeVisible()
	await go(page, '#buscar/preguntas')
	await expect(topics(page, 'Hoy')).toHaveCount(1)

	for (const [answer, says] of [[refuse(), 'No se pudo borrar. Vuelve a intentarlo en un momento.'], [refuse(gone), gone]]) {
		await page.route(TOPIC, answer)
		await erase(page, 'xilófono').click()
		await shows(page, says)
		await expect(topics(page, 'Hoy')).toHaveCount(1)
		await expect(undo(page)).toHaveCount(0)
		await page.unroute(TOPIC)
	}

	for (const [answer, says] of [[refuse(), 'No se pudo abrir tu pregunta. Vuelve a intentarlo en un momento.'], [refuse(gone), gone]]) {
		await page.route(TOPIC, answer)
		await topics(page, 'Hoy').getByRole('link').click()
		await expect(page.locator('main').getByText(says, { exact: true })).toBeVisible()
		await expect(field(page), 'another one can be asked').toBeVisible()
		await page.unroute(TOPIC)
		await go(page, '#buscar/preguntas')
	}

	// Two topics asked for one after the other: only the last one shows.
	const slow = hold()
	await page.route(TOPIC, async (route) => {
		const late = route.request().url().endsWith('/7')
		await (late ? slow.until : null)
		const { json } = asked({ state: 'done' })
		await route.fulfill(ocsAnswer({ questions: [{ ...json.ocs.data, question: late ? 'la primera' : 'la segunda' }] }))
	})
	await go(page, '#buscar/7')
	await expect(page.getByRole('img', { name: 'Abriendo tu pregunta', exact: true })).toBeVisible()
	await expect(field(page)).toHaveCount(0)
	await go(page, '#buscar/8')
	await expect(turn(page, 'la segunda')).toBeVisible()
	const late = page.waitForResponse(/\/topics\/7$/)
	slow.release()
	await (await late).finished()
	await expect(turn(page, 'la segunda')).toBeVisible()
	await expect(turn(page, 'la primera')).toHaveCount(0)
	await page.unroute(TOPIC)

	await go(page, '#buscar/preguntas')
	await page.route(RESTORE, refuse())
	await erase(page, 'xilófono').click()
	await undo(page).click()
	await shows(page, 'No se pudo deshacer.')
	await expect(noTopics(page)).toBeVisible()
})

test('a person picks a folder for a question, its follow-up keeps it, and the page says which one was left out', async ({ page, who }) => {
	const suffix = randomBytes(3).toString('hex')
	const group = `equipo-${suffix}`
	const [some, farmacia, direccion] = ['SOME', 'Farmacia', 'Dirección'].map((name) => `Unidades/${name} ${suffix}`)
	const folders = teamFolders(who, group, [some, farmacia, direccion])
	occ(['config:app:set', 'ia', 'protected_folders', '--type=array', `--value=${JSON.stringify([direccion])}`])
	const says = `No se buscó en ${named(direccion)}: está protegida.`
	try {
		await indexed(who, `${farmacia}/reglamento de farmacia.txt`, LAW)
		await indexed(who, `${some}/reglamento de some.txt`, LAW)
		await indexed(who, 'reglamento propio.txt', LAW)
		await login(page, who, '#buscar')

		await test.step('it starts with all that is theirs', async () => {
			await expect(where(page)).toHaveText('Buscar en: todas mis carpetas')
			await expect(where(page)).toHaveAttribute('aria-expanded', 'false')
			await expect(page.getByRole('checkbox')).toHaveCount(0)
			await askServer(page, QUESTION)
			await expect(sources(page)).toHaveCount(3)
			await expect(leftOut(page)).toHaveText(says)
			await expect(seeFolders(page), 'only for those who administer «IA»').toHaveCount(0)
			await expect(where(page), 'a topic keeps its folders').toHaveCount(0)
			await expect(page.getByText(/^Buscar en: /)).toHaveCount(0)
		})

		await test.step('with one picked, the others are not searched', async () => {
			await startOver(page)
			await where(page).click()
			await expect(where(page)).toHaveAttribute('aria-expanded', 'true')
			const list = page.getByRole('group', { name: 'Carpetas en las que buscar', exact: true })
			await expect(list.getByRole('checkbox')).toHaveCount(2)
			await list.getByText(named(farmacia), { exact: true }).click()
			await expect(list.getByRole('checkbox', { name: named(farmacia), exact: true })).toBeChecked()
			await expect(where(page)).toHaveText('Buscar en: 1 carpeta')
			await askServer(page, QUESTION)
			await expect(sources(page)).toHaveCount(1)
			await expect(sources(page).getByText('reglamento de farmacia.txt', { exact: true })).toBeVisible()
			await expect(leftOut(page)).toHaveText(says)
		})

		await test.step('a follow-up says its topic\'s folder and searches there', async () => {
			await expect(page.getByText(`Buscar en: ${named(farmacia)}`, { exact: true })).toBeVisible()
			await askServer(page, FOLLOW_UP, next(page))
			await expect(turn(page, FOLLOW_UP)).toBeFocused()
			await expect(sources(turn(page, FOLLOW_UP))).toHaveCount(1)
		})

		await test.step('«Nueva pregunta» starts with all again, and 0 results say it too', async () => {
			await startOver(page)
			await expect(where(page)).toHaveText('Buscar en: todas mis carpetas')
			await askServer(page, 'xilófono')
			await expect(page.getByText('0 resultados en tus documentos', { exact: true })).toBeVisible()
			await expect(leftOut(page)).toHaveText(says)
		})
	} finally {
		occ(['config:app:delete', 'ia', 'protected_folders'])
		removeTeamFolders(group, folders)
	}
})

test('the folders are picked with the keyboard alone at 320 px, where nothing overlaps nor scrolls sideways', async ({ page, admin }) => {
	const long = `Unidades/${'esterilización_'.repeat(5)}central`
	const folders = [{ id: 11, path: long }, { id: 12, path: 'Protocolos' }]
	let reply = asked({ state: 'failed' }, undefined, 7, { folders: [long, 'Protocolos'], leftOut: ['Unidades/Dirección', long] })
	const sent = []
	await page.route(FOLDERS, (route) => route.fulfill(ocsAnswer({ folders })))
	await page.route(SEARCH, (route) => {
		sent.push(route.request().postDataJSON().folders)
		return route.fulfill(reply)
	})
	await page.setViewportSize({ width: 320, height: 640 })
	await login(page, admin, '#buscar')
	const neat = async (what) => {
		expect(await fits(page), `${what} fits`).toBe(true)
		expect(await covered(page, 'main'), what).toEqual([])
	}
	const box = (path) => page.getByRole('checkbox', { name: named(path), exact: true })

	await test.step('they are ticked and unticked with the space bar', async () => {
		await tabTo(page, where(page))
		await page.keyboard.press('Enter')
		await expect(where(page)).toHaveAttribute('aria-expanded', 'true')
		await expect(page.getByText('Si no eliges ninguna, busco en todas, en tus archivos y en lo que comparten contigo.', { exact: true })).toBeVisible()
		for (const [path, says] of [[long, '1 carpeta'], ['Protocolos', '2 carpetas']]) {
			await tabTo(page, box(path))
			await page.keyboard.press('Space')
			await expect(box(path)).toBeChecked()
			await expect(where(page)).toHaveText(`Buscar en: ${says}`)
		}
		await neat('the list')
	})

	await test.step('they are sent, and the page says those left out and where they are changed', async () => {
		await ask(page, QUESTION)
		await expect(sources(page)).toHaveCount(2)
		expect(sent).toEqual([[11, 12]])
		await expect(leftOut(page)).toHaveText(`No se buscó en Unidades / Dirección ni ${named(long)}: están protegidas.`)
		await expect(page.getByText(`Buscar en: ${named(long)}, Protocolos`, { exact: true })).toBeVisible()
		await neat('the sources')
	})

	await test.step('with none of them left, the topic says so', async () => {
		reply = asked({ state: 'none' }, [], 8, { folders: [] })
		await ask(page, FOLLOW_UP, next(page))
		await expect(page.getByText('Ya no puedo buscar en las carpetas que elegiste.', { exact: true })).toBeVisible()
		await neat('no result')
	})

	await test.step('«Ver carpetas» leads whoever administers «IA» to them', async () => {
		await expect(seeFolders(page)).toHaveCount(1)
		await seeFolders(page).press('Enter')
		await expect(page.getByRole('heading', { name: 'Carpetas', exact: true })).toBeVisible()
	})

	await test.step('unticked, it is all again; and what the server refuses is said', async () => {
		await go(page, '#buscar')
		await where(page).click()
		await box('Protocolos').press('Space')
		await expect(where(page)).toHaveText('Buscar en: 1 carpeta')
		await box('Protocolos').press('Space')
		await expect(where(page)).toHaveText('Buscar en: todas mis carpetas')
		reply = { status: 404, json: refused('No encontramos esa carpeta, o ya no puedes abrirla.') }
		await ask(page, QUESTION)
		await expect(page.getByText('No encontramos esa carpeta, o ya no puedes abrirla.', { exact: true })).toBeVisible()
		expect(sent.at(-1)).toBeNull()
	})
})

test('without a folder to pick, or when they do not load, a question is searched in all, with no button', async ({ page, who }) => {
	await page.route(SEARCH, (route) => route.fulfill(asked({ state: 'failed' })))
	for (const reply of [ocsAnswer({ folders: [] }), { status: 500, body: '' }]) {
		await page.route(FOLDERS, (route) => route.fulfill(reply))
		const answered = page.waitForResponse(FOLDERS)
		await (page.url() === 'about:blank' ? login(page, who, '#buscar') : open(page, '#buscar'))
		await (await answered).finished()
		await expect(where(page)).toHaveCount(0)
		await ask(page, QUESTION)
		await expect(sources(page)).toHaveCount(2)
		await expect(leftOut(page)).toHaveCount(0)
		await page.unroute(FOLDERS)
	}
})
