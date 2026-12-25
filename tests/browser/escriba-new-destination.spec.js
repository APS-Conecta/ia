// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The destination on «Nueva acta» and the team filter on Escriba's list (APS-Conecta/ia#170):
// «Nueva acta» starts on the Destination of the person's latest Meeting, lists the Destinations
// grouped by kind and says the header row the Acta gets; an Acta anterior switches it to its own
// Destination. The list's filter has «Todos los equipos» and one option per team or Instancia
// its Meetings use. A team and a kind come from the installer's contract, which the instance has
// none of: the Destinations answer is stubbed to give them (Seam 1's DestinationsTest reads them
// from the server).

const { DESTINATION, DESTINATIONS, expect, select, test } = require('./escriba')
const { destination, folder, login, ocs } = require('./instance')

/** Starts and ends a Meeting titled $title of $who's in their Destination $folderId, so that it has an Acta. */
async function meeting(who, title, folderId) {
	const started = await ocs(who, 'POST', 'meetings', { title, folder: folderId, consent: true })
	expect(started.status, 'starting the Meeting').toBe(201)
	const ended = await ocs(who, 'POST', `meetings/${started.data.meeting.id}/end`)
	expect(ended.status, 'ending the Meeting').toBe(200)
}

/** $who's second Destination, a folder named $name (an Instancia), and the first one's id. */
async function second(who, name) {
	const id = await folder(who, name)
	await destination(who, id)
	const home = (await ocs(who, 'GET', 'destinations')).data.destinations.find((destination) => destination.name === DESTINATION)
	return { second: id, home: home.folder }
}

/** Makes the page's Destinations answer carry $change(destination) over each real one. */
function describe(page, change) {
	return page.route(DESTINATIONS, async (route) => {
		if (route.request().method() !== 'GET') {
			return route.fallback()
		}
		const response = await route.fetch()
		const body = await response.json()
		body.ocs.data.destinations = body.ocs.data.destinations.map((destination) => ({ ...destination, ...change(destination) }))
		return route.fulfill({ response, json: body })
	})
}

/** The options of the open «Destino» select, in order. */
async function options(page) {
	await page.getByRole('combobox', { name: 'Destino' }).click()
	await expect.poll(() => page.getByRole('option').count(), { timeout: 15_000 }).toBeGreaterThan(1)
	const texts = await page.getByRole('option').allTextContents()
	await page.keyboard.press('Escape')
	return texts.map((text) => text.trim())
}

test('«Nueva acta» starts on the latest Meeting\'s Destination and an Acta anterior switches it', async ({ page, who }) => {
	const tag = Date.now().toString(36)
	const council = `Consejo ${tag}`
	const { second: councilFolder, home } = await second(who, council)
	await meeting(who, `Reunión de sector ${tag}`, home)
	await meeting(who, `Consejo técnico ${tag}`, councilFolder)

	await login(page, who, '#escriba/nueva')
	await test.step('it starts on the Destination of the latest Meeting, and the hint says the header row', async () => {
		await expect(page.getByText(`/${council}`, { exact: true })).toBeVisible()
		await expect(page.getByText(`«Instancia: ${council}»`, { exact: false })).toBeVisible()
	})
	await test.step('an Acta anterior of the other Destination switches to it', async () => {
		await page.getByLabel('Acta anterior', { exact: true }).click()
		await page.getByRole('option').filter({ hasText: `Reunión de sector ${tag}` }).click()
		await expect(page.getByText(`/${DESTINATION}`, { exact: true })).toBeVisible()
		await expect(page.getByText(`«Instancia: ${DESTINATION}»`, { exact: false })).toBeVisible()
	})
})

test('«Nueva acta» lists the Destinations grouped by kind, and the hint names the kind', async ({ page, who }) => {
	const council = `Consejo ${Date.now().toString(36)}`
	await second(who, council)
	await describe(page, (destination) => ({ kind: destination.name === DESTINATION ? 'unidad' : 'programa' }))

	await login(page, who, '#escriba/nueva')
	await expect(page.getByText(`«Programa: ${council}»`, { exact: false })).toBeVisible()
	expect(await options(page)).toEqual([`/${council}`, `/${DESTINATION}`])
})

test('the list filters by team: a team covers all its Destinations, an Instancia has its own option', async ({ page, who }) => {
	const tag = Date.now().toString(36)
	const programa = `Programa ${tag}`
	const instancia = `Instancia ${tag}`
	const { second: instanciaFolder, home } = await second(who, instancia)
	const teamFolder = await folder(who, `Equipo ${tag}`)
	await destination(who, teamFolder)
	await meeting(who, `Reunión de sector ${tag}`, home)
	await meeting(who, `Reunión de equipo ${tag}`, teamFolder)
	await meeting(who, `Reunión de instancia ${tag}`, instanciaFolder)
	await describe(page, (destination) => (destination.name === instancia ? {} : { kind: 'programa', team: { id: 'programa-1', name: programa } }))

	await login(page, who, '#escriba')
	const filter = page.getByRole('combobox', { name: 'Equipo' })
	// Scoped to the page: a notification («El acta está lista: …») carries a Meeting's title too.
	const list = page.getByRole('main')
	const titles = list.getByRole('listitem').filter({ hasText: `${tag}` })
	await expect(titles).toHaveCount(3)

	await filter.click()
	// The options follow the Meetings' order, which the test does not pin: «Todos los equipos» first, then both in any order.
	const shown = page.getByRole('option')
	await expect(shown).toHaveCount(3)
	await expect(shown.first()).toHaveText('Todos los equipos')
	await expect(page.getByRole('option', { name: programa })).toHaveCount(1)
	await expect(page.getByRole('option', { name: instancia })).toHaveCount(1)
	await page.getByRole('option', { name: programa }).click()
	await expect(titles).toHaveCount(2)
	await expect(list.getByText(`Reunión de instancia ${tag}`, { exact: true })).toHaveCount(0)

	await filter.click()
	await page.getByRole('option', { name: instancia }).click()
	await expect(titles).toHaveCount(1)
	await expect(list.getByText(`Reunión de instancia ${tag}`, { exact: true })).toBeVisible()
	// One Meeting, so one block and one heading, whose left edge is the content column's.
	const column = await list.getByRole('heading', { level: 3 }).boundingBox()
	expect((await select(page, 'Equipo').boundingBox()).x, 'the left edge of «Equipo»').toBe(column.x)

	await filter.click()
	await page.getByRole('option', { name: 'Todos los equipos' }).click()
	await expect(titles).toHaveCount(3)
})

test('the list shows every Meeting and no team filter when the Destinations refuse', async ({ page, who }) => {
	const tag = Date.now().toString(36)
	const { second: councilFolder, home } = await second(who, `Consejo ${tag}`)
	await meeting(who, `Reunión de sector ${tag}`, home)
	await meeting(who, `Reunión de consejo ${tag}`, councilFolder)
	await page.route(DESTINATIONS, (route) => (route.request().method() === 'GET' ? route.fulfill({ status: 500, json: { ocs: { meta: { status: 'failure', statuscode: 500, message: '' }, data: [] } } }) : route.fallback()))

	await login(page, who, '#escriba')
	await expect(page.getByRole('listitem').filter({ hasText: tag })).toHaveCount(2)
	await expect(page.getByRole('combobox', { name: 'Equipo' })).toHaveCount(0)
})
