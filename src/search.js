// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// What an Answer source of «Buscar en documentos» and an Answer in line read as, and how the page goes to a part of it.

import { fullDate } from './bulletins.js'

/**
 * Where an Answer source says it and when: «Artículo 13, página 4 · 12 de noviembre de 2026».
 *
 * @param source
 */
export const whereText = (source) => `${source.place} · ${fullDate(source.date)}`

/**
 * Where an Answer under way stands: in line, after how many when that is known, or being written.
 *
 * @param answer
 */
export function lineText(answer) {
	if (answer.state === 'working') {
		// loading-check: status line
		return 'Escribiendo…'
	}
	return answer.ahead ? `En fila: ${answer.ahead} antes` : 'En fila'
}

/**
 * Brings a part of the page to the top, and the focus to it.
 *
 * @param element
 */
export function goTo(element) {
	element.scrollIntoView()
	element.focus({ preventScroll: true })
}
