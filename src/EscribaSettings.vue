<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<NcSettingsSection
			v-if="admin"
			name="Quién lo usa"
			:description="`Graba las reuniones en la sala y escribe su acta con el modelo del servidor. Si eliges grupos, solo sus miembros lo ven en «IA». ${OUTSIDE}`">
			<NcLoadingIcon v-if="!settings" :size="32" />
			<template v-else>
				<NcCheckboxRadioSwitch v-model="settings.escriba.enabled" type="switch" @update:modelValue="save">
					«Escriba Virtual» encendido
				</NcCheckboxRadioSwitch>
				<GroupPicker v-model="settings.escriba.groups" label="Grupos que lo usan" @update:modelValue="save" />
				<p class="ia-hint">
					{{ settings.escriba.groups.length === 0 ? 'Todos los que usan «IA».' : 'Lo usan solo los miembros de estos grupos.' }}
				</p>
				<p>La grabación y la transcripción se borran al finalizar el acta, o un día después de escrita.</p>
				<p>Idioma: español.</p>
			</template>
		</NcSettingsSection>

		<NcSettingsSection
			name="Micrófono de este equipo"
			description="El micrófono y el volumen se guardan solo en este navegador; no se envían al servidor.">
			<EscribaMicrophone />
		</NcSettingsSection>

		<EscribaDestinations :admin="admin" />

		<NcSettingsSection v-if="settings" name="Membrete de las actas">
			<figure class="letterhead" aria-label="Membrete de las actas">
				<img :src="settings.escriba.letterhead.logo" alt="Logo del establecimiento">
				<figcaption>{{ settings.escriba.letterhead.name }}</figcaption>
			</figure>
			<NcButton v-if="settings.escriba.opensTheming" :href="theming" variant="secondary">
				Cambiar en Diseño
			</NcButton>
		</NcSettingsSection>
	</div>
</template>

<script>
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import EscribaDestinations from './EscribaDestinations.vue'
import EscribaMicrophone from './EscribaMicrophone.vue'
import GroupPicker from './GroupPicker.vue'
import { ocsGet, ocsPut, refusal } from './api.js'
import { adminSettings, OUTSIDE } from './page.js'

/** «Diseño»: the establishment's name and logo, which the Actas' Letterhead takes. */
const theming = generateUrl('/settings/admin/theming')

/**
 * «Escriba Virtual»'s part of «Configuración»: the microphone of this browser and the Destinations
 * the person can open; for those who administer «IA», also who uses it and the Letterhead.
 */
export default {
	name: 'EscribaSettings',
	components: { EscribaDestinations, EscribaMicrophone, GroupPicker, NcButton, NcCheckboxRadioSwitch, NcLoadingIcon, NcSettingsSection },
	props: { admin: { type: Boolean, required: true } },
	setup: () => ({ OUTSIDE, theming }),
	data: () => ({ settings: null }),
	async mounted() {
		if (this.admin) {
			this.settings = await adminSettings()
		}
	},

	methods: {
		/** Saves who uses it; a refused save puts it back as the server keeps it. */
		async save() {
			try {
				this.settings = await ocsPut('admin/escriba', {
					enabled: this.settings.escriba.enabled,
					groups: this.settings.escriba.groups.map((group) => group.id),
				})
				showSuccess('Guardado')
			} catch (error) {
				showError(refusal(error) ?? 'No se pudo guardar. Inténtalo de nuevo.')
				this.settings = await ocsGet('admin/settings')
			}
		},
	},
}
</script>

<style scoped>
.letterhead {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
	margin-block: calc(var(--default-grid-baseline) * 2);
}

.letterhead img {
	max-height: calc(var(--default-grid-baseline) * 12);
}
</style>
