<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="folders.length > 0" class="ia-chips left-out">
		<NcIconSvgWrapper :path="mdiLockOutline" />
		<span class="ia-hint">{{ start }} {{ folders.map(folderName).join(' ni ') }}: {{ folders.length === 1 ? 'está protegida' : 'están protegidas' }}.</span>
		<NcButton v-if="admin" variant="secondary" href="#configuracion/buscar">
			Ver carpetas
		</NcButton>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiLockOutline } from './icons.js'
import { folderName } from './search.js'

/** The team folders that the person can open and «IA» doesn't read by itself, wherever it says what it searched or counted. */
export default {
	name: 'LeftOutFolders',
	components: { NcButton, NcIconSvgWrapper },
	props: {
		/** What wasn't done in them: «No se buscó en». */
		start: { type: String, required: true },
		/** Their paths. */
		folders: { type: Array, required: true },
		/** Whether the person administers «IA». */
		admin: { type: Boolean, default: false },
	},

	setup: () => ({ folderName, mdiLockOutline }),
}
</script>

<style scoped>
.left-out > .ia-hint {
	flex: 0 1 auto;
	/* Beside the icon, however long. */
	max-width: calc(100% - var(--default-clickable-area) - var(--default-grid-baseline) * 2);
	overflow-wrap: anywhere;
}
</style>
