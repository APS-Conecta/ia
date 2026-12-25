<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<div class="ia-page">
			<h2>Configuración</h2>
			<div role="tablist" aria-label="Configuración" class="ia-tabs">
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
		<div id="ia-panel" role="tabpanel" :aria-labelledby="`ia-tab-${tab}`">
			<AdminEstado v-if="tab === 'estado'" />
			<AdminSettings v-else />
		</div>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import AdminEstado from './AdminEstado.vue'
import AdminSettings from './AdminSettings.vue'

/** The tabs, in order, by the name the URL's hash gives each. */
const TABS = { general: 'General', estado: 'Estado' }

/** «Configuración», for those who administer «IA»: its tabs, moved through with the arrow keys. */
export default {
	name: 'IaConfiguracion',
	components: { AdminEstado, AdminSettings, NcButton },
	props: { tab: { type: String, required: true } },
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
	gap: var(--default-grid-baseline);
}
</style>
