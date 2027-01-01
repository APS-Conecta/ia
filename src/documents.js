// What «Documentos» says of a document, and its address.

/** A watched document's Reading's status, as the table says it. */
export const READING = { read: 'Leído', unread: 'Sin leer', scan: 'Escaneado, sin texto', failed: 'No se pudo leer' }

/**
 * «2 hallazgos», «1 hallazgo», «Sin hallazgos».
 *
 * @param count
 */
export const findingsText = (count) => (count === 0 ? 'Sin hallazgos' : `${count} ${count === 1 ? 'hallazgo' : 'hallazgos'}`)

/** What each Document type is called, in the order in which they show. */
export const TYPES = { acta: 'Actas', protocolo: 'Protocolos', instructivo: 'Instructivos y guías', informe: 'Informes', resolucion: 'Resoluciones y oficios', otro: 'Otros' }

/** What one document of each type that a question can count is called. */
export const ONE = { acta: 'acta', protocolo: 'protocolo', instructivo: 'instructivo o guía', informe: 'informe', resolucion: 'resolución u oficio' }

/** The address of the part of «Documentos» for Editors. */
export const WATCHED = '#documentos/vigilados'

/**
 * The address of the Document list that these filters leave, null for any. Never the name: an address stays in the browser's history.
 *
 * @param filters
 * @param filters.type
 * @param filters.team
 * @param filters.year
 * @param filters.folders the ids of the team folders picked
 */
export function listAddress({ type = null, team = null, year = null, folders = null }) {
	const query = new URLSearchParams(Object.entries({ tipo: type, equipo: team, anio: year, carpetas: folders }).filter(([, value]) => value !== null))
	// Only a list of ids has a comma.
	return query.size === 0 ? '#documentos' : `#documentos?${query}`.replaceAll('%2C', ',')
}

/**
 * The filters that such an address says, from its part after the «?».
 *
 * @param query
 */
export function filtersOf(query) {
	const said = new URLSearchParams(query)
	const number = (name) => (/^\d{1,15}$/.test(said.get(name) ?? '') ? Number(said.get(name)) : null)
	const folders = said.get('carpetas')
	return {
		type: Object.hasOwn(TYPES, said.get('tipo')) ? said.get('tipo') : null,
		team: number('equipo'),
		year: number('anio'),
		// None at all is what is left when a question's folders are gone.
		folders: folders !== null && /^(\d{1,15}(,\d{1,15})*)?$/.test(folders) ? folders.split(',').filter(Boolean).map(Number) : null,
	}
}
