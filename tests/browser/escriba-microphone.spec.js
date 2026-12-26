// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Volumen del micrófono» in the browser (APS-Conecta/ia#161): the slider and the microphone stay in
// this browser, and the volume sets what the Cutter hears and the level of the signal, its bar and word;
// «Probar» shows that level too, and closes the microphone once it ends (APS-Conecta/ia#292) or is unplugged; the
// remembered microphone outlives a browser that hides its devices (APS-Conecta/ia#296).

const { MICROPHONE_REFUSED, allowMicrophone, answered, asked, end, expect, fill, go, listening, meter, microphone, refuseMicrophone, seconds, select, start, test, timer, tone, shows, silence, uploads, watchMicrophone } = require('./escriba')
const { login } = require('./instance')

/** The slider of «Volumen del micrófono». */
const slider = (page) => page.getByRole('slider', { name: 'Volumen del micrófono' })
/** The id of the microphone this browser remembers. */
const chosen = (page) => page.evaluate(() => localStorage.getItem('ia-escriba-mic'))
/** A stretch of the quiet input: about −43 dBFS, so under QUIET (−40 dBFS) at 100 % and over it at 200 %. */
const hush = (seconds) => tone(seconds, 0.007)

// A quiet input cut on pauses about every 12 s, then a loud one that clips at 200 %.
test.use(microphone('volume', [hush(11), silence(1), hush(11), silence(1), hush(11), silence(1), tone(60, 0.4)]))

test('the volume and the microphone stay in this browser, and nothing about them is sent', async ({ page, who }) => {
	await page.addInitScript(() => {
		navigator.mediaDevices.enumerateDevices = async () => [
			{ kind: 'audioinput', deviceId: 'mic-a', label: 'Micrófono A' },
			{ kind: 'audioinput', deviceId: 'mic-b', label: 'Micrófono B' },
		]
	})
	const writes = []
	page.on('request', (request) => request.method() !== 'GET' && request.url().includes('/apps/ia/') && writes.push(request.url()))
	await login(page, who, '#escriba')
	await fill(page, 'Volumen')
	await expect(slider(page)).toHaveValue('100')
	await slider(page).fill('150')
	await page.getByRole('combobox', { name: 'Micrófono' }).click()
	await page.getByRole('option').getByTitle('Micrófono B', { exact: true }).click()
	const above = await select(page, 'Micrófono').boundingBox()
	const label = await page.getByText('Volumen del micrófono', { exact: true }).boundingBox()
	expect(label.x, 'the left edge of «Volumen del micrófono»').toBe(above.x)
	expect(label.y, 'the top of «Volumen del micrófono»').toBeGreaterThanOrEqual(above.y + above.height)

	await page.reload()
	await expect(slider(page)).toHaveValue('150')
	await expect(slider(page)).toHaveAttribute('aria-valuetext', '150 %')
	await expect(page.getByText('Micrófono B', { exact: true })).toBeVisible()

	await test.step('a remembered microphone the browser does not list is gone: the default one stands in', async () => {
		await page.evaluate(() => localStorage.setItem('ia-escriba-mic', 'ya-no-esta'))
		await page.reload()
		await expect(select(page, 'Micrófono')).toContainText('Micrófono del equipo (predeterminado)')
		await expect.poll(() => chosen(page)).toBe('')
	})
	expect(writes).toEqual([])
})

test('the remembered microphone stays chosen while the browser hides its devices, and records', async ({ page, who }) => {
	await page.addInitScript(() => {
		// A page that may not use the microphone yet gets one nameless device per kind.
		window.iaList = navigator.mediaDevices.enumerateDevices.bind(navigator.mediaDevices)
		window.iaHidden = 0
		navigator.mediaDevices.enumerateDevices = async () => {
			window.iaHidden++
			return [{ kind: 'audioinput', deviceId: '', label: '' }]
		}
	})
	await watchMicrophone(page)
	/** Opens $hash and waits until the browser has answered its $times-th list. */
	const open = async (hash, times) => {
		await go(page, hash)
		await expect(slider(page)).toBeVisible()
		await expect.poll(() => page.evaluate(() => window.iaHidden)).toBe(times)
	}
	await login(page, who, '#escriba')

	await test.step('with none remembered, only the default one is offered', async () => {
		await open('#escriba/nueva', 1)
		await page.getByRole('combobox', { name: 'Micrófono' }).click()
		await expect(page.getByRole('option')).toHaveCount(1)
		await go(page, '#escriba')
		await expect(slider(page)).toHaveCount(0)
	})

	// The headless browser gives each page's microphones new ids: this page's own is read.
	const id = await page.evaluate(async () => (await window.iaList()).findLast((device) => device.kind === 'audioinput').deviceId)
	await page.evaluate((id) => localStorage.setItem('ia-escriba-mic', id), id)
	for (const [i, hash] of ['#configuracion/escriba', '#escriba/nueva'].entries()) {
		await test.step(`${hash} leaves it as it was`, async () => {
			await open(hash, i + 2)
			expect(await chosen(page)).toBe(id)
			await expect(select(page, 'Micrófono')).toContainText('Micrófono que elegiste antes')
			await expect(select(page, 'Micrófono')).not.toContainText(id)
		})
	}

	await go(page, '#escriba')
	await start(page, 'Micrófono oculto')
	expect(await asked(page)).toEqual([id])
	expect(await chosen(page)).toBe(id)
	await end(page)
})

test('the volume decides what the Cutter hears and the word for the level', async ({ page, who }) => {
	await page.addInitScript(() => localStorage.setItem('ia-escriba-vol', '50'))
	const sent = uploads(page)
	await login(page, who, '#escriba')
	await start(page, 'Volumen')
	await expect(slider(page)).toHaveValue('50')

	await test.step('a quiet input reads «Muy bajo» at 50 %', async () => {
		await expect(page.getByText('Muy bajo', { exact: true })).toBeVisible({ timeout: 15_000 })
		expect(answered(sent)).toEqual([])
	})

	await test.step('at 200 % the quiet input is heard and cut on its pauses', async () => {
		await slider(page).fill('200')
		await expect(page.getByText('Bien', { exact: true })).toBeVisible()
		await expect.poll(() => answered(sent), { timeout: 40_000 }).toEqual(['0:201'])
		// Without the gain the whole quiet input is a pause and the Cutter cuts at SHORTEST (10 s) exactly.
		expect(sent[0].duration).toBeGreaterThan(10_000)
	})

	await test.step('a clipping input reads «Muy alto: se satura», and a normal one «Bien»', async () => {
		await expect.poll(async () => seconds(await timer(page).textContent()), { timeout: 60_000 }).toBeGreaterThan(37)
		await expect(page.getByText('Muy alto: se satura', { exact: true })).toBeVisible({ timeout: 10_000 })
		await slider(page).fill('100')
		await expect(page.getByText('Bien', { exact: true })).toBeVisible()
	})

	await end(page)
})

test('a browser that refuses its storage records at 100 %', async ({ page, who }) => {
	await page.addInitScript(() => {
		// Only the keys of Escriba: Nextcloud's own scripts need the rest of the storage to mount the page.
		const refusing = (original) => function(key, ...rest) {
			if (String(key).startsWith('ia-escriba-')) {
				throw new DOMException('refused', 'SecurityError')
			}
			return original.call(this, key, ...rest)
		}
		Storage.prototype.getItem = refusing(Storage.prototype.getItem)
		Storage.prototype.setItem = refusing(Storage.prototype.setItem)
	})
	await login(page, who, '#escriba')
	await start(page, 'Sin almacenamiento')
	await expect(slider(page)).toHaveValue('100')
	await expect.poll(async () => seconds(await timer(page).textContent()), { timeout: 15_000 }).toBeGreaterThanOrEqual(2)
	await end(page)
})

/** Keeps in window.played the seconds of each sound the page plays back. */
function watchPlayback(page) {
	return page.addInitScript(() => {
		window.played = []
		const start = AudioBufferSourceNode.prototype.start
		AudioBufferSourceNode.prototype.start = function(...args) {
			window.played.push(this.buffer.duration)
			return start.apply(this, args)
		}
	})
}

/** The button «Probar». */
const probar = (page) => page.getByRole('button', { name: 'Probar' })
/** Sees «Probar» end on a filled «Nueva acta» because its microphone failed: the toast, the microphone closed and both buttons free. */
async function failed(page, timeout = undefined) {
	await shows(page, MICROPHONE_REFUSED, timeout)
	expect(await listening(page)).toBe(0)
	await expect(page.getByRole('status').filter({ hasText: /prueba/ })).toHaveCount(0)
	await expect(probar(page)).toBeEnabled()
	await expect(page.getByRole('button', { name: 'Comenzar grabación' })).toBeEnabled()
}
/** What the page says while «Probar» records, and while it plays back. */
const RECORDING = 'Grabando 5 segundos de prueba: habla normalmente'
const PLAYING = 'Reproduciendo la prueba'

// The quiet input's level on the bar, from −60 dBFS (0) to 0 dBFS (100): −43.1 dBFS reads 28 at 100 %, −37.1 dBFS reads 38 at 200 %.
for (const { place, hash, buttons, volume, word, level } of [
	{ place: '«Nueva acta»', hash: '#escriba', buttons: ['Probar', 'Comenzar grabación'], volume: '100', word: 'Muy bajo', level: 28 },
	{ place: '«Configuración»', hash: '#configuracion/escriba', buttons: ['Probar'], volume: '200', word: 'Bien', level: 38 },
]) {
	test(`«Probar» in ${place} records 5 seconds with the level's bar and word, plays them back and sends nothing`, async ({ page, who }) => {
		await page.addInitScript((percent) => localStorage.setItem('ia-escriba-vol', percent), volume)
		await watchMicrophone(page)
		await watchPlayback(page)
		const requests = []
		page.on('request', (request) => request.method() !== 'GET' && request.url().includes('/apps/ia/') && requests.push(request.url()))
		await login(page, who, hash)
		if (hash === '#escriba') {
			await fill(page, 'Prueba')
		}
		await expect(probar(page)).toBeEnabled()
		await expect(meter(page)).toHaveCount(0)
		expect(await asked(page), 'no microphone is asked for before «Probar»').toEqual([])

		await probar(page).click()
		await expect(page.getByText(RECORDING, { exact: true })).toBeVisible()
		await expect.poll(async () => Math.abs(Number(await meter(page).getAttribute('aria-valuenow')) - level), `the bar reads about ${level}`).toBeLessThanOrEqual(2)
		await expect(page.getByText(word, { exact: true })).toBeVisible()
		expect(await listening(page)).toBe(1)
		for (const button of buttons) {
			await expect(page.getByRole('button', { name: button })).toBeDisabled()
		}

		await expect(page.getByText(PLAYING, { exact: true })).toBeVisible({ timeout: 15_000 })
		await expect(meter(page)).toHaveCount(0)
		await expect(page.getByText(word, { exact: true })).toHaveCount(0)
		await expect(probar(page)).toBeEnabled({ timeout: 15_000 })
		await expect(page.getByRole('status').filter({ hasText: /prueba/ })).toHaveCount(0)
		expect(await listening(page), 'the microphone is closed after «Probar»').toBe(0)
		expect(await asked(page)).toEqual([null])
		const [length] = await page.evaluate(() => window.played)
		expect(length).toBeGreaterThanOrEqual(5)
		expect(requests).toEqual([])
	})
}

test('leaving the page during «Probar» closes the microphone at once, and nothing plays back', async ({ page, who }) => {
	await watchMicrophone(page)
	await watchPlayback(page)
	await login(page, who, '#escriba/nueva')

	/** Leaves «Nueva acta», sees the microphone closed sooner than the test or its playback would end, and comes back. */
	const leave = async (answer = () => {}) => {
		await go(page, '#escriba')
		await expect(probar(page)).toHaveCount(0)
		await answer()
		await expect.poll(() => listening(page), { timeout: 2_000 }).toBe(0)
		await go(page, '#escriba/nueva')
		await expect(probar(page)).toBeEnabled({ timeout: 2_000 })
		await expect(page.getByText(MICROPHONE_REFUSED, { exact: true }), 'leaving is no refusal').toHaveCount(0)
	}

	await test.step('while it records', async () => {
		await probar(page).click()
		await expect.poll(() => listening(page)).toBe(1)
		await leave()
		expect(await page.evaluate(() => window.played)).toEqual([])
	})

	await test.step('while the browser asks for the microphone, the level says nothing yet; allowed too late, it closes', async () => {
		await page.evaluate(() => {
			window.getUserMedia = navigator.mediaDevices.getUserMedia
			navigator.mediaDevices.getUserMedia = async (constraints) => {
				await new Promise((resolve) => {
					window.iaAllow = resolve
				})
				return window.getUserMedia(constraints)
			}
		})
		await probar(page).click()
		await expect(meter(page)).toHaveAttribute('aria-valuenow', '0')
		await expect(page.getByText('Bien', { exact: true })).toHaveCount(0)
		await leave(async () => {
			await page.evaluate(() => window.iaAllow())
			await expect.poll(() => page.evaluate(() => window.iaStreams.length)).toBe(2)
		})
		await allowMicrophone(page)
		expect(await page.evaluate(() => window.played)).toEqual([])
	})

	await test.step('while it plays back', async () => {
		await probar(page).click()
		await expect(page.getByText(PLAYING, { exact: true })).toBeVisible({ timeout: 15_000 })
		await leave()
	})
})

test('«Probar» with a microphone or a playback the browser refuses says so, closes the microphone and lets both buttons go', async ({ page, who }) => {
	await watchMicrophone(page)
	await login(page, who, '#escriba')
	await fill(page, 'Rechazada')
	const refusedTest = async () => {
		await probar(page).click()
		await failed(page, 15_000)
	}

	await refuseMicrophone(page)
	await refusedTest()
	expect(await page.evaluate(() => window.iaRefused), 'a refusal is not asked again').toBe(1)
	await allowMicrophone(page)

	await page.evaluate(() => {
		AudioBufferSourceNode.prototype.start = () => {
			throw new DOMException('Not allowed', 'NotAllowedError')
		}
	})
	await refusedTest()
	expect(await asked(page), 'the microphone was opened').toEqual([null])
})

test('a microphone unplugged during «Probar» ends it, says so and lets both buttons go', async ({ page, who }) => {
	await watchMicrophone(page)
	await watchPlayback(page)
	await login(page, who, '#escriba')
	await fill(page, 'Desenchufado')
	/** Ends the microphone's track as unplugging it does. */
	const unplug = () => page.evaluate(() => {
		const [track] = window.iaStreams.at(-1).getAudioTracks()
		track.stop()
		track.dispatchEvent(new Event('ended'))
	})

	await test.step('while it records: nothing plays back', async () => {
		await probar(page).click()
		await expect.poll(async () => Number(await meter(page).getAttribute('aria-valuenow'))).toBeGreaterThan(0)
		await unplug()
		await failed(page)
		expect(await page.evaluate(() => window.played)).toEqual([])
	})

	await test.step('while it plays back', async () => {
		await probar(page).click()
		await expect(page.getByText(PLAYING, { exact: true })).toBeVisible({ timeout: 15_000 })
		await unplug()
		await failed(page)
	})

	await test.step('before the page hears it', async () => {
		await page.evaluate(() => {
			const load = AudioWorklet.prototype.addModule
			AudioWorklet.prototype.addModule = async function(...args) {
				await load.apply(this, args)
				await new Promise((resolve) => {
					window.iaLoaded = resolve
				})
			}
		})
		await probar(page).click()
		await expect.poll(() => page.evaluate(() => window.iaLoaded !== undefined)).toBe(true)
		await unplug()
		await page.evaluate(() => window.iaLoaded())
		await failed(page)
	})
})

test('«Probar» is off while a Meeting records', async ({ page, who }) => {
	await login(page, who, '#escriba')
	await start(page, 'Grabando')
	const meeting = new URL(page.url()).hash
	await go(page, '#escriba/nueva')
	await expect(probar(page)).toBeDisabled()
	await go(page, meeting)
	await end(page)
})
