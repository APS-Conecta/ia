// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Escriba Virtual» in the browser (APS-Conecta/ia#56, #57, #58), with a spoken meeting as the microphone:
// a Secretario de actas fills «Nueva acta», records, watches the text appear piece by piece, ends
// the Meeting and follows the steps to its Acta; and what the page does when the server, the
// microphone or the worklet refuse.
// Only what doesn't depend on the Speech model's wording is asserted.

const { login } = require('./instance')
const { DESTINATION, END, LOOK, PIECE, SPOKEN, end, expect, go, microphone, pick, refused, silence, start, test, transcript, uploads } = require('./escriba')

/** Milliseconds the Model may take to write the Acta of a short Meeting on a CPU runner. */
const ACTA_WAIT = 10 * 60_000
const MICROPHONE_REFUSED = 'No se pudo usar el micrófono. Permite que esta página lo use y vuelve a intentarlo.'
/** What a Secretario de actas types in «Nueva acta»'s header, by field. */
const HEADER = {
	Lugar: 'Sala de reuniones, segundo piso',
	Preside: 'Carolina Fuentes — Directora',
	Asistentes: 'Ana Pérez — Enfermera coordinadora\nLuis Soto',
	'Se excusan': 'Pedro Soto — Kinesiólogo (feriado legal)',
	'Tabla (opcional)': 'Campaña de invierno\n\nVarios',
}
/** The most characters the server takes in each field of the header (Meetings::start). */
const HEADER_LIMITS = { Lugar: 200, Preside: 200, Asistentes: 4000, 'Se excusan': 4000, 'Tabla (opcional)': 4000 }

/** Sees the toast that says $text, and waits until it goes. */
async function shows(page, text) {
	const toast = page.getByText(text, { exact: true })
	await expect(toast).toBeVisible()
	await expect(toast).toBeHidden({ timeout: 15_000 })
}

// Four spoken sentences with a pause after each: about 37 s.
test.use(microphone('spoken', [silence(1), SPOKEN, silence(1.2), SPOKEN, silence(1.2), SPOKEN, silence(1.2), SPOKEN, silence(3)]))

test('a Meeting records, its text appears piece by piece, «Terminar reunión» ends it, and its Acta lands in the folder', async ({ page, who }) => {
	// The config's 5 minutes, and the Model's ACTA_WAIT.
	test.setTimeout(5 * 60_000 + ACTA_WAIT)
	const sent = uploads(page)
	const ends = []
	page.on('request', (request) => {
		if (END.test(request.url())) {
			ends.push(sent.length)
		}
	})
	await login(page, who)
	await page.getByRole('link', { name: 'Escriba Virtual' }).click()
	await expect(page.getByRole('heading', { name: 'Escriba Virtual', level: 2 })).toBeVisible()
	await expect(page.getByText('Todavía no grabas ninguna reunión')).toBeVisible()

	await start(page, 'Consejo técnico')
	await expect(page.getByRole('heading', { name: 'Consejo técnico', level: 2 })).toBeVisible()
	const timer = page.getByRole('timer', { name: 'Tiempo grabado' })
	await expect(timer).toHaveText(/^00:0[3-9]$/)
	const meter = page.getByRole('meter', { name: 'Nivel de sonido' })
	await expect.poll(async () => Number(await meter.getAttribute('aria-valuenow')), { timeout: 15_000 }).toBeGreaterThan(0)

	await test.step('the first Piece waits as «procesando…», then its text appears', async () => {
		await expect.poll(() => sent.length, { timeout: 40_000 }).toBeGreaterThanOrEqual(1)
		await expect(transcript(page).getByText('procesando…')).toBeVisible()
		await expect(transcript(page).getByRole('listitem').first()).toHaveText(/^\s*00:00\s*\S/, { timeout: 180_000 })
		await expect.poll(() => sent.length, { timeout: 60_000 }).toBeGreaterThanOrEqual(2)
	})

	await test.step('the home shows the Meeting recording now, and «Nueva acta» starts no second one', async () => {
		await go(page, '#escriba')
		await expect(page.getByRole('list', { name: 'Ahora' }).getByRole('listitem').filter({ hasText: 'Consejo técnico' })).toContainText('Grabando')
		await go(page, '#escriba/nueva')
		await expect(page.getByText('Ya estás grabando «Consejo técnico»', { exact: false })).toBeVisible()
		await expect(page.getByText('Termina la grabación en curso para comenzar otra.')).toBeVisible()
		await expect(page.getByRole('button', { name: 'Comenzar grabación' })).toBeDisabled()
		await page.getByRole('link', { name: 'Ir a la grabación' }).click()
		await expect(timer).toBeVisible()
	})

	await test.step('«Seguir grabando» keeps recording', async () => {
		await page.getByRole('button', { name: 'Terminar reunión' }).click()
		const dialog = page.getByRole('dialog', { name: '¿Terminar la reunión?' })
		await dialog.getByRole('button', { name: 'Seguir grabando' }).click()
		await expect(dialog).toBeHidden()
		const shown = await timer.textContent()
		await expect(timer).not.toHaveText(shown)
		expect(ends).toEqual([])
	})

	await end(page)
	await page.waitForURL(/#escriba$/)
	// The Model writes its Acta once every Piece is back: «Transcribiendo», then «Redactando el acta».
	await expect(page.getByRole('list', { name: 'En curso' }).getByRole('listitem').filter({ hasText: 'Consejo técnico' })).toContainText(/Transcribiendo|Redactando el acta/)
	await expect(page.getByRole('list', { name: 'Ahora' })).toHaveCount(0)
	await page.getByRole('list', { name: 'En curso' }).getByRole('link', { name: /Consejo técnico/ }).click()
	await expect(page.getByText(/Comenzó el .* · (Transcribiendo|Redactando el acta)/)).toBeVisible()
	await expect(transcript(page).getByRole('listitem').first()).toHaveText(/^\s*00:00\s*\S/)
	await expect(page.getByRole('button', { name: 'Terminar reunión' })).toHaveCount(0)

	await test.step('the steps to the Acta end at the folder it is saved in', async () => {
		const steps = page.getByRole('list', { name: 'Avance del acta' }).getByRole('listitem')
		await expect(steps).toHaveCount(3)
		await expect(steps.nth(0)).toHaveText('Transcribiendo')
		await expect(steps.nth(1)).toHaveText('Redactando el acta')
		await expect(steps.nth(2)).toHaveText(`Guardada en ${DESTINATION}`, { timeout: ACTA_WAIT })
		await expect(steps.nth(2)).toHaveAttribute('aria-current', 'step')
		await expect(page.getByText(/Comenzó el .* · Acta lista/)).toBeVisible()
	})

	await test.step('an Acta file the server no longer finds is said to be in the person\'s folder', async () => {
		await page.route(LOOK, async (route) => {
			const response = await route.fetch()
			const json = await response.json()
			json.ocs.data.meeting.acta = null
			await route.fulfill({ response, json })
		})
		await expect(page.getByRole('list', { name: 'Avance del acta' }).getByRole('listitem').nth(2)).toHaveText('Guardada en tu carpeta')
		await page.unroute(LOOK)
	})

	await test.step('the home lists the Meeting as ready to review', async () => {
		await go(page, '#escriba')
		await expect(page.getByRole('list', { name: 'Listas para revisar' }).getByRole('listitem').filter({ hasText: 'Consejo técnico' })).toContainText('Acta lista')
		await expect(page.getByRole('list', { name: 'En curso' })).toHaveCount(0)
	})

	// Every Piece was taken, in order, back to back, each but the last from 10 to 30 s, and all of them before the end.
	expect(sent.map((piece) => piece.sequence)).toEqual(sent.map((_, i) => i))
	expect(sent.map((piece) => piece.status)).toEqual(sent.map(() => 201))
	sent.slice(1).forEach((piece, i) => expect(piece.offset).toBe(sent[i].offset + sent[i].duration))
	for (const piece of sent.slice(0, -1)) {
		expect(piece.duration).toBeGreaterThanOrEqual(10_000)
		expect(piece.duration).toBeLessThanOrEqual(30_000)
	}
	expect(ends).toEqual([sent.length])
})

test('a refused Piece is dropped, a failed or throttled upload is sent again in order, and a failed end can be asked again', async ({ page, who }) => {
	const sent = uploads(page)
	const tries = new Map()
	await page.route(PIECE, async (route) => {
		const sequence = Number(PIECE.exec(route.request().url())[1])
		tries.set(sequence, (tries.get(sequence) ?? 0) + 1)
		if (sequence === 0) {
			await route.fulfill({ status: 422, json: refused('La pieza no sirve.') })
		} else if (sequence === 1 && tries.get(1) === 1) {
			await route.fulfill({ status: 503 })
		} else if (sequence === 1 && tries.get(1) === 2) {
			await route.fulfill({ status: 429, json: refused('Demasiadas solicitudes.') })
		} else {
			await route.continue()
		}
	})
	await login(page, who, '#escriba')
	await start(page, 'Reunión de sector')

	await test.step('the refused Piece waits for no text', async () => {
		await expect.poll(() => sent.length, { timeout: 40_000 }).toBe(1)
		await expect(transcript(page).getByText('procesando…')).toBeHidden()
		await expect(transcript(page).getByRole('listitem')).toHaveCount(0)
	})

	await test.step('the next Piece is sent again after a failure and a throttle, and its text appears', async () => {
		await expect.poll(() => sent.slice(0, 4).map((piece) => `${piece.sequence}:${piece.status}`), { timeout: 60_000 }).toEqual(['0:422', '1:503', '1:429', '1:201'])
		await expect(transcript(page).getByRole('listitem').first()).toHaveText(/^\s*00:\d\d\s*\S/, { timeout: 180_000 })
	})

	await test.step('a failed end leaves the Meeting recording, and asked again it ends', async () => {
		let ends = 0
		await page.route(END, async (route) => {
			ends++
			await (ends === 1 ? route.fulfill({ status: 500 }) : route.continue())
		})
		await end(page)
		await shows(page, 'No se pudo terminar la reunión. Vuelve a intentarlo en un momento.')
		await expect(page).toHaveURL(/#escriba\/\d+$/)
		// The last Piece went before the end was asked, and this page no longer records.
		expect(sent.at(-1).status).toBe(201)
		await expect(page.getByRole('meter', { name: 'Nivel de sonido' })).toHaveCount(0)
		await end(page)
		await page.waitForURL(/#escriba$/)
		await expect(page.getByRole('listitem').filter({ hasText: 'Reunión de sector' })).toBeVisible()
		expect(ends).toBe(2)
	})
})

test('what «Escriba Virtual» cannot do is said plainly, and no Meeting starts', async ({ page, who }) => {
	await test.step('with no provider for the Speech model, the navigation has no «Escriba Virtual»', async () => {
		await page.route(/\/api\/v1\/me$/, async (route) => {
			const response = await route.fetch()
			const json = await response.json()
			json.ocs.data.escriba = false
			await route.fulfill({ response, json })
		})
		const me = page.waitForResponse(/\/api\/v1\/me$/)
		await login(page, who)
		await me
		await expect(page.getByRole('link', { name: 'Revisiones' })).toBeVisible()
		await expect(page.getByRole('link', { name: 'Escriba Virtual' })).toHaveCount(0)
		await page.unroute(/\/api\/v1\/me$/)
	})

	await test.step('the Meetings that cannot be listed say so', async () => {
		await page.route(/\/api\/v1\/meetings$/, (route) => route.fulfill({ status: 500 }))
		await go(page, '#escriba')
		await expect(page.getByText('No se pudieron cargar tus reuniones.', { exact: false })).toBeVisible()
		await page.unroute(/\/api\/v1\/meetings$/)
	})

	await test.step('a Meeting that is not the person\'s is not found, and an address that names none is the home', async () => {
		await go(page, '#escriba/999999')
		await expect(page.getByText('No encontramos esa reunión.')).toBeVisible()
		await go(page, '#escriba/abc')
		await expect(page.getByText('Graba una reunión en la sala y recibe su acta en tu carpeta de actas.')).toBeVisible()
	})

	const button = page.getByRole('button', { name: 'Comenzar grabación' })
	await test.step('«Comenzar grabación» waits for the title, the Destination and the consent', async () => {
		await go(page, '#escriba/nueva')
		await expect(button).toBeDisabled()
		await expect(page.getByText('Falta el título.')).toBeVisible()
		await page.getByLabel('Título o tipo de reunión').fill('Comité de calidad')
		await expect(page.getByText('Falta elegir el destino.')).toBeVisible()
		await page.getByRole('button', { name: 'Elegir destino' }).click()
		const picker = page.getByRole('dialog', { name: 'Elegir el destino' })
		await expect(picker).toBeVisible()
		await page.keyboard.press('Escape')
		await expect(picker).toBeHidden()
		await expect(page.getByText('Ningún destino elegido')).toBeVisible()
		await expect(button).toBeDisabled()
		await pick(page, DESTINATION)
		await expect(page.getByText('Falta confirmar que informaste la grabación.')).toBeVisible()
		await expect(button).toBeDisabled()
		const consent = page.getByText('Informé a los asistentes que la reunión será grabada.')
		await consent.click()
		await expect(page.getByText('Listo para grabar.')).toBeVisible()
		await expect(button).toBeEnabled()
		await consent.click()
		await expect(button).toBeDisabled()
		await consent.click()
		await expect(button).toBeEnabled()
	})

	await test.step('the typed header takes its fields as the server limits them', async () => {
		for (const [field, limit] of Object.entries(HEADER_LIMITS)) {
			await expect(page.getByRole('textbox', { name: field, exact: true })).toHaveAttribute('maxlength', String(limit))
		}
		for (const [field, text] of Object.entries(HEADER)) {
			await page.getByRole('textbox', { name: field, exact: true }).fill(text)
		}
		await expect(button).toBeEnabled()
	})

	await test.step('a start the server refuses shows its reason, and the typed header went with it as written', async () => {
		let sent = null
		await page.route(/\/api\/v1\/meetings$/, (route) => {
			sent = route.request().postDataJSON()
			return route.fulfill({ status: 422, json: refused('Esta carpeta no sirve de destino.') })
		})
		await button.click()
		await shows(page, 'Esta carpeta no sirve de destino.')
		expect(sent).toMatchObject({ place: HEADER.Lugar, presides: HEADER.Preside, attendees: HEADER.Asistentes, excused: HEADER['Se excusan'], tabla: HEADER['Tabla (opcional)'] })
		await expect(page).toHaveURL(/#escriba\/nueva$/)
		await expect(button).toBeEnabled()
		await page.unroute(/\/api\/v1\/meetings$/)
	})

	// A page.route 404 for the worklet's module did not make the capture fail in CI (run 46999883679):
	// the browser API refuses instead.
	await test.step('a capture worklet that does not load leaves the microphone unused', async () => {
		await page.evaluate(() => {
			window.addModule = AudioWorklet.prototype.addModule
			AudioWorklet.prototype.addModule = () => Promise.reject(new DOMException('Not found', 'AbortError'))
		})
		await button.click()
		await shows(page, MICROPHONE_REFUSED)
		await expect(page).toHaveURL(/#escriba\/nueva$/)
		await page.evaluate(() => {
			AudioWorklet.prototype.addModule = window.addModule
		})
	})

	await test.step('a microphone the browser refuses starts nothing', async () => {
		await page.evaluate(() => {
			navigator.mediaDevices.getUserMedia = () => Promise.reject(new DOMException('Permission denied', 'NotAllowedError'))
		})
		await button.click()
		await shows(page, MICROPHONE_REFUSED)
		await expect(page).toHaveURL(/#escriba\/nueva$/)
	})

	await go(page, '#escriba')
	await expect(page.getByText('Todavía no grabas ninguna reunión')).toBeVisible()
})
