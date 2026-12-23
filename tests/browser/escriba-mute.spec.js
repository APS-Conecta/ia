// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Silenciar» in the browser (APS-Conecta/ia#164), with a tone as the microphone: while muted no Piece
// is cut or sent, the clock runs on and the live list carries the mark; another page viewing the
// Meeting sees it muted and has no «Silenciar»; «Pausar» and «Terminar reunión» unmute first.

const { END, SWITCH_FAILED, answered, end, expect, microphone, refused, seconds, shown, shows, silence, start, test, timer, tone, uploads } = require('./escriba')
const { IA, login } = require('./instance')

/** The mute, unmute, pause and end of a Meeting. */
const SWITCH = /\/api\/v1\/meetings\/\d+\/(mute|unmute|pause|end)$/
const MUTE = /\/api\/v1\/meetings\/\d+\/mute$/
const UNMUTE = /\/api\/v1\/meetings\/\d+\/unmute$/
/** The refusal the server gives a mute it does not take (Meetings::mute). */
const NOT_NOW = 'No se puede silenciar la reunión en este momento.'

// The first Piece is cut on the pause about 11.5 s in, then a minute of tone.
test.use(microphone('mute', [tone(11), silence(1), tone(11), silence(1), tone(60)]))

/** The mute, unmute, pause and end requests the page sends, as `<route> <offset>` in the order sent. */
function switches(page) {
	const sent = []
	page.on('request', (request) => {
		const route = SWITCH.exec(request.url())
		if (route !== null && request.method() === 'POST') {
			sent.push(`${route[1]} ${request.postDataJSON()?.offset ?? ''}`.trim())
		}
	})
	return sent
}

/** The names of the requests in $sent, in order. */
const routes = (sent) => sent.map((request) => request.split(' ')[0])

/** The live list of the Meeting, whose lines are the Pieces' texts and the muted marks. */
const live = (page) => page.getByRole('list', { name: 'Transcripción en vivo' })

test('muted, no Piece is cut or sent, the clock runs on and the live list carries the mark; another page sees it muted', async ({ context, page, who }) => {
	const sent = uploads(page)
	const calls = switches(page)
	await login(page, who, '#escriba')
	await start(page, 'Silenciada')
	await expect.poll(() => answered(sent), { timeout: 40_000 }).toEqual(['0:201'])

	let heard = 0
	await test.step('«Silenciar» mutes: the status says it, the button turns into «Activar sonido», the clock goes on', async () => {
		heard = seconds(await timer(page).textContent())
		await Promise.all([page.waitForResponse(MUTE), page.getByRole('button', { name: 'Silenciar' }).click()])
		// The button is enabled again once the change has run to its end, so a failure's toast is up.
		await expect(page.getByRole('button', { name: 'Activar sonido' })).toBeEnabled()
		await expect(page.getByText(SWITCH_FAILED, { exact: true })).toHaveCount(0)
		await expect(page.getByText('Grabando · silenciado', { exact: true })).toBeVisible()
		await expect(page.getByRole('button', { name: 'Silenciar', exact: true })).toBeHidden()
		await expect.poll(async () => seconds(await timer(page).textContent()), { timeout: 30_000 }).toBeGreaterThan(heard + 6)
		await expect(live(page).getByText('(silenciado)', { exact: true })).toBeVisible({ timeout: 10_000 })
	})

	await test.step('another page viewing the Meeting says «silenciado» and has no «Silenciar» or «Activar sonido»', async () => {
		const other = await context.newPage()
		await other.goto(`${IA}#escriba/${shown(page)}`)
		await expect(other.getByText('Grabando · silenciado', { exact: true })).toBeVisible({ timeout: 10_000 })
		await expect(other.getByRole('button', { name: 'Silenciar', exact: true })).toHaveCount(0)
		await expect(other.getByRole('button', { name: 'Activar sonido' })).toHaveCount(0)
		await other.close()
	})

	await test.step('«Activar sonido» sounds again: the next Piece starts after the muted stretch, and none lies inside it', async () => {
		await Promise.all([page.waitForResponse(UNMUTE), page.getByRole('button', { name: 'Activar sonido' }).click()])
		await expect(page.getByRole('button', { name: 'Silenciar', exact: true })).toBeEnabled()
		await expect(page.getByText(SWITCH_FAILED, { exact: true })).toHaveCount(0)
		await expect(page.getByText('Grabando', { exact: true })).toBeVisible()
		const [muteAt, unmuteAt] = calls.map((call) => Number(call.split(' ')[1]))
		expect(routes(calls)).toEqual(['mute', 'unmute'])
		expect(unmuteAt - muteAt, 'the muted stretch lasts what the clock ran').toBeGreaterThanOrEqual(6_000)
		await expect.poll(() => sent.some((piece) => piece.offset >= unmuteAt), { timeout: 60_000 }).toBe(true)
		for (const piece of sent) {
			expect(piece.offset + piece.duration <= muteAt || piece.offset >= unmuteAt, `the Piece ${piece.sequence} lies outside the muted stretch`).toBe(true)
		}
		await expect(live(page).getByText('(silenciado menos de 1 min)', { exact: true })).toBeVisible({ timeout: 10_000 })
	})

	await end(page)
	await page.waitForURL(/#escriba$/)
})

test('«Pausar» unmutes first', async ({ page, who }) => {
	const calls = switches(page)
	await login(page, who, '#escriba')
	await start(page, 'Silenciada y en pausa')
	await page.getByRole('button', { name: 'Silenciar' }).click()
	await expect(page.getByText('Grabando · silenciado', { exact: true })).toBeVisible()
	await page.getByRole('button', { name: 'Pausar' }).click()
	await expect(page.getByRole('button', { name: 'Reanudar' })).toBeVisible()
	await expect(page.getByRole('strong').filter({ hasText: /^En pausa$/ })).toBeVisible()
	expect(routes(calls)).toEqual(['mute', 'unmute', 'pause'])
	await expect(page.getByRole('button', { name: 'Silenciar', exact: true })).toBeHidden()
	await end(page)
	await page.waitForURL(/#escriba$/)
})

test('«Terminar reunión» unmutes first', async ({ page, who }) => {
	const calls = switches(page)
	await login(page, who, '#escriba')
	await start(page, 'Silenciada y terminada')
	await page.getByRole('button', { name: 'Silenciar' }).click()
	await expect(page.getByText('Grabando · silenciado', { exact: true })).toBeVisible()
	await Promise.all([page.waitForResponse(END), end(page)])
	await page.waitForURL(/#escriba$/)
	expect(routes(calls)).toEqual(['mute', 'unmute', 'end'])
})

test('a mute the server refuses leaves the page sounding, and says why', async ({ page, who }) => {
	const sent = uploads(page)
	await login(page, who, '#escriba')
	await start(page, 'Silencio rechazado')
	await page.route(MUTE, (route) => route.fulfill({ status: 422, json: refused(NOT_NOW) }), { times: 1 })
	await page.getByRole('button', { name: 'Silenciar' }).click()
	await shows(page, NOT_NOW)
	await expect(page.getByRole('button', { name: 'Silenciar', exact: true })).toBeVisible()
	await expect(page.getByText('Grabando · silenciado', { exact: true })).toBeHidden()
	// The page hears again: the tone is cut into a Piece once its pause comes.
	await expect.poll(() => sent.length, { timeout: 40_000 }).toBeGreaterThan(0)
	await end(page)
	await page.waitForURL(/#escriba$/)
})
