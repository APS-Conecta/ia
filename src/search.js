// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// What an Answer source of «Buscar en documentos», an Answer in line, a team folder and the documents that wait for the night read as, how the page goes to a part of it, and
// the person's Topics.

import { showError, showUndo } from '@nextcloud/dialogs'
import { reactive } from 'vue'
import { ocsDelete, ocsGet, ocsPost, refusal } from './api.js'
import { fullDate } from './bulletins.js'

/**
 * Where an Answer source says it and when: «Artículo 13, página 4 · 12 de noviembre de 2026».
 *
 * @param source
 */
export const whereText = (source) => `${source.place} · ${fullDate(source.date)}`

/**
 * A team folder as a person reads it: «Unidades / Farmacia».
 *
 * @param path
 */
export const folderName = (path) => path.split('/').join(' / ')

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
 * What the start says of the person's documents that wait for the night, a line for each number over 0.
 *
 * @param waiting - how many get their vectors then, and how many are read
 */
export function nightLines({ toPrepare, toRead }) {
	const line = ({ count, more }, [one, untilThenOne], [many, untilThen]) => {
		if (more) {
			return `Más de ${count} ${many} de noche. Mientras tanto, ${untilThen}`
		}
		return count === 1 ? `1 ${one} esta noche. Hasta mañana, ${untilThenOne}` : `${count} ${many} esta noche. Hasta mañana, ${untilThen}`
	}
	return [
		toPrepare.count > 0 && line(toPrepare, ['documento nuevo se prepara', 'búscalo con las palabras que usa.'], ['documentos nuevos se preparan', 'búscalos con las palabras que usan.']),
		toRead.count > 0 && line(toRead, ['documento se lee', 'no lo encontrarás aquí.'], ['documentos se leen', 'no los encontrarás aquí.']),
	].filter(Boolean)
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

/** The person's Topics, the last asked first, for «Tus preguntas» and the start; null until they are known, or when they did not load. */
export const saved = reactive({ topics: null, failed: false })
let looked = 0

/** Reads the person's Topics. Only the last look counts: an earlier one may still hold what was erased since. */
export async function loadTopics() {
	const look = ++looked
	let topics = null
	try {
		topics = (await ocsGet('topics')).topics
	} catch (error) {
		console.error('ia: «Tus preguntas» did not load', error.response?.status)
	}
	if (look === looked) {
		saved.topics = topics
		saved.failed = topics === null
	}
}

/**
 * Erases the Topic $id, or all of them, and offers «Deshacer».
 *
 * @param id
 */
export async function eraseTopics(id = null) {
	try {
		const { erased } = await ocsDelete(id === null ? 'topics' : `topics/${id}`)
		showUndo(id === null ? 'Preguntas borradas.' : 'Pregunta borrada.', () => restoreTopics(erased))
	} catch (error) {
		console.error('ia: a topic was not erased', error.response?.status)
		showError(refusal(error) ?? 'No se pudo borrar. Vuelve a intentarlo en un momento.')
	}
	await loadTopics()
}

/**
 * @param topics
 */
async function restoreTopics(topics) {
	try {
		await ocsPost('topics/restore', { topics })
	} catch (error) {
		console.error('ia: a topic was not brought back', error.response?.status)
		showError(refusal(error) ?? 'No se pudo deshacer.')
	}
	await loadTopics()
}

/**
 * The day of a Unix time: «Hoy», «Ayer» or its date.
 *
 * @param seconds
 */
export function dayText(seconds) {
	const date = new Date(seconds * 1000)
	// Rounded: a day the clocks change has 23 or 25 hours.
	const days = Math.round((new Date().setHours(0, 0, 0, 0) - new Date(date).setHours(0, 0, 0, 0)) / 86_400_000)
	return ['Hoy', 'Ayer'][days] ?? date.toLocaleDateString('es-CL', { day: 'numeric', month: 'long', year: 'numeric' })
}
