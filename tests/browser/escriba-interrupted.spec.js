// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Interrumpida Meetings in the browser (APS-Conecta/ia#62), with a tone as the microphone: a dropped
// connection keeps the Pieces in this browser and sends them in order once it is back; a closed tab
// leaves the Meeting Interrumpida and «Continuar grabación» records on into it; «Terminar y escribir
// el acta» ends it; and a page whose Meeting turned Interrumpida while it still recorded goes on.

const { END, MICROPHONE_REFUSED, OFFLINE, allowMicrophone, answered, asked, back, end, endsAlone, expect, go, inputs, listening, microphone, refuseMicrophone, refused, seconds, shown, shows, silence, start, test, timer, tone, uploads, watchMicrophone } = require('./escriba')
const { IA, login, ocs, tick } = require('./instance')

/** The page's heartbeat, and «Continuar grabación». */
const HEARTBEAT = /\/api\/v1\/meetings\/\d+\/heartbeat$/
const CONTINUE = /\/api\/v1\/meetings\/\d+\/continue$/
/** Milliseconds between two heartbeats of the recording page (escriba.js HEARTBEAT), and a margin. */
const BEAT = 45_000
/** Minutes after which the run engine's tick finds a silent page's Meeting Interrumpida (Meetings::SILENT is 2), and one more. */
const SILENT = 3

/** The line under the Meeting's title, which says its state. */
const lead = (page, state) => page.getByText(new RegExp(`^\\s*Comenzó el .* · ${state}\\s*$`))

// Pieces cut on a pause about every 11.5 s, then a minute of tone.
test.use(microphone('interrupted', [tone(11), silence(1), tone(11), silence(1), tone(11), silence(1), tone(11), silence(1), tone(60)]))

for (const store of ['its site data', 'no site data']) {
	test(`a dropped connection keeps the Pieces in this browser (${store}), says so, and sends them in order once it is back`, async ({ context, page, who }) => {
		if (store === 'no site data') {
			// A browser that keeps no site data: the Pieces wait in the page alone.
			await page.addInitScript(() => {
				IDBFactory.prototype.open = CacheStorage.prototype.open = () => {
					throw new DOMException('The operation is insecure.', 'SecurityError')
				}
			})
		}
		const sent = uploads(page)
		const beats = []
		page.on('response', (response) => HEARTBEAT.test(response.url()) && beats.push(response.status()))
		await login(page, who, '#escriba')
		await start(page, 'Sin señal')
		await expect.poll(() => answered(sent), { timeout: 40_000 }).toEqual(['0:201'])

		await test.step('the page sends its heartbeat while it records', async () => {
			await expect.poll(() => beats, { timeout: BEAT }).toContain(200)
		})

		let online = []
		await test.step('offline, the page says the Pieces wait in this browser, and the recording goes on', async () => {
			online = answered(sent)
			await context.setOffline(true)
			await expect(page.getByText(OFFLINE, { exact: true })).toBeVisible({ timeout: 40_000 })
			const heard = seconds(await timer(page).textContent())
			// Another Piece is cut while offline.
			await expect.poll(async () => seconds(await timer(page).textContent()), { timeout: 30_000 }).toBeGreaterThan(heard + 12)
			expect(answered(sent)).toEqual(online)
		})

		await test.step('back online, the Pieces are sent in order and the notice goes', async () => {
			await context.setOffline(false)
			// The two Pieces cut offline, at least.
			await expect.poll(() => sent.length, { timeout: 30_000 }).toBeGreaterThanOrEqual(online.length + 2)
			await expect(page.getByText(OFFLINE, { exact: true })).toBeHidden()
			expect(answered(sent)).toEqual(sent.map((piece, i) => `${i}:201`))
			for (let i = 1; i < sent.length; i++) {
				expect(sent[i].offset, `the Piece ${i} starts where the one before ended`).toBe(sent[i - 1].offset + sent[i - 1].duration)
			}
		})

		await end(page)
		await page.waitForURL(/#escriba$/)
	})
}

test('a closed tab leaves its Meeting Interrumpida, the Piece it kept is sent when «IA» opens again, and «Continuar grabación» records on into the same Meeting', async ({ context, page, who }) => {
	const first = uploads(page)
	await login(page, who, '#escriba')
	await start(page, 'Pestaña cerrada')
	const id = shown(page)
	await expect.poll(() => answered(first), { timeout: 40_000 }).toEqual(['0:201'])
	// The next Piece is cut offline and kept in this browser when the tab closes.
	await context.setOffline(true)
	await expect(page.getByText(OFFLINE, { exact: true })).toBeVisible({ timeout: 40_000 })
	await page.close()
	await context.setOffline(false)
	tick(SILENT)

	const again = await context.newPage()
	const sent = uploads(again)
	await again.goto(IA + `#escriba/${id}`)

	await test.step('the Piece the closed tab kept is sent, and the Meeting is Interrumpida; its home row says when it ends by itself', async () => {
		await expect.poll(() => answered(sent), { timeout: 15_000 }).toEqual(['1:201'])
		await expect(lead(again, 'Interrumpida')).toBeVisible()
		await expect(back(again)).toHaveCount(0)
		await go(again, '#escriba')
		const row = again.getByRole('list', { name: 'Ahora' }).getByRole('listitem').filter({ hasText: 'Pestaña cerrada' })
		await expect(row).toContainText('Interrumpida')
		const { endsBy } = (await ocs(who, 'GET', `meetings/${id}`)).data.meeting
		await expect(row).toContainText(await endsAlone(again, endsBy))
		await go(again, `#escriba/${id}`)
	})

	await test.step('«Continuar grabación» records on from the last Piece, in the same Meeting', async () => {
		await again.getByRole('button', { name: 'Continuar grabación' }).click()
		await expect(timer(again)).toBeVisible()
		await expect(lead(again, 'Grabando')).toBeVisible()
		await expect(back(again)).toContainText('Grabando')
		expect(shown(again)).toBe(id)
		expect(seconds(await timer(again).textContent())).toBeGreaterThanOrEqual(Math.floor((sent[0].offset + sent[0].duration) / 1000))
		await expect.poll(() => sent.length, { timeout: 40_000 }).toBe(2)
		expect([sent[1].sequence, sent[1].offset, sent[1].status]).toEqual([2, sent[0].offset + sent[0].duration, 201])
	})

	await end(again)
	await again.waitForURL(/#escriba$/)
})

test('«Continuar grabación» waits while this page records another Meeting and says why it cannot go on, and «Terminar y escribir el acta» ends the Meeting', async ({ page, who }) => {
	await login(page, who, '#escriba')
	await start(page, 'Cortada')
	const id = shown(page)
	// A reload ends this page's recording, as a closed tab does.
	await page.reload()
	tick(SILENT)
	await expect(lead(page, 'Interrumpida')).toBeVisible({ timeout: 10_000 })
	const button = page.getByRole('button', { name: 'Continuar grabación' })

	await test.step('while this page records another Meeting, «Continuar grabación» waits', async () => {
		await go(page, '#escriba')
		await start(page, 'Otra reunión')
		const other = shown(page)
		await go(page, `#escriba/${id}`)
		await expect(button).toBeDisabled()
		await expect(page.getByText('Termina la grabación en curso para continuar esta.', { exact: true })).toBeVisible()
		await go(page, `#escriba/${other}`)
		await end(page)
		await page.waitForURL(/#escriba$/)
		await go(page, `#escriba/${id}`)
		await expect(button).toBeEnabled()
	})

	await test.step('a microphone the browser refuses continues nothing', async () => {
		await refuseMicrophone(page)
		await button.click()
		await shows(page, MICROPHONE_REFUSED)
		await expect(lead(page, 'Interrumpida')).toBeVisible()
		await allowMicrophone(page)
	})

	await test.step('a «Continuar grabación» the server refuses says why and lets the microphone go', async () => {
		await page.route(CONTINUE, (route) => route.fulfill({ status: 409, json: refused('Ya estás grabando «Comité de calidad». Termínala antes de comenzar otra.') }))
		await button.click()
		await shows(page, 'Ya estás grabando «Comité de calidad». Termínala antes de comenzar otra.')
		await expect(timer(page)).toHaveCount(0)
		await expect(back(page)).toHaveCount(0)
		await expect(button).toBeEnabled()
		await page.unroute(CONTINUE)
	})

	await test.step('«Terminar y escribir el acta» asks first, then ends the Meeting', async () => {
		const ends = []
		page.on('request', (request) => END.test(request.url()) && ends.push(request.url()))
		await page.getByRole('button', { name: 'Terminar y escribir el acta' }).click()
		const dialog = page.getByRole('dialog', { name: '¿Terminar la reunión?' })
		await dialog.getByRole('button', { name: 'Seguir después' }).click()
		await expect(dialog).toBeHidden()
		expect(ends).toEqual([])
		await page.getByRole('button', { name: 'Terminar y escribir el acta' }).click()
		await dialog.getByRole('button', { name: 'Terminar y escribir el acta' }).click()
		await page.waitForURL(/#escriba$/)
		expect(ends).toHaveLength(1)
		await expect(page.getByRole('listitem').filter({ hasText: 'Cortada' })).not.toContainText('Interrumpida')
		await expect(page.getByRole('list', { name: 'Ahora' })).toHaveCount(0)
	})
})

test('«Continuar grabación» records with the microphone this browser remembers, and with its default one when that one is gone', async ({ page, who }) => {
	await watchMicrophone(page)
	await login(page, who, '#escriba')
	await start(page, 'Micrófono recordado')
	for (const gone of [false, true]) {
		// A reload ends this page's recording, as a closed tab does.
		await page.reload()
		tick(SILENT)
		// The headless browser gives each page's microphones new ids: this page's own are read.
		const remembered = gone ? 'ya-no-esta' : (await inputs(page)).at(-1).id
		await page.evaluate((id) => localStorage.setItem('ia-escriba-mic', id), remembered)
		await page.getByRole('button', { name: 'Continuar grabación' }).click()
		await expect(timer(page)).toBeVisible()
		expect(await asked(page)).toEqual(gone ? [remembered, null] : [remembered])
		expect(await listening(page)).toBe(1)
	}
	await end(page)
	await page.waitForURL(/#escriba$/)
})

for (const answer of ['taken', 'refused', 'lost']) {
	test(`a page whose Meeting turned Interrumpida while it still recorded continues it, when «Continuar grabación» is ${answer}`, async ({ page, who }) => {
		const sent = uploads(page)
		const continues = []
		page.on('response', (response) => CONTINUE.test(response.url()) && continues.push(response.status()))
		page.on('requestfailed', (request) => CONTINUE.test(request.url()) && continues.push('lost'))
		if (answer === 'refused') {
			await page.route(CONTINUE, (route) => route.fulfill({ status: 422, json: refused('Esta reunión ya terminó.') }))
		} else if (answer === 'lost') {
			await page.route(CONTINUE, (route) => route.abort('internetdisconnected'))
		}
		await login(page, who, '#escriba')
		await start(page, 'Señal intermitente')
		await expect.poll(() => answered(sent), { timeout: 40_000 }).toEqual(['0:201'])
		// Its heartbeats missed the tick, as when the connection drops for over 2 minutes.
		tick(SILENT)

		if (answer === 'refused') {
			await expect.poll(() => continues, { timeout: BEAT }).toEqual([422])
			await shows(page, 'Esta reunión ya terminó.')
			await expect(timer(page)).toHaveCount(0)
			await expect(back(page)).toHaveCount(0)
			await expect(lead(page, 'Interrumpida')).toBeVisible()
			await expect(page.getByRole('button', { name: 'Continuar grabación' })).toBeEnabled()
			return
		}
		if (answer === 'lost') {
			// A «Continuar grabación» that does not reach the server stops nothing: the next heartbeat tries again.
			await expect.poll(() => continues, { timeout: BEAT }).toEqual(['lost'])
			await page.unroute(CONTINUE)
		}
		await expect.poll(() => continues.filter((status) => status !== 'lost'), { timeout: BEAT }).toEqual([200])
		await expect(lead(page, 'Grabando')).toBeVisible()
		await expect(timer(page)).toBeVisible()
		await expect(back(page)).toContainText('Grabando')
		await expect.poll(() => sent.length, { timeout: 40_000 }).toBeGreaterThanOrEqual(2)
		expect(answered(sent)).toEqual(sent.map((piece, i) => `${i}:201`))
		expect(sent[1].offset).toBe(sent[0].offset + sent[0].duration)
		await end(page)
		await page.waitForURL(/#escriba$/)
	})
}

test('a heartbeat refused after the Meeting ended in this page stops nothing more', async ({ page, who }) => {
	let answer = null
	await page.route(HEARTBEAT, async (route) => {
		await new Promise((resolve) => {
			answer = resolve
		})
		await route.fulfill({ status: 422, json: refused('Esta reunión no se está grabando.') })
	})
	const continues = []
	await page.route(CONTINUE, (route) => {
		continues.push(route.request().url())
		return route.fulfill({ status: 422, json: refused('Esta reunión ya terminó.') })
	})
	const errors = []
	page.on('pageerror', (error) => errors.push(error.message))
	await login(page, who, '#escriba')
	await start(page, 'Terminada a tiempo')
	await expect.poll(() => answer, { timeout: BEAT }).not.toBeNull()
	await end(page)
	await page.waitForURL(/#escriba$/)
	answer()
	await expect.poll(() => continues).toHaveLength(1)
	await page.waitForTimeout(2000)
	await expect(page.getByText('Esta reunión ya terminó.', { exact: true })).toHaveCount(0)
	expect(errors).toEqual([])
	await expect(page.getByText('Graba una reunión en la sala y recibe su acta en tu carpeta de actas.', { exact: true })).toBeVisible()
})
