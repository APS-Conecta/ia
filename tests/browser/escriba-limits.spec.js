// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Escriba Virtual» in the browser (APS-Conecta/ia#61), with a tone as the microphone: «Pausar» and
// «Reanudar», the way back to the recording from anywhere in «IA», one Meeting at a time, the end
// at 3 hours of recording, the microphone picked in «Nueva acta», and a phone's awake screen.

const { END, PIECE, SWITCH_FAILED, back, changeAnswer, end, expect, fill, go, hold, microphone, seconds, shown, shows, silence, start, test, timer, tone, uploads } = require('./escriba')
const { IA, login, ocs } = require('./instance')

/** The longest Recording, in milliseconds: 3 hours (Meetings::MAX_RECORDING). */
const LONGEST_MEETING = 3 * 3600 * 1000
/** A pause or a resume of a Meeting. */
const SWITCH = /\/api\/v1\/meetings\/\d+\/(pause|resume)$/
/** What the Meeting's view says while it is paused. */
const PAUSED_NOTE = 'Lo que se diga mientras está en pausa no se graba ni queda en el acta.'
const LOCK_WARNING = 'En un teléfono, deja la pantalla encendida: si se bloquea, la grabación se detiene. Escriba Virtual la mantiene encendida mientras graba.'
const PHONE = { width: 390, height: 844 }
const DESKTOP = { width: 1280, height: 800 }

/** The microphones «Nueva acta»'s open select offers, by their titles: NcSelect cuts a long name in two. */
const offered = (page) => page.getByRole('option').evaluateAll((options) => options.map((option) => option.querySelector('[title]')?.title))

/** Keeps the capture worklet's node as window.iaCapture, so that the test can post it sound in place of the microphone. */
function exposeCapture(page) {
	return page.addInitScript(() => {
		const Node = window.AudioWorkletNode
		window.AudioWorkletNode = class extends Node {
			constructor(...args) {
				super(...args)
				window.iaCapture = this
			}
		}
	})
}

/** Posts the capture $batches of loud sound in the worklet's batches of 100 ms, as if the microphone had heard them. */
function loud(page, batches) {
	return page.evaluate((count) => {
		const batch = new Float32Array(1600).fill(0.5)
		for (let i = 0; i < count; i++) {
			window.iaCapture.port.onmessage?.({ data: batch })
		}
	}, batches)
}

/**
 * Asks «Pausar» with the server's answer held: until it comes, the page reads «Grabando», shows no
 * pause note and «Pausar» waits. Answers the function that lets the pause through to the server,
 * or answers it with $status.
 */
async function pauseHeld(page, status = null) {
	const asked = hold()
	const answer = hold()
	await page.route(SWITCH, async (route) => {
		asked.release()
		await answer.until
		await (status === null ? route.continue() : route.fulfill({ status }))
	}, { times: 1 })
	await page.getByRole('button', { name: 'Pausar' }).click()
	await asked.until
	await expect(back(page)).toContainText('Grabando')
	await expect(page.getByText('Grabando', { exact: true })).toBeVisible()
	await expect(page.getByText(PAUSED_NOTE, { exact: false })).toBeHidden()
	await expect(page.getByRole('button', { name: 'Pausar' })).toBeDisabled()
	return answer.release
}

// A tone cut by a pause at about 11.5 s, then a minute of tone: about 72 s.
test.use(microphone('limits', [tone(11), silence(1), tone(60)]))

test('«Pausar» stops the capture, «Reanudar» restarts it where it left off, and the header leads back to the recording from anywhere in «IA»', async ({ page, who }) => {
	const sent = uploads(page)
	const switches = []
	page.on('response', (response) => SWITCH.test(response.url()) && switches.push([SWITCH.exec(response.url())[1], response.status()]))
	await exposeCapture(page)
	await login(page, who, '#escriba')
	await start(page, 'Con pausa')
	const begun = Date.now()
	const id = shown(page)
	await expect(back(page)).toContainText('Grabando')

	await test.step('the header leads back to the recording from every view of «IA»', async () => {
		for (const hash of ['#', '#boletines', '#revisiones', '#escriba', '#escriba/nueva', `#escriba/${id}`]) {
			await go(page, hash)
			await back(page).click()
			await expect(page).toHaveURL(new RegExp(`#escriba/${id}$`))
			await expect(timer(page)).toBeVisible()
		}
	})

	await expect.poll(() => sent.length, { timeout: 40_000 }).toBe(1)
	// The next Piece holds sound when the pause cuts it: an empty Piece is never sent.
	await expect.poll(async () => seconds(await timer(page).textContent()), { timeout: 15_000 }).toBeGreaterThan((sent[0].offset + sent[0].duration) / 1000)
	let pausedFor = 0
	let held = ''
	await test.step('«Pausar» sends the Piece heard so far, and nothing is captured or counted while paused', async () => {
		const answer = await pauseHeld(page)
		const pausedAt = Date.now()
		// Until the server accepts the pause, what the stopped capture still delivers is not counted either.
		held = await timer(page).textContent()
		await loud(page, 100)
		await expect(timer(page)).toHaveText(held)
		answer()
		await expect(page.getByText(PAUSED_NOTE, { exact: false })).toBeVisible()
		await expect(back(page)).toContainText('En pausa')
		await expect.poll(() => sent.length).toBe(2)
		await expect.poll(() => switches).toEqual([['pause', 200]])
		await page.waitForTimeout(4000)
		await expect(timer(page)).toHaveText(held)
		await go(page, '#escriba')
		await expect(page.getByRole('list', { name: 'Ahora' }).getByRole('listitem').filter({ hasText: 'Con pausa' })).toContainText('En pausa')
		await back(page).click()
		expect(sent).toHaveLength(2)
		await page.getByRole('button', { name: 'Reanudar' }).click()
		pausedFor = Date.now() - pausedAt
	})

	await test.step('«Reanudar» counts again from where the pause stopped', async () => {
		await expect(back(page)).toContainText('Grabando')
		await expect.poll(() => switches).toEqual([['pause', 200], ['resume', 200]])
		await expect(timer(page)).not.toHaveText(held)
		await page.waitForTimeout(2000)
		await end(page)
		await page.waitForURL(/#escriba$/)
	})

	// Each Piece starts where the one before ended, and the Recording is shorter than the time
	// since the page started recording by at least the pause: 1 s for the capture's batches, the
	// clicks and the start's own wait.
	expect(sent).toHaveLength(3)
	expect(sent[1].offset).toBe(sent[0].offset + sent[0].duration)
	expect(sent[2].offset).toBe(sent[1].offset + sent[1].duration)
	expect(sent[2].offset + sent[2].duration).toBeLessThanOrEqual(Date.now() - begun - pausedFor + 1000)
	await expect(back(page)).toBeHidden()

	await test.step('a pause answered after its Meeting ended leaves the next Meeting recording', async () => {
		await start(page, 'Pausa tardía')
		const late = shown(page)
		const lateAnswer = `**/api/v1/meetings/${late}/pause`
		const held = hold()
		// The server pauses the Meeting at once; the page has its answer only once the next Meeting records.
		await changeAnswer(page, lateAnswer, async (data) => {
			await held.until
			return data
		})
		await page.getByRole('button', { name: 'Pausar' }).click()
		await expect.poll(async () => (await ocs(who, 'GET', `meetings/${late}`)).data.meeting.state).toBe('paused')
		await end(page)
		await start(page, 'Después de la pausa tardía')
		const answered = page.waitForResponse(lateAnswer)
		held.release()
		await answered
		const read = await timer(page).textContent()
		await loud(page, 100)
		await expect(timer(page)).not.toHaveText(read)
		await expect(back(page)).toContainText('Grabando')
		await expect(page.getByText('Grabando', { exact: true })).toBeVisible()
		await end(page)
		await page.waitForURL(/#escriba$/)
	})
})

test('a pause or a resume the server or the browser refuses leaves the recording as it was', async ({ page, who }) => {
	await login(page, who, '#escriba')
	await start(page, 'Pausa rechazada')

	/** Refuses the next pause or resume: the server's (500) or the browser's (the audio context's $method rejects). */
	const refuseNext = (by, method) => (by === 'server'
		? page.route(SWITCH, (route) => route.fulfill({ status: 500 }), { times: 1 })
		: page.evaluate((name) => {
				const original = AudioContext.prototype[name]
				AudioContext.prototype[name] = function() {
					AudioContext.prototype[name] = original
					return Promise.reject(new DOMException('Refused', 'InvalidStateError'))
				}
			}, method))

	for (const by of ['server', 'browser']) {
		await test.step(`a pause the ${by} refuses keeps recording`, async () => {
			if (by === 'server') {
				const refuse = await pauseHeld(page, 500)
				refuse()
			} else {
				await refuseNext(by, 'suspend')
				await page.getByRole('button', { name: 'Pausar' }).click()
			}
			await shows(page, SWITCH_FAILED)
			await expect(page.getByRole('button', { name: 'Pausar' })).toBeEnabled()
			await expect(back(page)).toContainText('Grabando')
			const held = await timer(page).textContent()
			await expect(timer(page)).not.toHaveText(held)
		})

		await test.step(`a resume the ${by} refuses stays paused, and asked again it resumes`, async () => {
			await page.getByRole('button', { name: 'Pausar' }).click()
			await expect(back(page)).toContainText('En pausa')
			await refuseNext(by, 'resume')
			const held = await timer(page).textContent()
			await page.getByRole('button', { name: 'Reanudar' }).click()
			await shows(page, SWITCH_FAILED)
			await expect(back(page)).toContainText('En pausa')
			await expect(timer(page)).toHaveText(held)
			await page.getByRole('button', { name: 'Reanudar' }).click()
			await expect(back(page)).toContainText('Grabando')
			await expect(timer(page)).not.toHaveText(held)
		})
	}
	await end(page)
	await page.waitForURL(/#escriba$/)
})

test('a second start is refused with a link to the Meeting recording in another tab', async ({ page, who, context }) => {
	await login(page, who, '#escriba')
	const other = await context.newPage()
	await other.goto(IA + '#escriba')
	await start(other, 'En otra pestaña')
	const running = shown(other)

	await fill(page, 'Segunda reunión')
	const button = page.getByRole('button', { name: 'Comenzar grabación' })
	await button.click()
	await expect(page.getByText('Ya estás grabando «En otra pestaña». Termínala antes de comenzar otra.', { exact: false })).toBeVisible()
	await expect(button).toBeEnabled()
	await expect(page).toHaveURL(/#escriba\/nueva$/)
	await expect(back(page)).toBeHidden()

	await page.getByRole('link', { name: 'Ir a la grabación' }).click()
	await expect(page).toHaveURL(new RegExp(`#escriba/${running}$`))
	await expect(page.getByRole('heading', { name: 'En otra pestaña', level: 2 })).toBeVisible()
	await expect(page.getByRole('button', { name: 'Terminar reunión' })).toBeVisible()
	await expect(page.getByRole('button', { name: 'Pausar' })).toBeHidden()
	await end(other)
	await other.waitForURL(/#escriba$/)

	await test.step('once the other recording ends, «Comenzar grabación» starts the Meeting', async () => {
		await go(page, '#escriba')
		await start(page, 'Segunda reunión')
		await expect(back(page)).toBeVisible()
		await end(page)
		await page.waitForURL(/#escriba$/)
	})
})

for (const answer of ['answered', 'refused']) {
	test(`a Meeting ends by itself at 3 hours of recording, as «Terminar reunión», its end ${answer}`, async ({ page, who }) => {
		test.setTimeout(15 * 60_000)
		// The capture worklet's node, so that the test can post it 3 hours of sound in minutes.
		await exposeCapture(page)
		// The Pieces are answered here: 3 hours of tone would keep the Speech model busy for hours.
		await page.route(PIECE, (route) => {
			const query = new URL(route.request().url()).searchParams
			route.fulfill({ status: 201, json: { ocs: { meta: { status: 'ok', statuscode: 201, message: 'OK' }, data: { piece: { sequence: Number(PIECE.exec(route.request().url())[1]), offset: Number(query.get('offset')), duration: Number(query.get('duration')), state: 'transcribing', text: null } } } } })
		})
		const sent = uploads(page)
		/** The Piece uploads and the ends the page asks, in the order it asks them. */
		const asked = []
		page.on('request', (request) => {
			if (END.test(request.url())) {
				asked.push('end')
			} else if (PIECE.test(request.url()) && request.method() === 'PUT') {
				asked.push('piece')
			}
		})
		await login(page, who, '#escriba')
		await start(page, 'Tres horas')
		if (answer === 'refused') {
			await page.route(END, (route) => route.fulfill({ status: 500 }), { times: 1 })
		}

		// Ten minutes of loud sound at a time: 20 Pieces of 30 s.
		for (let minutes = 10; minutes <= 180; minutes += 10) {
			await loud(page, 6000)
			await expect.poll(() => sent.length, { timeout: 120_000 }).toBeGreaterThanOrEqual(minutes * 2)
		}

		await shows(page, answer === 'answered'
			? 'La reunión llegó a 3 horas de grabación y terminó sola.'
			: 'La reunión llegó a 3 horas de grabación y no se pudo terminar. Termínala tú.', 60_000)
		await expect.poll(() => asked.at(-1)).toBe('end')
		expect(asked.filter((one) => one === 'end')).toHaveLength(1)
		expect(sent).toHaveLength(asked.length - 1)
		expect(sent.at(-1).offset + sent.at(-1).duration).toBe(LONGEST_MEETING)
		await expect(back(page)).toBeHidden()
		await expect(timer(page)).toBeHidden()
		const count = sent.length
		await page.waitForTimeout(2000)
		expect(sent).toHaveLength(count)

		if (answer === 'refused') {
			await test.step('the Meeting the server did not end is ended with «Terminar reunión»', async () => {
				await end(page)
				await page.waitForURL(/#escriba$/)
				expect(asked.filter((one) => one === 'end')).toHaveLength(2)
				expect(sent).toHaveLength(count)
			})
		}
	})
}

test('the microphone picked in «Nueva acta» is the one recorded, and a list the browser refuses leaves its default', async ({ page, who }) => {
	await page.addInitScript(() => {
		window.iaAsked = []
		const ask = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices)
		navigator.mediaDevices.getUserMedia = (constraints) => {
			window.iaAsked.push(constraints.audio.deviceId?.exact ?? null)
			return ask(constraints)
		}
	})
	await login(page, who, '#escriba')
	const inputs = await page.evaluate(async () => (await navigator.mediaDevices.enumerateDevices())
		.filter((device) => device.kind === 'audioinput' && !['', 'default', 'communications'].includes(device.deviceId))
		.map((device) => ({ id: device.deviceId, label: device.label })))
	expect(inputs.length, 'Chromium offers its fake microphones').toBeGreaterThan(0)
	const chosen = inputs.at(-1)
	expect(chosen.label).not.toBe('')

	await start(page, 'Micrófono elegido', chosen.label)
	expect(await page.evaluate(() => window.iaAsked)).toEqual([chosen.id])
	await end(page)
	await page.waitForURL(/#escriba$/)

	await test.step('with no microphone picked, the browser\'s default is recorded', async () => {
		await page.evaluate(() => localStorage.removeItem('ia-escriba-mic'))
		await start(page, 'Micrófono del equipo')
		expect(await page.evaluate(() => window.iaAsked)).toEqual([chosen.id, null])
		await end(page)
		await page.waitForURL(/#escriba$/)
	})

	await test.step('microphones the browser lists without names are numbered, its default and cameras left out', async () => {
		await page.evaluate(() => {
			navigator.mediaDevices.enumerateDevices = async () => [
				{ kind: 'audioinput', deviceId: 'default', label: '' },
				{ kind: 'audioinput', deviceId: 'mesa', label: '' },
				{ kind: 'videoinput', deviceId: 'camara', label: '' },
				{ kind: 'audioinput', deviceId: 'sala', label: '' },
			]
		})
		await go(page, '#escriba/nueva')
		await page.getByRole('combobox', { name: 'Micrófono' }).click()
		await expect.poll(() => offered(page)).toEqual(['Micrófono del equipo (predeterminado)', 'Micrófono 1', 'Micrófono 2'])
		await page.keyboard.press('Escape')
		await go(page, '#escriba')
	})

	await test.step('a list of microphones the browser refuses leaves only its default', async () => {
		await page.evaluate(() => {
			navigator.mediaDevices.enumerateDevices = () => Promise.reject(new DOMException('Not allowed', 'NotAllowedError'))
		})
		await go(page, '#escriba/nueva')
		await page.getByRole('combobox', { name: 'Micrófono' }).click()
		await expect.poll(() => offered(page)).toEqual(['Micrófono del equipo (predeterminado)'])
	})
})

/** The Wake Lock API as the browser may offer it: granting locks it records, refusing, or absent. */
const LOCKS = {
	granted: () => {
		window.iaLocks = []
		Object.defineProperty(navigator, 'wakeLock', {
			value: {
				request: async (type) => {
					const lock = {
						type,
						released: false,
						release: async () => {
							lock.released = true
						},
					}
					window.iaLocks.push(lock)
					return lock
				},
			},
		})
	},
	refused: () => {
		Object.defineProperty(navigator, 'wakeLock', { value: { request: () => Promise.reject(new DOMException('Not allowed', 'NotAllowedError')) } })
	},
	absent: () => {
		Object.defineProperty(navigator, 'wakeLock', { value: undefined })
	},
}

for (const [api, offer] of Object.entries(LOCKS)) {
	test(`the lock warning shows only at a phone's width, and with the Wake Lock API ${api} the recording goes on`, async ({ page, who }) => {
		await page.addInitScript(offer)
		await login(page, who, '#escriba')
		await start(page, `Pantalla ${api}`)
		const warning = page.getByText(LOCK_WARNING, { exact: true })
		await expect(warning).toBeHidden()
		await page.setViewportSize(PHONE)
		await expect(warning).toBeVisible()
		await page.setViewportSize(DESKTOP)
		await expect(warning).toBeHidden()
		await page.setViewportSize(PHONE)
		await expect(warning).toBeVisible()
		await expect(timer(page)).toHaveText(/^00:0[2-9]$/, { timeout: 15_000 })

		if (api === 'granted') {
			await test.step('the screen is kept on, asked again when the page shows after the browser let it go, and let go at the end', async () => {
				const locks = () => page.evaluate(() => window.iaLocks.map((lock) => [lock.type, lock.released]))
				expect(await locks()).toEqual([['screen', false]])
				await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')))
				expect(await locks()).toEqual([['screen', false]])
				await page.evaluate(() => {
					window.iaLocks[0].released = true
					document.dispatchEvent(new Event('visibilitychange'))
				})
				await expect.poll(locks).toEqual([['screen', true], ['screen', false]])
				// A page that hides, or shows once the recording is over, asks for none.
				await page.evaluate(() => {
					window.iaLocks[1].released = true
					Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true })
					document.dispatchEvent(new Event('visibilitychange'))
					delete document.visibilityState
					window.iaLocks[1].released = false
				})
				expect(await locks()).toEqual([['screen', true], ['screen', false]])
				await end(page)
				await expect.poll(locks).toEqual([['screen', true], ['screen', true]])
				await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')))
				expect(await locks()).toEqual([['screen', true], ['screen', true]])
			})
		} else {
			await end(page)
		}
		await page.waitForURL(/#escriba$/)
	})
}
