// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// «Configuración», at the foot of «IA»'s menu (APS-Conecta/ia#218, #219): an admin changes the Editor
// groups and Off hours under «General» and both are kept; Nextcloud's administration page and the
// address «Escriba Virtual»'s own «Configuración» had lead there; its tabs work with the arrow keys
// and at a phone's width; and it waits for who the person is. «Modelo» (APS-Conecta/ia#134): an admin follows
// a switch of the Model, reads why one failed, and a delegated administrator sees it all and switches nothing.

const { expect } = require('@playwright/test')
const { randomBytes } = require('node:crypto')
const { changeAnswer, hold, refused } = require('./escriba')
const { fits, login, occ, ocsAnswer, open, shown, test } = require('./instance')

/** The read and the save of «General»'s Editor groups and Off hours. */
const SAVE = /\/api\/v1\/admin\/settings$/
/** «Estado»'s answer. */
const ESTADO = /\/api\/v1\/admin\/estado$/
/** The start of a switch of the Model. */
const SWITCH = /\/api\/v1\/admin\/model$/
/** Whether the server's graphics card goes unused. */
const GPU = /\/api\/v1\/admin\/gpu$/
/** What «Modelo» says when it does. */
const UNUSED = 'La tarjeta gráfica del servidor no se está usando'
/** The answer about who the person is. */
const ME = /\/api\/v1\/me$/

/** Waits for «General»'s next save and answers its response's status. */
const saved = (page) => page.waitForResponse((response) => SAVE.test(response.url()) && response.request().method() === 'PUT').then((response) => response.status())

/** Two Models as the server offers them. */
const E2B = { model: 'gemma4:e2b', name: 'Gemma 4 E2B', downloadGb: 4.6 }
const E4B = { model: 'gemma4:e4b', name: 'Gemma 4 E4B', downloadGb: 6.6 }

/** «General»'s answer $data on a server that offers both, with $model in use and «Modelo» as $rest says. */
function withModelo(data, { model = E2B.model, ...rest } = {}) {
	return {
		...data,
		models: { model, speech: 'parakeet' },
		modelSwitch: { allowed: true, offered: [E2B, E4B], offList: false, switch: null, replaced: [], ...rest },
	}
}

/** A switch to Gemma 4 E4B at $step, with $progress percent downloaded. */
const switching = (step, progress = 0, error = null) => ({ model: E4B.model, name: E4B.name, step, progress, error })

/** The list of Models «Modelo» offers, and one's row in it. */
const offered = (page) => page.getByRole('list', { name: 'Modelos para este servidor' }).getByRole('listitem')
const row = (page, { name }) => offered(page).filter({ hasText: name })

/** A name of 48 characters without a space, as a person may give an Automatic action. */
const LONG_NAME = 'protocolo_'.repeat(4) + 'urgencia'

/** The terms on the page whose text runs under its value. */
function covered(page) {
	return page.evaluate(() => [...document.querySelectorAll('dt')].filter((term) => {
		const text = document.createRange()
		text.selectNodeContents(term)
		return text.getBoundingClientRect().right > term.nextElementSibling.getBoundingClientRect().left
	}).map((term) => term.textContent))
}

test('an admin changes the Editor groups and Off hours in «Configuración», and both are kept after a reload', async ({ page, admin }) => {
	const suffix = randomBytes(3).toString('hex')
	const group = `editores-${suffix}`
	const groupName = `Editores de boletines ${suffix}`
	occ(['group:add', group, `--display-name=${groupName}`])
	try {
		await login(page, admin)
		await page.locator('a[href="#configuracion"]').click()
		await expect(page.getByRole('heading', { name: 'Configuración', level: 2 })).toBeVisible()
		await expect(page.getByRole('list', { name: 'Quién administra «IA»' }).getByRole('listitem').filter({ hasText: 'admin' })).toBeVisible()
		await expect(page.getByRole('heading', { name: 'Modelo', exact: true })).toBeVisible()
		await expect(shown(page, 'Modelo de voz')).toHaveText('parakeet')

		const picker = page.getByLabel('Grupos editores')
		await picker.click()
		await picker.fill(groupName)
		let save = saved(page)
		await page.getByRole('option').filter({ hasText: groupName }).click()
		expect(await save).toBe(200)
		await expect(page.getByText('Guardado', { exact: true })).toBeVisible()
		for (const [label, time] of [['Desde', '21:30'], ['Hasta', '05:15']]) {
			save = saved(page)
			await page.getByLabel(label).fill(time)
			expect(await save).toBe(200)
		}

		await page.reload()
		await expect(page.getByLabel('Desde')).toHaveValue('21:30')
		await expect(page.getByLabel('Hasta')).toHaveValue('05:15')
		await expect(page.locator('.vs__selected').filter({ hasText: groupName })).toBeVisible()
	} finally {
		occ(['config:app:delete', 'ia', 'editor_groups'])
		occ(['config:app:delete', 'ia', 'off_hours'])
		occ(['group:delete', group])
	}
})

test('Nextcloud\'s administration page for «IA» leads to «Configuración»', async ({ page, admin }) => {
	await login(page, admin)
	await page.goto('/index.php/settings/admin/ia')
	await page.getByRole('link', { name: 'Ir a «Configuración»', exact: true }).click()
	await expect(page).toHaveURL(/\/apps\/ia\/#configuracion$/)
	await expect(page.getByRole('heading', { name: 'Configuración', level: 2 })).toBeVisible()
})

test('«Configuración»\'s tabs work with the arrow keys and at 390 px', async ({ page, admin }) => {
	await page.setViewportSize({ width: 390, height: 844 })
	await login(page, admin)
	await open(page, '#configuracion')
	const general = page.getByRole('tab', { name: 'General', exact: true })
	const search = page.getByRole('tab', { name: 'Buscar en documentos', exact: true })
	const escriba = page.getByRole('tab', { name: 'Escriba Virtual', exact: true })
	const estado = page.getByRole('tab', { name: 'Estado', exact: true })
	await expect(page.getByRole('tab')).toHaveText(['General', 'Buscar en documentos', 'Escriba Virtual', 'Estado'])
	await expect(general).toHaveAttribute('aria-selected', 'true')
	await expect(shown(page, 'Modelo de voz')).toBeVisible()
	expect(await fits(page), '«General» at 390 px').toBe(true)
	await general.focus()

	const voice = shown(page, 'Modelo de voz')
	const documents = page.getByRole('list', { name: 'Documentos que faltan' })
	const users = page.getByText('Todos los que usan «IA».', { exact: true })
	const last = shown(page, 'Último trabajo terminado')
	for (const [key, tab, hash, data] of [
		['ArrowRight', search, /#configuracion\/buscar$/, documents],
		['ArrowRight', escriba, /#configuracion\/escriba$/, users],
		['ArrowRight', estado, /#configuracion\/estado$/, last],
		['ArrowRight', general, /#configuracion$/, voice],
		['ArrowLeft', estado, /#configuracion\/estado$/, last],
		['ArrowLeft', escriba, /#configuracion\/escriba$/, users],
		['ArrowLeft', search, /#configuracion\/buscar$/, documents],
		['ArrowLeft', general, /#configuracion$/, voice],
	]) {
		await page.keyboard.press(key)
		await expect(tab).toBeFocused()
		await expect(tab).toHaveAttribute('aria-selected', 'true')
		await expect(page).toHaveURL(hash)
		// The tab's data shows: the page is as wide as it gets.
		await expect(data).toBeVisible()
		expect(await fits(page), `the tab at ${hash} at 390 px`).toBe(true)
	}
})

test('the address «Escriba Virtual»\'s «Configuración» had leads an admin to the tab', async ({ page, admin }) => {
	await login(page, admin, '#escriba/configuracion')
	await expect(page.getByRole('tab', { name: 'Escriba Virtual', exact: true })).toHaveAttribute('aria-selected', 'true')
	await expect(page.getByRole('heading', { name: 'Dónde se guardan las actas', exact: true })).toBeVisible()
	// The two addresses are one place: the other tabs work from it.
	await page.getByRole('tab', { name: 'General', exact: true }).click()
	await expect(shown(page, 'Modelo de voz')).toBeVisible()
})

test('«Configuración» shows its tabs once the server says the person administers «IA»', async ({ page, admin }) => {
	const microphone = page.getByRole('heading', { name: 'Micrófono de este equipo', exact: true })
	await login(page, admin)

	await test.step('while the answer is on its way, neither the tabs nor the staff\'s part', async () => {
		const held = hold()
		await changeAnswer(page, ME, async (data) => {
			await held.until
			return data
		})
		await open(page, '#configuracion')
		await expect(page.getByRole('heading', { name: 'Configuración', level: 2 })).toBeVisible()
		await expect(page.getByRole('tab')).toHaveCount(0)
		await expect(microphone).toHaveCount(0)
		held.release()
		await expect(page.getByRole('tab')).toHaveCount(4)
		await page.unroute(ME)
	})

	await test.step('when it fails, the staff\'s part', async () => {
		await page.route(ME, (route) => route.fulfill({ status: 500, body: '' }))
		await open(page, '#configuracion')
		await expect(microphone).toBeVisible()
		await expect(page.getByRole('tab')).toHaveCount(0)
		await page.unroute(ME)
	})

	await test.step('staff for whom «Escriba Virtual» is off have nothing in it, and no way in', async () => {
		await changeAnswer(page, ME, (data) => ({ ...data, admin: false, escriba: false, editorGroups: [{ id: 'editores', name: 'Editores' }] }))
		await open(page)
		// «Acciones automáticas» comes from the same answer.
		await expect(page.getByRole('link', { name: 'Acciones automáticas', exact: true })).toBeVisible()
		await expect(page.locator('a[href="#configuracion"]')).toHaveCount(0)
		await page.unroute(ME)
	})
})

for (const width of [390, 1280]) {
	test(`«Estado» with its data fits ${width} px, and no term runs under its value`, async ({ page, admin }) => {
		await page.setViewportSize({ width, height: 844 })
		await login(page, admin, '#configuracion/estado')
		await expect(shown(page, 'Último trabajo terminado')).toBeVisible()
		expect(await covered(page)).toEqual([])
		expect(await fits(page)).toBe(true)

		await test.step('a 48-character name without spaces breaks inside its value', async () => {
			await changeAnswer(page, ESTADO, (data) => ({ ...data, lastDone: { id: 1, kind: 'action', name: LONG_NAME, date: null, error: null, at: 1_798_200_000 } }))
			await open(page, '#configuracion/estado')
			const last = shown(page, 'Último trabajo terminado')
			await expect(last).toContainText(LONG_NAME)
			expect(await fits(page), 'the page with the long name').toBe(true)
			expect(await covered(page)).toEqual([])
			// A name that may break at any letter must not leave its column a letter wide.
			expect(await last.evaluate((value) => value.offsetWidth / value.parentElement.offsetWidth), 'the value\'s share of the list').toBeGreaterThan(1 / 3)
			await page.unroute(ESTADO)
		})

		await test.step('nor does that name on a failed Run widen the page', async () => {
			await changeAnswer(page, ESTADO, (data) => ({ ...data, failed: [{ id: 1, kind: 'action', name: LONG_NAME, date: null, error: 'El modelo no respondió.', at: 1_798_200_000 }] }))
			await open(page, '#configuracion/estado')
			await expect(page.getByRole('list', { name: 'Fallas', exact: true })).toContainText(LONG_NAME)
			expect(await fits(page), 'the page with the long name').toBe(true)
			expect(await covered(page)).toEqual([])
			await page.unroute(ESTADO)
		})
	})
}

test('«Configuración» says when a Model is not set, when the server refuses and when nothing needs attention', async ({ page, admin }) => {
	await login(page, admin)

	await test.step('no Model or Speech model set, and a refused save says why', async () => {
		await changeAnswer(page, SAVE, (data) => ({ ...data, models: { model: '', speech: '' } }))
		await open(page, '#configuracion')
		await expect(page.getByText('Sin configurar', { exact: true })).toHaveCount(2)
		await page.unroute(SAVE)
		await page.route(SAVE, (route) => route.fulfill({ status: 422, json: refused('Motivo de prueba del rechazo.') }))
		const save = saved(page)
		await page.getByLabel('Desde').fill('21:00')
		expect(await save).toBe(422)
		await expect(page.getByText('Motivo de prueba del rechazo.', { exact: true })).toBeVisible()
		await page.unroute(SAVE)
	})

	await test.step('a tab the hash does not name is «General», whose refused load says so', async () => {
		await page.route(SAVE, (route) => route.fulfill({ status: 500, body: '' }))
		await open(page, '#configuracion/otra')
		await expect(page.getByRole('tab', { name: 'General', exact: true })).toHaveAttribute('aria-selected', 'true')
		await expect(page.getByText('No se pudo cargar «Configuración». Recarga la página.', { exact: true })).toBeVisible()
		await page.unroute(SAVE)
	})

	await test.step('with no Interrumpida Meeting and no failure, nothing needs attention', async () => {
		await changeAnswer(page, ESTADO, (data) => ({ ...data, interrupted: [], failed: [] }))
		await open(page, '#configuracion/estado')
		await expect(page.getByText('Nada requiere tu atención.', { exact: true })).toBeVisible()
		await page.unroute(ESTADO)
	})
})

test('an admin switches the Model from the keyboard at 390 px and follows it to the end', async ({ page, admin }) => {
	await page.setViewportSize({ width: 390, height: 844 })
	await page.clock.install()
	let now = {}
	await changeAnswer(page, SAVE, (data) => withModelo(data, now))
	const sent = []
	await page.route(SWITCH, (route) => {
		sent.push(route.request().postDataJSON())
		now = { switch: switching('waiting') }
		return route.fulfill(ocsAnswer(withModelo({}, now)))
	})
	/** What the page says once it asks again, with the server as $next says. */
	const then = async (next, text) => {
		now = next
		await page.clock.runFor(5_000)
		await expect(page.getByText(text, { exact: true })).toBeVisible({ timeout: 15_000 })
		expect(await fits(page), `«Modelo» at 390 px: ${text}`).toBe(true)
	}
	await login(page, admin, '#configuracion')
	await expect(offered(page)).toHaveCount(2)
	await expect(shown(page, 'Modelo')).toHaveText('Gemma 4 E2B (gemma4:e2b)')
	await expect(row(page, E2B)).toContainText('En uso')
	await expect(row(page, E2B).getByRole('button')).toHaveCount(0)
	await expect(row(page, E4B)).toContainText('gemma4:e4b · 6,6 GB de descarga')
	expect(await fits(page), '«Modelo» at 390 px').toBe(true)

	const use = page.getByRole('button', { name: 'Usar este modelo: Gemma 4 E4B', exact: true })
	await use.focus()
	await page.keyboard.press('Enter')
	await expect(page.getByText('Cambiando a Gemma 4 E4B', { exact: true })).toBeVisible()
	await expect(page.getByText('Empieza en menos de 5 minutos.', { exact: true })).toBeVisible()
	await expect(page.getByText('El modelo en uso sigue trabajando hasta que el nuevo responda. Mientras se comprueba, el trabajo en fila puede esperar unos minutos. Puedes cerrar esta página.', { exact: true })).toBeVisible()
	expect(sent).toEqual([{ model: 'gemma4:e4b' }])
	await expect(use).toBeDisabled()

	await then({ switch: switching('download', 50) }, 'Descargando: 3,3 de 6,6 GB')
	await expect(page.getByRole('progressbar', { name: 'Descargando: 3,3 de 6,6 GB' })).toHaveAttribute('value', '50')
	// Nextcloud doesn't answer once: the page asks again.
	let lost = false
	await page.route(SAVE, (route) => {
		lost = true
		return route.abort()
	}, { times: 1 })
	await page.clock.runFor(5_000)
	await expect.poll(() => lost, { timeout: 15_000 }).toBe(true)
	await then({ switch: switching('check', 100) }, 'Comprobando que responde…')
	await then({ model: E4B.model, replaced: [E2B.model] }, 'Listo: «IA» usa Gemma 4 E4B.')
	await expect(row(page, E4B)).toContainText('En uso')
	await expect(page.getByText('Cambiando a Gemma 4 E4B', { exact: true })).toHaveCount(0)
	await expect(page.getByText('gemma4:e2b se borra cuando termine el trabajo que ya empezó con él.', { exact: true })).toBeVisible()
})

test('«Modelo» says why a switch failed or was refused, and that the Model left the list', async ({ page, admin }) => {
	await login(page, admin)

	await test.step('a failed switch says why and what stays in use, and may be tried again', async () => {
		await changeAnswer(page, SAVE, (data) => withModelo(data, { switch: switching('download', 40, 'El motor se detuvo a mitad de la descarga.') }))
		await open(page, '#configuracion')
		await expect(page.getByText('No se cambió el modelo', { exact: true })).toBeVisible()
		await expect(page.getByText('Gemma 4 E4B: El motor se detuvo a mitad de la descarga. Sigue en uso Gemma 4 E2B.', { exact: true })).toBeVisible()
		await page.route(SWITCH, (route) => route.fulfill({ status: 422, json: refused('Motivo de prueba del rechazo.') }))
		await row(page, E4B).getByRole('button').click()
		await expect(page.getByText('Motivo de prueba del rechazo.', { exact: true })).toBeVisible()
		await page.unroute(SAVE)
	})

	await test.step('a Model that left the list', async () => {
		await changeAnswer(page, SAVE, (data) => withModelo(data, { model: 'viejo:7b', offList: true }))
		await open(page, '#configuracion')
		await expect(page.getByText('viejo:7b ya no está en la lista de modelos aprobados. Sigue respondiendo, pero elige otro de la lista.', { exact: true })).toBeVisible()
		await expect(shown(page, 'Modelo')).toHaveText('viejo:7b')
		await expect(offered(page).getByRole('button')).toHaveCount(2)
		await page.unroute(SAVE)
	})

	await test.step('a delegated administrator sees it all and switches nothing', async () => {
		await changeAnswer(page, SAVE, (data) => withModelo(data, { model: 'viejo:7b', offList: true, allowed: false }))
		await open(page, '#configuracion')
		await expect(page.getByText('Solo los administradores de Nextcloud cambian el modelo.', { exact: true })).toBeVisible()
		await expect(page.getByText('viejo:7b ya no está en la lista de modelos aprobados. Sigue respondiendo, pero pide a un administrador de Nextcloud que elija otro.', { exact: true })).toBeVisible()
		await expect(offered(page)).toHaveCount(2)
		await expect(offered(page).getByRole('button')).toHaveCount(0)
		await page.unroute(SAVE)
	})
})

test('«Modelo» says that the graphics card is not used, without making the page wait for it', async ({ page, admin }) => {
	const notice = page.getByText(UNUSED, { exact: true })
	let now = {}
	await changeAnswer(page, SAVE, (data) => withModelo(data, now))
	await login(page, admin)

	for (const [width, height] of [[390, 844], [1366, 768]]) {
		await test.step(`the page is there before the answer, then the notice, at ${width} px`, async () => {
			await page.setViewportSize({ width, height })
			const held = hold()
			await changeAnswer(page, GPU, async () => {
				await held.until
				return { unused: true }
			})
			await open(page, '#configuracion')
			await expect(offered(page)).toHaveCount(2)
			await expect(notice).toHaveCount(0)
			held.release()
			await expect(notice).toBeVisible()
			await expect(page.getByText('Las respuestas de «IA» tardan más de lo que podrían, porque el modelo corre en el procesador. Pide a quien mantiene el servidor que revise el controlador de la tarjeta.', { exact: false })).toBeVisible()
			expect(await fits(page), `«Modelo» with the notice at ${width} px`).toBe(true)
			await page.unroute(GPU)
		})
	}

	await test.step('after a switch it asks about the new Model', async () => {
		await page.clock.install()
		now = { switch: switching('check', 100) }
		await changeAnswer(page, GPU, () => ({ unused: now.model !== E4B.model }))
		await open(page, '#configuracion')
		await expect(notice).toBeVisible()
		now = { model: E4B.model }
		await page.clock.runFor(5_000)
		await expect(row(page, E4B)).toContainText('En uso')
		await expect(notice).toHaveCount(0)
		await page.unroute(GPU)
	})

	await test.step('the answer about the replaced Model, come late, changes nothing', async () => {
		now = { switch: switching('check', 100) }
		const held = hold()
		const asked = []
		await page.route(GPU, async (route) => {
			const first = asked.push(route.request()) === 1
			await (first ? held.until : null)
			await route.fulfill(ocsAnswer({ unused: !first }))
		})
		const late = page.waitForRequest(GPU)
		await open(page, '#configuracion')
		await late
		now = { model: E4B.model }
		await page.clock.runFor(5_000)
		await expect(notice).toBeVisible()
		held.release()
		expect(asked).toHaveLength(2)
		for (const request of asked) {
			await (await request.response()).finished()
		}
		await expect(notice).toBeVisible()
		await page.unroute(GPU)
	})

	for (const [what, answer] of [
		['a card in use, or no card', ocsAnswer({ unused: false })],
		['a refused question', { status: 500, body: '' }],
	]) {
		await test.step(`${what}: no notice and no error`, async () => {
			await page.route(GPU, (route) => route.fulfill(answer))
			const answered = page.waitForResponse(GPU)
			await open(page, '#configuracion')
			await (await answered).finished()
			await expect(offered(page)).toHaveCount(2)
			await expect(notice).toHaveCount(0)
			await expect(page.locator('.toastify')).toHaveCount(0)
			await page.unroute(GPU)
		})
	}
})

test('«Modelo» stops asking once the person leaves it', async ({ page, admin }) => {
	await page.clock.install()
	let asked = 0
	let held = { until: null }
	await changeAnswer(page, SAVE, async (data) => {
		asked++
		await held.until
		return withModelo(data, { switch: switching('download', 50) })
	})
	await login(page, admin, '#configuracion')
	await expect(page.getByText('Descargando: 3,3 de 6,6 GB', { exact: true })).toBeVisible()
	held = hold()
	const before = asked
	await page.clock.runFor(5_000)
	await expect.poll(() => asked, { timeout: 15_000 }).toBe(before + 1)
	const last = page.waitForResponse(SAVE)
	await page.getByRole('tab', { name: 'Estado', exact: true }).click()
	await expect(shown(page, 'Último trabajo terminado')).toBeVisible()
	held.release()
	await (await last).finished()
	await page.clock.runFor(60_000)
	expect(asked).toBe(before + 1)
})
