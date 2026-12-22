// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Configuración» in the browser (APS-Conecta/ia#165, #169): the Destinations are shared. A staff
// member lists the ones whose folder they can open, with no way to change one, and «Nueva acta»
// offers the ones they can create files in; whoever manages a Destination renames and removes it,
// and a jefatura only the team's; an admin adds one with Nextcloud's folder picker; «Este equipo»
// holds the microphone and volume «Nueva acta» uses; and what the pages do when the server refuses
// or fails.

const { DESTINATION, DESTINATIONS, expect, go, pick, refused, shows, test } = require('./escriba')
const { folder, login, occ, ocsAnswer } = require('./instance')

/** The folder the admin adds as a second Destination. */
const PROGRAMA = 'Programa cardiovascular'
const ONE = /\/api\/v1\/destinations\/\d+$/

/** Answers the page's $method calls to $url with $answer; any other call goes to the server. */
const refuse = (page, url, method, answer) => page.route(url, (route) => (route.request().method() === method ? route.fulfill(answer) : route.fallback()))

/**
 * The ways a person closes the settled folder picker without a choice. Nextcloud's picker ignores
 * Escape in its filter field, where it puts the focus, so Escape counts once Tab has left that field.
 */
const CLOSINGS = {
	'closed with «Cerrar»': (page, picker) => picker.getByRole('button', { name: 'Cerrar' }).click(),
	'closed with Escape after Tab': async (page) => {
		await page.keyboard.press('Tab')
		await page.keyboard.press('Escape')
	},
}

/** «Configuración»' list of the Destinations of kind $group (the ones a test makes are Instancias). */
const list = (page, group = 'Instancias') => page.getByRole('list', { name: group })

/** A Destination as the server answers it, with $fields over a read-only Instancia that is not the caller's to manage. */
const destinationOf = (id, name, fields = {}) => ({ id, folder: id, name, path: `/${name}`, writable: true, kind: 'instancia', manages: false, ...fields })

/** Answers the list of Destinations with $destinations. */
const listing = (page, destinations, canAdd = destinations.some((one) => one.manages)) => page.route(DESTINATIONS, (route) => (route.request().method() === 'GET' ? route.fulfill(ocsAnswer({ destinations, canAdd })) : route.fallback()))

/** Opens the actions of the Destination at $path, unless they are open, and asks $action in that menu. */
async function act(page, path, action) {
	const button = page.getByRole('button', { name: `Acciones de ${path}` })
	// A removal the server refuses leaves the Destination and its menu open (aria-expanded true, one visible «Quitar destino», measured in ia#196): a click on the button would shut it.
	if ((await button.getAttribute('aria-expanded')) !== 'true') {
		await button.click()
	}
	await expect(button).toHaveAttribute('aria-expanded', 'true')
	const menu = page.locator(`[id="${await button.getAttribute('aria-controls')}"]`)
	await menu.getByRole('menuitem', { name: action }).click()
}

/** The Destinations «Nueva acta» offers, as its select lists them. */
async function offered(page) {
	await page.getByRole('combobox', { name: 'Destino' }).click()
	// ia#95: the select can still be empty while «Nueva acta» waits for the Destinations list, so wait
	// for its options before reading them.
	await expect.poll(() => page.getByRole('option').count(), { timeout: 15_000 }).toBeGreaterThan(0)
	const options = await page.getByRole('option').allTextContents()
	await page.keyboard.press('Escape')
	return options.map((option) => option.trim())
}

test('a staff member lists their Destinations without changing one, and «Nueva acta» offers them', async ({ page, who }) => {
	await login(page, who, '#escriba')
	await expect(page.getByRole('link', { name: 'Destinos', exact: true })).toHaveCount(0)
	await page.getByRole('link', { name: 'Configuración', exact: true }).click()
	await expect(page.getByRole('heading', { name: 'Configuración', level: 2 })).toBeVisible()
	await expect(page.getByRole('heading', { name: 'Destinos del establecimiento', level: 3 })).toBeVisible()
	await expect(page.getByRole('heading', { name: 'Instancias', level: 4 })).toBeVisible()
	await expect(page.getByText('Quién los administra')).toBeVisible()
	await expect(list(page).getByRole('listitem')).toHaveCount(1)
	await expect(list(page).getByRole('listitem').first()).toContainText(`/${DESTINATION}`)
	await expect(page.getByRole('button', { name: 'Agregar destino' })).toHaveCount(0)
	await expect(page.getByRole('button', { name: `Acciones de /${DESTINATION}` })).toHaveCount(0)
	await expect(list(page).getByText('Predeterminado')).toHaveCount(0)
	await expect(page.getByRole('heading', { name: 'Este equipo', level: 3 })).toBeVisible()

	await go(page, '#escriba/nueva')
	expect(await offered(page)).toEqual([`/${DESTINATION}`])
	await expect(page.getByText(`/${DESTINATION}`)).toBeVisible()
	await page.getByRole('link', { name: 'Administrar destinos' }).click()
	await expect(page).toHaveURL(/#escriba\/configuracion$/)
})

test('a Destination the person can write in is offered, one they can only read is listed and not offered', async ({ page, who }) => {
	await login(page, who, '#escriba/configuracion')
	await expect(list(page).getByRole('listitem')).toHaveCount(1)
	await page.route(DESTINATIONS, async (route) => {
		const response = await route.fetch()
		const json = await response.json()
		json.ocs.data.destinations.push(destinationOf(999999999, 'Solo lectura', { writable: false }))
		await route.fulfill({ response, json })
	})
	await go(page, '#escriba')
	await go(page, '#escriba/configuracion')
	await expect(list(page).getByRole('listitem')).toHaveCount(2)
	await expect(list(page).getByRole('listitem').nth(1)).toContainText('/Solo lectura')
	await go(page, '#escriba/nueva')
	expect(await offered(page)).toEqual([`/${DESTINATION}`])
	await page.unroute(DESTINATIONS)
})

test('an admin adds a Destination with the folder picker and removes one, and the server refusing or failing says so', async ({ page, who }) => {
	occ(['group:adduser', 'admin', who.uid])
	await folder(who, PROGRAMA)
	await login(page, who, '#escriba/configuracion')
	if (process.env.SLOW_RATE) {
		const cdp = await page.context().newCDPSession(page)
		await cdp.send('Animation.enable')
		await cdp.send('Animation.setPlaybackRate', { playbackRate: Number(process.env.SLOW_RATE) })
	}
	const seen = []
	let focusedAtFill
	const t0 = Date.now()
	page.on('response', (r) => ONE.test(r.url()) && seen.push(`${r.request().method()} ${r.status()} +${Date.now() - t0}ms`))

	await test.step('a folder picked in the folder picker is added', async () => {
		await expect(list(page).getByRole('listitem')).toHaveCount(1)
		await pick(page, PROGRAMA)
		await expect(list(page).getByRole('listitem')).toHaveCount(2)
		await expect(list(page).getByRole('listitem').nth(1)).toContainText(`/${PROGRAMA}`)
	})

	await test.step('a Destination is renamed in a dialog; the server refusing or failing says so and keeps the name', async () => {
		const rename = async (name) => {
			await act(page, `/${PROGRAMA}`, 'Cambiar nombre')
			const dialog = page.getByRole('dialog', { name: 'Cambiar nombre' })
			const box = dialog.getByRole('textbox', { name: 'Nombre del destino' })
			focusedAtFill = await box.evaluate((el) => el === document.activeElement)
			await box.fill(name)
			await dialog.getByRole('button', { name: 'Guardar' }).click()
		}
		await refuse(page, ONE, 'PUT', { status: 422, json: refused('Escribe un nombre de hasta 255 caracteres.') })
		await rename('Cardiovascular')
		await shows(page, 'Escribe un nombre de hasta 255 caracteres.')
		await page.unroute(ONE)
		await refuse(page, ONE, 'PUT', { status: 500 })
		await rename('Cardiovascular')
		await shows(page, 'No se pudo cambiar el nombre. Vuelve a intentarlo en un momento.')
		await page.unroute(ONE)
		await expect(page.getByText('Cardiovascular', { exact: true })).toHaveCount(0)
		seen.length = 0
		const clicked = Date.now() - t0
		await rename('Cardiovascular')
		try {
			await expect(page.getByText('Cardiovascular', { exact: true })).toBeVisible()
		} catch (error) {
			console.log(`PROBE clickedAt=+${clicked}ms failedAt=+${Date.now() - t0}ms puts=[${seen}] focusedAtFill=${focusedAtFill} box=${JSON.stringify(await page.getByRole('textbox', { name: 'Nombre del destino' }).inputValue({ timeout: 1000 }).catch(() => 'none'))} dialogs=${await page.getByRole('dialog').count()} named=${await page.getByText('Cardiovascular').count()} items=${JSON.stringify(await list(page).getByRole('listitem').allInnerTexts())}`)
			throw error
		}
		await expect(page.getByText(`/${PROGRAMA}`, { exact: true })).toBeVisible()
	})

	await test.step('the folder picker closed without a choice adds nothing', async () => {
		const additions = []
		page.on('request', (request) => DESTINATIONS.test(request.url()) && request.method() === 'POST' && additions.push(request.url()))
		for (const [way, close] of Object.entries(CLOSINGS)) {
			await test.step(way, async () => {
				await page.getByRole('button', { name: 'Agregar destino' }).click()
				const picker = page.getByRole('dialog', { name: 'Elegir el destino' })
				// The settled picker, as a person meets it: its focus trap holds the filter field.
				await expect(picker.getByRole('textbox', { name: 'Filtrar lista de archivos' })).toBeFocused()
				await close(page, picker)
				await expect(picker).toBeHidden()
			})
		}
		const listed = page.waitForResponse((r) => DESTINATIONS.test(r.url()) && r.request().method() === 'GET')
		await go(page, '#escriba/nueva')
		await listed
		expect(additions).toEqual([])
		await go(page, '#escriba/configuracion')
		await expect(list(page).getByRole('listitem')).toHaveCount(2)
	})

	await test.step('an addition the server refuses shows its reason, one that fails says so', async () => {
		await refuse(page, DESTINATIONS, 'POST', { status: 422, json: refused('Elige una carpeta donde puedas crear archivos.') })
		await pick(page, PROGRAMA)
		await shows(page, 'Elige una carpeta donde puedas crear archivos.')
		await page.unroute(DESTINATIONS)
		await refuse(page, DESTINATIONS, 'POST', { status: 500 })
		await pick(page, PROGRAMA)
		await shows(page, 'No se pudo agregar el destino. Vuelve a intentarlo en un momento.')
		await page.unroute(DESTINATIONS)
		await expect(list(page).getByRole('listitem')).toHaveCount(2)
	})

	await test.step('a removal the server refuses or fails says so', async () => {
		await refuse(page, ONE, 'DELETE', { status: 404, json: refused('No encontramos ese destino.') })
		await act(page, `/${DESTINATION}`, 'Quitar destino')
		await shows(page, 'No encontramos ese destino.')
		await page.unroute(ONE)
		await refuse(page, ONE, 'DELETE', { status: 500 })
		await act(page, `/${DESTINATION}`, 'Quitar destino')
		await shows(page, 'No se pudo quitar el destino. Vuelve a intentarlo en un momento.')
		await page.unroute(ONE)
		await expect(list(page).getByRole('listitem')).toHaveCount(2)
	})

	await test.step('removing the Destinations one by one leaves none, and «Nueva acta» waits for one', async () => {
		await act(page, `/${PROGRAMA}`, 'Quitar destino')
		await expect(list(page).getByRole('listitem')).toHaveCount(1)
		await act(page, `/${DESTINATION}`, 'Quitar destino')
		await expect(page.getByText('Todavía no hay destinos que puedas abrir')).toBeVisible()
		await go(page, '#escriba/nueva')
		await page.getByLabel('Título o tipo de reunión').fill('Comité de calidad')
		await expect(page.getByText('Falta elegir el destino.')).toBeVisible()
		await expect(page.getByPlaceholder('Ningún destino elegido')).toBeVisible()
		await expect(page.getByRole('button', { name: 'Comenzar grabación' })).toBeDisabled()
	})

	await test.step('Destinations that do not load say so on both pages', async () => {
		await refuse(page, DESTINATIONS, 'GET', { status: 500 })
		await go(page, '#escriba/configuracion')
		await expect(page.getByText('No se pudieron cargar los destinos.', { exact: false })).toBeVisible()
		await expect(page.getByRole('button', { name: 'Agregar destino' })).toHaveCount(0)
		await go(page, '#escriba/nueva')
		await expect(page.getByText('No se pudieron cargar tus destinos.', { exact: false })).toBeVisible()
		await page.unroute(DESTINATIONS)
	})
})

test('a jefatura changes only their team, the director every Destination, and the picker opens in the team folder', async ({ page, who }) => {
	await folder(who, PROGRAMA)
	const team = (id, name, kind, manages) => destinationOf(id, name, { kind, manages })
	const jefatura = [team(1, PROGRAMA, 'programa', true), team(2, 'Sector Norte', 'sector', false), team(3, 'Dirección', 'equipo', false)]
	await listing(page, jefatura)
	await login(page, who, '#escriba/configuracion')
	await expect(page.getByRole('heading', { level: 4 })).toHaveText(['Dirección y Subdirección', 'Programas', 'Sectores'])
	await expect(list(page, 'Programas').getByRole('listitem')).toHaveCount(1)
	await expect(page.getByRole('button', { name: /^Acciones de / })).toHaveCount(1)
	await page.getByRole('button', { name: `Acciones de /${PROGRAMA}` }).click()
	await expect(page.getByRole('menuitem')).toHaveText(['Cambiar nombre', 'Quitar destino'])
	await page.keyboard.press('Escape')

	const opened = page.waitForRequest((request) => request.method() === 'PROPFIND' && decodeURIComponent(request.url()).includes(`/files/${who.uid}/${PROGRAMA}`))
	await page.getByRole('button', { name: 'Agregar destino' }).click()
	await opened
	await page.getByRole('dialog', { name: 'Elegir el destino' }).getByRole('button', { name: 'Cerrar' }).click()

	// A jefatura who sees only their own team's Destination: the list is all managed, and the picker still opens in the team folder.
	await page.unroute(DESTINATIONS)
	await listing(page, [team(1, PROGRAMA, 'programa', true)])
	await go(page, '#escriba')
	await go(page, '#escriba/configuracion')
	const openedAlone = page.waitForRequest((request) => request.method() === 'PROPFIND' && decodeURIComponent(request.url()).includes(`/files/${who.uid}/${PROGRAMA}`))
	await page.getByRole('button', { name: 'Agregar destino' }).click()
	await openedAlone
	await page.getByRole('dialog', { name: 'Elegir el destino' }).getByRole('button', { name: 'Cerrar' }).click()

	await page.unroute(DESTINATIONS)
	await listing(page, jefatura.map((one) => ({ ...one, manages: true })))
	await go(page, '#escriba')
	await go(page, '#escriba/configuracion')
	await expect(page.getByRole('button', { name: /^Acciones de / })).toHaveCount(3)
})

test('«Agregar destino» follows what the server says the person may add, not the Destinations listed', async ({ page, who }) => {
	await listing(page, [], true)
	await login(page, who, '#escriba/configuracion')
	await expect(page.getByRole('heading', { name: 'Este equipo', level: 3 })).toBeVisible()
	await expect(page.getByRole('button', { name: 'Agregar destino' })).toBeVisible()

	await page.unroute(DESTINATIONS)
	await listing(page, [destinationOf(1, 'Sala', { manages: true })], false)
	await go(page, '#escriba')
	await go(page, '#escriba/configuracion')
	await expect(list(page).getByRole('listitem')).toHaveCount(1)
	await expect(page.getByRole('button', { name: 'Agregar destino' })).toHaveCount(0)
})

test('«Este equipo» changes the microphone and volume «Nueva acta» uses, and sends nothing', async ({ page, who }) => {
	await page.addInitScript(() => {
		navigator.mediaDevices.enumerateDevices = async () => [{ kind: 'audioinput', deviceId: 'mic-a', label: 'Micrófono A' }]
	})
	const writes = []
	page.on('request', (request) => request.method() !== 'GET' && request.url().includes('/apps/ia/') && writes.push(request.url()))
	await login(page, who, '#escriba/configuracion')
	await page.getByRole('slider', { name: 'Volumen del micrófono' }).fill('150')
	await page.getByRole('combobox', { name: 'Micrófono' }).click()
	await page.getByRole('option').getByTitle('Micrófono A', { exact: true }).click()
	await expect(page.getByRole('button', { name: 'Probar' })).toBeEnabled()

	await go(page, '#escriba/nueva')
	await expect(page.getByRole('slider', { name: 'Volumen del micrófono' })).toHaveValue('150')
	await expect(page.getByText('Micrófono A', { exact: true })).toBeVisible()
	expect(writes).toEqual([])
})
