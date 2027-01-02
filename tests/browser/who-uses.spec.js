// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Quiénes usan «IA»», first in «Configuración»'s «General» (APS-Conecta/ia#312): the director opens «IA» to a group,
// whose member then has it in the suite's menu, and «Deshacer» takes it back; whoever else administers «IA» only sees the
// list; the first group of a server without a list is asked about; and what the server refuses is said and changes nothing.

const { expect } = require('@playwright/test')
const { randomBytes } = require('node:crypto')
const { changeAnswer, hold, refused } = require('./escriba')
const { closeAndRemove, fits, login, notice, occ, ocs, ocsAnswer, open, person, test: shared, undo } = require('./instance')

const TAB = '#configuracion'
const SETTINGS = /\/api\/v1\/admin\/settings$/
/** The save of the list. */
const LIST = /\/api\/v1\/admin\/ia-groups$/
const ONLY_READ = 'Lo cambian Dirección, Subdirección y Administración.'
const EVERYBODY = 'Por ahora la usa todo el personal.'
const OTHERS = 'El resto del personal no la ve en su menú.'
/** «IA»'s administration page, which Nextcloud delegates to the jefaturas. */
const ADMIN_PAGE = 'OCA\\Ia\\Settings\\Admin'
/** A name of 48 characters without a space, as a group may have. */
const LONG_NAME = 'jefaturas_'.repeat(4) + 'urgencia'

const list = (page) => page.getByRole('list', { name: 'Quiénes usan «IA»', exact: true })
const listed = (page) => list(page).getByRole('listitem')
const add = (page) => page.getByLabel('Abrir a otro grupo')
const take = (page, name) => page.getByRole('button', { name: `Quitar ${name}`, exact: true })

/**
 * The shared test, with a centre's groups as `centre`: `who` directs it, one of its jefaturas, who are those on the list,
 * and `staff`, a person with a page of their own, is one of its técnicos, who are not.
 */
const test = shared.extend({
	staff: async ({ browser }, use) => {
		const context = await browser.newContext()
		const staff = person()
		await use({ ...staff, page: await context.newPage() })
		await closeAndRemove(context, staff.uid)
		await context.close()
	},
	centre: async ({ who, staff }, use) => {
		const suffix = randomBytes(3).toString('hex')
		const group = (id, name, ...members) => {
			occ(['group:add', `${id}-${suffix}`, `--display-name=${name} ${suffix}`])
			members.forEach((member) => occ(['group:adduser', `${id}-${suffix}`, member.uid]))
			return { id: `${id}-${suffix}`, name: `${name} ${suffix}` }
		}
		const [direccion, jefaturas, tecnicos] = [group('direccion', 'Dirección', who), group('jefaturas', 'Jefaturas', who), group('tecnicos', 'Técnicos', staff)]
		const contract = (key, { id }) => occ(['config:app:set', 'ia', key, '--type=array', `--value=${JSON.stringify([id])}`])
		contract('escriba_managers', direccion)
		// The account's first request, in which Nextcloud copies its example files, can take longer than the poll below waits.
		await ocs(staff, 'GET', 'me')
		contract('ia_groups', jefaturas)
		occ(['admin-delegation:add', ADMIN_PAGE, jefaturas.id])
		// The web server keeps app config in APCu for 3 s.
		await expect.poll(async () => (await ocs(staff, 'GET', 'me')).status).toBe(403)
		await use({ direccion, jefaturas, tecnicos })
		occ(['admin-delegation:remove', ADMIN_PAGE, jefaturas.id])
		occ(['config:app:delete', 'ia', 'ia_groups'])
		occ(['config:app:delete', 'ia', 'escriba_managers'])
		for (const { id } of [direccion, jefaturas, tecnicos]) {
			occ(['group:delete', id])
		}
	},
})

/** Waits until the suite's menu, opened by $page's person, has «IA» in it, or has not. */
async function menuHas(page, has) {
	await expect(async () => {
		await page.goto('/index.php/apps/files/')
		await page.locator('.app-menu__waffle').click()
		await expect(page.locator('.app-menu__grid a')).not.toHaveCount(0)
		await expect(page.locator('.app-menu__grid a[href$="/apps/ia/"]')).toHaveCount(has ? 1 : 0, { timeout: 1_000 })
	}).toPass({ timeout: 60_000 })
}

/** Waits for the next save of the list, and answers the groups it sent and its answer's status. */
async function saving(page) {
	const response = await page.waitForResponse(LIST)
	return [response.request().postDataJSON().groups, response.status()]
}

/** Picks the group named $name in «Abrir a otro grupo», as a person who types it. */
async function pick(page, name) {
	await add(page).click()
	await add(page).fill(name)
	await page.getByRole('option').filter({ hasText: name }).click()
}

/** «General»'s answer $data with the list $groups, for one who may change it unless $allowed is false. */
const withList = (data, groups, allowed = true) => ({ ...data, whoUses: { groups, allowed } })

test('the director opens «IA» to a group, whose member then has it in the menu, and «Deshacer» takes it back', async ({ page, who, staff, centre }) => {
	const { jefaturas, tecnicos } = centre
	await login(staff.page, staff)
	await menuHas(staff.page, false)
	await login(page, who, TAB)

	await test.step('the card is the first one, with the group that keeps the director in, which can\'t be removed', async () => {
		await expect(listed(page)).toHaveText([jefaturas.name, 'Administración'])
		await expect(page.getByRole('main').getByRole('heading', { level: 2 })).toHaveText(['Configuración', 'Quiénes usan «IA»', 'Quién administra «IA»', 'Grupos editores', 'Fuera de horario', 'Modelo'])
		await expect(page.getByText(OTHERS, { exact: true })).toBeVisible()
		await expect(list(page).getByRole('button')).toHaveCount(0)
		await expect(page.getByText(ONLY_READ, { exact: true })).toHaveCount(0)
	})

	await test.step('it is opened to the técnicos', async () => {
		const saved = saving(page)
		await pick(page, tecnicos.name)
		expect(await saved).toEqual([[jefaturas.id, tecnicos.id], 200])
		await expect(notice(page, `${tecnicos.name} ya usa «IA».`)).toBeVisible()
		await expect(listed(page)).toHaveText([jefaturas.name, tecnicos.name, 'Administración'].map((name) => new RegExp(name)))
		await expect(take(page, tecnicos.name)).toBeVisible()
	})

	await test.step('«Deshacer» takes it back', async () => {
		const saved = saving(page)
		await undo(page).click()
		expect(await saved).toEqual([[jefaturas.id], 200])
		await expect(listed(page)).toHaveText([jefaturas.name, 'Administración'])
	})

	await test.step('opened again and left so, a member has «IA» in the menu', async () => {
		const saved = saving(page)
		await pick(page, tecnicos.name)
		expect((await saved)[1]).toBe(200)
		await menuHas(staff.page, true)
		await open(page, TAB)
		await expect(listed(page)).toHaveCount(3)
	})

	await test.step('a group on the list is not offered a second time', async () => {
		const answered = page.waitForResponse((response) => response.url().includes(`/admin/groups?search=${encodeURIComponent(tecnicos.name)}`))
		await add(page).click()
		await add(page).fill(tecnicos.name)
		expect((await (await answered).json()).ocs.data.groups).toEqual([tecnicos])
		await expect(page.getByRole('option').filter({ hasText: tecnicos.name })).toHaveCount(0)
		await page.keyboard.press('Escape')
	})

	await test.step('it is removed, brought back with «Deshacer», and removed for good', async () => {
		for (const [act, groups] of [
			[() => take(page, tecnicos.name).click(), [jefaturas.id]],
			[() => undo(page).click(), [jefaturas.id, tecnicos.id]],
			[() => take(page, tecnicos.name).click(), [jefaturas.id]],
		]) {
			const saved = saving(page)
			await act()
			expect(await saved).toEqual([groups, 200])
			await expect(listed(page)).toHaveCount(groups.length + 1)
		}
		await expect(notice(page, `${tecnicos.name} ya no usa «IA».`)).toBeVisible()
		await menuHas(staff.page, false)
	})
})

test('one who administers «IA» without directing the centre sees the list and has nothing to change it with', async ({ page, who, centre }) => {
	occ(['group:removeuser', centre.direccion.id, who.uid])
	await login(page, who, TAB)
	await expect(listed(page)).toHaveText([centre.jefaturas.name, 'Administración'])
	await expect(page.getByText(ONLY_READ, { exact: true })).toBeVisible()
	await expect(list(page).getByRole('button')).toHaveCount(0)
	await expect(add(page)).toHaveCount(0)
	expect((await ocs(who, 'PUT', 'admin/ia-groups', { groups: [centre.jefaturas.id, centre.tecnicos.id] })).status).toBe(403)

	await test.step('nor on a server without a list', async () => {
		await changeAnswer(page, SETTINGS, (data) => withList(data, null, false))
		await open(page, TAB)
		await expect(page.getByText(EVERYBODY, { exact: true })).toBeVisible()
		await expect(page.getByText(ONLY_READ, { exact: true })).toBeVisible()
		await expect(add(page)).toHaveCount(0)
	})
})

test('on a server without a list, the first group is asked about before it is saved', async ({ page, admin, centre }) => {
	const { jefaturas } = centre
	// As for `staff` in `centre`: the account's first request can take longer than the poll below waits.
	await ocs(admin, 'GET', 'me')
	occ(['config:app:delete', 'ia', 'ia_groups'])
	await expect.poll(async () => (await ocs(admin, 'GET', 'admin/settings')).data.whoUses.groups).toBe(null)
	const sent = []
	page.on('request', (request) => LIST.test(request.url()) && sent.push(request.postDataJSON()))
	await login(page, admin, TAB)
	await expect(page.getByText(EVERYBODY, { exact: true })).toBeVisible()
	await expect(page.getByText(OTHERS, { exact: true })).toHaveCount(0)
	await expect(list(page)).toHaveCount(0)

	const dialog = page.getByRole('dialog', { name: '¿Limitar «IA» a este grupo?', exact: true })
	await pick(page, jefaturas.name)
	await expect(dialog.getByText(`Desde ahora la usan solo ${jefaturas.name} y Administración. El resto del personal deja de verla en su menú, hasta que agregues sus grupos.`, { exact: true })).toBeVisible()
	await dialog.getByRole('button', { name: 'Cancelar', exact: true }).click()
	await expect(dialog).toHaveCount(0)
	await expect(page.getByText(EVERYBODY, { exact: true })).toBeVisible()
	expect(sent).toEqual([])

	const saved = saving(page)
	await pick(page, jefaturas.name)
	await dialog.getByRole('button', { name: 'Limitar «IA»', exact: true }).click()
	expect(await saved).toEqual([[jefaturas.id], 200])
	await expect(page.getByText('Guardado', { exact: true })).toBeVisible()
	await expect(listed(page)).toHaveText([jefaturas.name, 'Administración'])
	// Back to everybody there is no way from here: the page offers none.
	await expect(undo(page)).toHaveCount(0)
	expect(sent).toEqual([{ groups: [jefaturas.id] }])
})

test('a refused save says why and changes nothing, and two in a row are both kept', async ({ page, admin }) => {
	const groups = [{ id: 'jefaturas', name: 'Jefaturas', fixed: true }, { id: 'tecnicos', name: 'Técnicos', fixed: false }, { id: 'clinicos', name: 'Clínicos', fixed: false }]
	await changeAnswer(page, SETTINGS, (data) => withList(data, groups))
	await login(page, admin, TAB)
	await expect(listed(page)).toHaveCount(4)

	for (const [answer, reason] of [
		[{ status: 422, json: refused('Motivo de prueba del rechazo.') }, 'Motivo de prueba del rechazo.'],
		[{ status: 500, body: '' }, 'No se pudo guardar. Inténtalo de nuevo.'],
	]) {
		await page.route(LIST, (route) => route.fulfill(answer))
		await take(page, 'Técnicos').click()
		await expect(page.getByText(reason, { exact: true })).toBeVisible()
		await expect(listed(page)).toHaveCount(4)
		await page.unroute(LIST)
	}

	await test.step('the second, asked while the first is on its way, keeps what the first changed', async () => {
		const held = hold()
		const sent = []
		await page.route(LIST, async (route) => {
			const ids = route.request().postDataJSON().groups
			sent.push(ids)
			await held.until
			await route.fulfill(ocsAnswer(withList({}, groups.filter(({ id }) => ids.includes(id)))))
		})
		await take(page, 'Técnicos').click()
		await take(page, 'Clínicos').click()
		await expect.poll(() => sent).toEqual([['jefaturas', 'clinicos']])
		held.release()
		await expect(listed(page)).toHaveText(['Jefaturas', 'Administración'])
		expect(sent).toEqual([['jefaturas', 'clinicos'], ['jefaturas']])
	})

	await test.step('«Deshacer» goes with the page it belongs to', async () => {
		await expect(undo(page)).toBeVisible()
		await page.getByRole('tab', { name: 'Escriba Virtual', exact: true }).click()
		await expect(page.getByRole('heading', { name: 'Quién lo usa', exact: true })).toBeVisible()
		await expect(undo(page)).toHaveCount(0)
	})
})

for (const [width, height] of [[390, 844], [1366, 768]]) {
	test(`the card works with the keyboard alone and fits ${width} px, however long a group's name`, async ({ page, admin }) => {
		await page.setViewportSize({ width, height })
		let groups = [{ id: 'jefaturas', name: LONG_NAME, fixed: true }, { id: 'largo', name: `${LONG_NAME}_noche`, fixed: false }]
		await changeAnswer(page, SETTINGS, (data) => withList(data, groups))
		await page.route(/\/api\/v1\/admin\/groups\?search=/, (route) => route.fulfill(ocsAnswer({ groups: [{ id: 'admin', name: 'admin' }, { id: 'tecnicos', name: 'Técnicos' }] })))
		await page.route(LIST, (route) => {
			const ids = route.request().postDataJSON().groups
			groups = [...groups, { id: 'tecnicos', name: 'Técnicos', fixed: false }].filter(({ id }) => ids.includes(id))
			return route.fulfill(ocsAnswer(withList({}, groups)))
		})
		await login(page, admin, TAB)
		await expect(listed(page)).toHaveCount(3)
		expect(await fits(page), 'the card').toBe(true)
		// A name is cut at the card's edge, never past it.
		expect(await listed(page).evaluateAll((items) => items.every((item) => item.getBoundingClientRect().right <= item.parentElement.getBoundingClientRect().right + 1))).toBe(true)

		await take(page, `${LONG_NAME}_noche`).focus()
		await page.keyboard.press('Enter')
		await expect(listed(page)).toHaveCount(2)
		await expect(list(page), 'the focus stays in the card').toBeFocused()
		await page.keyboard.press('Tab')
		await expect(add(page)).toBeFocused()
		await page.keyboard.press('ArrowDown')
		await expect(page.getByRole('option')).toHaveText([/Técnicos/])
		await page.keyboard.press('Enter')
		await expect(listed(page)).toHaveText([LONG_NAME, 'Técnicos', 'Administración'].map((name) => new RegExp(name)))
		expect(await fits(page), 'the card with another group').toBe(true)
	})
}
