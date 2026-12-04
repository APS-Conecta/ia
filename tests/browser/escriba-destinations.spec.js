// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Destinos» in the browser (APS-Conecta/ia#59): a Secretario de actas adds a Destination with
// Nextcloud's folder picker, makes it the default and removes one; «Nueva acta» offers their
// Destinations with the default chosen and links «Administrar destinos»; and what both pages do
// when the server refuses or fails.

const { folder, login } = require('./instance')
const { DESTINATION, expect, go, pick, refused, shows, test } = require('./escriba')

/** The folder the person adds as a second Destination. */
const PROGRAMA = 'Programa cardiovascular'
/** The Destinations' routes: the list and an addition; one Destination's default and removal. */
const DESTINATIONS = /\/api\/v1\/destinations$/
const ONE = /\/api\/v1\/destinations\/\d+(\/default)?$/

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

/** «Destinos»' list. */
const list = (page) => page.getByRole('list', { name: 'Mis destinos' })

/** Opens the actions of the Destination at $path and asks $action. */
async function act(page, path, action) {
	await page.getByRole('button', { name: `Acciones de ${path}` }).click()
	await page.getByRole('menuitem', { name: action }).click()
}

// PROBE ia#95 (temporary hunt commit): the Destinations GETs asked and answered when offered() reads.
const probes = new WeakMap()
function watch(page) {
	if (!probes.has(page)) {
		const count = { asked: 0, answered: 0, reads: 0 }
		page.on('request', (r) => DESTINATIONS.test(r.url()) && r.method() === 'GET' && count.asked++)
		page.on('response', (r) => DESTINATIONS.test(r.url()) && r.request().method() === 'GET' && count.answered++)
		probes.set(page, count)
	}
	return probes.get(page)
}

/** The Destinations «Nueva acta» offers, as its select lists them. */
async function offered(page) {
	const count = watch(page)
	await page.getByRole('combobox', { name: 'Destino' }).click()
	// ia#95: the select can still be empty while «Nueva acta» waits for the Destinations list, so wait
	// for its options before reading them.
	await expect.poll(() => page.getByRole('option').count(), { timeout: 15_000 }).toBeGreaterThan(0)
	const options = await page.getByRole('option').allTextContents()
	const at = { read: ++count.reads, asked: count.asked, answered: count.answered, options: options.length }
	if (count.answered < count.asked) {
		await page.waitForResponse((r) => DESTINATIONS.test(r.url()) && r.request().method() === 'GET', { timeout: 15_000 }).catch(() => null)
		await expect.poll(() => page.getByRole('option').count(), { timeout: 5_000 }).toBeGreaterThan(0).catch(() => null)
	}
	at.later = await page.getByRole('option').count()
	console.log(`PROBE95 ${JSON.stringify(at)}`)
	await page.keyboard.press('Escape')
	return options.map((option) => option.trim())
}

test('a Secretario de actas keeps their Destinations, one the default, and «Nueva acta» offers them', async ({ page, who }) => {
	watch(page)
	await folder(who, PROGRAMA)
	await login(page, who, '#escriba')
	await page.getByRole('link', { name: 'Destinos', exact: true }).click()
	await expect(page.getByRole('heading', { name: 'Destinos', level: 2 })).toBeVisible()
	await expect(list(page).getByRole('listitem')).toHaveCount(1)
	await expect(list(page).getByRole('listitem').first()).toContainText(`/${DESTINATION}`)
	await expect(list(page).getByRole('listitem').first()).toContainText('Predeterminado')
	await list(page).getByRole('link', { name: `/${DESTINATION}` }).click()
	await expect(page).toHaveURL(/#escriba\/destinos$/)

	await test.step('a folder picked in the folder picker is added, not the default', async () => {
		await pick(page, PROGRAMA)
		await expect(list(page).getByRole('listitem')).toHaveCount(2)
		await expect(list(page).getByRole('listitem').nth(1)).toContainText(`/${PROGRAMA}`)
		await expect(list(page).getByRole('listitem').nth(1)).not.toContainText('Predeterminado')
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
		await go(page, '#escriba/destinos')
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

	await test.step('«Nueva acta» offers both, the default chosen, and links «Administrar destinos»', async () => {
		await go(page, '#escriba/nueva')
		await expect(page.getByText(`/${DESTINATION} (predeterminado)`)).toBeVisible()
		expect(await offered(page)).toEqual([`/${DESTINATION} (predeterminado)`, `/${PROGRAMA}`])
		await page.getByRole('link', { name: 'Administrar destinos' }).click()
		await expect(page).toHaveURL(/#escriba\/destinos$/)
		await expect(page.getByRole('heading', { name: 'Destinos', level: 2 })).toBeVisible()
	})

	await test.step('another Destination made the default is the only one, and «Nueva acta» chooses it', async () => {
		await act(page, `/${PROGRAMA}`, 'Usar como predeterminado')
		await expect(list(page).getByRole('listitem').nth(1)).toContainText('Predeterminado')
		await expect(list(page).getByRole('listitem').first()).not.toContainText('Predeterminado')
		await go(page, '#escriba/nueva')
		await expect(page.getByText(`/${PROGRAMA} (predeterminado)`)).toBeVisible()
		await go(page, '#escriba/destinos')
	})

	await test.step('a change of the default or a removal the server refuses or fails says so', async () => {
		await refuse(page, ONE, 'PUT', { status: 500 })
		await act(page, `/${DESTINATION}`, 'Usar como predeterminado')
		await shows(page, 'No se pudo cambiar el destino predeterminado. Vuelve a intentarlo en un momento.')
		await page.unroute(ONE)
		await refuse(page, ONE, 'DELETE', { status: 404, json: refused('No encontramos ese destino.') })
		await act(page, `/${DESTINATION}`, 'Quitar de mis destinos')
		await shows(page, 'No encontramos ese destino.')
		await page.unroute(ONE)
		await refuse(page, ONE, 'DELETE', { status: 500 })
		await act(page, `/${DESTINATION}`, 'Quitar de mis destinos')
		await shows(page, 'No se pudo quitar el destino. Vuelve a intentarlo en un momento.')
		await page.unroute(ONE)
		await expect(list(page).getByRole('listitem').nth(1)).toContainText('Predeterminado')
	})

	await test.step('a Destination whose folder the person can no longer open is shown, and not offered', async () => {
		await page.route(DESTINATIONS, async (route) => {
			if (route.request().method() !== 'GET') {
				return route.fallback()
			}
			const response = await route.fetch()
			const json = await response.json()
			json.ocs.data.destinations.push({ id: 999999999, folder: 999999999, path: null, default: false })
			// PROBE ia#95: the forced rows answer the Destinations GET late.
			if (process.env.SLOW_DESTINATIONS) {
				await new Promise((resolve) => setTimeout(resolve, Number(process.env.SLOW_DESTINATIONS)))
			}
			await route.fulfill({ response, json })
		})
		await go(page, '#escriba')
		await go(page, '#escriba/destinos')
		await expect(list(page).getByRole('listitem')).toHaveCount(3)
		await expect(list(page).getByRole('listitem').nth(2)).toContainText('Una carpeta que ya no puedes abrir')
		await go(page, '#escriba/nueva')
		expect(await offered(page)).toEqual([`/${DESTINATION}`, `/${PROGRAMA} (predeterminado)`])
		await page.unroute(DESTINATIONS)
	})

	await test.step('removing the default makes the one left the default; removing the last leaves none', async () => {
		await go(page, '#escriba/destinos')
		await act(page, `/${PROGRAMA}`, 'Quitar de mis destinos')
		await expect(list(page).getByRole('listitem')).toHaveCount(1)
		await expect(list(page).getByRole('listitem').first()).toContainText('Predeterminado')
		await act(page, `/${DESTINATION}`, 'Quitar de mis destinos')
		await expect(page.getByText('Todavía no tienes destinos')).toBeVisible()
	})

	await test.step('with no Destination, «Nueva acta» waits for one', async () => {
		await go(page, '#escriba/nueva')
		await page.getByLabel('Título o tipo de reunión').fill('Comité de calidad')
		await expect(page.getByText('Falta elegir el destino.')).toBeVisible()
		await expect(page.getByPlaceholder('Ningún destino elegido')).toBeVisible()
		await expect(page.getByRole('button', { name: 'Comenzar grabación' })).toBeDisabled()
	})

	await test.step('Destinations that do not load say so on both pages', async () => {
		await refuse(page, DESTINATIONS, 'GET', { status: 500 })
		await go(page, '#escriba/destinos')
		await expect(page.getByText('No se pudieron cargar tus destinos.', { exact: false })).toBeVisible()
		await expect(page.getByRole('button', { name: 'Agregar destino' })).toBeDisabled()
		await go(page, '#escriba/nueva')
		await expect(page.getByText('No se pudieron cargar tus destinos.', { exact: false })).toBeVisible()
		await page.unroute(DESTINATIONS)
	})
})
