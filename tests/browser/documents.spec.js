// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Documentos» (APS-Conecta/ia#322): how many documents of each type the team folders a person can open have, the list
// behind each number, its filters and its address, at a phone's width and with the keyboard alone; for whoever administers
// «IA», the correction of a type (APS-Conecta/ia#323); the list as an Excel file (APS-Conecta/ia#324); and, for an Editor, the documents their groups watch. The first test reads real documents in real team folders; what takes many documents,
// or an answer out of the instance's control, is stubbed.

const { expect } = require('@playwright/test')
const { randomBytes } = require('node:crypto')
const { readFileSync } = require('node:fs')
const { asEditor, changeAnswer, go, hold, refused, select } = require('./escriba')
const { covered, DOCUMENTS, fileId, fits, indexed, login, notice, occ, ocsAnswer, open, put, removeTeamFolders, saved, sidebar, tabTo, teamFolders, test, undo } = require('./instance')

/** The Document list, whatever its filters. */
const LIST = /\/api\/v1\/document-list$/
/** The list as an Excel file. */
const EXCEL = /\/api\/v1\/document-list\/file$/
/** The correction of a document's type. */
const CORRECTION = /\/api\/v1\/admin\/document-list\/(\d+)$/
const CORRECTED = 'Tipo corregido. «IA» lo respeta desde ahora.'
const TYPES = { acta: 'Actas', protocolo: 'Protocolos', instructivo: 'Instructivos y guías', informe: 'Informes', resolucion: 'Resoluciones y oficios', otro: 'Otros' }
const UPDATED = 'La lista se actualiza cada noche. Reúne las carpetas de equipo que puedes abrir, sin archivos personales.'
/** A name of 69 characters without a space. */
const LONG = 'protocolo_'.repeat(6) + 'urgencia.txt'

const types = (page) => page.getByRole('group', { name: 'Tipo de documento', exact: true }).getByRole('button')
const type = (page, label) => types(page).filter({ hasText: label })
const rows = (page) => page.getByRole('table').getByRole('row').filter({ has: page.getByRole('link') })
const links = (page) => page.getByRole('table').getByRole('link')
const name = (page) => page.getByLabel('Nombre', { exact: true })
const excel = (page) => page.getByRole('button', { name: 'Descargar Excel', exact: true })
/** What a screen reader hears of the list. */
const heard = (page) => page.locator('main').getByRole('status')
/** «Todos» or «De tus boletines y acciones», for an Editor. */
const choice = (page) => page.getByRole('group', { name: 'Qué documentos ver', exact: true })
const WATCHED = 'De tus boletines y acciones'
/** The choice of the type of the document $name, and all of them. */
const typeOf = (page, name) => page.getByRole('combobox', { name: `Tipo de ${name}`, exact: true })
const typesOf = (page) => page.getByRole('combobox', { name: /^Tipo de / })

/** Does $act and waits for the list that the server answers it with; the filters it was asked for. */
async function asking(page, act) {
	const [response] = await Promise.all([page.waitForResponse(LIST), act()])
	await response.finished()
	return response.request().postDataJSON()
}

/** Picks $option in the filter $label. */
async function choose(page, label, option) {
	await page.getByLabel(label, { exact: true }).click()
	await page.getByRole('option', { name: option, exact: true }).click()
}

/** Corrects the type of the document $name to $label, and waits for the list after it; what was saved. */
async function correct(page, name, label) {
	await typeOf(page, name).click()
	const save = saved(page, CORRECTION)
	await asking(page, () => page.getByRole('option').filter({ hasText: label }).click())
	return save
}

/** A document of the list as the server gives one, for a stub. */
const listed = (id, name = `Acta ${id}.txt`) => ({ fileId: id, name, folder: '/Unidades/SOME', type: 'acta', corrected: false, team: { id: 11, name: 'SOME' }, date: '2026-04-15' })
/** A part of the list as the server gives it, for a stub: $documents of $count, all of them actas. */
const part = (documents, count = documents.length, leftOut = []) => ocsAnswer({ count, ofAnyType: count, types: { acta: count, protocolo: 0, instructivo: 0, informe: 0, resolucion: 0, otro: 0 }, teams: [{ id: 11, name: 'SOME', count }], years: [{ year: 2026, count }], documents, leftOut })

/** Has the page's person administer «IA» over a stub of $documents, whose types can be corrected; what it is asked, in order. */
async function correctable(page, documents) {
	const corrected = new Map()
	const asked = []
	await changeAnswer(page, /\/api\/v1\/me$/, (data) => ({ ...data, admin: true }))
	await page.route(LIST, (route) => {
		const { type, offset } = route.request().postDataJSON()
		asked.push(`from ${offset}`)
		const kept = documents.map((one) => ({ ...one, type: corrected.get(one.fileId) ?? one.type, corrected: corrected.has(one.fileId) }))
			.filter((one) => type === null || one.type === type)
		return route.fulfill(part(kept.slice(offset, offset + 50), kept.length))
	})
	await page.route(CORRECTION, (route) => {
		const id = Number(CORRECTION.exec(route.request().url())[1])
		const { type } = route.request().postDataJSON()
		asked.push(`${id} ${type}`)
		const before = corrected.get(id) ?? null
		if (type === null) {
			corrected.delete(id)
		} else {
			corrected.set(id, type)
		}
		return route.fulfill(ocsAnswer({ before }))
	})
	return asked
}

test('each number leads to its list, the three filters narrow both, and the address says all of them but the name', async ({ page, who }) => {
	const suffix = randomBytes(3).toString('hex')
	const group = `equipo-${suffix}`
	const [some, farmacia, direccion] = ['SOME', 'Farmacia', 'Dirección'].map((team) => `${team} ${suffix}`)
	const folders = teamFolders(who, group, [some, farmacia, direccion].map((team) => `Unidades/${team}`))
	occ(['config:app:set', 'ia', 'protected_folders', '--type=array', `--value=${JSON.stringify([`Unidades/${direccion}`])}`])
	const urls = []
	page.on('request', (request) => urls.push(request.url()))
	const counts = (...numbers) => expect(types(page)).toHaveText(['Todos', ...Object.values(TYPES)].map((label, i) => new RegExp(`^${numbers[i] ?? 0}\\s*${label}$`)))
	try {
		await indexed(who, `Unidades/${some}/Acta de reunión.txt`, 'Fecha: 12-11-2025')
		await indexed(who, `Unidades/${some}/Protocolo de caídas.txt`, 'Fecha: 10-05-2024')
		await indexed(who, `Unidades/${farmacia}/Acta de bodega.txt`, 'Fecha: 09-02-2024')
		await put(who, `Unidades/${direccion}/Acta reservada.txt`, 'Fecha: 01-12-2025')
		await indexed(who, 'Acta personal.txt', 'Fecha: 01-12-2025')
		await login(page, who)

		await test.step('the menu leads there, in its main part', async () => {
			// «Buscar en documentos» comes with the answer about who the person is.
			await expect(page.locator('a[href="#buscar"]')).toBeVisible()
			expect(await page.getByRole('navigation', { name: 'IA' }).getByRole('link').evaluateAll((links) => links.slice(1, 5).map((link) => link.getAttribute('href')))).toEqual(['#buscar', '#buscar/preguntas', '#documentos', '#boletines'])
			await asking(page, () => page.getByRole('link', { name: 'Documentos', exact: true }).click())
			await expect(page.getByRole('heading', { name: 'Documentos', level: 2 })).toBeVisible()
			await expect(choice(page), 'only for Editors').toHaveCount(0)
		})

		await test.step('it starts with all of them, the newest first, and says what was left out', async () => {
			await counts(3, 2, 1)
			await expect(type(page, 'Todos')).toHaveAttribute('aria-pressed', 'true')
			await expect(page.getByRole('columnheader')).toHaveText(['Documento', 'Tipo', 'Equipo', 'Fecha'])
			await expect(rows(page)).toHaveText([
				new RegExp(`^Acta de reunión\\.txt\\s*Unidades / ${some}\\s*Actas\\s*${some}\\s*12 de noviembre de 2025$`),
				new RegExp(`^Protocolo de caídas\\.txt\\s*Unidades / ${some}\\s*Protocolos\\s*${some}\\s*10 de mayo de 2024$`),
				new RegExp(`^Acta de bodega\\.txt\\s*Unidades / ${farmacia}\\s*Actas\\s*${farmacia}\\s*9 de febrero de 2024$`),
			])
			await expect(page.getByText(`Sin contar Unidades / ${direccion}: está protegida.`, { exact: true })).toBeVisible()
			await expect(page.getByText(UPDATED, { exact: true })).toBeVisible()
			await expect(page.getByRole('button', { name: 'Ver más', exact: true })).toHaveCount(0)
			await expect(heard(page)).toHaveText('3 documentos')
		})

		await test.step('a number shows its list', async () => {
			await asking(page, () => type(page, 'Actas').click())
			await expect(links(page)).toHaveText(['Acta de reunión.txt', 'Acta de bodega.txt'])
			await expect(type(page, 'Actas')).toHaveAttribute('aria-pressed', 'true')
			await expect(type(page, 'Todos')).toHaveAttribute('aria-pressed', 'false')
			await counts(3, 2, 1)
			await expect(heard(page)).toHaveText('2 documentos')
			await expect(page).toHaveURL(/#documentos\?tipo=acta$/)
		})

		await test.step('a team narrows the list and the numbers, and going back widens them', async () => {
			await asking(page, () => choose(page, 'Equipo', farmacia))
			await expect(links(page)).toHaveText(['Acta de bodega.txt'])
			await counts(1, 1)
			await expect(heard(page)).toHaveText('1 documento')
			await expect(page).toHaveURL(/#documentos\?tipo=acta&equipo=\d+$/)
			await asking(page, () => page.goBack())
			await expect(links(page)).toHaveCount(2)
			await expect(select(page, 'Equipo')).toContainText('Todos')
		})

		await test.step('so does a year', async () => {
			await asking(page, () => choose(page, 'Año', '2025'))
			await expect(links(page)).toHaveText(['Acta de reunión.txt'])
			await counts(1, 1)
			await expect(page).toHaveURL(/#documentos\?tipo=acta&anio=2025$/)
			await asking(page, () => choose(page, 'Año', 'Todos'))
			await expect(page).toHaveURL(/#documentos\?tipo=acta$/)
		})

		await test.step('so does a name, without its capitals nor accents', async () => {
			await asking(page, () => name(page).fill('REUNION'))
			await expect(links(page)).toHaveText(['Acta de reunión.txt'])
			await counts(1, 1)
		})

		await test.step('the Excel file is of the filters that the page shows', async () => {
			const [request, file] = await Promise.all([page.waitForRequest(EXCEL), page.waitForEvent('download'), excel(page).click()])
			expect(request.postDataJSON()).toEqual({ type: 'acta', team: null, year: null, folders: null, name: 'REUNION' })
			expect(file.suggestedFilename()).toBe('Documentos.xlsx')
			expect(readFileSync(await file.path()).subarray(0, 2).toString(), 'a ZIP package').toBe('PK')
		})

		await test.step('with nothing left there is nothing to download, and the name was in no address', async () => {
			await asking(page, () => type(page, 'Protocolos').click())
			await expect(page.getByText('Ningún documento', { exact: true })).toBeVisible()
			await expect(excel(page)).toHaveCount(0)
			await expect(page.getByText('Cambia el nombre, el tipo, el equipo o el año.', { exact: true })).toBeVisible()
			await expect(heard(page)).toHaveText('0 documentos')
			expect([...urls, page.url()].filter((url) => /reunion/i.test(url))).toEqual([])
		})

		await test.step('a link to a list opens it', async () => {
			await asking(page, () => open(page, '#documentos?tipo=acta&anio=2024'))
			await expect(links(page)).toHaveText(['Acta de bodega.txt'])
			await expect(select(page, 'Año')).toContainText('2024')
			await expect(name(page)).toHaveValue('')
		})

		await test.step('a document opens in another tab', async () => {
			const id = await fileId(who, `Unidades/${farmacia}/Acta de bodega.txt`)
			const [file] = await Promise.all([page.context().waitForEvent('page'), links(page).click()])
			await file.waitForURL(new RegExp(`/apps/files/files/${id}\\?.*openfile=true`))
			await file.close()
			await expect(links(page)).toHaveCount(1)
		})
	} finally {
		occ(['config:app:delete', 'ia', 'protected_folders'])
		removeTeamFolders(group, folders)
	}
})

test('the list comes in parts of 50, and «Ver más» goes on from the last one', async ({ page, who }) => {
	const all = Array.from({ length: 1120 }, (_, id) => listed(id + 1))
	const offsets = []
	await page.route(LIST, (route) => {
		const { offset } = route.request().postDataJSON()
		offsets.push(offset)
		// A document that came in meanwhile: the second part starts with the last one of the first.
		const from = offset === 50 ? 49 : offset
		return route.fulfill(part(all.slice(from, from + 50), all.length))
	})
	await login(page, who, '#documentos')
	const more = page.getByRole('button', { name: 'Ver más', exact: true })
	await expect(links(page)).toHaveCount(50)
	await expect(type(page, 'Todos')).toHaveText(/^1\.120/)

	await more.press('Enter')
	await expect(links(page)).toHaveCount(99)
	await expect(page.getByRole('link', { name: 'Acta 51.txt', exact: true })).toBeFocused()
	await asking(page, () => type(page, 'Actas').click())
	await expect(links(page)).toHaveCount(50)
	expect(offsets).toEqual([0, 50, 0])

	await page.route(LIST, (route) => route.fulfill({ status: 500, body: '' }))
	await more.click()
	await expect(page.getByText('No se pudieron cargar los documentos. Recarga la página.', { exact: true })).toBeVisible()
	await expect(links(page), 'those shown stay').toHaveCount(50)
})

test('the page says that it loads, that there is nothing, and what the server refuses', async ({ page, who }) => {
	const first = hold()
	await page.route(LIST, async (route) => {
		await first.until
		await route.fulfill(part([]))
	})
	await login(page, who, '#documentos')
	await expect(page.getByRole('img', { name: 'Cargando los documentos', exact: true })).toBeVisible()
	await expect(excel(page)).toHaveCount(0)
	first.release()
	await expect(page.getByText('Ningún documento', { exact: true })).toBeVisible()
	await expect(page.getByText('Aquí verás los de las carpetas de equipo que puedes abrir, cuando «IA» los haya leído.', { exact: true })).toBeVisible()
	await expect(page.getByText(/^Sin contar /)).toHaveCount(0)

	// A team that has no document they can open, and a type that there isn't.
	expect(await asking(page, () => go(page, '#documentos?tipo=minuta&equipo=99&anio=x'))).toEqual({ type: null, team: 99, year: null, folders: null, name: '', offset: 0 })
	await expect(select(page, 'Equipo')).toContainText('Equipo sin documentos')
	await asking(page, () => choose(page, 'Equipo', 'Todos'))
	await expect(page).toHaveURL(/#documentos$/)

	for (const says of ['«IA» todavía no ha leído los documentos. Prueba de nuevo más tarde.', 'La búsqueda de la suite no responde. Prueba de nuevo más tarde.']) {
		await page.route(LIST, (route) => route.fulfill({ status: 503, json: refused(says) }))
		await open(page, '#documentos')
		await expect(page.getByText(says, { exact: true })).toBeVisible()
		await expect(page.getByText('Ningún documento', { exact: true })).toHaveCount(0)
		await expect(page.getByText(UPDATED, { exact: true })).toBeVisible()
	}
})

test('«Descargar Excel» waits for its file, says what the server refuses, and is only there with a list', async ({ page, who }) => {
	await page.route(LIST, (route) => route.fulfill(part([listed(1)])))
	const first = hold()
	await page.route(EXCEL, async (route) => {
		await first.until
		await route.fulfill({ body: 'PK' })
	})
	await asEditor(page)
	await login(page, who, '#documentos')
	await expect(excel(page)).toBeEnabled()
	const [title, button] = await Promise.all([page.getByRole('heading', { name: 'Documentos', level: 2 }), excel(page)].map((part) => part.boundingBox()))
	expect(button.y + button.height, 'in the title\'s row').toBeLessThanOrEqual(title.y + title.height)
	await page.evaluate(() => {
		const drop = URL.revokeObjectURL
		URL.revokeObjectURL = (url) => {
			window.dropped = url
			drop.call(URL, url)
		}
	})
	await excel(page).click()
	await expect(excel(page)).toBeDisabled()
	const [file] = await Promise.all([page.waitForEvent('download'), first.release()])
	expect(readFileSync(await file.path(), 'utf8')).toBe('PK')
	expect(await page.evaluate(() => window.dropped), 'its address is let go').toBe(file.url())
	await expect(excel(page)).toBeEnabled()

	const down = 'La búsqueda de la suite no responde. Prueba de nuevo más tarde.'
	const failed = 'No se pudo descargar la lista. Inténtalo de nuevo.'
	for (const [answer, says] of [[(route) => route.fulfill({ status: 503, json: refused(down) }), down], [(route) => route.fulfill({ status: 500, body: '' }), failed], [(route) => route.abort(), failed]]) {
		await page.route(EXCEL, answer)
		// Afresh: two of them say the same.
		await open(page, '#documentos')
		await excel(page).click()
		await expect(notice(page, says)).toBeVisible()
		await expect(excel(page)).toBeEnabled()
	}

	await page.route(LIST, (route) => route.fulfill({ status: 500, body: '' }), { times: 1 })
	await asking(page, () => type(page, 'Actas').click())
	await expect(excel(page), 'no document is shown').toBeDisabled()
	await choice(page).getByRole('button', { name: WATCHED, exact: true }).click()
	await expect(types(page)).toHaveCount(0)
	await expect(excel(page)).toHaveCount(0)
})

test('a name is asked for once the person stops typing, and a late answer never replaces a newer one', async ({ page, who }) => {
	const slow = hold()
	const names = []
	await page.route(LIST, async (route) => {
		const { name } = route.request().postDataJSON()
		names.push(name)
		await (name === 'primera' ? slow.until : null)
		await route.fulfill(part([listed(names.length, `${name || 'todas'}.txt`)]))
	})
	await page.clock.install()
	await login(page, who, '#documentos')
	await expect(links(page)).toHaveText(['todas.txt'])

	// From here the page's clock moves only when it is told to.
	await page.clock.pauseAt(await page.evaluate(() => Date.now() + 1_000))
	await name(page).pressSequentially('primera')
	expect(names).toEqual([''])
	await page.clock.runFor(1_000)
	await expect.poll(() => names).toEqual(['', 'primera'])

	await name(page).fill('segunda')
	await asking(page, () => page.clock.runFor(1_000))
	await expect(links(page)).toHaveText(['segunda.txt'])
	const late = page.waitForResponse(LIST)
	slow.release()
	await (await late).finished()
	await expect(links(page)).toHaveText(['segunda.txt'])
	expect(names).toEqual(['', 'primera', 'segunda'])
})

for (const width of [320, 390]) {
	test(`with the keyboard alone at ${width} px, nothing overlaps nor scrolls sideways`, async ({ page, who }) => {
		await page.route(LIST, (route) => {
			const { name, team } = route.request().postDataJSON()
			const documents = [listed(1, LONG), listed(2), listed(3)].filter((one) => one.name.toLowerCase().includes(name) && (team ?? 11) === 11)
			return route.fulfill(part(documents, documents.length, ['Unidades/Dirección', `Unidades/${'esterilización_'.repeat(5)}central`]))
		})
		await asEditor(page)
		await page.setViewportSize({ width, height: 844 })
		await login(page, who, '#documentos')
		const neat = async (what) => {
			expect(await fits(page), `${what} fits`).toBe(true)
			expect(await covered(page, 'main'), what).toEqual([])
		}
		await expect(links(page)).toHaveCount(3)
		await expect(choice(page)).toBeVisible()
		await expect(excel(page)).toBeVisible()
		await neat('the list')

		await tabTo(page, type(page, 'Actas'))
		await asking(page, () => page.keyboard.press('Enter'))
		await expect(type(page, 'Actas')).toBeFocused()
		await expect(heard(page)).toHaveText('3 documentos')

		await tabTo(page, name(page))
		await asking(page, () => page.keyboard.type('urgencia'))
		await expect(name(page)).toBeFocused()
		await expect(heard(page)).toHaveText('1 documento')
		await neat('a long name')

		await tabTo(page, page.getByRole('combobox', { name: 'Equipo' }))
		await page.keyboard.type('SOME')
		expect((await asking(page, () => page.keyboard.press('Enter'))).team).toBe(11)
		await expect(select(page, 'Equipo')).toContainText('SOME')
		await tabTo(page, links(page))
		await neat('the filters')
	})
}

test('an Editor finds the documents their groups watch in one step, with their filters and their sidebar', async ({ page, who }) => {
	const watched = { fileId: 7, name: 'protocolo-curaciones.txt', folder: 'Protocolos', status: 'read', expires: '2031-03-01', review: null, modifiedAt: 1_700_000_000 }
	await page.route(LIST, (route) => route.fulfill(part([listed(1)])))
	await page.route(DOCUMENTS, (route) => route.fulfill(ocsAnswer({ documents: [watched], counts: { all: 4, changed: 3, expiring: 2, findings: 0 } })))
	await page.route(/\/api\/v1\/documents\/7$/, (route) => route.fulfill(ocsAnswer({ document: { ...watched, summary: 'Resumen de prueba.', readAt: 1_700_000_000, latestReview: null, appearsIn: [] } })))
	await asEditor(page)
	await login(page, who, '#documentos')
	await expect(links(page)).toHaveCount(1)
	await expect(choice(page).getByRole('button', { name: 'Todos', exact: true })).toHaveAttribute('aria-pressed', 'true')

	await choice(page).getByRole('button', { name: WATCHED, exact: true }).click()
	await expect(choice(page).getByRole('button', { name: WATCHED, exact: true })).toHaveAttribute('aria-pressed', 'true')
	await expect(types(page)).toHaveCount(0)
	await expect(page.getByRole('columnheader')).toHaveText(['Nombre', 'Lectura', 'Vigencia', 'Revisión'])
	const filters = page.getByRole('group', { name: 'Filtrar documentos', exact: true }).getByRole('button')
	await expect(filters).toHaveText([/^\s*Todos · 4\s*$/, /^\s*Nuevos y cambiados · 3\s*$/, /^\s*Por vencer · 2\s*$/, /^\s*Con hallazgos · 0\s*$/])
	await Promise.all([page.waitForRequest(/\/documents\?filter=expiring$/), filters.filter({ hasText: 'Por vencer' }).click()])

	await page.getByRole('cell', { name: /^protocolo-curaciones\.txt/ }).click()
	const document = sidebar(page, 'protocolo-curaciones.txt')
	await expect(document.getByRole('tab')).toHaveText([/Lectura/, /Revisión/, /Aparece en/])
	await expect(document.getByText('Resumen de prueba.', { exact: true })).toBeVisible()

	await asking(page, () => page.goBack())
	await expect(links(page)).toHaveCount(1)
	await expect(document).toHaveCount(0)
})

test('who isn\'t an Editor finds the list at the address of the Editors\' part', async ({ page, who }) => {
	await page.route(LIST, (route) => route.fulfill(part([listed(1)])))
	await login(page, who, '#documentos/vigilados')
	await expect(links(page)).toHaveText(['Acta 1.txt'])
	await expect(choice(page)).toHaveCount(0)
})

test('whoever administers «IA» corrects a type and undoes it, and the others read what it is', async ({ page, admin }) => {
	const group = `equipo-${randomBytes(3).toString('hex')}`
	const folder = `Unidades/SOME ${group}`
	const folders = teamFolders(admin, group, [folder])
	const meeting = 'Reunión 3 de diciembre.txt'
	const counts = (actas, otros) => Promise.all([['Actas', actas], ['Otros', otros]].map(([label, count]) => expect(type(page, label)).toHaveText(new RegExp(`^${count}\\s*${label}$`))))
	const row = rows(page).filter({ hasText: meeting })
	const corrected = row.getByText('Corregido', { exact: true })
	try {
		await indexed(admin, `${folder}/${meeting}`, 'Temas tratados.')
		await indexed(admin, `${folder}/Acta de bodega.txt`, 'Temas tratados.')
		await login(page, admin, '#documentos')
		await expect(typesOf(page)).toHaveCount(2)
		await counts(1, 1)

		await test.step('corrected, the numbers follow and the focus stays', async () => {
			await typeOf(page, meeting).click()
			await expect(page.getByRole('option')).toHaveText(Object.values(TYPES))
			await page.keyboard.press('Escape')
			expect(await correct(page, meeting, 'Actas')).toEqual({ body: { type: 'acta' }, status: 200 })
			await counts(2, 0)
			await expect(select(page, `Tipo de ${meeting}`)).toContainText('Actas')
			await expect(corrected).toBeVisible()
			await expect(notice(page, CORRECTED)).toBeVisible()
			await expect(typeOf(page, meeting)).toBeFocused()
		})

		await test.step('«Deshacer» puts back what there was: another correction, and then none', async () => {
			expect((await correct(page, meeting, 'Informes')).body).toEqual({ type: 'informe' })
			await counts(1, 0)
			await asking(page, () => undo(page).click())
			await counts(2, 0)
			await expect(corrected).toBeVisible()
			await expect(undo(page)).toHaveCount(0)
			await open(page, '#documentos')
			await correct(page, meeting, 'Otros')
			await counts(1, 1)
			await expect(corrected, 'what the rules say is a correction too').toBeVisible()
		})

		await test.step('with the filter by type, it leaves the list and «Deshacer» brings it back', async () => {
			await asking(page, () => type(page, 'Otros').click())
			await correct(page, meeting, 'Protocolos')
			await expect(page.getByText('Ningún documento', { exact: true })).toBeVisible()
			await counts(1, 0)
			await expect(notice(page, CORRECTED)).toBeVisible()
			await asking(page, () => undo(page).click())
			await expect(row).toHaveCount(1)
			await expect(typeOf(page, meeting)).toBeFocused()
			await counts(1, 1)
		})

		await test.step('who doesn\'t administer «IA» reads the type, and that it was corrected', async () => {
			await correct(page, meeting, 'Actas')
			occ(['group:removeuser', 'admin', admin.uid])
			await asking(page, () => open(page, '#documentos'))
			await expect(row).toHaveText(new RegExp(`^${meeting}\\s*Unidades / SOME ${group}\\s*Actas\\s*Corregido\\s*SOME ${group}`))
			// «Buscar en documentos» comes with the answer about who the person is, as the choices would.
			await expect(page.locator('a[href="#buscar"]')).toBeVisible()
			await expect(typesOf(page)).toHaveCount(0)
		})
	} finally {
		removeTeamFolders(group, folders)
	}
})

test('with the keyboard alone at 390 px a type is corrected and undone, with the focus where it was', async ({ page, who }) => {
	await correctable(page, [listed(1, LONG), listed(2), listed(3)])
	await page.setViewportSize({ width: 390, height: 844 })
	await login(page, who, '#documentos?tipo=acta')
	await expect(typesOf(page)).toHaveCount(3)
	const neat = async () => {
		expect(await fits(page)).toBe(true)
		expect(await covered(page, 'main')).toEqual([])
	}
	await neat()
	const choose = async (key) => {
		await page.keyboard.press('Enter')
		await expect(page.getByRole('option')).toHaveCount(6)
		await page.keyboard.press(key)
		return asking(page, () => page.keyboard.press('Enter'))
	}

	await tabTo(page, typeOf(page, 'Acta 2.txt'))
	await choose('ArrowDown')
	await expect(links(page)).toHaveText([LONG, 'Acta 3.txt'])
	await expect(typeOf(page, 'Acta 3.txt'), 'the one in its place').toBeFocused()
	await tabTo(page, undo(page))
	await asking(page, () => page.keyboard.press('Enter'))
	await expect(links(page)).toHaveCount(3)
	await expect(typeOf(page, 'Acta 2.txt')).toBeFocused()

	await asking(page, () => go(page, '#documentos'))
	await tabTo(page, typeOf(page, LONG))
	await choose('ArrowDown')
	await expect(rows(page).first().getByText('Corregido', { exact: true })).toBeVisible()
	await expect(select(page, `Tipo de ${LONG}`)).toContainText('Protocolos')
	await expect(typeOf(page, LONG)).toBeFocused()
	await neat()
})

test('a correction keeps the parts shown and waits for what was asked before it', async ({ page, who }) => {
	const asked = await correctable(page, Array.from({ length: 120 }, (_, id) => listed(id + 1)))
	await login(page, who, '#documentos')
	await expect(links(page)).toHaveCount(50)
	const more = page.getByRole('button', { name: 'Ver más', exact: true })
	await more.click()
	await expect(links(page)).toHaveCount(100)

	await correct(page, 'Acta 70.txt', 'Informes')
	await expect(rows(page).filter({ hasText: 'Acta 70.txt' }).getByText('Corregido', { exact: true })).toBeVisible()
	await expect(links(page)).toHaveCount(100)
	await expect(typeOf(page, 'Acta 70.txt')).toBeFocused()
	await expect(typeOf(page, 'Acta 70.txt')).toBeInViewport()
	expect(asked.splice(0)).toEqual(['from 0', 'from 50', '70 informe', 'from 0', 'from 50'])

	const first = hold()
	await page.route(CORRECTION, async (route) => {
		await first.until
		await route.fallback()
	})
	await typeOf(page, 'Acta 71.txt').click()
	await page.getByRole('option', { name: 'Otros', exact: true }).click()
	await expect(select(page, 'Tipo de Acta 71.txt'), 'the choice shows at once').toContainText('Otros')
	await typeOf(page, 'Acta 72.txt').click()
	await page.getByRole('option', { name: 'Otros', exact: true }).click()
	await more.click()
	expect(asked).toEqual([])
	first.release()
	await expect(links(page)).toHaveCount(120)
	await expect(page.getByText('Corregido', { exact: true })).toHaveCount(3)
	await expect(page.getByRole('link', { name: 'Acta 101.txt', exact: true })).toBeFocused()
	expect(asked).toEqual(['71 otro', 'from 0', 'from 50', '72 otro', 'from 0', 'from 50', 'from 100'])
})

test('a correction that fails says so, and the page shows nothing that isn\'t true', async ({ page, who }) => {
	await correctable(page, [listed(1), listed(2)])
	await login(page, who, '#documentos')
	const gone = 'No encontramos ese documento, o ya no puedes abrirlo.'
	for (const [answer, says] of [[{ status: 404, json: refused(gone) }, gone], [{ status: 500, body: '' }, 'No se pudo guardar. Inténtalo de nuevo.']]) {
		await page.route(CORRECTION, (route) => route.fulfill(answer), { times: 1 })
		expect((await correct(page, 'Acta 1.txt', 'Otros')).status).toBe(answer.status)
		await expect(notice(page, says)).toBeVisible()
		await expect(select(page, 'Tipo de Acta 1.txt')).toContainText('Actas')
		await expect(page.getByText('Corregido', { exact: true })).toHaveCount(0)
		await expect(undo(page)).toHaveCount(0)
	}

	await page.route(LIST, (route) => route.fulfill({ status: 500, body: '' }), { times: 1 })
	await correct(page, 'Acta 1.txt', 'Otros')
	await expect(page.getByText('No se pudieron cargar los documentos. Recarga la página.', { exact: true })).toBeVisible()
	await expect(links(page), 'their types may not be true any more').toHaveCount(0)
	await asking(page, () => undo(page).click())
	await expect(links(page)).toHaveCount(2)
	await expect(page.getByText('Corregido', { exact: true })).toHaveCount(0)

	await correct(page, 'Acta 1.txt', 'Otros')
	await expect(undo(page)).toBeVisible()
	await page.getByRole('link', { name: 'Boletines', exact: true }).click()
	await expect(page.getByRole('heading', { name: 'Documentos', level: 2 })).toHaveCount(0)
	await expect(undo(page), 'it goes with its page').toHaveCount(0)
})
