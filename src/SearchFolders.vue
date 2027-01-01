<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSettingsSection
		name="Carpetas"
		description="«IA» no lee por su cuenta una carpeta protegida, para nadie: no la usa en respuestas ni en boletines. La cambia quien responde por ella; Dirección y Subdirección, cualquiera.">
		<NcLoadingIcon v-if="state === 'loading'" :size="32" />
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudieron cargar las carpetas. Recarga la página.
		</NcNoteCard>
		<div v-else class="columns">
			<section v-for="(shown, title) in lists" :key="title">
				<h3>{{ title }}</h3>
				<ul :aria-label="title">
					<li v-for="folder in shown" :key="folder.id">
						<NcIconSvgWrapper :path="folder.protected ? mdiLockOutline : mdiFolderOutline" />
						<div class="folder">
							<strong>{{ name(folder) }}</strong>
							<div class="ia-hint">
								{{ folder.responsible === null ? 'Siempre protegida' : `Responde ${folder.responsible}` }}
							</div>
						</div>
						<NcButton
							v-if="folder.manages"
							:id="`ia-folder-${folder.id}`"
							:aria-label="`${folder.protected ? 'Permitir' : 'Proteger'} ${name(folder)}`"
							@click="change(folder)">
							{{ folder.protected ? 'Permitir' : 'Proteger' }}
						</NcButton>
					</li>
					<li v-if="shown.length === 0" class="ia-hint">
						Ninguna de las que puedes abrir.
					</li>
				</ul>
			</section>
		</div>
	</NcSettingsSection>
</template>

<script>
import { showError, showUndo } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import { ocsGet, ocsPut, refusal } from './api.js'
import { mdiFolderOutline, mdiLockOutline } from './icons.js'
import { folderName } from './search.js'

/**
 * «Carpetas»: the team folders the person can open, those «IA» uses and the Protected ones, each with who is responsible
 * for it, and for whoever may change it with the way to protect it or allow it.
 */
export default {
	name: 'SearchFolders',
	components: { NcButton, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard, NcSettingsSection },
	setup: () => ({ mdiFolderOutline, mdiLockOutline }),
	/** folders: as the server last answered them; saved: once the last change is over; toast: the last «Deshacer». */
	data: () => ({ state: 'loading', folders: [], saved: Promise.resolve(), toast: null }),
	computed: {
		lists() {
			return {
				'«IA» las usa': this.folders.filter((folder) => !folder.protected),
				Protegidas: this.folders.filter((folder) => folder.protected),
			}
		},
	},

	async mounted() {
		try {
			this.folders = (await ocsGet('admin/folders')).folders
			this.state = 'ready'
		} catch (error) {
			console.error('ia: the team folders did not load', error)
			this.state = 'failed'
		}
	},

	beforeUnmount() {
		this.toast?.hideToast()
	},

	methods: {
		name: (folder) => folderName(folder.path),

		async change(folder) {
			const protect = !folder.protected
			if (await this.save(folder.id, protect)) {
				this.toast?.hideToast()
				this.toast = showUndo(protect
					? `«IA» ya no lee ${this.name(folder)}.`
					: `«IA» ya puede leer ${this.name(folder)}. Sus archivos entran en la fila; los que tienen escaneos o muchas páginas esperan la noche.`, () => this.save(folder.id, !protect))
			}
		},

		/**
		 * Protects the folder $id, or allows it, after the change before: each is answered with the whole list. Answers
		 * whether the server took it.
		 *
		 * @param id
		 * @param protect
		 */
		save(id, protect) {
			this.saved = this.saved.then(async () => {
				try {
					this.folders = (await ocsPut(`admin/folders/${id}`, { protected: protect })).folders
				} catch (error) {
					showError(refusal(error) ?? 'No se pudo guardar. Inténtalo de nuevo.')
					return false
				}
				await this.$nextTick()
				// The button that had the focus went with its row: the folder is in the other list.
				if (document.activeElement === document.body) {
					document.getElementById(`ia-folder-${id}`)?.focus({ preventScroll: true })
				}
				return true
			})
			return this.saved
		},
	},
}
</script>

<style scoped>
.columns {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(100%, 300px), 1fr));
	gap: 0 calc(var(--default-grid-baseline) * 6);
}

li {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
	padding-block: calc(var(--default-grid-baseline) * 2);
	border-bottom: 1px solid var(--color-border);
}

.folder {
	flex: 1;
	min-width: 0;
	overflow-wrap: anywhere;
}
</style>
