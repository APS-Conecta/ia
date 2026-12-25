// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Configuración», at the foot of «IA»'s menu (APS-Conecta/ia#218, #219): an admin changes the Editor
// groups and Off hours under «General» and both are kept; Nextcloud's administration page and the
// address «Escriba Virtual»'s own «Configuración» had lead there; its tabs work with the arrow keys
// and at a phone's width; and it waits for who the person is.

const { expect } = require('@playwright/test')
const { randomBytes } = require('node:crypto')
const { changeAnswer, hold, refused } = require('./escriba')
const { login, occ, open, shown, test } = require('./instance')

/** The read and the save of «General»'s Editor groups and Off hours. */
const SAVE = /\/api\/v1\/admin\/settings$/
/** «Estado»'s answer. */
const ESTADO = /\/api\/v1\/admin\/estado$/
/** The answer about who the person is. */
const ME = /\/api\/v1\/me$/

/** Waits for «General»'s next save and answers its response's status. */
const saved = (page) => page.waitForResponse((response) => SAVE.test(response.url()) && response.request().method() === 'PUT').then((response) => response.status())

/** Whether the page and its tabs fit the window with no sideways scroll. */
const fits = (page) => page.evaluate(() => [document.querySelector('main'), ...document.querySelectorAll('[role=tab]')].every((element) => element.getBoundingClientRect().right <= window.innerWidth && element.scrollWidth <= element.clientWidth + 1))

/** The terms on the page whose text runs under its value. */
function covered(page) {
	return page.evaluate(() => [...document.querySelectorAll('dt')].filter((term) => {
		const text = document.createRange()
		text.selectNodeContents(term)
		return text.getBoundingClientRect().right > term.nextElementSibling.getBoundingClientRect().left
	}).map((term) => term.textContent))
}

test('an admin changes the Editor groups and Off hours in «Configuración», and both are kept after a reload', async ({ page, admin }) => {
	const suffix = randomBytes(3).toString('hex')
	const group = `editores-${suffix}`
	const groupName = `Editores de boletines ${suffix}`
	occ(['group:add', group, `--display-name=${groupName}`])
	try {
		await login(page, admin)
		await page.locator('a[href="#configuracion"]').click()
		await expect(page.getByRole('heading', { name: 'Configuración', level: 2 })).toBeVisible()
		await expect(page.getByRole('list', { name: 'Quién administra «IA»' }).getByRole('listitem').filter({ hasText: 'admin' })).toBeVisible()
		await expect(page.getByRole('heading', { name: 'Modelo', exact: true })).toBeVisible()
		await expect(shown(page, 'Modelo de voz')).toHaveText('parakeet')

		const picker = page.getByLabel('Grupos editores')
		await picker.click()
		await picker.fill(groupName)
		let save = saved(page)
		await page.getByRole('option').filter({ hasText: groupName }).click()
		expect(await save).toBe(200)
		await expect(page.getByText('Guardado', { exact: true })).toBeVisible()
		for (const [label, time] of [['Desde', '21:30'], ['Hasta', '05:15']]) {
			save = saved(page)
			await page.getByLabel(label).fill(time)
			expect(await save).toBe(200)
		}

		await page.reload()
		await expect(page.getByLabel('Desde')).toHaveValue('21:30')
		await expect(page.getByLabel('Hasta')).toHaveValue('05:15')
		await expect(page.locator('.vs__selected').filter({ hasText: groupName })).toBeVisible()
	} finally {
		occ(['config:app:delete', 'ia', 'editor_groups'])
		occ(['config:app:delete', 'ia', 'off_hours'])
		occ(['group:delete', group])
	}
})

test('Nextcloud\'s administration page for «IA» leads to «Configuración»', async ({ page, admin }) => {
	await login(page, admin)
	await page.goto('/index.php/settings/admin/ia')
	await page.getByRole('link', { name: 'Ir a «Configuración»', exact: true }).click()
	await expect(page).toHaveURL(/\/apps\/ia\/#configuracion$/)
	await expect(page.getByRole('heading', { name: 'Configuración', level: 2 })).toBeVisible()
})

test('«Configuración»\'s tabs work with the arrow keys and at 390 px', async ({ page, admin }) => {
	await page.setViewportSize({ width: 390, height: 844 })
	await login(page, admin)
	await open(page, '#configuracion')
	const general = page.getByRole('tab', { name: 'General', exact: true })
	const escriba = page.getByRole('tab', { name: 'Escriba Virtual', exact: true })
	const estado = page.getByRole('tab', { name: 'Estado', exact: true })
	await expect(page.getByRole('tab')).toHaveText(['General', 'Escriba Virtual', 'Estado'])
	await expect(general).toHaveAttribute('aria-selected', 'true')
	await expect(shown(page, 'Modelo de voz')).toBeVisible()
	expect(await fits(page), '«General» at 390 px').toBe(true)
	await general.focus()

	const voice = shown(page, 'Modelo de voz')
	const users = page.getByText('Lo usa todo el personal.', { exact: true })
	const last = shown(page, 'Último trabajo terminado')
	for (const [key, tab, hash, data] of [
		['ArrowRight', escriba, /#configuracion\/escriba$/, users],
		['ArrowRight', estado, /#configuracion\/estado$/, last],
		['ArrowRight', general, /#configuracion$/, voice],
		['ArrowLeft', estado, /#configuracion\/estado$/, last],
		['ArrowLeft', escriba, /#configuracion\/escriba$/, users],
		['ArrowLeft', general, /#configuracion$/, voice],
	]) {
		await page.keyboard.press(key)
		await expect(tab).toBeFocused()
		await expect(tab).toHaveAttribute('aria-selected', 'true')
		await expect(page).toHaveURL(hash)
		// The tab's data shows: the page is as wide as it gets.
		await expect(data).toBeVisible()
		expect(await fits(page), `the tab at ${hash} at 390 px`).toBe(true)
	}
})

test('the address «Escriba Virtual»\'s «Configuración» had leads an admin to the tab', async ({ page, admin }) => {
	await login(page, admin, '#escriba/configuracion')
	await expect(page.getByRole('tab', { name: 'Escriba Virtual', exact: true })).toHaveAttribute('aria-selected', 'true')
	await expect(page.getByRole('heading', { name: 'Dónde se guardan las actas', exact: true })).toBeVisible()
	// The two addresses are one place: the other tabs work from it.
	await page.getByRole('tab', { name: 'General', exact: true }).click()
	await expect(shown(page, 'Modelo de voz')).toBeVisible()
})

test('«Configuración» shows its tabs once the server says the person administers «IA»', async ({ page, admin }) => {
	const microphone = page.getByRole('heading', { name: 'Micrófono de este equipo', exact: true })
	await login(page, admin)

	await test.step('while the answer is on its way, neither the tabs nor the staff\'s part', async () => {
		const held = hold()
		await changeAnswer(page, ME, async (data) => {
			await held.until
			return data
		})
		await open(page, '#configuracion')
		await expect(page.getByRole('heading', { name: 'Configuración', level: 2 })).toBeVisible()
		await expect(page.getByRole('tab')).toHaveCount(0)
		await expect(microphone).toHaveCount(0)
		held.release()
		await expect(page.getByRole('tab')).toHaveCount(3)
		await page.unroute(ME)
	})

	await test.step('when it fails, the staff\'s part', async () => {
		await page.route(ME, (route) => route.fulfill({ status: 500, body: '' }))
		await open(page, '#configuracion')
		await expect(microphone).toBeVisible()
		await expect(page.getByRole('tab')).toHaveCount(0)
		await page.unroute(ME)
	})

	await test.step('staff for whom «Escriba Virtual» is off have nothing in it, and no way in', async () => {
		await changeAnswer(page, ME, (data) => ({ ...data, admin: false, escriba: false, editorGroups: [{ id: 'editores', name: 'Editores' }] }))
		await open(page)
		// «Documentos» comes from the same answer.
		await expect(page.getByRole('link', { name: 'Documentos', exact: true })).toBeVisible()
		await expect(page.locator('a[href="#configuracion"]')).toHaveCount(0)
		await page.unroute(ME)
	})
})

for (const width of [390, 1280]) {
	test(`«Estado» with its data fits ${width} px, and no term runs under its value`, async ({ page, admin }) => {
		await page.setViewportSize({ width, height: 844 })
		await login(page, admin, '#configuracion/estado')
		await expect(shown(page, 'Último trabajo terminado')).toBeVisible()
		expect(await covered(page)).toEqual([])
		expect(await fits(page)).toBe(true)
	})
}

test('«Configuración» says when a Model is not set, when the server refuses and when nothing needs attention', async ({ page, admin }) => {
	await login(page, admin)

	await test.step('no Model or Speech model set, and a refused save says why', async () => {
		await changeAnswer(page, SAVE, (data) => ({ ...data, models: { model: '', speech: '' } }))
		await open(page, '#configuracion')
		await expect(page.getByText('Sin configurar', { exact: true })).toHaveCount(2)
		await page.unroute(SAVE)
		await page.route(SAVE, (route) => route.fulfill({ status: 422, json: refused('Motivo de prueba del rechazo.') }))
		const save = saved(page)
		await page.getByLabel('Desde').fill('21:00')
		expect(await save).toBe(422)
		await expect(page.getByText('Motivo de prueba del rechazo.', { exact: true })).toBeVisible()
		await page.unroute(SAVE)
	})

	await test.step('a tab the hash does not name is «General», whose refused load says so', async () => {
		await page.route(SAVE, (route) => route.fulfill({ status: 500, body: '' }))
		await open(page, '#configuracion/otra')
		await expect(page.getByRole('tab', { name: 'General', exact: true })).toHaveAttribute('aria-selected', 'true')
		await expect(page.getByText('No se pudo cargar «Configuración». Recarga la página.', { exact: true })).toBeVisible()
		await page.unroute(SAVE)
	})

	await test.step('with no Interrumpida Meeting and no failure, nothing needs attention', async () => {
		await changeAnswer(page, ESTADO, (data) => ({ ...data, interrupted: [], failed: [] }))
		await open(page, '#configuracion/estado')
		await expect(page.getByText('Nada requiere tu atención.', { exact: true })).toBeVisible()
		await page.unroute(ESTADO)
	})
})
