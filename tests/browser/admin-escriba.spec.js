// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Escriba Virtual»'s tab of «Configuración» (APS-Conecta/ia#64, #219): an admin turns it off and on
// and limits it to groups, and «IA»'s navigation follows; the Letterhead preview comes from theming,
// with the way to «Diseño» only for who can open it, and a refused save says why. «Configuración»'s «Estado» (#65) shows the
// Speech model, the Pieces waiting and the Recordings' disk, and the Interrumpida Meetings, which an
// admin ends or deletes (#66).

const { expect } = require('@playwright/test')
const { randomBytes } = require('node:crypto')
const { SPOKEN_WAV, changeAnswer, endsAlone, hold, meetingStarted, piecePut, refused, shownAt } = require('./escriba')
const { folder, login, ocs, ocsAnswer, occ, open, person, remove, shown, test: shared, tick } = require('./instance')

/** «Configuración»'s tabs for «Escriba Virtual» and «Estado». */
const ESCRIBA_TAB = '#configuracion/escriba'
const ESTADO_TAB = '#configuracion/estado'
/** The footer's «Configuración». */
const FOOTER = 'a[href="#configuracion"]'
/** The read of the settings. */
const SETTINGS = /\/api\/v1\/admin\/settings$/
/** The save of «Escriba Virtual»'s section. */
const ESCRIBA = /\/api\/v1\/admin\/escriba$/
/** «Estado»'s answer. */
const ESTADO = /\/api\/v1\/admin\/estado$/
/** A gibibyte, as «Estado» counts the Recordings' disk. */
const GIB = 1024 ** 3

/** The shared `admin`, with the settings a test changes reset after it. */
const test = shared.extend({
	admin: async ({ admin }, use) => {
		await use(admin)
		occ(['config:app:delete', 'ia', 'escriba_enabled'])
		occ(['config:app:delete', 'ia', 'escriba_groups'])
		occ(['theming:config', 'name', '--reset'])
	},
})

/**
 * Opens «IA» as an admin and answers whether its navigation offers «Escriba Virtual», once it shows
 * the footer's «Configuración»: both come from the same answer about the caller.
 */
async function offered(page) {
	await open(page)
	await expect(page.locator(FOOTER)).toBeVisible()
	return page.getByRole('link', { name: 'Escriba Virtual' }).isVisible()
}

/** The section's switch, a checkbox to assistive technology, and its label. */
const SWITCH = '«Escriba Virtual» encendido'

/** Waits for the section's next save and answers its request's body and its response's status. */
async function saved(page) {
	const response = await page.waitForResponse((response) => ESCRIBA.test(response.url()) && response.request().method() === 'PUT')
	return { body: response.request().postDataJSON(), status: response.status() }
}

/** Flips the section's switch, as a person clicks its label, and answers the save's request and response. */
async function flip(page) {
	const save = saved(page)
	await page.getByText(SWITCH, { exact: true }).click()
	return save
}

test('an admin turns «Escriba Virtual» off and on and limits it to a group, and «IA»\'s navigation follows', async ({ page, admin }) => {
	const establishment = `CESFAM Las Quilas ${randomBytes(3).toString('hex')}`
	occ(['theming:config', 'name', establishment])
	const suffix = randomBytes(3).toString('hex')
	const group = `secretarias-${suffix}`
	const groupName = `Secretarías de actas ${suffix}`
	occ(['group:add', group, `--display-name=${groupName}`])
	try {
		await login(page, admin)
		await open(page, ESCRIBA_TAB)
		const enabled = page.getByRole('checkbox', { name: SWITCH })

		await test.step('the section shows it on for all staff, the letterhead from theming and the fixed facts', async () => {
			await expect(enabled).toBeChecked()
			await expect(page.getByRole('tab', { name: 'Escriba Virtual', exact: true })).toHaveAttribute('aria-selected', 'true')
			await expect(page.getByRole('main').getByRole('heading', { level: 2 })).toHaveText(['Configuración', 'Quién lo usa', 'Micrófono de este equipo', 'Dónde se guardan las actas', 'Membrete de las actas'])
			await expect(page.getByText('Lo usa todo el personal.', { exact: true })).toBeVisible()
			const letterhead = page.getByRole('figure', { name: 'Membrete de las actas' })
			await expect(letterhead.getByText(establishment, { exact: true })).toBeVisible()
			await expect(letterhead.getByRole('img', { name: 'Logo del establecimiento' })).toBeVisible()
			await expect(page.getByRole('link', { name: 'Cambiar en Diseño' })).toHaveAttribute('href', /\/settings\/admin\/theming$/)
			await expect(page.getByText('La grabación y la transcripción se borran al finalizar el acta, o un día después de escrita.', { exact: true })).toBeVisible()
			await expect(page.getByText('Idioma: español.', { exact: true })).toBeVisible()
		})

		await test.step('who cannot open «Diseño» sees the establishment\'s name and no way there', async () => {
			await changeAnswer(page, SETTINGS, (data) => ({ ...data, escriba: { ...data.escriba, opensTheming: false } }))
			await open(page, ESCRIBA_TAB)
			await expect(page.getByRole('figure', { name: 'Membrete de las actas' }).getByText(establishment, { exact: true })).toBeVisible()
			await expect(page.getByRole('link', { name: 'Cambiar en Diseño' })).toHaveCount(0)
			await page.unroute(SETTINGS)
		})

		await test.step('a refused save says why and leaves the switch as it was', async () => {
			await page.route(ESCRIBA, (route) => route.fulfill({ status: 422, json: refused('Motivo de prueba del rechazo.') }))
			expect((await flip(page)).status).toBe(422)
			await expect(page.getByText('Motivo de prueba del rechazo.', { exact: true })).toBeVisible()
			await expect(enabled).toBeChecked()
			await page.unroute(ESCRIBA)
		})

		await test.step('turned off, «IA»\'s navigation leaves it out; on again, it is back', async () => {
			expect(await flip(page)).toEqual({ body: { enabled: false, groups: [] }, status: 200 })
			expect(await offered(page)).toBe(false)
			await open(page, ESCRIBA_TAB)
			await expect(enabled).not.toBeChecked()
			expect(await flip(page)).toEqual({ body: { enabled: true, groups: [] }, status: 200 })
			expect(await offered(page)).toBe(true)
		})

		await test.step('limited to a group the admin is not in, their navigation leaves it out', async () => {
			await open(page, ESCRIBA_TAB)
			const save = saved(page)
			const picker = page.getByLabel('Grupos que lo usan')
			await picker.click()
			await picker.fill(groupName)
			// NcSelect ellipsises a long option's name in the middle: its text holds the whole name.
			await page.getByRole('option').filter({ hasText: groupName }).click()
			expect(await save).toEqual({ body: { enabled: true, groups: [group] }, status: 200 })
			await expect(page.getByText('Lo usan solo los miembros de estos grupos.', { exact: true })).toBeVisible()
			expect(await offered(page)).toBe(false)
		})
	} finally {
		occ(['group:delete', group])
	}
})

/**
 * Opens «Estado» with «Estado»'s answer changed by $change (its data, as the server sent it),
 * and answers the data it shows.
 */
async function estadoAs(page, change) {
	await changeAnswer(page, ESTADO, change)
	const answered = page.waitForResponse(ESTADO)
	await open(page, ESTADO_TAB)
	const data = (await (await answered).json()).ocs.data
	await page.unroute(ESTADO)
	return data
}

test('«Estado» shows the Speech model, the Pieces waiting and the Recordings\' disk, never naming the engine', async ({ page, admin }) => {
	await login(page, admin)

	await test.step('as the server answers: the Speech model\'s line, the Pieces waiting and the disk, outside the backups', async () => {
		const estado = await estadoAs(page, (data) => data)
		await expect(shown(page, 'Modelo de voz')).toContainText(/Responde|No responde|Sin comprobar todavía/)
		await expect(shown(page, 'Piezas de grabación por transcribir')).toHaveText(String(estado.waiting.pieces))
		await expect(page.getByRole('heading', { name: 'Espacio para grabaciones', exact: true })).toBeVisible()
		await expect(page.getByRole('note').filter({ hasText: 'Las grabaciones no entran en las copias de seguridad.' })).toBeVisible()
		await expect(shown(page, 'Usado por las grabaciones')).toHaveText(/\d B|KB|MB|GB/)
		await expect(page.locator('body')).not.toContainText(/parakeet|sherpa|nvidia/i)
	})

	await test.step('the Speech model down past the alert, Pieces waiting and the disk filling up', async () => {
		await estadoAs(page, (data) => ({
			...data,
			speech: { state: 'down', since: Math.floor(Date.now() / 1000) - 3600, answered: null, alerted: true, provider: true },
			waiting: { ...data.waiting, answer: 3, pieces: 7 },
			disk: { used: 3 * GIB, free: 4 * GIB },
		}))
		await expect(shown(page, 'Modelo de voz')).toContainText('No responde')
		await expect(page.getByRole('note').filter({ hasText: 'El modelo de voz no responde desde' })).toBeVisible()
		await expect(shown(page, 'Piezas de grabación por transcribir')).toHaveText('7')
		await expect(shown(page, 'Respuestas a preguntas')).toHaveText('3')
		await expect(shown(page, 'Usado por las grabaciones')).toHaveText('3 GB')
		await expect(shown(page, 'Libre')).toHaveText('4 GB')
	})

	await test.step('no provider for the Speech model, and a disk whose free space is not known', async () => {
		await estadoAs(page, (data) => ({ ...data, speech: { ...data.speech, provider: false }, disk: { used: 0, free: null } }))
		await expect(page.getByRole('alert').filter({ hasText: 'Ningún proveedor responde core:audio2text' })).toBeVisible()
		await expect(shown(page, 'Libre')).toHaveText('No se sabe')
		for (const name of ['Modelos', 'En la fila', 'Requieren tu atención']) {
			await expect(page.getByRole('heading', { name, exact: true })).toBeVisible()
		}
	})

	await test.step('a refused «Estado» says so', async () => {
		await page.route(ESTADO, (route) => route.fulfill({ status: 500, body: '' }))
		await open(page, ESTADO_TAB)
		await expect(page.getByText('No se pudo cargar «Estado». Recarga la página.', { exact: true })).toBeVisible()
		await page.unroute(ESTADO)
	})
})

/** An admin's «Terminar y escribir el acta» and «Borrar grabación» from «Estado». */
const MEETING_END = /\/api\/v1\/admin\/meetings\/\d+\/end$/
const MEETING_ERASE = /\/api\/v1\/admin\/meetings\/\d+$/
/** A failed Run's «Reintentar». */
const RETRY = /\/api\/v1\/admin\/runs\/\d+\/retry$/
/** Seconds after its cut at which an Interrumpida Meeting ends by itself (Meetings::FORGOTTEN), and a day. */
const FORGOTTEN = 7 * 24 * 60 * 60
const DAY = 24 * 60 * 60
/** The flag «Estado» puts on an Interrumpida Meeting cut over a day ago. */
const LATE = 'Lleva más de un día interrumpida'

/**
 * A fresh Secretario de actas with a run-unique display name, and their Meeting titled $title, its
 * page silent from the start: Interrumpida at the run engine's next tick. Its Pieces are $pieces,
 * each [offset, duration] in milliseconds.
 */
async function silentMeeting(title, pieces) {
	const name = `Secretaria Quillota ${randomBytes(3).toString('hex')}`
	const who = { ...person(name), name }
	who.meeting = await meetingStarted(who, title, await folder(who, 'Actas'))
	for (const [sequence, [offset, duration]] of pieces.entries()) {
		await piecePut(who, who.meeting.id, sequence, offset, duration, SPOKEN_WAV)
	}
	return who
}

test('«Estado» lists the Interrumpida Meetings with when each ends by itself, flags the ones cut over a day ago, and an admin ends one or deletes its Recording, confirmed', async ({ page, admin }) => {
	const run = randomBytes(3).toString('hex')
	const kept = await silentMeeting(`Comité de calidad ${run}`, [[0, 7_080], [60_000, 7_080]])
	const ended = await silentMeeting(`Consejo técnico ${run}`, [])
	tick(3)
	const rows = page.getByRole('list', { name: 'Reuniones interrumpidas' }).getByRole('listitem')
	const row = (who) => rows.filter({ hasText: who.meeting.title })
	const cut = kept.meeting.startedAt
	try {
		await login(page, admin)

		await test.step('each row says who, what, when it was cut and how long ago, how much was recorded and when it ends by itself; over a day old, it is flagged', async () => {
			for (const [after, ago, late] of [[3_599, 'hace menos de una hora', false], [3_600, 'hace 1 hora', false], [7_200, 'hace 2 horas', false], [DAY - 1, 'hace 23 horas', false], [DAY, 'hace 1 día', false], [DAY + 1, 'hace 1 día', true], [2 * DAY, 'hace 2 días', true]]) {
				await page.clock.setFixedTime((cut + after) * 1000)
				const answered = page.waitForResponse(ESTADO)
				await open(page, ESTADO_TAB)
				const listed = (await (await answered).json()).ocs.data.interrupted.find((meeting) => meeting.id === kept.meeting.id)
				expect([listed.cutAt, listed.endsBy]).toEqual([cut, cut + FORGOTTEN])
				await expect(row(kept)).toContainText(kept.name)
				await expect(row(kept)).toContainText('Grabado: 01:07')
				await expect(row(kept)).toContainText(`Interrumpida el ${await shownAt(page, cut)}, ${ago} · ${await endsAlone(page, cut + FORGOTTEN)}`)
				await (late ? expect(row(kept)).toContainText(LATE) : expect(row(kept)).not.toContainText(LATE))
			}
		})

		await test.step('a refused action says why and the row stays', async () => {
			for (const [pattern, name, answer, says] of [
				[MEETING_END, 'Terminar y escribir el acta', { status: 422, json: refused('Esta reunión no está interrumpida.') }, 'Esta reunión no está interrumpida.'],
				[MEETING_ERASE, 'Borrar grabación', { status: 500, body: '' }, 'No se pudo hacer. Inténtalo de nuevo.'],
			]) {
				await page.route(pattern, (route) => route.fulfill(answer))
				await row(ended).getByRole('button', { name }).click()
				const asked = page.waitForResponse(pattern)
				await page.getByRole('dialog').getByRole('button', { name }).click()
				await asked
				await expect(page.getByText(says, { exact: true })).toBeVisible()
				await expect(row(ended)).toHaveCount(1)
				await page.unroute(pattern)
			}
			expect((await ocs(ended, 'GET', `meetings/${ended.meeting.id}`)).data.meeting.state).toBe('interrupted')
		})

		await test.step('«Cancelar» leaves the Meeting Interrumpida', async () => {
			await row(ended).getByRole('button', { name: 'Terminar y escribir el acta' }).click()
			await page.getByRole('dialog').getByRole('button', { name: 'Cancelar' }).click()
			await expect(page.getByRole('dialog')).toHaveCount(0)
			expect((await ocs(ended, 'GET', `meetings/${ended.meeting.id}`)).data.meeting.state).toBe('interrupted')
		})

		// A failed Run only «Estado»'s answers hold. Its «Reintentar» is held while the dialog's end, which keeps the dialog open until it answers, goes ahead of it.
		const failed = { id: 2 ** 31 - 1, kind: 'acta', name: null, date: null, error: `Falla de prueba ${run}`, at: cut }
		const retried = hold()
		await test.step('a failed Run is listed in «Requieren tu atención» with its «Reintentar»', async () => {
			let estado = null
			await changeAnswer(page, ESTADO, (data) => {
				estado = { ...data, failed: [failed] }
				return estado
			})
			await page.route(RETRY, async (route) => {
				await retried.until
				await route.fulfill(ocsAnswer({ ...estado, failed: [] }))
			})
			await open(page, ESTADO_TAB)
			await expect(page.getByText(failed.error, { exact: true })).toBeVisible()
		})

		await test.step('«Terminar y escribir el acta», confirmed: no other action starts while it waits, a «Reintentar» asked before it answers after it and gives way, then the row goes and the Meeting has its Acta', async () => {
			const retry = page.getByRole('listitem').filter({ hasText: failed.error }).getByRole('button', { name: 'Reintentar' })
			await retry.click()
			await expect(retry).toBeDisabled()
			const held = hold()
			await changeAnswer(page, MEETING_END, async (data) => {
				await held.until
				return { ...data, failed: [...data.failed, failed] }
			})
			await row(ended).getByRole('button', { name: 'Terminar y escribir el acta' }).click()
			const asked = page.waitForResponse(MEETING_END)
			await page.getByRole('dialog').getByRole('button', { name: 'Terminar y escribir el acta' }).click()
			await expect(row(kept).getByRole('button', { name: 'Borrar grabación' })).toBeDisabled()
			await expect(row(kept).getByRole('button', { name: 'Terminar y escribir el acta' })).toBeDisabled()
			held.release()
			expect((await asked).status()).toBe(200)
			await page.unroute(MEETING_END)
			await expect(row(kept).getByRole('button', { name: 'Borrar grabación' })).toBeEnabled()
			await expect(row(ended)).toHaveCount(0)
			const answered = page.waitForResponse(RETRY)
			retried.release()
			await answered
			// The held «Reintentar» has settled once its button is enabled again; its answer, which still lists the ended Meeting, gave way.
			await expect(retry).toBeEnabled()
			await expect(page.getByText(failed.error, { exact: true })).toBeVisible()
			await expect(row(kept)).toHaveCount(1)
			await expect(row(ended)).toHaveCount(0)
			// A «Reintentar» nothing came after: its answer, the stub's, is the one shown.
			await retry.click()
			await expect(page.getByText(failed.error, { exact: true })).toHaveCount(0)
			await page.unroute(ESTADO)
			await page.unroute(RETRY)
			// With no Piece, the Acta is saved at once.
			expect((await ocs(ended, 'GET', `meetings/${ended.meeting.id}`)).data.meeting.state).toBe('ready')
		})

		await test.step('«Borrar grabación», confirmed: the row goes and the Meeting with it', async () => {
			await row(kept).getByRole('button', { name: 'Borrar grabación' }).click()
			await expect(page.getByRole('dialog')).toContainText('No se puede deshacer.')
			const asked = page.waitForResponse(MEETING_ERASE)
			await page.getByRole('dialog').getByRole('button', { name: 'Borrar grabación' }).click()
			expect((await asked).status()).toBe(200)
			await expect(row(kept)).toHaveCount(0)
			expect((await ocs(kept, 'GET', `meetings/${kept.meeting.id}`)).status).toBe(404)
		})
	} finally {
		await remove(kept.uid)
		await remove(ended.uid)
	}
})
