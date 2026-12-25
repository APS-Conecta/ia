<template>
	<div>
		<NcSettingsSection name="Quién administra «IA»">
			<NcLoadingIcon v-if="!settings" :size="32" />
			<ul v-else aria-label="Quién administra «IA»">
				<li v-for="group in settings.administrators" :key="group.id">
					{{ group.name }}
				</li>
			</ul>
		</NcSettingsSection>

		<NcSettingsSection
			name="Grupos editores"
			description="Sus miembros crean boletines y acciones automáticas.">
			<GroupPicker v-if="settings"
				v-model="settings.editorGroups"
				label="Grupos editores"
				@update:modelValue="save" />
		</NcSettingsSection>

		<NcSettingsSection
			name="Fuera de horario"
			description="Los boletines y las acciones automáticas corren solo en este horario, para no hacer esperar a quienes usan «IA» de día. Si el servidor se apaga de noche, muévelo, por ejemplo a 13:00–14:00.">
			<NcLoadingIcon v-if="!settings" :size="32" />
			<div v-else class="hours">
				<NcDateTimePickerNative
					id="ia-off-start"
					:modelValue="asDate(settings.offHours.start)"
					type="time"
					label="Desde"
					@update:modelValue="settings.offHours.start = asTime($event)"
					@change="save" />
				<NcDateTimePickerNative
					id="ia-off-end"
					:modelValue="asDate(settings.offHours.end)"
					type="time"
					label="Hasta"
					@update:modelValue="settings.offHours.end = asTime($event)"
					@change="save" />
				<span class="zone">{{ zone }}</span>
			</div>
		</NcSettingsSection>

		<NcSettingsSection name="Modelo">
			<NcLoadingIcon v-if="!settings" :size="32" />
			<dl v-else class="models">
				<dt>Modelo</dt>
				<dd>{{ settings.models.model || 'Sin configurar' }}</dd>
				<dt>Modelo de voz</dt>
				<dd>{{ settings.models.speech || 'Sin configurar' }}</dd>
			</dl>
		</NcSettingsSection>
	</div>
</template>

<script>
import { showError, showSuccess } from '@nextcloud/dialogs'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import GroupPicker from './GroupPicker.vue'
import { ocsPut, refusal } from './api.js'
import { adminSettings } from './page.js'

import '@nextcloud/dialogs/style.css'

/** The timezones of Chile, where Off hours read as «hora de Chile». */
const CHILE = ['America/Santiago', 'America/Punta_Arenas', 'Pacific/Easter']

/**
 * HH:MM as the Date NcDateTimePickerNative reads, and back; an emptied field is ''.
 *
 * @param time
 */
const asDate = (time) => (time ? new Date(`1970-01-01T${time}`) : null)
const asTime = (date) => date?.toTimeString().slice(0, 5) ?? ''

/** «Configuración»'s «General»: who administers «IA», the Editor groups, Off hours and the Models' names. */
export default {
	name: 'AdminSettings',
	components: { GroupPicker, NcDateTimePickerNative, NcLoadingIcon, NcSettingsSection },
	setup: () => ({ asDate, asTime }),
	data: () => ({ settings: null }),
	computed: {
		zone() {
			return CHILE.includes(this.settings.timezone) ? 'hora de Chile' : `hora del servidor (${this.settings.timezone})`
		},
	},

	async mounted() {
		this.settings = await adminSettings()
	},

	methods: {
		async save() {
			try {
				this.settings = await ocsPut('admin/settings', {
					editorGroups: this.settings.editorGroups.map((group) => group.id),
					offHours: this.settings.offHours,
				})
				showSuccess('Guardado')
			} catch (error) {
				showError(refusal(error) ?? 'No se pudo guardar. Inténtalo de nuevo.')
			}
		},
	},
}
</script>

<style scoped>
.models {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 4);
}

.models dd {
	margin: 0;
	overflow-wrap: anywhere;
}

.hours {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: flex-end;
}

.zone {
	color: var(--color-text-maxcontrast);
}
</style>
