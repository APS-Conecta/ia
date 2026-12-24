// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Configuración», at the foot of «IA»'s menu (APS-Conecta/ia#218): an admin changes the Editor
// groups and Off hours under «General» and both are kept; Nextcloud's administration page leads
// there; its tabs work with the arrow keys and at a phone's width.

const { expect, test: base } = require('@playwright/test')
const { randomBytes } = require('node:crypto')
const { login, occ, open, person, remove } = require('./instance')

/** The save of «General»'s Editor groups and Off hours. */
const SAVE = /\/api\/v1\/admin\/settings$/

/** Each test's admin: a fresh account in the admin group, removed afterwards. */
const test = base.extend({
	admin: async ({}, use) => {
		const admin = person()
		occ(['group:adduser', 'admin', admin.uid])
		await use(admin)
		remove(admin.uid)
	},
})

/** Waits for «General»'s next save and answers its response's status. */
const saved = (page) => page.waitForResponse((response) => SAVE.test(response.url()) && response.request().method() === 'PUT').then((response) => response.status())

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
		await expect(page.locator('dt', { hasText: /^Modelo de voz$/ }).locator('xpath=following-sibling::dd[1]')).toHaveText('parakeet')

		const picker = page.getByLabel('Grupos editores')
		await picker.click()
		await picker.fill(groupName)
		let save = saved(page)
		await page.getByRole('option').filter({ hasText: groupName }).click()
		expect(await save).toBe(200)
		await expect(page.getByText('Guardado', { exact: true }).last()).toBeVisible()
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
	const estado = page.getByRole('tab', { name: 'Estado', exact: true })
	const fits = () => page.evaluate(() => [document.querySelector('main'), ...document.querySelectorAll('[role=tab]')].every((element) => element.getBoundingClientRect().right <= window.innerWidth && element.scrollWidth <= element.clientWidth + 1))
	await expect(page.getByRole('tab')).toHaveCount(2)
	await expect(general).toHaveAttribute('aria-selected', 'true')
	await expect(page.getByRole('heading', { name: 'Grupos editores', exact: true })).toBeVisible()
	expect(await fits(), '«General» at 390 px').toBe(true)
	await general.focus()

	for (const [key, tab, hash, heading] of [
		['ArrowRight', estado, /#configuracion\/estado$/, 'Modelos'],
		['ArrowRight', general, /#configuracion$/, 'Grupos editores'],
		['ArrowLeft', estado, /#configuracion\/estado$/, 'Modelos'],
		['ArrowLeft', general, /#configuracion$/, 'Grupos editores'],
	]) {
		await page.keyboard.press(key)
		await expect(tab).toBeFocused()
		await expect(tab).toHaveAttribute('aria-selected', 'true')
		await expect(page).toHaveURL(hash)
		await expect(page.getByRole('heading', { name: heading, exact: true })).toBeVisible()
		expect(await fits(), `${heading} at 390 px`).toBe(true)
	}
})
