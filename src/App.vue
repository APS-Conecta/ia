<template>
	<NcContent appName="ia">
		<!-- The navigation lists only what works; each later section adds its entry here. -->
		<NcAppNavigation aria-label="IA">
			<template #list>
				<NcAppNavigationNew text="Revisar un documento" @click="pick">
					<template #icon>
						<NcIconSvgWrapper :path="mdiPlus" />
					</template>
				</NcAppNavigationNew>
				<NcAppNavigationItem name="Para ti" href="#" :active="view.name === 'para-ti'">
					<template #icon>
						<NcIconSvgWrapper :path="mdiStarOutline" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem
					name="Boletines"
					href="#boletines"
					:active="view.name === 'boletines'"
					:allowCollapse="bulletins.length > 0"
					:open="true">
					<template #icon>
						<NcIconSvgWrapper :path="mdiNewspaperVariantOutline" />
					</template>
					<NcAppNavigationItem
						v-for="bulletin in bulletins"
						:key="bulletin.id"
						:name="bulletin.name"
						:href="`#boletines/${bulletin.id}`"
						:active="view.name === 'boletin' && view.id === bulletin.id" />
				</NcAppNavigationItem>
				<NcAppNavigationItem name="Revisiones" href="#revisiones" :active="view.name === 'revisiones' || view.name === 'revision'">
					<template #icon>
						<NcIconSvgWrapper :path="mdiFileDocumentCheckOutline" />
					</template>
				</NcAppNavigationItem>
				<!-- Only while it is on for the caller and a provider takes the Speech model's tasks. -->
				<NcAppNavigationItem
					v-if="escriba"
					name="Escriba Virtual"
					href="#escriba"
					:active="view.name.startsWith('escriba') && view.name !== 'escriba-configuracion'"
					:open="true">
					<template #icon>
						<NcIconSvgWrapper :path="mdiMicrophoneMessage" />
					</template>
					<NcAppNavigationItem name="Configuración" href="#escriba/configuracion" :active="view.name === 'escriba-configuracion'" />
				</NcAppNavigationItem>
				<!-- Only Editors see this part. -->
				<template v-if="editorGroups.length > 0">
					<NcAppNavigationCaption name="Para editores" />
					<NcAppNavigationItem name="Documentos" href="#documentos" :active="view.name === 'documentos'">
						<template #icon>
							<NcIconSvgWrapper :path="mdiFileDocumentOutline" />
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem name="Acciones automáticas" href="#acciones" :active="view.name === 'acciones'">
						<template #icon>
							<NcIconSvgWrapper :path="mdiRobotOutline" />
						</template>
					</NcAppNavigationItem>
				</template>
			</template>
			<template #footer>
				<!-- For admins and the groups Settings\Admin is delegated to. -->
				<ul v-if="admin">
					<NcAppNavigationItem name="Configuración" href="#configuracion" :active="view.name === 'configuracion'">
						<template #icon>
							<NcIconSvgWrapper :path="mdiCogOutline" />
						</template>
					</NcAppNavigationItem>
				</ul>
			</template>
		</NcAppNavigation>

		<NcAppContent :pageHeading="HEADINGS[view.name]">
			<!-- While this page records a Meeting, anywhere in «IA»: back to the recording. -->
			<div v-if="recording.meeting !== null" class="ia-recording">
				<NcButton :href="`#escriba/${recording.meeting}`" variant="tertiary" title="Volver a la grabación">
					<template #icon>
						<NcIconSvgWrapper :path="recording.paused ? mdiPause : mdiRecordRec" />
					</template>
					{{ recording.paused ? 'En pausa' : 'Grabando' }} · {{ clock(recording.seconds) }}
				</NcButton>
			</div>
			<ParaTi v-if="view.name === 'para-ti'" />
			<BulletinList
				v-else-if="view.name === 'boletines'"
				:bulletins="bulletins"
				:editor="editorGroups.length > 0"
				@create="sidebar = { kind: 'bulletin', id: null }" />
			<BulletinPage
				v-else-if="view.name === 'boletin'"
				:id="view.id"
				:key="view.id"
				:edition="view.edition"
				:version="version"
				@edit="sidebar = { kind: 'bulletin', id: $event }" />
			<ActionList
				v-else-if="view.name === 'acciones'"
				:version="version"
				@create="sidebar = { kind: 'action', id: null }"
				@edit="sidebar = { kind: 'action', id: $event }" />
			<DocumentList
				v-else-if="view.name === 'documentos'"
				:selected="sidebar?.kind === 'document' ? sidebar.id : null"
				@open="sidebar = { kind: 'document', id: $event }" />
			<ReviewList v-else-if="view.name === 'revisiones'" />
			<EscribaHome v-else-if="view.name === 'escriba'" :version="version" @open="sidebar = { kind: 'meeting', id: $event }" />
			<EscribaNew v-else-if="view.name === 'escriba-nueva'" />
			<EscribaDestinations v-else-if="view.name === 'escriba-configuracion'" :admin="admin" />
			<EscribaMeeting v-else-if="view.name === 'escriba-reunion'" :id="view.id" :key="view.id" />
			<Configuracion v-else-if="view.name === 'configuracion'" :tab="view.tab" />
			<ReviewReport v-else :id="view.id" :key="view.id" />
		</NcAppContent>
		<BulletinSidebar
			v-if="sidebar?.kind === 'bulletin'"
			:id="sidebar.id"
			:key="sidebar.id ?? 'new'"
			:editorGroups="editorGroups"
			@close="sidebar = null"
			@saved="saved"
			@deleted="deleted" />
		<ActionSidebar
			v-else-if="sidebar?.kind === 'action'"
			:id="sidebar.id"
			:key="'action' + (sidebar.id ?? 'new')"
			:editorGroups="editorGroups"
			@close="sidebar = null"
			@saved="actionsChanged"
			@deleted="actionsChanged" />
		<DocumentSidebar
			v-else-if="sidebar?.kind === 'document'"
			:id="sidebar.id"
			:key="'document' + sidebar.id"
			@close="sidebar = null"
			@review="review" />
		<EscribaSidebar
			v-else-if="sidebar?.kind === 'meeting'"
			:id="sidebar.id"
			:key="'meeting' + sidebar.id"
			@close="sidebar = null"
			@changed="version++" />
	</NcContent>
</template>

<script>
import { getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { FileType } from '@nextcloud/files'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationNew from '@nextcloud/vue/components/NcAppNavigationNew'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import ActionList from './ActionList.vue'
import ActionSidebar from './ActionSidebar.vue'
import BulletinList from './BulletinList.vue'
import BulletinPage from './BulletinPage.vue'
import BulletinSidebar from './BulletinSidebar.vue'
import Configuracion from './Configuracion.vue'
import DocumentList from './DocumentList.vue'
import DocumentSidebar from './DocumentSidebar.vue'
import EscribaDestinations from './EscribaDestinations.vue'
import EscribaHome from './EscribaHome.vue'
import EscribaMeeting from './EscribaMeeting.vue'
import EscribaNew from './EscribaNew.vue'
import EscribaSidebar from './EscribaSidebar.vue'
import ParaTi from './ParaTi.vue'
import ReviewList from './ReviewList.vue'
import ReviewReport from './ReviewReport.vue'
import { ocsGet, ocsPost } from './api.js'
import { clock, recording } from './escriba.js'
import { mdiCogOutline, mdiFileDocumentCheckOutline, mdiFileDocumentOutline, mdiMicrophoneMessage, mdiNewspaperVariantOutline, mdiPause, mdiPlus, mdiRecordRec, mdiRobotOutline, mdiStarOutline } from './icons.js'
import { askInstructions } from './reviewInstructions.js'
import { reads, requestedText, requestFailedText } from './reviews.js'

import '@nextcloud/dialogs/style.css'

/** Each place's page heading, for screen readers. */
const HEADINGS = { 'para-ti': 'Para ti', boletines: 'Boletines', boletin: 'Boletines', revisiones: 'Revisiones', revision: 'Revisiones', documentos: 'Documentos', acciones: 'Acciones automáticas', escriba: 'Escriba Virtual', 'escriba-nueva': 'Escriba Virtual', 'escriba-configuracion': 'Escriba Virtual', 'escriba-reunion': 'Escriba Virtual', configuracion: 'Configuración' }

/**
 * The page's place, from the URL's hash: a section, one Bulletin or one Review in it, one of a
 * Bulletin's Editions, «Escriba Virtual»'s «Nueva acta», «Configuración» or one Meeting, or one tab
 * of «IA»'s «Configuración».
 *
 * @param hash
 */
function viewOf(hash) {
	const [section, id, edition] = hash.replace(/^#\/?/, '').split('/')
	if (section === 'configuracion') {
		return { name: section, tab: id === 'estado' ? 'estado' : 'general' }
	}
	if (section === 'acciones' || section === 'documentos') {
		return { name: section }
	}
	if (section === 'escriba') {
		if (id === 'nueva' || id === 'configuracion') {
			return { name: `escriba-${id}` }
		}
		return /^\d+$/.test(id ?? '') ? { name: 'escriba-reunion', id: Number(id) } : { name: 'escriba' }
	}
	const one = { boletines: 'boletin', revisiones: 'revision' }[section]
	if (one === undefined) {
		return { name: 'para-ti' }
	}
	if (!/^\d+$/.test(id ?? '')) {
		return { name: section }
	}
	return { name: one, id: Number(id), edition: one === 'boletin' && /^\d+$/.test(edition ?? '') ? Number(edition) : null }
}

export default {
	name: 'App',
	components: { ActionList, ActionSidebar, BulletinList, BulletinPage, BulletinSidebar, Configuracion, DocumentList, DocumentSidebar, EscribaDestinations, EscribaHome, EscribaMeeting, EscribaNew, EscribaSidebar, NcAppContent, NcAppNavigation, NcAppNavigationCaption, NcAppNavigationItem, NcAppNavigationNew, NcButton, NcContent, NcIconSvgWrapper, ParaTi, ReviewList, ReviewReport },
	setup: () => ({ HEADINGS, clock, mdiCogOutline, mdiFileDocumentCheckOutline, mdiFileDocumentOutline, mdiMicrophoneMessage, mdiNewspaperVariantOutline, mdiPause, mdiPlus, mdiRecordRec, mdiRobotOutline, mdiStarOutline, recording }),
	data: () => ({ view: viewOf(window.location.hash), editorGroups: [], admin: false, escriba: false, bulletins: [], sidebar: null, version: 0 }),
	async mounted() {
		window.addEventListener('hashchange', this.follow)
		try {
			const me = await ocsGet('me')
			this.editorGroups = me.editorGroups
			this.admin = me.admin
			this.escriba = me.escriba
		} catch (error) {
			console.error('ia: who the caller is did not load', error)
		}
		this.loadBulletins()
	},

	unmounted() {
		window.removeEventListener('hashchange', this.follow)
	},

	methods: {
		follow() {
			this.view = viewOf(window.location.hash)
			// A document's sidebar belongs to «Documentos», and an Acta's to «Escriba Virtual»'s home: their links lead elsewhere.
			if (this.sidebar?.kind === 'document' || this.sidebar?.kind === 'meeting') {
				this.sidebar = null
			}
		},

		async loadBulletins() {
			try {
				this.bulletins = (await ocsGet('bulletins')).bulletins
			} catch (error) {
				console.error('ia: «Boletines» did not load', error)
			}
		},

		async saved(id) {
			this.sidebar = null
			this.version++
			await this.loadBulletins()
			window.location.hash = `#boletines/${id}`
		},

		actionsChanged() {
			this.sidebar = null
			this.version++
		},

		async deleted() {
			this.sidebar = null
			await this.loadBulletins()
			window.location.hash = '#boletines'
		},

		async pick() {
			const picker = getFilePickerBuilder('Revisar un documento')
				.setMultiSelect(false)
				// Folders to find a file in, and the files «IA» reads.
				.setFilter((node) => node.type === FileType.Folder || reads(node))
				.addButton({ label: 'Revisar', variant: 'primary', callback: ([node]) => this.review(node.fileid) })
				.build()
			try {
				await picker.pick()
			} catch {
				// Closed without a choice.
			}
		},

		async review(fileId) {
			const instructions = await askInstructions()
			if (instructions === undefined) {
				return
			}
			try {
				const requested = await ocsPost('reviews', { fileId, instructions })
				window.location.hash = `#revisiones/${requested.review.id}`
				showSuccess(requestedText(requested))
			} catch (error) {
				showError(requestFailedText(error))
			}
		},
	},
}
</script>

<style>
/* «IA»'s page parts, shared by its views, unscoped and prefixed «ia-»: Nextcloud's variables only.
   NcAppNavigation's toggle sits in the content's top corner, open or folded: the title starts
   beside it, never under it (Estadística's heading). */
.ia-page h2 {
	display: flex;
	align-items: center;
	min-height: var(--default-clickable-area);
	margin: var(--app-navigation-padding) 0 0;
	padding-inline: calc(var(--default-clickable-area) + var(--default-grid-baseline) * 3) 24px;
}

/* The way back to the recording, above every view while this page records. */
.ia-recording {
	position: sticky;
	top: 0;
	z-index: 2;
	display: flex;
	justify-content: flex-end;
	padding: var(--app-navigation-padding);
	background: var(--color-main-background);
}

/* NcSelect's own margin rule (.v-select.select) outranks the first selector. */
.ia-page > :not(h2),
.ia-page > .v-select.select {
	margin-inline: calc(var(--default-grid-baseline) * 6);
}

.ia-page h3 {
	margin-block: calc(var(--default-grid-baseline) * 6) calc(var(--default-grid-baseline) * 2);
}

.ia-lead,
.ia-hint {
	color: var(--color-text-maxcontrast);
}

.ia-form {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
}

.ia-chips {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
}

.ia-finding {
	padding-block: calc(var(--default-grid-baseline) * 4);
	border-bottom: 1px solid var(--color-border);
}

.ia-finding blockquote {
	margin: calc(var(--default-grid-baseline) * 2) 0;
	padding-inline-start: calc(var(--default-grid-baseline) * 3);
	border-inline-start: 3px solid var(--color-border-maxcontrast);
}

.ia-suggestion {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: flex-start;
}
</style>
