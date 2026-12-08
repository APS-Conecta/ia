// SPDX-License-Identifier: AGPL-3.0-or-later
//
// TEMPORARY (APS-Conecta/ia#126): main's step «a resume the server refuses stays paused, and asked
// again it resumes» as f938ee4 has it, under real conditions and with the measured ordering forced
// (the pause request leaves the page after the resume's refusal is registered); and the wrong
// sample of escriba-limits.spec.js's held-timer check (the capture read as running while the pause
// is held). Dropped before the PR is ready.

const { back, end, expect, hold, microphone, shows, silence, start, test, timer, tone } = require('./escriba')
const { login } = require('./instance')

const SWITCH = /\/api\/v1\/meetings\/\d+\/(pause|resume)$/
const FAILED = 'No se pudo cambiar la grabación. Vuelve a intentarlo en un momento.'

test.use(microphone('limits', [tone(11), silence(1), tone(60)]))

for (const row of ['real', 'forced']) {
	test(`${row}: a resume the server refuses stays paused, and asked again it resumes`, async ({ page, who }) => {
		test.setTimeout(60_000)
		if (row === 'forced') {
			// The pause request leaves the page 1 s after the page asks it.
			await page.addInitScript(() => {
				const { open, send } = XMLHttpRequest.prototype
				XMLHttpRequest.prototype.open = function(method, url, ...rest) {
					this.iaPause = /\/meetings\/\d+\/pause$/.test(String(url))
					return open.call(this, method, url, ...rest)
				}
				XMLHttpRequest.prototype.send = function(...args) {
					if (this.iaPause) {
						setTimeout(() => send.apply(this, args), 1000)
						return
					}
					return send.apply(this, args)
				}
			})
		}
		let pauseAnswer = null
		page.on('response', (response) => /\/pause$/.test(response.url()) && (pauseAnswer = response.status()))
		await login(page, who, '#escriba')
		await start(page, 'Pausa rechazada')

		await page.getByRole('button', { name: 'Pausar' }).click()
		await expect(back(page)).toContainText('En pausa')
		console.log(`HUNT126 ${row} pause answered when the refusal is registered: ${pauseAnswer ?? 'no'}`)
		await page.route(SWITCH, (route) => route.fulfill({ status: 500 }), { times: 1 })
		const held = await timer(page).textContent()
		await page.getByRole('button', { name: 'Reanudar' }).click()
		await shows(page, FAILED)
		await expect(back(page)).toContainText('En pausa')
		await expect(timer(page)).toHaveText(held)
		await page.getByRole('button', { name: 'Reanudar' }).click()
		await expect(back(page)).toContainText('Grabando')
		await expect(timer(page)).not.toHaveText(held)
		await end(page)
		await page.waitForURL(/#escriba$/)
	})
}

test('guard: a batch the page takes for a running capture while the pause is held moves the timer', async ({ page, who }) => {
	test.setTimeout(60_000)
	await page.addInitScript(() => {
		const Node = window.AudioWorkletNode
		window.AudioWorkletNode = class extends Node {
			constructor(...args) {
				super(...args)
				window.iaCapture = this
			}
		}
	})
	await login(page, who, '#escriba')
	await start(page, 'Pausa retenida')
	const asked = hold()
	const answer = hold()
	await page.route(SWITCH, async (route) => {
		asked.release()
		await answer.until
		await route.continue()
	}, { times: 1 })
	await page.getByRole('button', { name: 'Pausar' }).click()
	await asked.until
	const held = await timer(page).textContent()
	await page.evaluate(() => {
		Object.defineProperty(AudioContext.prototype, 'state', { get: () => 'running', configurable: true })
		const batch = new Float32Array(1600).fill(0.5)
		for (let i = 0; i < 100; i++) {
			window.iaCapture.port.onmessage?.({ data: batch })
		}
	})
	await expect(timer(page)).not.toHaveText(held)
	answer.release()
	await expect(back(page)).toContainText('En pausa')
	await end(page)
	await page.waitForURL(/#escriba$/)
})
