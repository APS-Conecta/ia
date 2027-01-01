// SPDX-License-Identifier: AGPL-3.0-or-later
//
// What «IA» builds from a Reading's Cargos ships hidden (APS-Conecta/ia#51): «Documentos» offers no
// Cargo filter or column, and «Para ti» lists no documents for the reader's Cargo nor a Reading's
// Cargos. Each server answer is stubbed with the Cargos a server that still sent them would give,
// so the page shows none whatever it is sent.

const { expect } = require('@playwright/test')
const { asEditor } = require('./escriba')
const { DOCUMENTS, login, ocsAnswer, test } = require('./instance')

/** «Para ti»'s answer. */
const PARA_TI = /\/api\/v1\/para-ti(\?|$)/
/** A Cargo, as a Reading would name it. */
const CARGO = 'Enfermera de prueba'

/** A read document $name, expiring on $expires, whose Reading names CARGO. */
const named = (fileId, name, expires) => ({ fileId, name, new: true, status: 'read', summary: 'Resumen de prueba.', readAt: 1_700_000_000, expires, cargos: [CARGO] })

test('«Documentos» offers no Cargo filter and shows no Cargos', async ({ page, who }) => {
	await page.route(DOCUMENTS, (route) => route.fulfill(ocsAnswer({
		documents: [{ ...named(7, 'protocolo-curaciones.txt', '2031-03-01'), folder: 'Protocolos', review: null, modifiedAt: 1_700_000_000 }],
		counts: { all: 1, changed: 0, expiring: 0, findings: 0, cargo: 1 },
	})))
	await asEditor(page)
	await login(page, who, '#documentos/vigilados')

	const filters = page.getByRole('group', { name: 'Filtrar documentos' }).getByRole('button')
	await expect(filters).toHaveText([/^Todos/, /^Nuevos y cambiados/, /^Por vencer/, /^Con hallazgos/])
	await expect(page.getByRole('cell', { name: /protocolo-curaciones\.txt/ })).toBeVisible()
	await expect(page.getByRole('columnheader')).toHaveText(['Nombre', 'Lectura', 'Vigencia', 'Revisión'])
	await expect(page.getByText(CARGO, { exact: true })).toHaveCount(0)
})

test('«Para ti» lists no documents for the Cargo, and a Reading shows no Cargos', async ({ page, who }) => {
	await page.route(PARA_TI, (route) => route.fulfill(ocsAnswer({
		bulletins: [{ id: 1, name: 'Boletín de prueba' }],
		editions: [],
		meetings: [],
		documents: [named(8, 'para-tu-cargo.txt', null)],
		expiring: [named(9, 'por-vencer.txt', '2031-03-01')],
	})))
	await login(page, who)

	await expect(page.getByText('Estas listas vienen de tu calendario, no del modelo.', { exact: true })).toBeVisible()
	await expect(page.getByRole('heading', { name: 'Protocolos por vencer' })).toBeVisible()
	await expect(page.getByText('para-tu-cargo.txt', { exact: true })).toHaveCount(0)

	await page.getByText('por-vencer.txt', { exact: true }).click()
	const reading = page.getByRole('dialog', { name: 'por-vencer.txt' })
	await expect(reading.getByText('Resumen de prueba.', { exact: true })).toBeVisible()
	await expect(reading.getByText(CARGO, { exact: true })).toHaveCount(0)
})
