// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// A session that ends while Pieces wait in the browser (APS-Conecta/ia#241), with a tone as the
// microphone: Nextcloud empties the browser's IndexedDB and opens the login form. The same person,
// signed in there again, still has the Pieces; the person who signs in there in between does not.

const { OFFLINE, PIECE, SPOKEN_WAV, answered, back, expect, hold, meetingStarted, microphone, shown, silence, start, test, tone, uploads } = require('./escriba')
const { folder, login, occ, ocs, person, remove } = require('./instance')

/** What this browser holds of the Meetings' Pieces: the names of its IndexedDB stores, and its sealed Pieces' bytes. */
function held(page) {
	return page.evaluate(async () => {
		const all = await (await caches.open('ia-escriba')).matchAll()
		return {
			stores: (await indexedDB.databases()).map(({ name }) => name).filter((name) => name.startsWith('ia-escriba')),
			sealed: await Promise.all(all.map(async (piece) => new TextDecoder('latin1').decode(await piece.arrayBuffer()))),
		}
	})
}

/** The key that seals the Pieces of the person signed in on $page, as «IA»'s page gives it. */
const pagesKey = (page) => page.locator('#ia').getAttribute('data-pieces-key')

/** Asks $method ('put' or 'count') of the IndexedDB store «IA» 0.3.0 kept $who's Pieces in, with $piece, its WAV in base64; answers the result. */
function oldStore(page, who, method, piece) {
	return page.evaluate(([name, method, piece]) => new Promise((resolve, reject) => {
		if (piece) {
			piece.wav = new Blob([Uint8Array.from(atob(piece.wav), (char) => char.charCodeAt(0))], { type: 'audio/wav' })
		}
		const opening = indexedDB.open(name, 1)
		opening.onerror = reject
		opening.onsuccess = () => {
			const asked = opening.result.transaction('pieces', 'readwrite').objectStore('pieces')[method](piece)
			asked.onerror = reject
			asked.onsuccess = () => resolve(asked.result)
		}
	}), [`ia-escriba-${who.uid}`, method, piece])
}

/** Ways a session ends from outside the page that records: $who's, in $context's browser. */
const ENDS = {
	'their account is disabled': (context, who) => occ(['user:disable', who.uid]),
	'their session is closed from another device': (context, who) => {
		for (const { id } of JSON.parse(occ(['user:auth-tokens:list', who.uid, '--output=json']))) {
			occ(['user:auth-tokens:delete', who.uid, String(id)])
		}
	},
	'they press «Cerrar sesión» in another tab': async (context) => {
		const tab = await context.newPage()
		// Not «IA», which would send the Piece itself, nor Files, whose service worker outlives the tab.
		await tab.goto('/apps/dashboard/')
		const token = await tab.evaluate(() => document.head.dataset.requesttoken)
		await tab.goto(`/logout?requesttoken=${encodeURIComponent(token)}`)
		await tab.waitForURL(/\/login/)
		await tab.close()
	},
}

// Pieces cut on a pause about every 11.5 s, then a minute of tone.
test.use(microphone('session', [tone(11), silence(1), tone(11), silence(1), tone(60)]))

for (const [way, endSession] of Object.entries(ENDS)) {
	test(`a Piece not yet sent when ${way} waits for the same person's next session, sealed from the next person at that browser`, async ({ context, page, who }) => {
		const sent = uploads(page)
		await login(page, who, '#escriba')
		await start(page, 'Sesión cortada')
		const id = shown(page)
		const key = await pagesKey(page)
		await expect.poll(() => answered(sent), { timeout: 40_000 }).toEqual(['0:201'])

		await test.step('the session ends while a Piece waits: Nextcloud empties IndexedDB and opens the login form', async () => {
			await page.route(PIECE, (route) => route.abort('internetdisconnected'))
			await expect(page.getByText(OFFLINE, { exact: true })).toBeVisible({ timeout: 40_000 })
			// Nextcloud's own check, which opens the login form, waits for the upload to meet the 401 too.
			const check = hold()
			await page.route(/\/apps\/files$/, async (route) => {
				await check.until
				await route.continue()
			})
			await endSession(context, who)
			await expect.poll(async () => (await context.request.get('/ocs/v2.php/apps/ia/api/v1/meetings', { headers: { 'OCS-APIRequest': 'true' } })).status(), { timeout: 30_000 }).toBe(401)
			await page.unroute(PIECE)
			await expect.poll(() => answered(sent), { timeout: 15_000 }).toContain('1:401')
			check.release()
			await page.waitForURL(/\/login/)
			await expect.poll(async () => (await held(page)).stores).toEqual([])
			// An account enabled again gets its old session back: the next person needs the login form.
			await context.clearCookies()
			occ(['user:enable', who.uid])
		})

		await test.step('the next person at this browser gets nothing of it: no upload, and no sound to read', async () => {
			const next = person()
			sent.length = 0
			const [listed] = await Promise.all([page.waitForResponse(/\/api\/v1\/meetings$/), login(page, next, '#escriba')])
			expect(listed.ok()).toBe(true)
			await expect(back(page)).toHaveCount(0)
			const { sealed } = await held(page)
			expect.soft(sealed, 'the Piece waits in the browser').toHaveLength(1)
			expect(sealed.join('')).not.toContain('WAVE')
			expect(sent).toEqual([])
			// The list's answer does not show that the page is done with the sealed Pieces: its key, another one, opens none.
			const nextKey = await pagesKey(page)
			expect(nextKey).toBeTruthy()
			expect(nextKey).not.toBe(key)
			await page.goto('about:blank')
			await context.clearCookies()
			await remove(next.uid)
		})

		await test.step('the same person signs in again: the Piece is sent, the server holds it, and it leaves the browser', async () => {
			await login(page, who, `#escriba/${id}`)
			await expect.poll(() => answered(sent), { timeout: 15_000 }).toEqual(['1:201'])
			await expect.poll(async () => (await held(page)).sealed).toEqual([])
			const { pieces } = (await ocs(who, 'GET', `meetings/${id}?since=-1`)).data.meeting
			expect(pieces.map(({ sequence }) => sequence)).toEqual([0, 1])
		})
	})
}

test('a Piece «IA» 0.3.0 kept in IndexedDB is sent by the next page, and leaves the browser', async ({ page, who }) => {
	const { id } = await meetingStarted(who, 'Antes de actualizar', await folder(who, 'Otras actas'))
	const sent = uploads(page)
	await login(page, who, '#escriba')
	await oldStore(page, who, 'put', { meeting: id, sequence: 0, offset: 0, duration: 7080, wav: SPOKEN_WAV.toString('base64') })
	await page.reload()
	await expect.poll(() => answered(sent), { timeout: 15_000 }).toEqual(['0:201'])
	await expect.poll(() => oldStore(page, who, 'count')).toBe(0)
})
