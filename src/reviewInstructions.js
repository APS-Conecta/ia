// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Asks the person what else a manual Review should check: the text ('' for none), or undefined
 * when they cancel. Loaded when asked, so the Files page pays for nothing before it.
 */
export async function askInstructions() {
	const [{ spawnDialog }, { default: ReviewInstructions }] = await Promise.all([import('@nextcloud/vue/functions/dialog'), import('./ReviewInstructions.vue')])
	return spawnDialog(ReviewInstructions)
}
