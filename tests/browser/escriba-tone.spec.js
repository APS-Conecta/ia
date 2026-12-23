// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Escriba Virtual» in the browser (APS-Conecta/ia#56), with a tone as the microphone, its pauses
// timed against where the page cuts Pieces: on a pause (0.5 s under a loudness of 0.01) from 10 s,
// at 30 s without one.

const { LOOK, changeAnswer, end, expect, microphone, silence, start, test, tone, transcript, uploads } = require('./escriba')
const { login } = require('./instance')

/** Seconds between EscribaMeeting's looks at the Meeting's Pieces. */
const POLL = 3

// About 98 s: the test says where each cut falls.
test.use(microphone('tone', [
	tone(11),
	silence(1),
	tone(10),
	silence(0.46),
	tone(1),
	tone(1, 0.011),
	tone(0.5),
	tone(1, 0.009),
	tone(8.5),
	silence(2),
	tone(29.5),
	silence(1),
	tone(27.9),
	silence(3),
]))

test('Pieces are cut on a pause from 10 s and at 30 s, and the page says when the text runs behind', async ({ page, who }) => {
	const sent = uploads(page)
	await login(page, who, '#escriba')
	await start(page, 'Tono')
	const behind = page.getByText('El texto va atrasado', { exact: true })

	await test.step('one Piece waiting is «procesando…»; two are the text running behind', async () => {
		await page.route(LOOK, (route) => route.fulfill({ status: 500 }))
		await expect.poll(() => sent.length, { timeout: 40_000 }).toBe(1)
		await expect(transcript(page).getByText('procesando…', { exact: true })).toBeVisible()
		await expect(behind).toBeHidden()
		await expect.poll(() => sent.length, { timeout: 40_000 }).toBe(2)
		await expect(behind).toBeVisible()
		await expect(page.getByText('el texto va 2 partes atrás', { exact: false })).toBeVisible()
	})

	await test.step('a Piece the Speech model could not read says so, and the text catches up', async () => {
		await page.unroute(LOOK)
		// The Piece 0 answered as failed, and as starting past an hour: the time shows the hours.
		await changeAnswer(page, LOOK, (data) => {
			for (const piece of data.meeting.pieces.filter((one) => one.sequence === 0)) {
				Object.assign(piece, { state: 'failed', text: null, offset: 3_723_000 })
			}
			return data
		})
		// The live list is in recording time: the Piece moved past an hour sorts last.
		await expect(transcript(page).getByRole('listitem').filter({ hasText: '1:02:03' })).toHaveText(/^\s*1:02:03\s*No se pudo transcribir esta parte\.$/)
		await expect(behind).toBeHidden({ timeout: 180_000 })
	})

	await expect.poll(() => sent.length, { timeout: 150_000 }).toBe(5)

	await test.step('a look answered after the Meeting ends starts no other', async () => {
		let caught
		const caughtLook = new Promise((resolve) => {
			caught = resolve
		})
		let release
		const released = new Promise((resolve) => {
			release = resolve
		})
		await page.route(LOOK, async (route) => {
			caught()
			await released
			await route.continue()
		}, { times: 1 })
		await caughtLook
		await end(page)
		await page.waitForURL(/#escriba$/)
		const looks = []
		page.on('request', (request) => LOOK.test(request.url()) && looks.push(request.url()))
		release()
		await page.waitForTimeout(2 * POLL * 1000)
		expect(looks).toEqual([])
	})

	// The tone ends at 11 s: the pause that follows cuts the Piece 0 at about 11.5 s. The Piece 1
	// meets a silence of 0.46 s, under a pause, then a tone of loudness 0.011, loud, and is cut
	// 0.5 s into a tone of loudness 0.009, quiet: at about 13.96 s. The Piece 2 meets a pause at
	// 9.5 s, which cuts nothing under 10 s, and is cut at 10 s, the pause still on. The Piece 3
	// hears no pause and is cut at 30 s. The Piece 4 meets a pause at about 29.9 s, which cuts it
	// before 30 s. A cut falls on the page's 20 ms frames: each time is good to 40 ms.
	const durations = sent.map((piece) => piece.duration)
	expect(durations[0]).toBeGreaterThanOrEqual(10_000)
	expect(durations[1]).toBeGreaterThanOrEqual(13_920)
	expect(durations[1]).toBeLessThanOrEqual(14_000)
	expect(durations[2]).toBe(10_000)
	expect(durations[3]).toBe(30_000)
	expect(durations[4]).toBeGreaterThanOrEqual(29_860)
	expect(durations[4]).toBeLessThan(30_000)
})
