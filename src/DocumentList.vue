<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ia-page">
		<div class="heading">
			<h2>Documentos</h2>
			<NcButton
				v-if="!watched && list !== null && list.count > 0"
				variant="secondary"
				:disabled="documents.length === 0 || downloading"
				@click="download">
				<template #icon>
					<NcIconSvgWrapper :path="mdiDownload" />
				</template>
				Descargar Excel
			</NcButton>
		</div>
		<div
			v-if="editor"
			class="ia-chips choice"
			role="group"
			aria-label="Qué documentos ver">
			<NcButton :variant="watched ? 'secondary' : 'primary'" :aria-pressed="!watched" @click="go(listAddress({}))">
				Todos
			</NcButton>
			<NcButton :variant="watched ? 'primary' : 'secondary'" :aria-pressed="watched" @click="go(WATCHED)">
				De tus boletines y acciones
			</NcButton>
		</div>
		<WatchedDocuments v-if="watched" :selected="selected" @open="$emit('open', $event)" />
		<div
			v-else
			ref="list"
			tabindex="-1"
			class="list">
			<template v-if="list !== null">
				<div class="types" role="group" aria-label="Tipo de documento">
					<NcButton
						v-for="[key, label, count] in types"
						:key="label"
						wide
						alignment="start"
						:variant="type === key ? 'primary' : 'secondary'"
						:aria-pressed="type === key"
						@click="filter({ type: key })">
						<span class="types__count">{{ number(count) }}</span>
						<span class="types__label">{{ label }}</span>
					</NcButton>
				</div>
				<div class="filters">
					<div>
						<label for="ia-document-name">Nombre</label>
						<NcTextField
							id="ia-document-name"
							v-model="name"
							labelOutside
							placeholder="Buscar por nombre" />
					</div>
					<NcSelect
						:modelValue="chosen(teams, team, 'Equipo sin documentos')"
						inputLabel="Equipo"
						label="name"
						:options="teams"
						:clearable="false"
						@update:modelValue="filter({ team: $event.id })" />
					<NcSelect
						:modelValue="chosen(years, year, String(year))"
						inputLabel="Año"
						label="name"
						:options="years"
						:clearable="false"
						@update:modelValue="filter({ year: $event.id })" />
				</div>
				<div v-if="folders !== null" class="ia-chips">
					<NcIconSvgWrapper :path="mdiFolderOutline" />
					<span class="ia-hint">Solo en {{ folders.length === 1 ? '1 carpeta elegida' : `${folders.length} carpetas elegidas` }}.</span>
					<NcButton variant="secondary" @click="everyFolder">
						Ver todas
					</NcButton>
				</div>
				<LeftOutFolders start="Sin contar" :folders="list.leftOut" :admin="admin" />
			</template>
			<table v-if="documents.length > 0">
				<thead>
					<tr>
						<th>Documento</th>
						<th>Tipo</th>
						<th>Equipo</th>
						<th>Fecha</th>
					</tr>
				</thead>
				<tbody ref="rows">
					<tr v-for="document in documents" :key="document.fileId">
						<td>
							<!-- In another tab: this one keeps the list and its filters. -->
							<a :href="generateUrl(`/f/${document.fileId}`)" target="_blank" rel="noreferrer noopener"><strong>{{ document.name }}</strong></a>
							<div class="ia-hint">
								{{ folderName(document.folder.slice(1)) }}
							</div>
						</td>
						<td>
							<NcSelect
								v-if="admin"
								:modelValue="chosen(CHOICES, document.type)"
								:inputId="`ia-type-${document.fileId}`"
								:ariaLabelCombobox="`Tipo de ${document.name}`"
								label="name"
								:options="CHOICES"
								:searchable="false"
								:clearable="false"
								@update:modelValue="correct(document.fileId, $event.id)" />
							<template v-else>
								{{ TYPES[document.type] }}
							</template>
							<div v-if="document.corrected" class="ia-hint">
								Corregido
							</div>
						</td>
						<td>{{ document.team.name }}</td>
						<td>{{ fullDate(document.date) }}</td>
					</tr>
				</tbody>
			</table>
			<NcEmptyContent v-else-if="state === 'ready'" name="Ningún documento" :description="hint">
				<template #icon>
					<NcIconSvgWrapper :path="mdiFileDocumentOutline" />
				</template>
			</NcEmptyContent>
			<div role="status">
				<NcLoadingIcon v-if="state === 'loading'" name="Cargando los documentos" :size="44" />
				<span v-else-if="state === 'ready'" class="hidden-visually">{{ list.count === 1 ? '1 documento' : `${number(list.count)} documentos` }}</span>
			</div>
			<NcNoteCard v-if="state === 'failed'" type="error">
				{{ failure }}
			</NcNoteCard>
			<NcButton v-if="documents.length > 0 && documents.length < list.count" variant="secondary" @click="more">
				Ver más
			</NcButton>
			<p class="ia-hint">
				La lista se actualiza cada noche. Reúne las carpetas de equipo que puedes abrir, sin archivos personales.
			</p>
		</div>
	</div>
</template>

<script>
import { showError, showUndo } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LeftOutFolders from './LeftOutFolders.vue'
import WatchedDocuments from './WatchedDocuments.vue'
import { ocsPost, ocsPostBlob, ocsPut, refusal } from './api.js'
import { fullDate } from './bulletins.js'
import { listAddress, TYPES, WATCHED } from './documents.js'
import { mdiDownload, mdiFileDocumentOutline, mdiFolderOutline } from './icons.js'
import { number } from './page.js'
import { folderName } from './search.js'

/** Milliseconds without a key after which the person has stopped typing. */
const TYPED = 400
/** The Document types, as a document's choice has them. */
const CHOICES = Object.entries(TYPES).map(([id, name]) => ({ id, name }))
/** What no filter by team, or by year, is called. */
const ANY = { id: null, name: 'Todos' }

/** «Documentos»: the Document list, its counts and its filters, for whoever uses «IA», with the correction of a type for whoever administers it; and, for Editors, the documents their groups watch. */
export default {
	name: 'DocumentList',
	components: { LeftOutFolders, NcButton, NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard, NcSelect, NcTextField, WatchedDocuments },
	props: {
		/** The Document type, the id of the team's folder and the year that the page's address says; null for any. */
		type: { type: String, default: null },
		team: { type: Number, default: null },
		year: { type: Number, default: null },
		/** The ids of the team folders to list alone, those picked for a question, or null for all. */
		folders: { type: Array, default: null },
		/** Whether the person is an Editor, and whether they see the documents their groups watch. */
		editor: { type: Boolean, default: false },
		watched: { type: Boolean, default: false },
		/** Whether the person administers «IA»; null until it is known. */
		admin: { type: Boolean, default: false },
		/** The watched document open in the sidebar, or null. */
		selected: { type: Number, default: null },
	},

	emits: ['open'],
	setup: () => ({ CHOICES, TYPES, WATCHED, folderName, fullDate, generateUrl, listAddress, mdiDownload, mdiFileDocumentOutline, mdiFolderOutline }),
	/**
	 * list: the server's last answer; documents: those shown, of all the parts asked for; turn: once the last correction, or
	 * «Ver más», is over; toast: the last «Deshacer»; downloading: whether an Excel file is on its way; gone: whether the page is closed.
	 */
	data: () => ({ name: '', state: 'loading', list: null, documents: [], failure: null, asked: 0, timer: null, turn: Promise.resolve(), toast: null, downloading: false, gone: false }),
	computed: {
		/** What the page's address says of the list. */
		filters() {
			return { type: this.type, team: this.team, year: this.year, folders: this.folders }
		},

		/** All that it says. */
		place() {
			return [this.watched, listAddress(this.filters)].join()
		},

		types() {
			return [[null, 'Todos', this.list.ofAnyType], ...Object.entries(TYPES).map(([type, label]) => [type, label, this.list.types[type]])]
		},

		teams() {
			return [ANY, ...this.list.teams]
		},

		years() {
			return [ANY, ...this.list.years.map(({ year }) => ({ id: year, name: String(year) }))]
		},

		hint() {
			return Object.values(this.filters).every((value) => value === null) && this.name.trim() === ''
				? 'Aquí verás los de las carpetas de equipo que puedes abrir, cuando «IA» los haya leído.'
				: 'Cambia el nombre, el tipo, el equipo o el año.'
		},
	},

	watch: {
		place: 'load',
		name() {
			clearTimeout(this.timer)
			this.timer = setTimeout(this.load, TYPED)
		},
	},

	created() {
		this.load()
	},

	beforeUnmount() {
		this.gone = true
		this.toast?.hideToast()
	},

	unmounted() {
		clearTimeout(this.timer)
		// What still comes is dropped.
		this.asked++
	},

	methods: {
		number,

		/**
		 * The one of $options with this $id or, when no document the person can open has it, one called $name.
		 *
		 * @param options
		 * @param id
		 * @param name
		 */
		chosen: (options, id, name) => options.find((option) => option.id === id) ?? { id, name },

		go(address) {
			window.location.hash = address
		},

		filter(changed) {
			this.go(listAddress({ ...this.filters, ...changed }))
		},

		/** Lists all the person's folders again, with the focus on the list: the button leaves. */
		everyFolder() {
			this.filter({ folders: null })
			this.$refs.list.focus({ preventScroll: true })
		},

		/** Shows the first part of what the filters leave. */
		load() {
			clearTimeout(this.timer)
			this.documents = []
			if (this.watched) {
				this.asked++
				return
			}
			this.ask()
		},

		/** Downloads as an Excel file all the documents that the filters leave, not only those shown. */
		async download() {
			this.downloading = true
			try {
				const url = URL.createObjectURL(await ocsPostBlob('document-list/file', { ...this.filters, name: this.name }))
				Object.assign(document.createElement('a'), { href: url, download: 'Documentos.xlsx' }).click()
				URL.revokeObjectURL(url)
			} catch (error) {
				showError(refusal(error) ?? 'No se pudo descargar la lista. Inténtalo de nuevo.')
			}
			this.downloading = false
		},

		/**
		 * Asks for the part after the documents shown or, $again, for as many as are shown, which stay until all have come.
		 *
		 * @param again
		 */
		async ask(again = false) {
			const asked = ++this.asked
			const documents = again ? [] : [...this.documents]
			this.state = again ? this.state : 'loading'
			let list = null
			let failure = null
			let more = true
			try {
				while (more && asked === this.asked) {
					list = await ocsPost('document-list', { ...this.filters, name: this.name, offset: documents.length })
					// A document that came in meanwhile moves the next part: its first one is already here.
					const had = new Set(documents.map(({ fileId }) => fileId))
					const next = list.documents.filter(({ fileId }) => !had.has(fileId))
					documents.push(...next)
					more = again && next.length > 0 && documents.length < Math.min(this.documents.length, list.count)
				}
			} catch (error) {
				// The status alone: the error holds the name.
				console.error('ia: the document list did not load', error.response?.status)
				failure = refusal(error) ?? 'No se pudieron cargar los documentos. Recarga la página.'
			}
			// An answer that comes after something else was asked is dropped.
			if (asked !== this.asked) {
				return
			}
			if (failure === null) {
				this.list = list
				this.documents = documents
			} else if (again) {
				// What they were before may not be true.
				this.documents = []
			}
			this.failure = failure
			this.state = failure === null ? 'ready' : 'failed'
		},

		/**
		 * Does $act after what was asked for before: each asks for the list, and would drop the other's answer.
		 *
		 * @param act
		 */
		inTurn(act) {
			this.turn = this.turn.then(act)
		},

		/** Shows the next part, with the focus on its first document. */
		more() {
			this.inTurn(async () => {
				const shown = this.documents.length
				await this.ask()
				await this.$nextTick()
				this.$refs.rows?.querySelectorAll('a')[shown]?.focus()
			})
		},

		/**
		 * Has the document $id be of $type, null for the one that the rules say, and asks for the list again, whether the server
		 * took it or not. «Deshacer» puts back what the server had.
		 *
		 * @param id
		 * @param type
		 * @param undoing
		 */
		correct(id, type, undoing = false) {
			this.inTurn(async () => {
				const at = this.documents.findIndex(({ fileId }) => fileId === id)
				if (at !== -1 && type !== null) {
					// The choice shows at once.
					this.documents[at].type = type
				}
				try {
					const { before } = await ocsPut(`admin/document-list/${id}`, { type })
					if (!undoing && !this.gone) {
						this.toast?.hideToast()
						this.toast = showUndo('Tipo corregido. «IA» lo respeta desde ahora.', () => this.correct(id, before, true))
					}
				} catch (error) {
					showError(refusal(error) ?? 'No se pudo guardar. Inténtalo de nuevo.')
				}
				if (this.gone) {
					return
				}
				await this.ask(true)
				await this.$nextTick()
				// What had the focus left the page: «Deshacer», or a document that the filters don't hold any more.
				if (document.activeElement === document.body) {
					const choices = this.$refs.rows?.querySelectorAll('input') ?? []
					const next = document.getElementById(`ia-type-${id}`) ?? choices[Math.min(at, choices.length - 1)] ?? this.$refs.list
					next?.focus({ preventScroll: true })
				}
			})
		},
	},
}
</script>

<style scoped>
/* «Descargar Excel» at the end of the title's row, or under it where it doesn't fit. */
.heading {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: flex-end;
	margin-inline: 0 calc(var(--default-grid-baseline) * 3);
}

.heading h2 {
	flex: 1;
	padding-inline-end: calc(var(--default-grid-baseline) * 2);
}

.heading .button-vue {
	/* The title's own. */
	margin-block-start: var(--app-navigation-padding);
}

.choice {
	margin-block: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 4);
}

/* What the narrow layout measures: the page beside the navigation, not the window. */
.list {
	container-type: inline-size;
}

.list > * {
	margin-block-end: calc(var(--default-grid-baseline) * 4);
}

.types {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(calc(var(--default-grid-baseline) * 30), 1fr));
	gap: calc(var(--default-grid-baseline) * 2);
}

.types .button-vue {
	height: 100%;
	padding: calc(var(--default-grid-baseline) * 2);
	align-items: start;
}

.types :deep(.button-vue__text) {
	overflow-wrap: anywhere;
	text-align: start;
	white-space: normal;
}

.types__count,
.types__label {
	display: block;
}

.types__count {
	font-size: 1.6em;
	line-height: 1.3;
}

.types__label {
	font-weight: normal;
	line-height: 1.3;
}

.filters {
	display: grid;
	grid-template-columns: 2fr 1fr 1fr;
	gap: calc(var(--default-grid-baseline) * 3);
}

.filters .v-select.select {
	min-width: 0;
	margin: 0;
}

table {
	width: 100%;
	border-collapse: collapse;
	/* Nextcloud keeps a table's cells in one line. */
	white-space: normal;
}

th,
td {
	padding: calc(var(--default-grid-baseline) * 2);
	text-align: start;
	vertical-align: top;
	border-bottom: 1px solid var(--color-border);
	overflow-wrap: anywhere;
}

th {
	color: var(--color-text-maxcontrast);
}

td:not(:first-child) {
	/* A word or two in one piece. */
	min-width: calc(var(--default-grid-baseline) * 32);
}

td:last-child {
	white-space: nowrap;
}

td .v-select.select {
	/* All alike, with «Resoluciones y oficios» in one piece. */
	width: calc(var(--default-grid-baseline) * 58);
	min-width: 0;
	margin: 0;
}

.list:focus {
	/* Only the page puts the focus here. */
	outline: none;
}

td a {
	text-decoration: underline;
}

/* Two lines for each document: its name and folder, and what it is under them. */
@container (max-width: 700px) {
	.filters {
		grid-template-columns: repeat(auto-fit, minmax(calc(var(--default-grid-baseline) * 38), 1fr));
	}

	.filters > :first-child {
		grid-column: 1 / -1;
	}

	thead {
		position: absolute;
		clip-path: inset(50%);
	}

	tbody tr {
		display: flex;
		flex-wrap: wrap;
		gap: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 4);
		padding-block: calc(var(--default-grid-baseline) * 2);
		border-bottom: 1px solid var(--color-border);
	}

	td,
	td:not(:first-child) {
		min-width: 0;
		padding: 0;
		border: 0;
	}

	td:first-child {
		flex: 1 0 100%;
	}
}
</style>
