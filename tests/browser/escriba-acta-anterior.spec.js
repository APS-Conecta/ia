// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The Acta anterior on «Nueva acta» (APS-Conecta/ia#60): the picker lists the Secretario's Actas
// that have a file; choosing one copies its header and Destination into the form and offers its
// Pendientes and Acuerdos, read from the corrected file, for the Tabla. The Actas are of Meetings
// with no text, written at once without the Model, then corrected through WebDAV with Seam 1's
// fixture acta-anterior-corregida.odt.

const fs = require('node:fs')
const path = require('node:path')
const { BASE, credentials, dav, destination, folder, login } = require('./instance')
const { DESTINATION, MEETINGS, expect, refused, test } = require('./escriba')

/** An Acta anterior's Carry-over. */
const CARRY_OVER = /\/api\/v1\/meetings\/\d+\/carry-over$/
/** The corrected Acta anterior, Seam 1's fixture. */
const CORRECTED = fs.readFileSync(path.join(__dirname, '..', 'seam', 'fixtures', 'acta-anterior-corregida.odt'))

/** The option $title of an open NcSelect: it ellipsises a long one's name in the middle, its text holds it whole. */
const option = (page, title) => page.getByRole('option').filter({ hasText: title })

/** A request of $who's to the instance, as their client would make it. */
async function as(who, method, url, body, headers = {}) {
	const response = await fetch(BASE + url, {
		method,
		body,
		headers: { ...credentials(who), ...headers },
	})
	expect(response.ok, `${method} ${url} answered ${response.status}`).toBe(true)
	return response
}

/** An OCS call of $who's to «IA»'s API, answered with its data. */
async function ocs(who, method, url, body) {
	const response = await as(who, method, `/ocs/v2.php/apps/ia/api/v1/${url}`, body === undefined ? undefined : JSON.stringify(body), {
		'OCS-APIRequest': 'true', Accept: 'application/json', 'Content-Type': 'application/json',
	})
	return (await response.json()).ocs.data
}

/** Starts and ends a Meeting of $who's with $header, its Acta going to the folder $folder, and answers its Acta's path in their Files. */
async function acta(who, folder, header) {
	const { meeting } = await ocs(who, 'POST', 'meetings', { ...header, folder, consent: true })
	const ended = (await ocs(who, 'POST', `meetings/${meeting.id}/end`)).meeting
	expect(ended.state).toBe('ready')
	return `${ended.acta.folder}/${ended.acta.name}`
}

/** Puts $content at $who's file $name, as their client would. */
const put = (who, name, content) => as(who, 'PUT', dav(who, name), content)

test('choosing an Acta anterior copies its header and offers its corrected Pendientes and Acuerdos for the Tabla', async ({ page, who }) => {
	const tag = Date.now().toString(36)
	const council = `Consejo ${tag}`
	const councilFolder = await folder(who, council)
	await destination(who, councilFolder)
	const home = (await ocs(who, 'GET', 'destinations')).destinations.find((one) => one.default).folder
	const corrected = await acta(who, councilFolder, {
		title: `Consejo técnico ${tag}`,
		place: `Sala de reuniones ${tag}`,
		presides: `Carolina Fuentes ${tag} — Directora`,
		attendees: `Ana Pérez ${tag} — Enfermera coordinadora\nLuis Soto ${tag}`,
		excused: `Pedro Soto ${tag}`,
	})
	await put(who, corrected, CORRECTED)
	await acta(who, home, { title: `Reunión de sector ${tag}` })
	const gone = await acta(who, home, { title: `Reunión sin acta ${tag}` })
	await as(who, 'DELETE', dav(who, gone))

	await login(page, who, '#escriba/nueva')
	const picker = page.getByLabel('Acta anterior', { exact: true })

	await test.step('the picker lists only the Actas that have a file', async () => {
		await picker.click()
		await expect(option(page, `Consejo técnico ${tag}`)).toBeVisible()
		await expect(option(page, `Reunión sin acta ${tag}`)).toHaveCount(0)
	})

	await test.step('choosing it copies the header and the Destination, never «Se excusan»', async () => {
		await expect(page.getByText(`/${DESTINATION} (predeterminado)`, { exact: true })).toBeVisible()
		await option(page, `Consejo técnico ${tag}`).click()
		await expect(page.getByLabel('Título o tipo de reunión', { exact: true })).toHaveValue(`Consejo técnico ${tag}`)
		await expect(page.getByLabel('Lugar', { exact: true })).toHaveValue(`Sala de reuniones ${tag}`)
		await expect(page.getByLabel('Preside', { exact: true })).toHaveValue(`Carolina Fuentes ${tag} — Directora`)
		await expect(page.getByLabel('Asistentes', { exact: true })).toHaveValue(`Ana Pérez ${tag} — Enfermera coordinadora\nLuis Soto ${tag}`)
		await expect(page.getByLabel('Se excusan', { exact: true })).toHaveValue('')
		await expect(page.getByText(`/${council}`, { exact: true })).toBeVisible()
	})

	const offered = page.getByRole('list', { name: 'Para agregar a la Tabla' })
	await test.step('its corrected Pendientes and Acuerdos are offered, and each one added becomes the last line of the Tabla', async () => {
		await expect(offered.getByRole('listitem')).toHaveText([
			/Pendiente: Definir el horario de extensión de diciembre/,
			/Pendiente: Actualizar el mural del pasillo/,
			/Seguimiento del acuerdo 1: Revisar el stock de insumos de curación/,
			/Seguimiento del acuerdo 2: Coordinar la campaña de influenza con los colegios del sector/,
			/Seguimiento de un acuerdo: Presentar el informe de listas de espera/,
		])
		const tabla = page.getByLabel('Tabla (opcional)', { exact: true })
		const add = (text) => offered.getByRole('listitem').filter({ hasText: text }).getByRole('button', { name: 'Agregar a la Tabla' }).click()
		await add('Seguimiento del acuerdo 1:')
		await expect(tabla).toHaveValue('Seguimiento del acuerdo 1: Revisar el stock de insumos de curación')
		await add('Pendiente: Actualizar')
		await expect(tabla).toHaveValue('Seguimiento del acuerdo 1: Revisar el stock de insumos de curación\nPendiente: Actualizar el mural del pasillo')
		await expect(offered.getByRole('listitem')).toHaveCount(3)
	})

	await test.step('a heading the Acta anterior lost is said', async () => {
		const notice = 'El acta anterior ya no tiene el título «PENDIENTES»: no se ofrece ningún pendiente.'
		await page.route(CARRY_OVER, async (route) => {
			const response = await route.fetch()
			const json = await response.json()
			Object.assign(json.ocs.data.carryOver, { items: [], notices: [notice] })
			await route.fulfill({ response, json })
		}, { times: 1 })
		await picker.click()
		await option(page, `Reunión de sector ${tag}`).click()
		await expect(page.getByLabel('Título o tipo de reunión', { exact: true })).toHaveValue(`Reunión de sector ${tag}`)
		await expect(page.getByText(`/${DESTINATION} (predeterminado)`, { exact: true })).toBeVisible()
		await expect(page.getByText(notice)).toBeVisible()
		await expect(offered).toHaveCount(0)
	})

	await test.step('a refused Acta anterior says why and leaves the form as it was', async () => {
		const message = '«IA» no lee la carpeta Recursos Humanos ni nada de lo que contiene.'
		await page.getByLabel('Lugar', { exact: true }).fill('Otra sala')
		await page.route(CARRY_OVER, (route) => route.fulfill({ status: 422, json: refused(message) }), { times: 1 })
		await picker.click()
		await option(page, `Consejo técnico ${tag}`).click()
		await expect(page.getByText(message)).toBeVisible()
		await expect(page.getByLabel('Lugar', { exact: true })).toHaveValue('Otra sala')

		await page.route(CARRY_OVER, (route) => route.fulfill({ status: 500 }), { times: 1 })
		await picker.click()
		await option(page, `Consejo técnico ${tag}`).click()
		await expect(page.getByText('No se pudo leer el acta anterior. Vuelve a intentarlo en un momento.')).toBeVisible()
		await expect(page.getByLabel('Lugar', { exact: true })).toHaveValue('Otra sala')
	})

	await test.step('a Carry-over with no Destination keeps the Destination already chosen', async () => {
		await page.route(CARRY_OVER, async (route) => {
			const response = await route.fetch()
			const json = await response.json()
			json.ocs.data.carryOver.folder = null
			await route.fulfill({ response, json })
		}, { times: 1 })
		await picker.click()
		await option(page, `Consejo técnico ${tag}`).click()
		await expect(page.getByLabel('Título o tipo de reunión', { exact: true })).toHaveValue(`Consejo técnico ${tag}`)
		await expect(page.getByText(`/${DESTINATION} (predeterminado)`, { exact: true })).toBeVisible()
		await expect(page.getByText(`/${council}`, { exact: true })).toHaveCount(0)
	})
})

test('with no Acta that has a file there is no picker, and a list that does not load says so', async ({ page, who }) => {
	const failed = page.getByText('No se pudieron cargar tus actas anteriores.', { exact: false })
	const listed = page.waitForResponse((response) => MEETINGS.test(response.url()) && response.request().method() === 'GET')
	await login(page, who, '#escriba/nueva')
	expect((await listed).status()).toBe(200)
	await expect(page.getByLabel('Título o tipo de reunión', { exact: true })).toBeVisible()
	await expect(page.getByLabel('Acta anterior', { exact: true })).toHaveCount(0)
	await expect(failed).toHaveCount(0)

	await page.route(MEETINGS, (route) => route.fulfill({ status: 500 }))
	await page.reload()
	await expect(failed).toBeVisible()
	await expect(page.getByLabel('Acta anterior', { exact: true })).toHaveCount(0)
	await expect(page.getByLabel('Título o tipo de reunión', { exact: true })).toBeVisible()
})
