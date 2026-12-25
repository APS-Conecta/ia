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
			<NcSelect
				v-if="settings"
				v-model="settings.editorGroups"
				inputLabel="Grupos editores"
				placeholder="Agregar un grupo…"
				label="name"
				:options="found"
				:loading="searching"
				:filterable="false"
				multiple
				@search="search"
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

		<NcSettingsSection
			name="Escriba Virtual"
			description="Graba las reuniones en la sala y escribe su acta con el modelo del servidor. Si eliges grupos, solo sus miembros lo ven en «IA».">
			<template v-if="settings">
				<NcCheckboxRadioSwitch
					v-model="settings.escriba.enabled"
					type="switch"
					@update:modelValue="saveEscriba">
					«Escriba Virtual» encendido
				</NcCheckboxRadioSwitch>
				<NcSelect
					v-model="settings.escriba.groups"
					inputLabel="Grupos que lo usan"
					placeholder="Agregar un grupo…"
					label="name"
					:options="found"
					:loading="searching"
					:filterable="false"
					multiple
					@search="search"
					@update:modelValue="saveEscriba" />
				<p class="hint">
					{{ settings.escriba.groups.length === 0 ? 'Lo usa todo el personal.' : 'Lo usan solo los miembros de estos grupos.' }}
				</p>
				<figure class="letterhead" aria-label="Membrete de las actas">
					<img :src="settings.escriba.letterhead.logo" alt="Logo del establecimiento">
					<figcaption>{{ settings.escriba.letterhead.name }}</figcaption>
				</figure>
				<NcButton :href="theming" variant="secondary">
					Cambiar en Diseño
				</NcButton>
				<p>La grabación y la transcripción se borran al finalizar el acta, o un día después de escrita.</p>
				<p>Idioma: español.</p>
			</template>
		</NcSettingsSection>
	</div>
</template>

<script>
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import { ocsGet, ocsPut, refusal } from './api.js'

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

/** Where an admin changes the establishment's name and logo, which the Actas' Letterhead takes. */
const theming = generateUrl('/settings/admin/theming')

/** «Configuración»'s «General»: who administers «IA», the Editor groups, Off hours, the Models' names and «Escriba Virtual». */
export default {
	name: 'AdminSettings',
	components: { NcButton, NcCheckboxRadioSwitch, NcDateTimePickerNative, NcLoadingIcon, NcSelect, NcSettingsSection },
	setup: () => ({ asDate, asTime, theming }),
	data: () => ({ settings: null, found: [], searching: false }),
	computed: {
		zone() {
			return CHILE.includes(this.settings.timezone) ? 'hora de Chile' : `hora del servidor (${this.settings.timezone})`
		},
	},

	async mounted() {
		try {
			this.settings = await ocsGet('admin/settings')
		} catch (error) {
			console.error('ia: the admin settings did not load', error)
			showError('No se pudo cargar «Configuración». Recarga la página.')
		}
		this.search('')
	},

	methods: {
		async search(text) {
			this.searching = true
			try {
				this.found = (await ocsGet(`admin/groups?search=${encodeURIComponent(text)}`)).groups
			} catch (error) {
				console.error('ia: the groups did not load', error)
			} finally {
				this.searching = false
			}
		},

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

		/** Saves «Escriba Virtual»'s section; a refused save puts the section back as the server keeps it. */
		async saveEscriba() {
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

.zone,
.hint {
	color: var(--color-text-maxcontrast);
}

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
