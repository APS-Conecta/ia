// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The ESLint rules of tests/browser (eslint.config.mjs): a toast or message is matched exactly, and an actions menu
// opens through escriba.js's helpers. Each case lints a spec as a string; `make style` runs this file.

import { ESLint } from 'eslint'
import assert from 'node:assert/strict'
import { test } from 'node:test'

const eslint = new ESLint()

/** The no-restricted-syntax errors ESLint reports for $code written as $file (the fixtures leave page and text undeclared). */
async function reported(code, file = 'tests/browser/fixture.spec.js') {
	const [result] = await eslint.lintText(code, { filePath: file })
	return result.messages.filter((message) => message.ruleId === 'no-restricted-syntax').map((message) => message.ruleId)
}

const LOOSE = [
	['a getByText with only a string', "page.getByText('Guardado.')"],
	['a getByText with only a template', 'page.getByText(`Guardado ${name}`)'],
	['a getByText with only a name', 'side.getByText(text)'],
	['a menuitem picked outside the helpers', "page.getByRole('menuitem', { name: 'Quitar destino' })"],
]
const FINE = [
	['an exact getByText', "page.getByText('Guardado.', { exact: true })"],
	['a getByText with a deliberate substring', "page.getByText('Guardado', { exact: false })"],
	['a getByText with a regular expression', 'page.getByText(/^Guardado/)'],
	['a getByText with a RegExp', 'page.getByText(new RegExp(name))'],
	['a button picked by role', "page.getByRole('button', { name: 'Guardar' })"],
]

for (const [name, code] of LOOSE) {
	test(`fails on ${name}`, async () => {
		assert.deepEqual(await reported(`${code}\n`), ['no-restricted-syntax'])
	})
}

for (const [name, code] of FINE) {
	test(`passes ${name}`, async () => {
		assert.deepEqual(await reported(`${code}\n`), [])
	})
}

test('passes a menuitem picked in escriba.js, where the helpers live', async () => {
	assert.deepEqual(await reported("page.getByRole('menuitem', { name: 'Quitar destino' })\n", 'tests/browser/escriba.js'), [])
})

test('fails a loose getByText in escriba.js, where only the menu click is allowed', async () => {
	assert.deepEqual(await reported("page.getByText('Guardado')\n", 'tests/browser/escriba.js'), ['no-restricted-syntax'])
})

test('passes a loose getByText outside tests/browser', async () => {
	assert.deepEqual(await reported("page.getByText('Guardado.')\n", 'tools/fixture.js'), [])
})
