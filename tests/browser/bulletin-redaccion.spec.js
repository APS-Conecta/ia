// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Redacción», the tab of a Bulletin's sidebar where its Editors choose how long the Resumen is and
// add instructions (APS-Conecta/ia#149): by keyboard, at a phone's width.

const { expect } = require('@playwright/test')
const { randomBytes } = require('node:crypto')
const { refused } = require('./escriba')
const { fits, folder, login, occ, ocs, open, test } = require('./instance')

/** The save of a Bulletin. */
const BULLETIN = /\/api\/v1\/bulletins\/\d+$/
const INSTRUCTIONS = 'Destaca lo que cambia para farmacia.'

test('an Editor chooses the length and adds instructions with the keyboard at 390 px, and both are kept', async ({ page, who }) => {
	const editors = `editores-${randomBytes(3).toString('hex')}`
	occ(['group:add', editors])
	occ(['group:adduser', editors, who.uid])
	occ(['config:app:set', 'ia', 'editor_groups', '--type=array', `--value=${JSON.stringify([editors])}`])
	let id = null
	try {
		// The account's first request, in which Nextcloud copies its example files, can take longer than the poll below waits.
		const source = { type: 'folder', id: String(await folder(who, 'Protocolos')) }
		// The web server keeps app config in APCu for 3 s, which occ can't clear.
		await expect.poll(async () => (await ocs(who, 'GET', 'me')).data.editorGroups.map(({ id }) => id)).toEqual([editors])
		const made = await ocs(who, 'POST', 'bulletins', { name: 'Boletín clínico', editorGroup: editors, sources: [source], readers: [editors], schedule: { kind: 'weekly', day: 1 } })
		expect(made.status).toBe(201)
		id = made.data.bulletin.id
		const hash = `#boletines/${id}`

		const radio = (name) => page.getByRole('group', { name: 'Largo' }).getByRole('radio', { name, exact: true })
		const instructions = page.getByRole('textbox', { name: 'Instrucciones (opcional)' })
		/** Opens the sidebar of the Bulletin on the page and goes to «Redacción» with the arrow keys. */
		const openTab = async () => {
			await page.getByRole('button', { name: 'Editar', exact: true }).click()
			// The Bulletin's Source shows: the sidebar holds what the server sent.
			await expect(page.getByRole('button', { name: 'Quitar Protocolos' })).toBeVisible()
			await page.getByRole('tab', { name: 'Fuentes' }).focus()
			const tab = page.getByRole('tab', { name: 'Redacción' })
			for (let presses = 0; presses < 3; presses++) {
				await page.keyboard.press('ArrowRight')
			}
			await expect(tab).toBeFocused()
			await expect(tab).toHaveAttribute('aria-selected', 'true')
		}

		await page.setViewportSize({ width: 390, height: 844 })
		await login(page, who, hash)
		await openTab()
		await expect(radio('Normal')).toBeChecked()
		await expect(instructions).toHaveValue('')
		await expect(page.getByText('Cuánto se extiende el resumen de cada edición.', { exact: true })).toBeVisible()
		await expect(instructions).toHaveAccessibleDescription('Di qué destacar o cómo escribirlo. «IA» las sigue mientras no contradigan sus reglas.')
		expect(await fits(page, 'aside'), '«Redacción» at 390 px').toBe(true)

		await radio('Normal').focus()
		await page.keyboard.press('ArrowDown')
		await expect(radio('Detallado')).toBeChecked()
		await page.keyboard.press('Tab')
		await expect(instructions).toBeFocused()
		await page.keyboard.type(INSTRUCTIONS)

		await test.step('a refused save says why and keeps what was typed', async () => {
			await page.route(BULLETIN, (route) => route.request().method() === 'PUT' ? route.fulfill({ status: 422, json: refused('Motivo de prueba del rechazo.') }) : route.fallback())
			await page.getByRole('button', { name: 'Guardar', exact: true }).click()
			await expect(page.getByText('Motivo de prueba del rechazo.', { exact: true })).toBeVisible()
			await expect(instructions).toHaveValue(INSTRUCTIONS)
			await page.unroute(BULLETIN)
		})

		await page.getByRole('button', { name: 'Guardar', exact: true }).click()
		await expect(page.getByText('Boletín guardado', { exact: true })).toBeVisible()
		await open(page, hash)
		await openTab()
		await expect(radio('Detallado')).toBeChecked()
		await expect(instructions).toHaveValue(INSTRUCTIONS)
	} finally {
		if (id !== null) {
			await ocs(who, 'DELETE', `bulletins/${id}`)
		}
		occ(['config:app:delete', 'ia', 'editor_groups'])
		occ(['group:delete', editors])
	}
})
