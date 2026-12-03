// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Escriba Virtual»'s section of the «IA» admin page (APS-Conecta/ia#64): an admin turns it off and
// on and limits it to groups, and «IA»'s navigation follows; the Letterhead preview comes from
// theming, and a refused save says why.

const { randomBytes } = require('node:crypto')
const { expect, test: base } = require('@playwright/test')
const { login, occ, person, remove } = require('./instance')
const { refused } = require('./escriba')

/** The «IA» admin page. */
const SETTINGS = '/index.php/settings/admin/ia'
/** «IA»'s page, where the navigation is. */
const IA = '/index.php/apps/ia/'
/** The save of «Escriba Virtual»'s section. */
const ESCRIBA = /\/api\/v1\/admin\/escriba$/

/** Each test's admin: a fresh account in the admin group, removed afterwards with the settings it changed. */
const test = base.extend({
	admin: async ({}, use) => {
		const admin = person()
		occ(['group:adduser', 'admin', admin.uid])
		await use(admin)
		remove(admin.uid)
		occ(['config:app:delete', 'ia', 'escriba_enabled'])
		occ(['config:app:delete', 'ia', 'escriba_groups'])
		occ(['theming:config', 'name', '--reset'])
	},
})

/**
 * Opens «IA» as an admin and answers whether its navigation offers «Escriba Virtual», once it shows
 * «Estado»: both come from the same answer about the caller.
 */
async function offered(page) {
	await page.goto(IA)
	await expect(page.getByRole('link', { name: 'Estado' })).toBeVisible()
	return page.getByRole('link', { name: 'Escriba Virtual' }).isVisible()
}

/** The section's switch, a checkbox to assistive technology, and its label. */
const SWITCH = '«Escriba Virtual» encendido'

/** Flips the section's switch, as a person clicks its label, and answers the save's request and response. */
async function flip(page) {
	const saved = page.waitForResponse((response) => ESCRIBA.test(response.url()) && response.request().method() === 'PUT')
	await page.getByText(SWITCH, { exact: true }).click()
	const response = await saved
	return { body: response.request().postDataJSON(), status: response.status() }
}

test('an admin turns «Escriba Virtual» off and on and limits it to a group, and «IA»\'s navigation follows', async ({ page, admin }) => {
	const establishment = `CESFAM Las Quilas ${randomBytes(3).toString('hex')}`
	occ(['theming:config', 'name', establishment])
	const suffix = randomBytes(3).toString('hex')
	const group = `secretarias-${suffix}`
	const groupName = `Secretarías de actas ${suffix}`
	occ(['group:add', group, `--display-name=${groupName}`])
	try {
		await login(page, admin)
		await page.goto(SETTINGS)
		const enabled = page.getByRole('checkbox', { name: SWITCH })

		await test.step('the section shows it on for all staff, the letterhead from theming and the fixed facts', async () => {
			await expect(enabled).toBeChecked()
			await expect(page.getByRole('heading', { name: 'Escriba Virtual', exact: true })).toBeVisible()
			await expect(page.getByText('Lo usa todo el personal.')).toBeVisible()
			const letterhead = page.getByRole('figure', { name: 'Membrete de las actas' })
			await expect(letterhead.getByText(establishment, { exact: true })).toBeVisible()
			await expect(letterhead.getByRole('img', { name: 'Logo del establecimiento' })).toBeVisible()
			await expect(page.getByRole('link', { name: 'Cambiar en Diseño' })).toHaveAttribute('href', /\/settings\/admin\/theming$/)
			await expect(page.getByText('La grabación y la transcripción se borran al finalizar el acta, o un día después de escrita.')).toBeVisible()
			await expect(page.getByText('Idioma: español.')).toBeVisible()
		})

		await test.step('a refused save says why and leaves the switch as it was', async () => {
			await page.route(ESCRIBA, (route) => route.fulfill({ status: 422, json: refused('Motivo de prueba del rechazo.') }))
			expect((await flip(page)).status).toBe(422)
			await expect(page.getByText('Motivo de prueba del rechazo.')).toBeVisible()
			await expect(enabled).toBeChecked()
			await page.unroute(ESCRIBA)
		})

		await test.step('turned off, «IA»\'s navigation leaves it out; on again, it is back', async () => {
			expect(await flip(page)).toEqual({ body: { enabled: false, groups: [] }, status: 200 })
			expect(await offered(page)).toBe(false)
			await page.goto(SETTINGS)
			await expect(enabled).not.toBeChecked()
			expect(await flip(page)).toEqual({ body: { enabled: true, groups: [] }, status: 200 })
			expect(await offered(page)).toBe(true)
		})

		await test.step('limited to a group the admin is not in, their navigation leaves it out', async () => {
			await page.goto(SETTINGS)
			const saved = page.waitForResponse((response) => ESCRIBA.test(response.url()) && response.request().method() === 'PUT')
			const picker = page.getByLabel('Grupos que lo usan')
			await picker.click()
			await picker.fill(groupName)
			// NcSelect ellipsises a long option's name in the middle: its text holds the whole name.
			await page.getByRole('option').filter({ hasText: groupName }).click()
			const response = await saved
			expect({ body: response.request().postDataJSON(), status: response.status() }).toEqual({ body: { enabled: true, groups: [group] }, status: 200 })
			await expect(page.getByText('Lo usan solo los miembros de estos grupos.')).toBeVisible()
			expect(await offered(page)).toBe(false)
		})
	} finally {
		occ(['group:delete', group])
	}
})
