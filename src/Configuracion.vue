<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<div class="ia-page">
			<h2>Configuración</h2>
			<div
				v-if="admin"
				role="tablist"
				aria-label="Configuración"
				class="ia-tabs">
				<NcButton
					v-for="(label, name) in TABS"
					:id="`ia-tab-${name}`"
					:key="name"
					role="tab"
					:variant="name === tab ? 'secondary' : 'tertiary'"
					:aria-selected="String(name === tab)"
					aria-controls="ia-panel"
					:tabindex="name === tab ? 0 : -1"
					@click="show(name)"
					@keydown.left.prevent="step(-1)"
					@keydown.right.prevent="step(1)">
					{{ label }}
				</NcButton>
			</div>
		</div>
		<NcLoadingIcon v-if="admin === null" :size="44" />
		<EscribaSettings v-else-if="!admin" :admin="false" />
		<div
			v-else
			id="ia-panel"
			role="tabpanel"
			:aria-labelledby="`ia-tab-${tab}`">
			<AdminEstado v-if="tab === 'estado'" />
			<SearchSettings v-else-if="tab === 'buscar'" />
			<EscribaSettings v-else-if="tab === 'escriba'" admin />
			<AdminSettings v-else />
		</div>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import AdminEstado from './AdminEstado.vue'
import AdminSettings from './AdminSettings.vue'
import EscribaSettings from './EscribaSettings.vue'
import SearchSettings from './SearchSettings.vue'

/** The tabs, in order, by the name the URL's hash gives each. */
const TABS = { general: 'General', buscar: 'Buscar en documentos', escriba: 'Escriba Virtual', estado: 'Estado' }

/**
 * «Configuración»: for those who administer «IA», its tabs, moved through with the arrow keys; for the
 * rest of the staff, only their part of «Escriba Virtual».
 */
export default {
	name: 'IaConfiguracion',
	components: { AdminEstado, AdminSettings, EscribaSettings, NcButton, NcLoadingIcon, SearchSettings },
	props: {
		tab: { type: String, required: true },
		/** Whether the person administers «IA»; null until the server says. */
		admin: { type: [Boolean, null], required: true },
	},

	setup: () => ({ TABS }),
	methods: {
		show(name) {
			window.location.hash = name === 'general' ? '#configuracion' : `#configuracion/${name}`
		},

		/** Selects and focuses the tab $by places on, round the ends. */
		step(by) {
			const names = Object.keys(TABS)
			const name = names[(names.indexOf(this.tab) + by + names.length) % names.length]
			this.show(name)
			document.getElementById(`ia-tab-${name}`).focus()
		},
	},
}
</script>

<style scoped>
.ia-tabs {
	display: flex;
	flex-wrap: wrap;
	gap: var(--default-grid-baseline);
}
</style>
