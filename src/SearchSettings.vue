<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<SearchFolders />
		<NcSettingsSection
			name="Quién la usa"
			:description="`Apagada, sale del menú de «IA» y nadie puede preguntar. «IA» sigue leyendo los documentos, para tenerlos listos cuando la actives. ${OUTSIDE}`">
			<NcLoadingIcon v-if="!settings" :size="32" />
			<template v-else>
				<NcCheckboxRadioSwitch v-model="settings.enabled" type="switch" @update:modelValue="save(settings.groups)">
					Activada
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch
					v-for="(label, value) in WHO"
					:key="value"
					v-model="who"
					:value="value"
					name="ia-search-who"
					type="radio"
					@update:modelValue="choose">
					{{ label }}
				</NcCheckboxRadioSwitch>
				<template v-if="who === 'some'">
					<GroupPicker v-model="groups" label="Grupos que la usan" @update:modelValue="choose" />
					<p v-if="groups.length === 0" class="ia-hint">
						Elige al menos un grupo. Hasta entonces nada cambia.
					</p>
				</template>
			</template>
		</NcSettingsSection>

		<NcSettingsSection name="Documentos" description="«IA» lee los archivos nuevos durante el día; los escaneos largos y la primera lectura completa, fuera de horario.">
			<template v-if="settings">
				<p v-if="settings.documents === null" class="ia-hint">
					No se puede saber ahora cómo están: la búsqueda de la suite no responde.
				</p>
				<template v-else>
					<p><strong>{{ number(settings.documents.ready) }} de {{ number(settings.documents.total) }} listos</strong></p>
					<p class="ia-hint">
						Los documentos que ya estaban en la suite se suman a esta cuenta la primera noche.
					</p>
					<ul aria-label="Documentos que faltan">
						<li>Esperan esta noche: {{ number(settings.documents.tonight) }}</li>
						<li>Nuevos o cambiados: {{ number(settings.documents.new) }}</li>
						<li>Por revisar: {{ number(settings.documents.unread) }}</li>
					</ul>
					<div v-if="settings.documents.unread > 0" class="ia-chips actions">
						<NcButton :aria-expanded="String(unread !== null)" :disabled="working" @click="toggle">
							{{ unread === null ? 'Ver por revisar' : 'Ocultar' }}
						</NcButton>
						<NcButton :disabled="working" @click="readAgain">
							<template #icon>
								<NcIconSvgWrapper :path="mdiRefresh" />
							</template>
							Leer de nuevo
						</NcButton>
					</div>
					<template v-if="unread">
						<ul v-if="unread.files.length > 0" aria-label="Por revisar" class="files">
							<li v-for="file in unread.files" :key="file.fileId">
								<strong>{{ file.name }}</strong>
								<span>{{ file.reason }}</span>
								<span class="ia-hint">{{ file.folder }}</span>
							</li>
						</ul>
						<p v-if="unread.hidden > 0" class="ia-hint">
							En carpetas que no puedes abrir: {{ number(unread.hidden) }}
						</p>
					</template>
				</template>
			</template>
		</NcSettingsSection>
	</div>
</template>

<script>
import { showError, showSuccess } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import GroupPicker from './GroupPicker.vue'
import SearchFolders from './SearchFolders.vue'
import { ocsGet, ocsPost, ocsPut, refusal } from './api.js'
import { mdiRefresh } from './icons.js'
import { OUTSIDE } from './page.js'

/** Who may use the section while it is on. */
const WHO = { all: 'Todos los que usan «IA»', some: 'Algunos grupos' }

/**
 * $count with its thousands apart: «4.812», which Spanish by default writes «4812».
 *
 * @param count
 */
const number = (count) => count.toLocaleString('es-CL', { useGrouping: 'always' })

/**
 * «Configuración»'s «Buscar en documentos», for those who administer «IA»: «Carpetas», who uses it, how many of its documents are
 * ready, and those it could not read. «Algunos grupos» with none chosen is not saved: it would be everybody who uses «IA».
 */
export default {
	name: 'SearchSettings',
	components: { GroupPicker, NcButton, NcCheckboxRadioSwitch, NcIconSvgWrapper, NcLoadingIcon, NcSettingsSection, SearchFolders },
	setup: () => ({ OUTSIDE, WHO, mdiRefresh, number }),
	/** settings: as the server keeps them; who, groups: what is chosen, saved or not; asked: the last request about them. */
	data: () => ({ settings: null, who: 'all', groups: [], unread: null, working: false, asked: 0 }),
	async mounted() {
		await this.load()
	},

	methods: {
		show(settings) {
			this.settings = settings
			this.groups = settings.groups
			this.who = settings.groups.length === 0 ? 'all' : 'some'
		},

		async load() {
			const mine = ++this.asked
			try {
				const settings = await ocsGet('admin/search')
				if (mine === this.asked) {
					this.show(settings)
				}
			} catch (error) {
				console.error('ia: the settings of «Buscar en documentos» did not load', error)
				showError('No se pudo cargar «Configuración». Recarga la página.')
			}
		},

		choose() {
			if (this.who === 'all') {
				this.save([])
			} else if (this.groups.length > 0) {
				this.save(this.groups)
			}
		},

		/**
		 * Saves who uses it; a refused save that no other one followed puts it back as the server keeps it.
		 *
		 * @param groups
		 */
		async save(groups) {
			const mine = ++this.asked
			try {
				const settings = await ocsPut('admin/search', { enabled: this.settings.enabled, groups: groups.map((group) => group.id) })
				// The answer to a save that another one followed is dropped.
				if (mine === this.asked) {
					this.show(settings)
					showSuccess('Guardado')
				}
			} catch (error) {
				showError(refusal(error) ?? 'No se pudo guardar. Inténtalo de nuevo.')
				if (mine === this.asked) {
					await this.load()
				}
			}
		},

		async toggle() {
			if (this.unread !== null) {
				this.unread = null
				return
			}
			await this.work(async () => {
				this.unread = await ocsGet('admin/search/unread')
			}, 'No se pudo cargar la lista. Inténtalo de nuevo.')
		},

		async readAgain() {
			await this.work(async () => {
				const { documents } = await ocsPost('admin/search/unread/again')
				this.settings.documents = documents
				this.unread = null
				showSuccess('De nuevo en la fila: «IA» los lee en los próximos minutos')
			}, 'No se pudo poner en la fila. Inténtalo de nuevo.')
		},

		/**
		 * Does $action with the buttons of «Documentos» off, and says $failed when it fails.
		 *
		 * @param action
		 * @param failed
		 */
		async work(action, failed) {
			this.working = true
			try {
				await action()
			} catch (error) {
				showError(refusal(error) ?? failed)
			} finally {
				this.working = false
			}
		},
	},
}
</script>

<style scoped>
.actions {
	margin-block: calc(var(--default-grid-baseline) * 3);
}

.files li {
	display: flex;
	flex-direction: column;
	padding-block: calc(var(--default-grid-baseline) * 2);
	border-bottom: 1px solid var(--color-border);
	overflow-wrap: anywhere;
}
</style>
