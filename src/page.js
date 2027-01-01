import { getFilePickerBuilder, showError } from '@nextcloud/dialogs'
import { ocsGet } from './api.js'

/**
 * NcListItem opens a link in a new tab: a plain click opens $hash here instead, while a click with
 * a modifier key keeps the browser's own behaviour.
 *
 * @param event
 * @param hash
 */
export function openHere(event, hash) {
	if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
		return
	}
	event.preventDefault()
	window.location.hash = hash
}

/**
 * $count with its thousands apart: «4.812», which Spanish by default writes «4812».
 *
 * @param count
 */
export const number = (count) => count.toLocaleString('es-CL', { useGrouping: 'always' })

/** What «Quién la usa» of each section says of whoever is outside «Quiénes usan «IA»». */
export const OUTSIDE = 'Quien no está en «Quiénes usan «IA»», en «General», no tiene «IA» aunque elijas aquí uno de sus grupos.'

/** «Configuración»'s settings, for those who administer «IA»; null, with a toast that says so, when they do not load. */
export async function adminSettings() {
	try {
		return await ocsGet('admin/settings')
	} catch (error) {
		console.error('ia: the admin settings did not load', error)
		showError('No se pudo cargar «Configuración». Recarga la página.')
		return null
	}
}

/**
 * The folder the person picks in Nextcloud's folder picker titled $title, as { id, name }, or null when they close it.
 *
 * @param title
 * @param startAt the path the picker opens at, or undefined for the root
 */
export async function pickFolder(title, startAt = undefined) {
	let picked = null
	const builder = getFilePickerBuilder(title)
		.allowDirectories(true)
		.setMimeTypeFilter(['httpd/unix-directory'])
		.addButton({
			label: 'Elegir',
			variant: 'primary',
			callback: ([node]) => {
				picked = { id: String(node.fileid), name: node.basename }
			},
		})
	if (startAt !== undefined) {
		builder.startAt(startAt)
	}
	const picker = builder.build()
	try {
		await picker.pick()
	} catch {
		// Closed without a choice.
	}
	return picked
}
