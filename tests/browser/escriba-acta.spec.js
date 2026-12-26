// SPDX-License-Identifier: AGPL-3.0-or-later
//
// A ready Acta in the browser (APS-Conecta/ia#63): from «Escriba Virtual»'s home its sidebar opens
// the file in Euro-Office, says where it is and when the Meeting ran, plays the Transcript piece by
// piece, its muted stretches marked, writes the Acta again («Rehacer acta») and finalizes it
// («Finalizar»); and what the page does when the server or the browser refuse. The Meetings are recorded through «IA»'s OCS API as
// the page records one. Only what doesn't depend on the Model's or the Speech model's wording is
// asserted.

const { execFileSync } = require('node:child_process')
const fs = require('node:fs')
const { SPOKEN_WAV, expect, go, hold, meetingStarted, piecePut, refused, settled, shows, test } = require('./escriba')
const { download, folder, login, ocs, sidebar } = require('./instance')

/** Milliseconds the Model may take to write the Acta of a short Meeting on a CPU runner. */
const ACTA_WAIT = 10 * 60_000
/** Milliseconds a Piece may take to come back from the Speech model on a CPU runner. */
const PIECE_WAIT = 3 * 60_000
/** A look at one Meeting, as the sidebar loads it. */
const MEETING = /\/api\/v1\/meetings\/\d+(\?since=-1)?$/
/** The home's list of Meetings. */
const MEETINGS = /\/api\/v1\/meetings$/
/** A Piece's audio, as the Transcript plays it. */
const AUDIO = /\/api\/v1\/meetings\/\d+\/pieces\/\d+$/
const REDO = /\/api\/v1\/meetings\/\d+\/redo$/
const FINALIZE = /\/api\/v1\/meetings\/\d+\/finalize$/
const NOT_PLAYED = 'No se pudo reproducir esta parte.'

/**
 * A Meeting $who records in their folder $folderId through the API, as the page does: started,
 * its Pieces $wavs uploaded, each one waited for until the Speech model settles it, the Meeting muted
 * for $muted milliseconds between one and the next, and ended. Answers its id.
 */
async function recorded(who, title, folderId, wavs = [], muted = 0) {
	const { id } = await meetingStarted(who, title, folderId)
	for (const [sequence, wav] of wavs.entries()) {
		const offset = sequence * (7_080 + muted)
		if (sequence > 0 && muted > 0) {
			expect((await ocs(who, 'POST', `meetings/${id}/mute`, { offset: offset - muted })).status, '«Silenciar»').toBe(200)
			expect((await ocs(who, 'POST', `meetings/${id}/unmute`, { offset })).status, '«Activar sonido»').toBe(200)
		}
		await piecePut(who, id, sequence, offset, 7_080, wav)
		await settled(who, id, (meeting) => meeting.pieces[sequence].state !== 'transcribing', PIECE_WAIT)
	}
	expect((await ocs(who, 'POST', `meetings/${id}/end`)).status, 'ending the Meeting').toBe(200)
	return id
}

const ready = (meeting) => meeting.state === 'ready'
/** The home's list $name. */
const list = (page, name) => page.getByRole('list', { name })
/** The Meeting titled $title in the home's list $name. */
const item = (page, name, title) => list(page, name).getByRole('listitem').filter({ hasText: title })

/** Opens the sidebar of the Meeting titled $title from the home's list $name. */
async function open(page, name, title) {
	await item(page, name, title).getByRole('link').click()
	await expect(sidebar(page, title)).toBeVisible()
	return sidebar(page, title)
}

/** Counts each audio the page plays in `window.played`, without playing it. */
function countPlays(page) {
	return page.evaluate(() => {
		window.played = 0
		HTMLMediaElement.prototype.play = () => {
			window.played++
			return Promise.resolve()
		}
	})
}

/** Asks for $button in the sidebar $side, and confirms it in the dialog $dialog with $confirm. */
async function confirm(page, side, button, dialog, confirmation) {
	await side.getByRole('button', { name: button, exact: true }).click()
	await page.getByRole('dialog', { name: dialog }).getByRole('button', { name: confirmation, exact: true }).click()
}

test('a ready Acta opens in Euro-Office from its sidebar, its Transcript plays piece by piece, «Rehacer acta» writes a new file and «Finalizar» deletes the Recording', async ({ page, who }) => {
	// The config's 5 minutes, and the Model's ACTA_WAIT twice.
	test.setTimeout(5 * 60_000 + 2 * ACTA_WAIT)
	const id = await recorded(who, 'Consejo técnico', await folder(who, 'Consejo'), [SPOKEN_WAV, SPOKEN_WAV], 120_000)
	const first = await settled(who, id, ready, ACTA_WAIT)
	await login(page, who, '#escriba')
	const side = await open(page, 'Listas para revisar', 'Consejo técnico')

	await test.step('the Acta tab opens the file in Euro-Office and says where it is, when the Meeting ran and when its Recording goes', async () => {
		await expect(side.getByRole('link', { name: 'Abrir en Euro-Office' })).toHaveAttribute('href', new RegExp(`/f/${first.acta.fileId}$`))
		await expect(side.getByText(`Consejo/Actas/${first.acta.name}`, { exact: true })).toBeVisible()
		await expect(side.getByText(/^\d{2}:\d{2} a \d{2}:\d{2} h\.$/)).toBeVisible()
		await expect(side.getByText('Se borran en 24 horas, o antes, cuando finalices el acta.', { exact: false })).toBeVisible()
		await expect(item(page, 'Listas para revisar', 'Consejo técnico')).toContainText('La grabación se borra en 24 horas o al finalizar.')
	})

	await test.step('the Transcript tab shows the muted stretch at its place, and the text of the Acta does not mention it', async () => {
		await side.getByRole('tab', { name: 'Transcripción' }).click()
		await expect(side.getByRole('list', { name: 'Transcripción' }).getByRole('listitem')).toHaveText([/^\s*00:00\s+\S/, /^\s*00:07\s+\(silenciado 2 min\)\s*$/, /^\s*02:07\s+\S/])
		const file = test.info().outputPath('acta.odt')
		fs.writeFileSync(file, (await download(who, `Consejo/Actas/${first.acta.name}`)).body)
		const text = execFileSync('unzip', ['-p', file, 'content.xml'], { encoding: 'utf8' })
		expect(text).toContain('CONSEJO TÉCNICO')
		expect(text).not.toMatch(/silenciad/i)
	})

	await test.step('the Transcript tab lists the Pieces, one plays from the Recording, and of two clicks that overlap the second plays', async () => {
		await side.getByRole('tab', { name: 'Transcripción' }).click()
		const pieces = side.getByRole('list', { name: 'Transcripción' }).getByRole('button')
		await expect(pieces).toHaveCount(2)
		await expect(pieces.first()).toHaveText(/^\s*00:00\s+\S/)
		await expect(pieces.nth(1)).toHaveText(/^\s*02:07\s+\S/)
		await expect(pieces.first()).toHaveAttribute('aria-pressed', 'false')
		const heard = page.waitForResponse((response) => AUDIO.test(response.url()) && response.request().method() === 'GET')
		await pieces.first().click()
		const response = await heard
		expect([response.status(), response.headers()['content-type']]).toEqual([200, 'audio/wav'])
		await expect(pieces.first()).toHaveAttribute('aria-pressed', 'true')

		// Two clicks that overlap: the first Piece's answer comes after the second Piece was asked for, and before its answer.
		await countPlays(page)
		const first = hold()
		const late = page.waitForResponse((response) => response.url().endsWith('/pieces/0'))
		await page.route(AUDIO, async (route) => {
			if (route.request().url().endsWith('/pieces/0')) {
				await first.until
			} else {
				first.release()
				await (await late).finished()
			}
			await route.continue()
		})
		await pieces.first().click()
		await pieces.nth(1).click()
		await expect(pieces.nth(1)).toHaveAttribute('aria-pressed', 'true')
		await expect.poll(() => page.evaluate(() => window.played)).toBe(1)
		await expect(pieces.first()).toHaveAttribute('aria-pressed', 'false')
		await page.unroute(AUDIO)
	})

	await test.step('«Rehacer acta» writes the Acta again into a new file beside the first', async () => {
		await side.getByRole('tab', { name: 'Acta' }).click()
		await confirm(page, side, 'Rehacer acta', '¿Rehacer el acta?', 'Rehacer acta')
		await shows(page, 'Rehaciendo el acta en un archivo nuevo. Te avisaremos cuando esté lista.')
		await expect(side).toBeHidden()
		await expect(item(page, 'En curso', 'Consejo técnico')).toContainText(/Redactando el acta|Acta lista/)
		const again = await settled(who, id, (meeting) => ready(meeting) && meeting.acta?.fileId !== first.acta.fileId, ACTA_WAIT)
		expect(again.acta.name).toBe(first.acta.name.replace(/\.odt$/, ' (2).odt'))
		await page.reload()
		const reopened = await open(page, 'Listas para revisar', 'Consejo técnico')
		await expect(reopened.getByText(`Consejo/Actas/${again.acta.name}`, { exact: true })).toBeVisible()
	})

	await test.step('«Finalizar» deletes the Recording and the Transcript, and the Acta is Finalizada', async () => {
		const side = sidebar(page, 'Consejo técnico')
		await confirm(page, side, 'Finalizar', '¿Finalizar el acta?', 'Finalizar y borrar la grabación')
		await shows(page, 'Acta finalizada. Se borraron la grabación y la transcripción.')
		await expect(side.getByText(/Finalizada el .+: la grabación y la transcripción se borraron\. El archivo sigue en su carpeta y se puede corregir\./)).toBeVisible()
		await expect(side.getByRole('tab', { name: 'Transcripción' })).toHaveCount(0)
		await expect(side.getByRole('button', { name: 'Finalizar', exact: true })).toHaveCount(0)
		await expect(side.getByRole('button', { name: 'Rehacer acta', exact: true })).toHaveCount(0)
		await expect(side.getByRole('link', { name: 'Abrir en Euro-Office' })).toBeVisible()
		await expect(item(page, 'Finalizadas', 'Consejo técnico')).toContainText(/Finalizada el .+: la grabación y la transcripción se borraron\./)
		await expect(list(page, 'Listas para revisar')).toHaveCount(0)
		expect((await ocs(who, 'GET', `meetings/${id}/pieces/0`)).status).toBe(404)
	})
})

test('the hours left, a Finalizada Acta, the ways out of the sidebar, and what it does when the server or the browser refuse', async ({ page, who }) => {
	const folderId = await folder(who, 'Sector')
	const readyId = await recorded(who, 'Reunión de sector', folderId)
	const meeting = await settled(who, readyId, ready, 30_000)
	const finalId = await recorded(who, 'Comité de calidad', folderId)
	await settled(who, finalId, ready, 30_000)
	expect((await ocs(who, 'POST', `meetings/${finalId}/finalize`)).status).toBe(200)
	await login(page, who, '#escriba')

	await test.step('a Finalizada Acta says when and how, and has no Transcript, «Rehacer acta» or «Finalizar»; its close button closes it', async () => {
		await go(page, '#escriba')
		await expect(item(page, 'Finalizadas', 'Comité de calidad')).toContainText(/Finalizada el .+: la grabación y la transcripción se borraron\./)
		const side = await open(page, 'Finalizadas', 'Comité de calidad')
		await expect(side.getByText(/Finalizada el .+: la grabación y la transcripción se borraron\. El archivo sigue en su carpeta y se puede corregir\./)).toBeVisible()
		await expect(side.getByRole('link', { name: 'Abrir en Euro-Office' })).toBeVisible()
		await expect(side.getByRole('tab', { name: 'Transcripción' })).toHaveCount(0)
		await expect(side.getByRole('button', { name: 'Finalizar', exact: true })).toHaveCount(0)
		await expect(side.getByRole('button', { name: 'Rehacer acta', exact: true })).toHaveCount(0)
		await side.getByRole('button', { name: /^(Cerrar|Close)/ }).click()
		await expect(side).toBeHidden()
	})

	await test.step('one the retention job finalized says it went by itself, a day after', async () => {
		const byRetention = async (route) => {
			const response = await route.fetch()
			const json = await response.json()
			for (const one of json.ocs.data.meetings ?? [json.ocs.data.meeting]) {
				if (one.state === 'finalizada') {
					one.finalizedBy = 'retention'
				}
			}
			await route.fulfill({ response, json })
		}
		await page.route(MEETINGS, byRetention)
		await page.route(MEETING, byRetention)
		await go(page, '#configuracion')
		await go(page, '#escriba')
		const text = /La grabación y la transcripción se borraron solas el .+, un día después de escribirse el acta\./
		await expect(item(page, 'Finalizadas', 'Comité de calidad')).toContainText(text)
		const side = await open(page, 'Finalizadas', 'Comité de calidad')
		await expect(side.getByText(text, { exact: true })).toBeVisible()
		await page.unroute(MEETINGS)
		await page.unroute(MEETING)
		await go(page, '#configuracion')
	})

	await test.step('an Acta that cannot be loaded says so', async () => {
		await page.route(MEETING, (route) => route.fulfill({ status: 500 }))
		await go(page, '#escriba')
		await item(page, 'Listas para revisar', 'Reunión de sector').getByRole('link').click()
		await expect(page.getByText('No se pudo cargar esta acta. Recarga la página.', { exact: true })).toBeVisible()
		await page.unroute(MEETING)
		await go(page, '#configuracion')
	})

	await go(page, '#escriba')
	const side = await open(page, 'Listas para revisar', 'Reunión de sector')

	await test.step('«Rehacer acta» and «Finalizar» the server refuses show its reason, and when they fail, a plain one', async () => {
		for (const [route, button, dialog, confirmation, failed] of [
			[REDO, 'Rehacer acta', '¿Rehacer el acta?', 'Rehacer acta', 'No se pudo rehacer el acta. Vuelve a intentarlo en un momento.'],
			[FINALIZE, 'Finalizar', '¿Finalizar el acta?', 'Finalizar y borrar la grabación', 'No se pudo finalizar el acta. Vuelve a intentarlo en un momento.'],
		]) {
			await page.route(route, (call) => call.fulfill({ status: 422, json: refused('Esta acta ya no está lista.') }))
			await confirm(page, side, button, dialog, confirmation)
			await shows(page, 'Esta acta ya no está lista.')
			await page.unroute(route)
			await page.route(route, (call) => call.fulfill({ status: 500 }))
			await confirm(page, side, button, dialog, confirmation)
			await shows(page, failed)
			await page.unroute(route)
			await expect(side).toBeVisible()
		}
		expect((await ocs(who, 'GET', `meetings/${readyId}`)).data.meeting.state).toBe('ready')
	})

	await test.step('«Cancelar» asks nothing of the server', async () => {
		let asked = 0
		await page.route(FINALIZE, (call) => {
			asked++
			return call.continue()
		})
		await side.getByRole('button', { name: 'Finalizar', exact: true }).click()
		const dialog = page.getByRole('dialog', { name: '¿Finalizar el acta?' })
		await dialog.getByRole('button', { name: 'Cancelar', exact: true }).click()
		await expect(dialog).toBeHidden()
		expect(asked).toBe(0)
		await page.unroute(FINALIZE)
	})

	await test.step('a Piece whose audio the server or the browser refuses says it cannot be played', async () => {
		// The Meeting has no Piece of its own: the server's answer is given one.
		await page.route(MEETING, async (route) => {
			const response = await route.fetch()
			const json = await response.json()
			json.ocs.data.meeting.pieces = [{ sequence: 0, offset: 0, duration: 7080, state: 'done', text: 'Una parte.' }]
			await route.fulfill({ response, json })
		})
		await go(page, '#configuracion')
		await go(page, '#escriba')
		const reopened = await open(page, 'Listas para revisar', 'Reunión de sector')
		await reopened.getByRole('tab', { name: 'Transcripción' }).click()
		const piece = reopened.getByRole('list', { name: 'Transcripción' }).getByRole('button')
		await expect(piece).toHaveText(/^\s*00:00\s+Una parte\.\s*$/)

		await piece.click()
		await shows(page, NOT_PLAYED)
		await expect(piece).toHaveAttribute('aria-pressed', 'false')

		await page.route(AUDIO, (route) => route.fulfill({ status: 200, contentType: 'audio/wav', body: SPOKEN_WAV }))
		await page.evaluate(() => {
			HTMLMediaElement.prototype.play = () => Promise.reject(new DOMException('Not allowed', 'NotAllowedError'))
		})
		await piece.click()
		await shows(page, NOT_PLAYED)
		await expect(piece).toHaveAttribute('aria-pressed', 'false')
		await page.unroute(AUDIO)
	})

	await test.step('audio that arrives after the sidebar has closed plays nowhere', async () => {
		const answer = hold()
		await page.route(AUDIO, async (route) => {
			await answer.until
			await route.fulfill({ status: 200, contentType: 'audio/wav', body: SPOKEN_WAV })
		})
		await countPlays(page)
		const side = sidebar(page, 'Reunión de sector')
		const answered = page.waitForResponse(AUDIO)
		await side.getByRole('list', { name: 'Transcripción' }).getByRole('button').click()
		await go(page, '#configuracion')
		await expect(side).toBeHidden()
		answer.release()
		await answered
		// The Piece played once the sidebar is open again is the only play: the late answer played nothing.
		await go(page, '#escriba')
		const reopened = await open(page, 'Listas para revisar', 'Reunión de sector')
		await reopened.getByRole('tab', { name: 'Transcripción' }).click()
		const piece = reopened.getByRole('list', { name: 'Transcripción' }).getByRole('button')
		await piece.click()
		await expect(piece).toHaveAttribute('aria-pressed', 'true')
		await expect.poll(() => page.evaluate(() => window.played)).toBe(1)
		await go(page, '#configuracion')
		await expect(reopened).toBeHidden()
		await page.unroute(AUDIO)
		await page.unroute(MEETING)
	})

	await test.step('an Acta whose file is gone says so, with nothing to open', async () => {
		await page.route(MEETING, async (route) => {
			const response = await route.fetch()
			const json = await response.json()
			json.ocs.data.meeting.acta = null
			await route.fulfill({ response, json })
		})
		await go(page, '#escriba')
		const side = await open(page, 'Listas para revisar', 'Reunión de sector')
		await expect(side.getByText('El archivo del acta ya no está en su carpeta.', { exact: true })).toBeVisible()
		await expect(side.getByRole('link', { name: 'Abrir en Euro-Office' })).toHaveCount(0)
		await page.unroute(MEETING)
	})

	// Last: a fixed clock stays fixed for the rest of the test.
	await test.step('the hours left before the Recording goes, at 5 h, 1 h and past the day', async () => {
		for (const [left, text] of [[5 * 3600 - 1, 'en 5 horas'], [30 * 60, 'en 1 hora'], [-3600, 'en las próximas horas']]) {
			await page.clock.setFixedTime((meeting.keptUntil - left) * 1000)
			await go(page, '#configuracion')
			await go(page, '#escriba')
			await expect(item(page, 'Listas para revisar', 'Reunión de sector')).toContainText(`La grabación se borra ${text} o al finalizar.`)
			const side = await open(page, 'Listas para revisar', 'Reunión de sector')
			await expect(side.getByText(`La grabación se borra ${text}`, { exact: true })).toBeVisible()
			await expect(side.getByText(`Se borran ${text}, o antes, cuando finalices el acta.`, { exact: false })).toBeVisible()
			await go(page, '#configuracion')
			await expect(side).toBeHidden()
		}
	})
})
