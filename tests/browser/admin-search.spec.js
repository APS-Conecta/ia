// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Buscar en documentos»'s tab of «Configuración» (APS-Conecta/ia#220): an admin turns the section off and on and limits
// it to a group, and «IA»'s navigation follows; its documents are counted, and those that could not be read are listed
// with their reason and put back in line. The counts of a whole centre, and what the server refuses, are stubbed.
// «Carpetas» (APS-Conecta/ia#314): a jefatura protects its team's folder and allows it, with «Deshacer», and has nothing
// to change the others with.

const { expect } = require('@playwright/test')
const { randomBytes } = require('node:crypto')
const fs = require('node:fs')
const path = require('node:path')
const { changeAnswer, hold, refused } = require('./escriba')
const { OUTSIDE, fileId, fits, flip, login, notice, occ, ocs, ocsAnswer, offered, open, put, saved, test: shared, undo } = require('./instance')

const TAB = '#configuracion/buscar'
const SECTION = 'Buscar en documentos'
const SWITCH = 'Activada'
/** The read and the save of the tab, the list of Unread files, and «Leer de nuevo». */
const SETTINGS = /\/api\/v1\/admin\/search$/
const UNREAD = /\/api\/v1\/admin\/search\/unread$/
const AGAIN = /\/api\/v1\/admin\/search\/unread\/again$/
/** The read of «Carpetas», and the change of one of them. */
const FOLDERS = /\/api\/v1\/admin\/folders$/
const FOLDER = /\/api\/v1\/admin\/folders\/\d+$/
/** Who uses it with no group chosen. */
const EVERYBODY = 'Todos los que usan «IA»'
const EVERYONE = { body: { enabled: true, groups: [] }, status: 200 }

/** The shared `admin`, with the settings a test changes reset after it. */
const test = shared.extend({
	admin: async ({ admin }, use) => {
		await use(admin)
		occ(['config:app:delete', 'ia', 'search_enabled'])
		occ(['config:app:delete', 'ia', 'search_groups'])
	},
})

const enabled = (page) => page.getByRole('checkbox', { name: SWITCH, exact: true })
const who = (page, name) => page.getByRole('radio', { name, exact: true })
const lacking = (page, text) => page.getByRole('list', { name: 'Documentos que faltan' }).getByText(text, { exact: true })
const listed = (page) => page.getByRole('list', { name: 'Por revisar', exact: true }).getByRole('listitem')
const button = (page, name) => page.getByRole('button', { name, exact: true })
/** The folders of «Carpetas» that «IA» uses, and the protected ones. */
const used = (page) => page.getByRole('list', { name: '«IA» las usa', exact: true }).getByRole('listitem')
const closed = (page) => page.getByRole('list', { name: 'Protegidas', exact: true }).getByRole('listitem')

test('an admin turns «Buscar en documentos» off and on and limits it to a group, and «IA»\'s navigation follows', async ({ page, admin }) => {
	const suffix = randomBytes(3).toString('hex')
	const group = `clinica-${suffix}`
	const groupName = `Equipo clínico ${suffix}`
	occ(['group:add', group, `--display-name=${groupName}`])
	try {
		await login(page, admin, TAB)

		await test.step('it is on, for everybody who uses «IA»', async () => {
			await expect(page.getByRole('tab', { name: SECTION, exact: true })).toHaveAttribute('aria-selected', 'true')
			await expect(enabled(page)).toBeChecked()
			await expect(who(page, EVERYBODY)).toBeChecked()
			await expect(page.getByText(OUTSIDE, { exact: false })).toBeVisible()
			await expect(page.getByLabel('Grupos que la usan')).toHaveCount(0)
		})

		await test.step('a refused save says why and leaves the switch as it was', async () => {
			await page.route(SETTINGS, (route) => route.request().method() === 'PUT' ? route.fulfill({ status: 422, json: refused('Motivo de prueba del rechazo.') }) : route.fallback())
			expect((await flip(page, SWITCH, SETTINGS)).status).toBe(422)
			await expect(page.getByText('Motivo de prueba del rechazo.', { exact: true })).toBeVisible()
			await expect(enabled(page)).toBeChecked()
			await page.unroute(SETTINGS)
		})

		await test.step('turned off, the navigation leaves it out; on again, it is back', async () => {
			expect(await flip(page, SWITCH, SETTINGS)).toEqual({ body: { enabled: false, groups: [] }, status: 200 })
			expect(await offered(page, SECTION)).toBe(false)
			await open(page, TAB)
			await expect(enabled(page)).not.toBeChecked()
			expect(await flip(page, SWITCH, SETTINGS)).toEqual(EVERYONE)
			expect(await offered(page, SECTION)).toBe(true)
		})

		await test.step('«Algunos grupos» saves nothing until there is one; then the admin, who is not in it, is left out', async () => {
			await open(page, TAB)
			const saves = []
			page.on('request', (request) => SETTINGS.test(request.url()) && request.method() === 'PUT' && saves.push(request.postDataJSON()))
			await page.getByText('Algunos grupos', { exact: true }).click()
			await expect(page.getByText('Elige al menos un grupo. Hasta entonces nada cambia.', { exact: true })).toBeVisible()
			const save = saved(page, SETTINGS)
			const picker = page.getByLabel('Grupos que la usan')
			await picker.click()
			await picker.fill(groupName)
			// NcSelect ellipsises a long option's name in the middle: its text holds the whole name.
			await page.getByRole('option').filter({ hasText: groupName }).click()
			const limited = { enabled: true, groups: [group] }
			expect(await save).toEqual({ body: limited, status: 200 })
			expect(saves).toEqual([limited])
			await expect(page.getByText('Elige al menos un grupo. Hasta entonces nada cambia.', { exact: true })).toHaveCount(0)
			expect(await offered(page, SECTION)).toBe(false)
		})

		await test.step('and «Todos los que usan «IA»» brings it back', async () => {
			await open(page, TAB)
			await expect(who(page, 'Algunos grupos')).toBeChecked()
			await expect(page.locator('.vs__selected').filter({ hasText: groupName })).toBeVisible()
			const save = saved(page, SETTINGS)
			await page.getByText(EVERYBODY, { exact: true }).click()
			expect(await save).toEqual(EVERYONE)
			expect(await offered(page, SECTION)).toBe(true)
		})
	} finally {
		occ(['group:delete', group])
	}
})

test('the last of two saves is the one that stays, whatever answers first', async ({ page, admin }) => {
	await login(page, admin, TAB)
	await expect(enabled(page)).toBeChecked()
	const held = hold()
	let saves = 0
	await page.route(SETTINGS, async (route) => {
		const { enabled } = route.request().postDataJSON()
		if (++saves === 1) {
			await held.until
		}
		await route.fulfill(ocsAnswer({ enabled, groups: [], documents: null }))
	})
	const first = page.waitForResponse((response) => SETTINGS.test(response.url()) && response.request().postDataJSON().enabled === false)
	await page.getByText(SWITCH, { exact: true }).click()
	await expect(enabled(page)).not.toBeChecked()
	expect((await flip(page, SWITCH, SETTINGS)).body.enabled).toBe(true)
	await expect(page.getByText('Guardado', { exact: true })).toBeVisible()
	held.release()
	await (await first).finished()
	// Two frames, in which the page would show what the first save answered.
	await page.evaluate(() => new Promise((resolve) => {
		requestAnimationFrame(() => requestAnimationFrame(resolve))
	}))
	await expect(enabled(page)).toBeChecked()

	await test.step('also when the first is refused while the second is on its way', async () => {
		const answers = [
			{ ...hold(), answer: { status: 422, json: refused('El primer guardado no vale.') } },
			{ ...hold(), answer: ocsAnswer({ enabled: false, groups: [], documents: null }) },
		]
		const asked = []
		await page.route(SETTINGS, async (route) => {
			if (route.request().method() === 'GET') {
				await route.fulfill(ocsAnswer({ enabled: true, groups: [{ id: 'clinica', name: 'Equipo clínico' }], documents: null }))
				return
			}
			const { until, answer } = answers[asked.push(route.request().postDataJSON()) - 1]
			await until
			await route.fulfill(answer)
		})
		await open(page, TAB)
		await expect(who(page, 'Algunos grupos')).toBeChecked()
		await page.getByText(SWITCH, { exact: true }).click()
		await expect.poll(() => asked).toEqual([{ enabled: false, groups: ['clinica'] }])
		await page.getByText(EVERYBODY, { exact: true }).click()
		await expect.poll(() => asked.slice(1)).toEqual([{ enabled: false, groups: [] }])
		answers[0].release()
		await expect(page.getByText('El primer guardado no vale.', { exact: true })).toBeVisible()
		answers[1].release()
		await expect(page.getByText('Guardado', { exact: true })).toBeVisible()
		await expect(enabled(page)).not.toBeChecked()
		await expect(who(page, EVERYBODY)).toBeChecked()
	})
})

test('an admin sees which of their files could not be read and why, and has them read again', async ({ page, admin }) => {
	const name = `roto-${randomBytes(3).toString('hex')}.pdf`
	await put(admin, name, fs.readFileSync(path.join(__dirname, '..', 'seam', 'fixtures', 'danado.pdf')))
	// Its exit code says that the file could not be read.
	const id = String(await fileId(admin, name))
	expect(() => occ(['ia:index', id])).toThrow()
	await login(page, admin, TAB)

	await button(page, 'Ver por revisar').click()
	const file = listed(page).filter({ hasText: name })
	await expect(file).toHaveCount(1)
	await expect(file.getByText('archivo dañado', { exact: true })).toBeVisible()
	await expect(button(page, 'Ocultar')).toHaveAttribute('aria-expanded', 'true')

	const again = page.waitForResponse(AGAIN)
	await button(page, 'Leer de nuevo').click()
	const { documents } = (await (await again).json()).ocs.data
	expect(documents.unread).toBe(0)
	await expect(page.getByText('De nuevo en la fila: «IA» los lee en los próximos minutos', { exact: true })).toBeVisible()
	await expect(lacking(page, 'Por revisar: 0')).toBeVisible()
	await expect(listed(page)).toHaveCount(0)
	await expect(button(page, 'Leer de nuevo')).toHaveCount(0)
	expect(occ(['ia:index', '--unread'])).not.toContain(`archivo ${id}:`)
})

test('the documents of a whole centre fit 390 px, and what fails says so', async ({ page, admin }) => {
	await page.setViewportSize({ width: 390, height: 844 })
	await login(page, admin)
	let documents = { ready: 4812, total: 5240, tonight: 400, new: 12, unread: 16 }
	await changeAnswer(page, SETTINGS, (data) => ({ ...data, documents }))
	await open(page, TAB)

	await test.step('the counts', async () => {
		await expect(page.getByText('4.812 de 5.240 listos', { exact: true })).toBeVisible()
		await expect(page.getByText('Los documentos que ya estaban en la suite se suman a esta cuenta la primera noche.', { exact: true })).toBeVisible()
		for (const text of ['Esperan esta noche: 400', 'Nuevos o cambiados: 12', 'Por revisar: 16']) {
			await expect(lacking(page, text)).toBeVisible()
		}
	})

	await test.step('a list or a reading that fails says so, and may be tried again', async () => {
		await page.route(UNREAD, (route) => route.fulfill({ status: 500, body: '' }))
		await button(page, 'Ver por revisar').click()
		await expect(page.getByText('No se pudo cargar la lista. Inténtalo de nuevo.', { exact: true })).toBeVisible()
		await page.unroute(UNREAD)
		await page.route(AGAIN, (route) => route.fulfill({ status: 500, body: '' }))
		await button(page, 'Leer de nuevo').click()
		await expect(page.getByText('No se pudo poner en la fila. Inténtalo de nuevo.', { exact: true })).toBeVisible()
		await expect(lacking(page, 'Por revisar: 16')).toBeVisible()
		await page.unroute(AGAIN)
	})

	await test.step('the files one can open by name, however long, and the rest as a count', async () => {
		const long = 'protocolo_'.repeat(6) + 'urgencia.pdf'
		await page.route(UNREAD, (route) => route.fulfill(ocsAnswer({ files: [{ fileId: 1, name: long, folder: '/Clínica', reason: 'pide contraseña' }], hidden: 15 })))
		await button(page, 'Ver por revisar').click()
		await expect(listed(page)).toHaveText([new RegExp(`${long}\\s*pide contraseña\\s*/Clínica`)])
		await expect(page.getByText('En carpetas que no puedes abrir: 15', { exact: true })).toBeVisible()
		expect(await fits(page)).toBe(true)
		await button(page, 'Ocultar').click()
		await expect(listed(page)).toHaveCount(0)
	})

	await test.step('without Elasticsearch, only who uses it', async () => {
		documents = null
		await open(page, TAB)
		await expect(page.getByText('No se puede saber ahora cómo están: la búsqueda de la suite no responde.', { exact: true })).toBeVisible()
		await expect(enabled(page)).toBeChecked()
		await expect(button(page, 'Leer de nuevo')).toHaveCount(0)
	})

	await test.step('and when the tab does not load, it says so', async () => {
		await page.unroute(SETTINGS)
		await page.route(SETTINGS, (route) => route.fulfill({ status: 500, body: '' }))
		await open(page, TAB)
		await expect(page.getByText('No se pudo cargar «Configuración». Recarga la página.', { exact: true })).toBeVisible()
	})
})

test('a jefatura protects its team\'s folder, takes it back with «Deshacer», and allows it; the others say who is responsible', async ({ page, who }) => {
	const suffix = randomBytes(3).toString('hex')
	const group = `jefaturas-${suffix}`
	const [own, other, rrhh] = [`Unidades/Farmacia ${suffix}`, `Unidades/SOME ${suffix}`, 'Unidades/Recursos Humanos']
	const [ownName, otherName] = [own, other].map((path) => path.replace('/', ' / '))
	occ(['group:add', group])
	occ(['group:adduser', group, who.uid])
	const folders = [own, other, rrhh].map((path) => {
		const id = occ(['groupfolders:create', path]).trim()
		occ(['groupfolders:group', id, group, 'read', 'write'])
		return id
	})
	const team = (folder, jefatura) => ({ id: folder, kind: 'unidad', name: folder, folder, jefatura })
	occ(['config:app:set', 'ia', 'escriba_teams', '--type=array', `--value=${JSON.stringify([team(own, who.uid), team(other, 'otra')])}`])
	occ(['admin-delegation:add', 'OCA\\Ia\\Settings\\Admin', group])
	const row = (name, says, change = '') => new RegExp(`^\\s*${name}\\s*${says}\\s*${change}\\s*$`)
	const [ownRow, otherRow] = [row(ownName, `Responde Jefatura de Farmacia ${suffix}`, 'Proteger'), row(otherName, `Responde Jefatura de SOME ${suffix}`)]
	const ownProtected = row(ownName, `Responde Jefatura de Farmacia ${suffix}`, 'Permitir')
	const always = row('Unidades / Recursos Humanos', 'Siempre protegida')
	try {
		await login(page, who, TAB)
		await expect(used(page)).toHaveText([ownRow, otherRow])
		await expect(closed(page)).toHaveText([always])

		await test.step('protected, with no question before', async () => {
			const save = saved(page, FOLDER)
			await button(page, `Proteger ${ownName}`).click()
			expect(await save).toEqual({ body: { protected: true }, status: 200 })
			await expect(notice(page, `«IA» ya no lee ${ownName}.`)).toBeVisible()
			await expect(used(page)).toHaveText([otherRow])
			await expect(closed(page)).toHaveText([ownProtected, always])
		})

		await test.step('«Deshacer» puts it back', async () => {
			const save = saved(page, FOLDER)
			await undo(page).click()
			expect(await save).toEqual({ body: { protected: false }, status: 200 })
			await expect(used(page)).toHaveText([ownRow, otherRow])
			await expect(closed(page)).toHaveText([always])
		})

		await test.step('protected and left so, it is still protected when the page opens again', async () => {
			const save = saved(page, FOLDER)
			await button(page, `Proteger ${ownName}`).click()
			expect((await save).status).toBe(200)
			await open(page, TAB)
			await expect(closed(page)).toHaveText([ownProtected, always])
		})

		await test.step('allowed, the page says when its files are read', async () => {
			const save = saved(page, FOLDER)
			await button(page, `Permitir ${ownName}`).click()
			expect(await save).toEqual({ body: { protected: false }, status: 200 })
			await expect(notice(page, `«IA» ya puede leer ${ownName}. Sus archivos entran en la fila; los que tienen escaneos o muchas páginas esperan la noche.`)).toBeVisible()
			await expect(used(page)).toHaveText([ownRow, otherRow])
			expect((await ocs(who, 'GET', 'admin/folders')).data.folders.map((folder) => folder.protected)).toEqual([false, true, false])
		})
	} finally {
		occ(['admin-delegation:remove', 'OCA\\Ia\\Settings\\Admin', group])
		occ(['config:app:delete', 'ia', 'escriba_teams'])
		occ(['config:app:delete', 'ia', 'protected_folders'])
		folders.forEach((id) => occ(['groupfolders:delete', '--force', id]))
		occ(['group:delete', group])
	}
})

test('«Carpetas» works with the keyboard alone, fits 390 px, and says what the server refuses', async ({ page, admin }) => {
	await page.setViewportSize({ width: 390, height: 844 })
	const long = `Unidades/${'esterilización_'.repeat(5)}central`
	const longName = long.replace('/', ' / ')
	const isProtected = { 1: false, 2: false }
	const answer = () => ocsAnswer({
		folders: [{ id: 1, path: long }, { id: 2, path: 'Protocolos' }].map((folder) => ({ ...folder, responsible: 'Dirección', protected: isProtected[folder.id], manages: true })),
	})
	await page.route(FOLDERS, (route) => route.fulfill(answer()))
	await login(page, admin, TAB)
	await expect(used(page)).toHaveCount(2)
	await expect(closed(page)).toHaveText(['Ninguna de las que puedes abrir.'])
	expect(await fits(page)).toBe(true)

	for (const [refusal, reason] of [
		[{ status: 403, json: refused('Motivo de prueba del rechazo.') }, 'Motivo de prueba del rechazo.'],
		[{ status: 500, body: '' }, 'No se pudo guardar. Inténtalo de nuevo.'],
	]) {
		await page.route(FOLDER, (route) => route.fulfill(refusal))
		await button(page, 'Proteger Protocolos').click()
		await expect(page.getByText(reason, { exact: true })).toBeVisible()
		await expect(used(page)).toHaveCount(2)
		await expect(undo(page)).toHaveCount(0)
		await page.unroute(FOLDER)
	}

	await test.step('two in a row are sent one after the other, and the focus goes with the folder unless it is elsewhere', async () => {
		const held = { 1: hold(), 2: hold() }
		const sent = []
		await page.route(FOLDER, async (route) => {
			const id = Number(route.request().url().split('/').pop())
			sent.push(id)
			await held[id].until
			isProtected[id] = route.request().postDataJSON().protected
			await route.fulfill(answer())
		})
		await button(page, `Proteger ${longName}`).focus()
		await page.keyboard.press('Enter')
		await expect.poll(() => sent).toEqual([1])
		await page.keyboard.press('Tab')
		await expect(button(page, 'Proteger Protocolos')).toBeFocused()
		await page.keyboard.press('Enter')
		held[1].release()
		await expect.poll(() => sent).toEqual([1, 2])
		await expect(button(page, `Permitir ${longName}`)).toBeVisible()
		await expect(button(page, 'Proteger Protocolos')).toBeFocused()
		held[2].release()
		await expect(button(page, 'Permitir Protocolos')).toBeFocused()
		await expect(used(page)).toHaveText(['Ninguna de las que puedes abrir.'])
		expect(await fits(page)).toBe(true)
	})

	await test.step('«Deshacer» goes with the page it belongs to', async () => {
		await expect(undo(page)).toBeVisible()
		await page.getByRole('tab', { name: 'Escriba Virtual', exact: true }).click()
		await expect(page.getByRole('heading', { name: 'Quién lo usa', exact: true })).toBeVisible()
		await expect(undo(page)).toHaveCount(0)
	})

	await test.step('and when the folders do not load, it says so', async () => {
		await page.route(FOLDERS, (route) => route.fulfill({ status: 500, body: '' }))
		await open(page, TAB)
		await expect(page.getByText('No se pudieron cargar las carpetas. Recarga la página.', { exact: true })).toBeVisible()
		await expect(enabled(page)).toBeVisible()
	})
})
