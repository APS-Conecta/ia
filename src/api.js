import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

/**
 * The page reads «IA»'s own OCS API (ApiController). @nextcloud/axios sends the session's request
 * token, and the payload sits inside the OCS envelope.
 *
 * @param path
 */
export async function ocsGet(path) {
	const { data } = await axios.get(generateOcsUrl(`/apps/ia/api/v1/${path}`))
	return data.ocs.data
}

/**
 * A file «IA»'s OCS API answers as it is, outside the OCS envelope, as a Blob.
 *
 * @param path
 */
export async function ocsBlob(path) {
	const { data } = await axios.get(generateOcsUrl(`/apps/ia/api/v1/${path}`), { responseType: 'blob' })
	return data
}

/**
 *
 * @param path
 * @param body
 */
export async function ocsPost(path, body = {}) {
	const { data } = await axios.post(generateOcsUrl(`/apps/ia/api/v1/${path}`), body)
	return data.ocs.data
}

/**
 * The file that a POST answers, as a Blob. What it is refused with comes as a Blob too: it is read, for refusal().
 *
 * @param path
 * @param body
 */
export async function ocsPostBlob(path, body) {
	try {
		const { data } = await axios.post(generateOcsUrl(`/apps/ia/api/v1/${path}`), body, { responseType: 'blob' })
		return data
	} catch (error) {
		if (error.response) {
			error.response.data = await new Response(error.response.data).json().catch(() => null)
		}
		throw error
	}
}

/**
 *
 * @param path
 * @param body
 */
export async function ocsPut(path, body) {
	const { data } = await axios.put(generateOcsUrl(`/apps/ia/api/v1/${path}`), body)
	return data.ocs.data
}

/**
 *
 * @param path
 */
export async function ocsDelete(path) {
	const { data } = await axios.delete(generateOcsUrl(`/apps/ia/api/v1/${path}`))
	return data.ocs.data
}

/**
 * The Spanish reason a refused call answers with, or null.
 *
 * @param error
 */
export function refusal(error) {
	return error?.response?.data?.ocs?.data?.message ?? null
}
