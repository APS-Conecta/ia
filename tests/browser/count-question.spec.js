// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «¿Cuántas actas hay?» in «Buscar en documentos» (APS-Conecta/ia#325), at a phone's width: the number and that of each
// team, and «Ver la lista», which opens «Documentos» with the same filters and folders. The first test counts real
// documents in real team folders; what the number is called, and what takes many documents, is stubbed.

const { expect } = require('@playwright/test')
const { randomBytes } = require('node:crypto')
const { go, refused } = require('./escriba')
const { covered, fileId, fits, indexed, login, occ, ocsAnswer, put, removeTeamFolders, teamFolders, test } = require('./instance')

const SEARCH = /\/api\/v1\/search$/
const LIST = /\/api\/v1\/document-list$/
const EXCEL = /\/api\/v1\/document-list\/file$/
const TOPIC = /\/api\/v1\/topics\/\d+$/
const QUESTION = '¿Cuántas actas hay de 2026?'
const FOLLOW_UP = '¿Cuántas actas hay?'

const turn = (page, question = QUESTION) => page.getByRole('region', { name: question, exact: true })
const total = (page, question) => turn(page, question).getByRole('paragraph').first()
const teams = (page, question) => turn(page, question).getByRole('list', { name: 'Por equipo', exact: true }).getByRole('listitem')
const list = (page, question) => turn(page, question).getByRole('link', { name: 'Ver la lista', exact: true })
const rows = (page) => page.getByRole('table').getByRole('link')
const picked = (page) => page.getByText(/^Solo en /)
const every = (page) => page.getByRole('button', { name: 'Ver todas', exact: true })
const hash = (page) => new URL(page.url()).hash

/** Asks $question as a person does, in the field called $field. */
async function ask(page, question, field = '¿Qué necesitas saber?') {
	await page.getByLabel(field).fill(question)
	await page.getByRole('button', { name: 'Buscar', exact: true }).click()
	await expect(turn(page, question)).toBeFocused()
}

/** What the page asks for at $address while it does $act, once it is answered. */
async function asking(page, address, act) {
	const [response] = await Promise.all([page.waitForResponse(address), act()])
	await response.finished()
	return response.request().postDataJSON()
}

/** QUESTION as the server answers it, for a stub, with $count over 3 actas of 2026 in two teams. */
function counted(count = {}, leftOut = []) {
	return {
		id: 7,
		question: QUESTION,
		searched: QUESTION,
		passages: [],
		answer: { state: 'none', ahead: null, statements: [], note: null },
		count: { type: 'acta', team: null, year: 2026, folders: null, total: 3, teams: [{ id: 11, name: 'SOME', count: 2 }, { id: 12, name: 'Farmacia', count: 1 }], ...count },
		folders: null,
		leftOut,
	}
}
/** An empty Document list, as the server answers it. */
const EMPTY = { count: 0, ofAnyType: 0, types: { acta: 0, protocolo: 0, instructivo: 0, informe: 0, resolucion: 0, otro: 0 }, teams: [], years: [], documents: [], leftOut: [] }

test.beforeEach(({ page }) => page.setViewportSize({ width: 390, height: 844 }))

test('it is counted by team, and «Ver la lista» opens those same documents, of the folders picked when some are', async ({ page, who }) => {
	const suffix = randomBytes(3).toString('hex')
	const group = `equipo-${suffix}`
	const [some, farmacia, direccion] = ['SOME', 'Farmacia', 'Dirección'].map((team) => `${team} ${suffix}`)
	const folders = teamFolders(who, group, [some, farmacia, direccion].map((team) => `Unidades/${team}`))
	occ(['config:app:set', 'ia', 'protected_folders', '--type=array', `--value=${JSON.stringify([`Unidades/${direccion}`])}`])
	try {
		await indexed(who, `Unidades/${some}/Acta de mayo.txt`, 'Fecha: 08-05-2026')
		await indexed(who, `Unidades/${some}/Acta de junio.txt`, 'Fecha: 03-06-2026')
		await indexed(who, `Unidades/${some}/Acta de 2024.txt`, 'Fecha: 10-05-2024')
		await indexed(who, `Unidades/${farmacia}/Acta de bodega.txt`, 'Fecha: 09-02-2026')
		await put(who, `Unidades/${direccion}/Acta reservada.txt`, 'Fecha: 01-12-2026')
		const id = await fileId(who, `Unidades/${some}`)
		await login(page, who, '#buscar')

		await test.step('the number, each team\'s and what was left out', async () => {
			await ask(page, QUESTION)
			await expect(total(page)).toHaveText('3 actas de 2026')
			await expect(teams(page)).toHaveText([new RegExp(`^${some}\\s*2$`), new RegExp(`^${farmacia}\\s*1$`)])
			await expect(turn(page).getByText('Cuenta los documentos de las carpetas de equipo que puedes abrir.', { exact: true })).toBeVisible()
			await expect(turn(page).getByText(`Sin contar Unidades / ${direccion}: está protegida.`, { exact: true })).toBeVisible()
			// Nothing of a search or of the Model.
			for (const other of ['Escrito por IA', 'Verifica la fuente.', '0 resultados en tus documentos', '0 fuentes']) {
				await expect(page.getByText(other, { exact: true }), other).toHaveCount(0)
			}
			expect(await fits(page)).toBe(true)
			expect(await covered(page, 'main')).toEqual([])
		})

		await test.step('the list behind it', async () => {
			expect(await asking(page, LIST, () => list(page).click())).toEqual({ type: 'acta', team: null, year: 2026, folders: null, name: '', offset: 0 })
			expect(hash(page)).toBe('#documentos?tipo=acta&anio=2026')
			await expect(rows(page)).toHaveText(['Acta de junio.txt', 'Acta de mayo.txt', 'Acta de bodega.txt'])
			await expect(picked(page)).toHaveCount(0)
		})

		await test.step('with a folder picked, both hold that one alone', async () => {
			await go(page, '#buscar')
			await page.getByRole('button', { name: /^Buscar en: / }).click()
			await page.getByRole('group', { name: 'Carpetas en las que buscar', exact: true }).getByText(`Unidades / ${some}`, { exact: true }).click()
			await ask(page, QUESTION)
			await expect(total(page)).toHaveText('2 actas de 2026')
			await expect(teams(page)).toHaveText([new RegExp(`^${some}\\s*2$`)])
			await expect(turn(page).getByText('Cuenta los documentos de las carpetas que elegiste.', { exact: true })).toBeVisible()
			await ask(page, FOLLOW_UP, 'Sigue preguntando sobre este tema')
			await expect(total(page, FOLLOW_UP)).toHaveText('3 actas')
			await expect(turn(page, FOLLOW_UP).getByText(/^Busqué/)).toHaveCount(0)
			await asking(page, LIST, () => list(page).click())
			expect(hash(page)).toBe(`#documentos?tipo=acta&anio=2026&carpetas=${id}`)
			await expect(rows(page)).toHaveText(['Acta de junio.txt', 'Acta de mayo.txt'])
			await expect(picked(page)).toHaveText('Solo en 1 carpeta elegida.')
			expect(await fits(page)).toBe(true)
		})

		await test.step('a filter keeps them, the Excel file follows them, and «Ver todas» takes them off', async () => {
			await asking(page, LIST, () => page.getByRole('group', { name: 'Tipo de documento', exact: true }).getByRole('button', { name: /Todos$/ }).click())
			expect(hash(page)).toBe(`#documentos?anio=2026&carpetas=${id}`)
			expect(await asking(page, EXCEL, () => page.getByRole('button', { name: 'Descargar Excel', exact: true }).click())).toEqual({ type: null, team: null, year: 2026, folders: [id], name: '' })
			await every(page).focus()
			await asking(page, LIST, () => page.keyboard.press('Enter'))
			expect(hash(page)).toBe('#documentos?anio=2026')
			await expect(rows(page)).toHaveText(['Acta de junio.txt', 'Acta de mayo.txt', 'Acta de bodega.txt'])
			await expect(picked(page)).toHaveCount(0)
			expect(await page.evaluate(() => document.activeElement !== document.body), 'the focus stays in the page').toBe(true)
		})
	} finally {
		occ(['config:app:delete', 'ia', 'protected_folders'])
		removeTeamFolders(group, folders)
	}
})

test('what the number is called, and the address of its list', async ({ page, admin }) => {
	const some = { id: 11, name: 'SOME' }
	let question = counted()
	await page.route(TOPIC, (route) => route.fulfill(ocsAnswer({ questions: [question] })))
	await login(page, admin, '#buscar')
	for (const [at, [count, says, address]] of [
		[{ total: 1, teams: [{ ...some, count: 1 }] }, '1 acta de 2026', '#documentos?tipo=acta&anio=2026'],
		[{ team: some, total: 2, teams: [{ ...some, count: 2 }] }, '2 actas de SOME de 2026', '#documentos?tipo=acta&equipo=11&anio=2026'],
		[{ type: 'protocolo', year: null, total: 1 }, '1 protocolo', '#documentos?tipo=protocolo'],
		[{ type: 'instructivo' }, '3 instructivos y guías de 2026', '#documentos?tipo=instructivo&anio=2026'],
		[{ type: 'instructivo', total: 1 }, '1 instructivo o guía de 2026', '#documentos?tipo=instructivo&anio=2026'],
		[{ type: 'informe', year: null, total: 1234 }, '1.234 informes', '#documentos?tipo=informe'],
		[{ type: 'resolucion' }, '3 resoluciones y oficios de 2026', '#documentos?tipo=resolucion&anio=2026'],
		[{ type: 'resolucion', total: 1 }, '1 resolución u oficio de 2026', '#documentos?tipo=resolucion&anio=2026'],
		[{ folders: [12, 15] }, '3 actas de 2026', '#documentos?tipo=acta&anio=2026&carpetas=12,15'],
		// The team's folder is none that they can open any more, and then those picked neither.
		[{ team: { id: 11, name: null }, total: 0, teams: [] }, '0 actas de 2026', '#documentos?tipo=acta&equipo=11&anio=2026'],
		[{ folders: [], total: 0, teams: [] }, '0 actas de 2026', '#documentos?tipo=acta&anio=2026&carpetas='],
	].entries()) {
		question = counted(count)
		await go(page, `#buscar/${at + 1}`)
		await expect(total(page), says).toHaveText(says)
		await expect(list(page)).toHaveAttribute('href', address)
		await expect(teams(page)).toHaveCount(question.count.teams.length)
		await expect(turn(page).getByText(count.folders ? 'Cuenta los documentos de las carpetas que elegiste.' : 'Cuenta los documentos de las carpetas de equipo que puedes abrir.', { exact: true })).toBeVisible()
	}

	await test.step('a long team and a folder left out fit, each with its bar for the eye alone', async () => {
		const long = `${'esterilización_'.repeat(5)}central`
		question = counted({ total: 1500, teams: [{ id: 13, name: long, count: 1000 }, { ...some, count: 500 }] }, [`Unidades/${long}`])
		await go(page, '#buscar/50')
		await expect(teams(page)).toHaveText([new RegExp(`^${long}\\s*1\\.000$`), /^SOME\s*500$/])
		const widths = await teams(page).locator('[aria-hidden="true"] > span').evaluateAll((bars) => bars.map((bar) => bar.getBoundingClientRect().width))
		expect(widths).toHaveLength(2)
		expect(widths[1] / widths[0]).toBeCloseTo(0.5, 1)
		await expect(turn(page).getByRole('link', { name: 'Ver carpetas', exact: true })).toBeVisible()
		expect(await fits(page)).toBe(true)
		expect(await covered(page, 'main')).toEqual([])
	})
})

test('the list reads the folders of its address, whatever it says, and a count that is refused says why', async ({ page, who }) => {
	await page.route(LIST, (route) => route.fulfill(ocsAnswer(EMPTY)))
	await login(page, who)
	for (const [query, folders, says] of [
		['carpetas=12,15', [12, 15], 'Solo en 2 carpetas elegidas.'],
		['carpetas=12%2C15', [12, 15], 'Solo en 2 carpetas elegidas.'],
		['carpetas=', [], 'Solo en 0 carpetas elegidas.'],
		['carpetas=12,mala', null, null],
		['carpetas=,12', null, null],
		['anio=2026', null, null],
	]) {
		await go(page, '#')
		expect((await asking(page, LIST, () => go(page, `#documentos?${query}`))).folders, query).toEqual(folders)
		await expect(page.getByText('Ningún documento', { exact: true })).toBeVisible()
		await expect(picked(page), query).toHaveText(says === null ? [] : [says])
	}

	const down = 'La búsqueda de la suite no responde. Prueba de nuevo más tarde.'
	await page.route(SEARCH, (route) => route.fulfill({ status: 503, json: refused(down) }))
	await go(page, '#buscar')
	await page.getByLabel('¿Qué necesitas saber?').fill(QUESTION)
	await page.getByRole('button', { name: 'Buscar', exact: true }).click()
	await expect(page.getByText(down, { exact: true })).toBeVisible()
	await expect(turn(page)).toHaveCount(0)
})
