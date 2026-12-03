// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Escriba Virtual»'s section of the «IA» admin page (APS-Conecta/ia#64): an admin turns it off and
// on and limits it to groups, and «IA»'s navigation follows; the Letterhead preview comes from
// theming, and a refused save says why. «Estado», at the top of the same page (#65), shows the
// Speech model, the Pieces waiting and the Recordings' disk.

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
/** «Estado»'s answer. */
const ESTADO = /\/api\/v1\/admin\/estado$/
/** A gibibyte, as «Estado» counts the Recordings' disk. */
const GIB = 1024 ** 3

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

/** Waits for the section's next save and answers its request's body and its response's status. */
async function saved(page) {
	const response = await page.waitForResponse((response) => ESCRIBA.test(response.url()) && response.request().method() === 'PUT')
	return { body: response.request().postDataJSON(), status: response.status() }
}

/** Flips the section's switch, as a person clicks its label, and answers the save's request and response. */
async function flip(page) {
	const save = saved(page)
	await page.getByText(SWITCH, { exact: true }).click()
	return save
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
			const save = saved(page)
			const picker = page.getByLabel('Grupos que lo usan')
			await picker.click()
			await picker.fill(groupName)
			// NcSelect ellipsises a long option's name in the middle: its text holds the whole name.
			await page.getByRole('option').filter({ hasText: groupName }).click()
			expect(await save).toEqual({ body: { enabled: true, groups: [group] }, status: 200 })
			await expect(page.getByText('Lo usan solo los miembros de estos grupos.')).toBeVisible()
			expect(await offered(page)).toBe(false)
		})
	} finally {
		occ(['group:delete', group])
	}
})

/**
 * Opens the admin page with «Estado»'s answer changed by $change (its data, as the server sent it),
 * and answers the data it shows.
 */
async function estadoAs(page, change) {
	await page.route(ESTADO, async (route) => {
		const response = await route.fetch()
		const json = await response.json()
		json.ocs.data = change(json.ocs.data)
		await route.fulfill({ response, json })
	})
	const answered = page.waitForResponse(ESTADO)
	await page.goto(SETTINGS)
	const data = (await (await answered).json()).ocs.data
	await page.unroute(ESTADO)
	return data
}

/** What «Estado» shows beside one of its terms («Modelo de voz», «Libre» …). */
const shown = (page, term) => page.locator('dt', { hasText: new RegExp(`^${term}$`) }).locator('xpath=following-sibling::dd[1]')

test('«Estado» shows the Speech model, the Pieces waiting and the Recordings\' disk, never naming the engine', async ({ page, admin }) => {
	await login(page, admin)

	await test.step('as the server answers: the Speech model\'s line, the Pieces waiting and the disk, outside the backups', async () => {
		const estado = await estadoAs(page, (data) => data)
		await expect(shown(page, 'Modelo de voz')).toContainText(/Responde|No responde|Sin comprobar todavía/)
		await expect(shown(page, 'Piezas de grabación por transcribir')).toHaveText(String(estado.waiting.pieces))
		await expect(page.getByRole('heading', { name: 'Grabaciones', exact: true })).toBeVisible()
		await expect(page.getByRole('note').filter({ hasText: 'Las grabaciones no entran en las copias de seguridad.' })).toBeVisible()
		await expect(shown(page, 'Usado por las grabaciones')).toHaveText(/\d B|KB|MB|GB/)
		await expect(page.locator('body')).not.toContainText(/parakeet|sherpa|nvidia/i)
	})

	await test.step('the Speech model down past the alert, Pieces waiting and the disk filling up', async () => {
		await estadoAs(page, (data) => ({
			...data,
			speech: { state: 'down', since: Math.floor(Date.now() / 1000) - 3600, answered: null, alerted: true, provider: true },
			waiting: { ...data.waiting, pieces: 7 },
			disk: { used: 3 * GIB, free: 4 * GIB },
		}))
		await expect(shown(page, 'Modelo de voz')).toContainText('No responde')
		await expect(page.getByRole('note').filter({ hasText: 'El modelo de voz no responde desde' })).toBeVisible()
		await expect(shown(page, 'Piezas de grabación por transcribir')).toHaveText('7')
		await expect(shown(page, 'Usado por las grabaciones')).toHaveText('3 GB')
		await expect(shown(page, 'Libre')).toHaveText('4 GB')
	})

	await test.step('no provider for the Speech model, and a disk whose free space is not known', async () => {
		await estadoAs(page, (data) => ({ ...data, speech: { ...data.speech, provider: false }, disk: { used: 0, free: null } }))
		await expect(page.getByRole('alert').filter({ hasText: 'Ningún proveedor responde core:audio2text' })).toBeVisible()
		await expect(shown(page, 'Libre')).toHaveText('No se sabe')
	})

	await test.step('a refused «Estado» says so', async () => {
		await page.route(ESTADO, (route) => route.fulfill({ status: 500, body: '' }))
		await page.goto(SETTINGS)
		await expect(page.getByText('No se pudo cargar «Estado». Recarga la página.', { exact: true })).toBeVisible()
		await page.unroute(ESTADO)
	})
})
