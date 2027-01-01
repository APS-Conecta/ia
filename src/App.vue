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
				<!-- Only while it is on for the caller, where the suite has its reader and Elasticsearch. -->
				<NcAppNavigationItem
					v-if="search"
					name="Buscar en documentos"
					href="#buscar"
					:active="view.name === 'buscar'"
					allowCollapse
					:open="true">
					<template #icon>
						<NcIconSvgWrapper :path="mdiMagnify" />
					</template>
					<NcAppNavigationItem name="Tus preguntas" href="#buscar/preguntas" :active="view.name === 'preguntas'" />
				</NcAppNavigationItem>
				<NcAppNavigationItem name="Documentos" href="#documentos" :active="view.name === 'documentos'">
					<template #icon>
						<NcIconSvgWrapper :path="mdiFileDocumentOutline" />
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
					:active="view.name.startsWith('escriba')">
					<template #icon>
						<NcIconSvgWrapper :path="mdiMicrophoneMessage" />
					</template>
				</NcAppNavigationItem>
				<!-- Only Editors see this part. -->
				<template v-if="editorGroups.length > 0">
					<NcAppNavigationCaption name="Para editores" />
					<NcAppNavigationItem name="Acciones automáticas" href="#acciones" :active="view.name === 'acciones'">
						<template #icon>
							<NcIconSvgWrapper :path="mdiRobotOutline" />
						</template>
					</NcAppNavigationItem>
				</template>
			</template>
			<template #footer>
				<!-- For those who administer «IA», and for whoever uses «Escriba Virtual»: their microphone and Destinations. -->
				<ul v-if="admin || escriba">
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
			<SearchHome
				v-else-if="view.name === 'buscar'"
				:topic="view.topic"
				:admin="admin"
				:selected="sidebar?.kind === 'passage' ? sidebar.source : null"
				@read="read" />
			<SearchHistory v-else-if="view.name === 'preguntas'" />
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
				:type="view.type"
				:team="view.team"
				:year="view.year"
				:folders="view.folders"
				:editor="editorGroups.length > 0"
				:watched="view.watched && editorGroups.length > 0"
				:admin="admin"
				:selected="sidebar?.kind === 'document' ? sidebar.id : null"
				@open="sidebar = { kind: 'document', id: $event }" />
			<ReviewList v-else-if="view.name === 'revisiones'" />
			<EscribaHome v-else-if="view.name === 'escriba'" :version="version" @open="sidebar = { kind: 'meeting', id: $event }" />
			<EscribaNew v-else-if="view.name === 'escriba-nueva'" />
			<EscribaMeeting v-else-if="view.name === 'escriba-reunion'" :id="view.id" :key="view.id" />
			<Configuracion v-else-if="view.name === 'configuracion'" :tab="view.tab" :admin="admin" />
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
		<PassageSidebar v-else-if="sidebar?.kind === 'passage'" :source="sidebar.source" @close="sidebar = null" />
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
import EscribaHome from './EscribaHome.vue'
import EscribaMeeting from './EscribaMeeting.vue'
import EscribaNew from './EscribaNew.vue'
import EscribaSidebar from './EscribaSidebar.vue'
import ParaTi from './ParaTi.vue'
import PassageSidebar from './PassageSidebar.vue'
import ReviewList from './ReviewList.vue'
import ReviewReport from './ReviewReport.vue'
import SearchHistory from './SearchHistory.vue'
import SearchHome from './SearchHome.vue'
import { ocsGet, ocsPost } from './api.js'
import { filtersOf, WATCHED } from './documents.js'
import { clock, recording } from './escriba.js'
import { mdiCogOutline, mdiFileDocumentCheckOutline, mdiFileDocumentOutline, mdiMagnify, mdiMicrophoneMessage, mdiNewspaperVariantOutline, mdiPause, mdiPlus, mdiRecordRec, mdiRobotOutline, mdiStarOutline } from './icons.js'
import { askInstructions } from './reviewInstructions.js'
import { reads, requestedText, requestFailedText } from './reviews.js'

import '@nextcloud/dialogs/style.css'

/** Each place's page heading, for screen readers. */
const HEADINGS = { 'para-ti': 'Para ti', buscar: 'Buscar en documentos', preguntas: 'Tus preguntas', boletines: 'Boletines', boletin: 'Boletines', revisiones: 'Revisiones', revision: 'Revisiones', documentos: 'Documentos', acciones: 'Acciones automáticas', escriba: 'Escriba Virtual', 'escriba-nueva': 'Escriba Virtual', 'escriba-reunion': 'Escriba Virtual', configuracion: 'Configuración' }

/**
 * The page's place, from the URL's hash: a section, one Bulletin or one Review in it, one of a
 * Bulletin's Editions, «Tus preguntas» or one Topic, «Documentos» with its filters or its part for Editors, «Escriba Virtual»'s «Nueva acta» or one Meeting, or one tab of
 * «Configuración», where the address «Escriba Virtual»'s own had also leads.
 *
 * @param hash
 */
function viewOf(hash) {
	const [path, query] = hash.replace(/^#\/?/, '').split('?')
	const [section, id, edition] = path.split('/')
	if (section === 'escriba' && id === 'configuracion') {
		return { name: 'configuracion', tab: 'escriba' }
	}
	if (section === 'configuracion') {
		return { name: section, tab: ['buscar', 'escriba', 'estado'].includes(id) ? id : 'general' }
	}
	if (section === 'buscar') {
		return id === 'preguntas' ? { name: 'preguntas' } : { name: section, topic: /^\d+$/.test(id ?? '') ? Number(id) : null }
	}
	if (section === 'documentos') {
		return { name: section, watched: `#${path}` === WATCHED, ...filtersOf(query) }
	}
	if (section === 'acciones') {
		return { name: section }
	}
	if (section === 'escriba') {
		if (id === 'nueva') {
			return { name: 'escriba-nueva' }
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
	components: { ActionList, ActionSidebar, BulletinList, BulletinPage, BulletinSidebar, Configuracion, DocumentList, DocumentSidebar, EscribaHome, EscribaMeeting, EscribaNew, EscribaSidebar, NcAppContent, NcAppNavigation, NcAppNavigationCaption, NcAppNavigationItem, NcAppNavigationNew, NcButton, NcContent, NcIconSvgWrapper, ParaTi, PassageSidebar, ReviewList, ReviewReport, SearchHistory, SearchHome },
	setup: () => ({ HEADINGS, clock, mdiCogOutline, mdiFileDocumentCheckOutline, mdiFileDocumentOutline, mdiMagnify, mdiMicrophoneMessage, mdiNewspaperVariantOutline, mdiPause, mdiPlus, mdiRecordRec, mdiRobotOutline, mdiStarOutline, recording }),
	data: () => ({ view: viewOf(window.location.hash), editorGroups: [], admin: null, escriba: false, search: false, bulletins: [], sidebar: null, version: 0 }),
	async mounted() {
		window.addEventListener('hashchange', this.follow)
		try {
			const me = await ocsGet('me')
			this.editorGroups = me.editorGroups
			this.admin = me.admin
			this.escriba = me.escriba
			this.search = me.search
		} catch (error) {
			console.error('ia: who the caller is did not load', error)
			this.admin = false
		}
		this.loadBulletins()
	},

	unmounted() {
		window.removeEventListener('hashchange', this.follow)
	},

	methods: {
		follow() {
			this.view = viewOf(window.location.hash)
			// A document's sidebar belongs to «Documentos», an Acta's to «Escriba Virtual»'s home and a Passage's to its answer: their links lead elsewhere.
			if (['document', 'meeting', 'passage'].includes(this.sidebar?.kind)) {
				this.sidebar = null
			}
		},

		/**
		 * Shows the text around an Answer source's quote, or closes it when there is none.
		 *
		 * @param source
		 */
		read(source) {
			if (source !== null) {
				this.sidebar = { kind: 'passage', source }
			} else if (this.sidebar?.kind === 'passage') {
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

/* A notice stands beside the open navigation, and @nextcloud/dialogs 7.5.0 takes it for open when it is closed: it looks for
   «app-navigation--close», and @nextcloud/vue writes «--closed». Below its 1024 px, where the navigation starts closed,
   «Deshacer» would stay outside a phone's screen. */
@media (max-width: 1023px) {
	body [class*='_toastContainer_navOpen_'] {
		left: var(--body-container-margin);
	}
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
