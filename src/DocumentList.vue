<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ia-page">
		<h2>Documentos</h2>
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
		<div v-else class="list">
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
						<td>{{ TYPES[document.type] }}</td>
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
import { ocsPost, refusal } from './api.js'
import { fullDate } from './bulletins.js'
import { listAddress, TYPES, WATCHED } from './documents.js'
import { mdiFileDocumentOutline } from './icons.js'
import { folderName } from './search.js'

/** Milliseconds without a key after which the person has stopped typing. */
const TYPED = 400
/** What no filter by team, or by year, is called. */
const ANY = { id: null, name: 'Todos' }

/** «Documentos»: the Document list, its counts and its filters, for whoever uses «IA»; and, for Editors, the documents their groups watch. */
export default {
	name: 'DocumentList',
	components: { LeftOutFolders, NcButton, NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard, NcSelect, NcTextField, WatchedDocuments },
	props: {
		/** The Document type, the id of the team's folder and the year that the page's address says; null for any. */
		type: { type: String, default: null },
		team: { type: Number, default: null },
		year: { type: Number, default: null },
		/** Whether the person is an Editor, and whether they see the documents their groups watch. */
		editor: { type: Boolean, default: false },
		watched: { type: Boolean, default: false },
		/** Whether the person administers «IA»; null until it is known. */
		admin: { type: Boolean, default: false },
		/** The watched document open in the sidebar, or null. */
		selected: { type: Number, default: null },
	},

	emits: ['open'],
	setup: () => ({ TYPES, WATCHED, folderName, fullDate, generateUrl, listAddress, mdiFileDocumentOutline }),
	/** list: the server's last answer; documents: those shown, of all the parts asked for. */
	data: () => ({ name: '', state: 'loading', list: null, documents: [], failure: null, asked: 0, timer: null }),
	computed: {
		/** What the page's address says. */
		place() {
			return [this.watched, this.type, this.team, this.year].join()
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
			return this.type === null && this.team === null && this.year === null && this.name.trim() === ''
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

	unmounted() {
		clearTimeout(this.timer)
		// What still comes is dropped.
		this.asked++
	},

	methods: {
		number: (count) => count.toLocaleString('es-CL'),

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
			this.go(listAddress({ type: this.type, team: this.team, year: this.year, ...changed }))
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

		/** Asks for the part after the documents shown. */
		async ask() {
			const asked = ++this.asked
			this.state = 'loading'
			let list = null
			let failure = null
			try {
				list = await ocsPost('document-list', { type: this.type, team: this.team, year: this.year, name: this.name, offset: this.documents.length })
			} catch (error) {
				// The status alone: the error holds the name.
				console.error('ia: the document list did not load', error.response?.status)
				failure = refusal(error) ?? 'No se pudieron cargar los documentos. Recarga la página.'
			}
			// An answer that comes after something else was asked is dropped.
			if (asked !== this.asked) {
				return
			}
			if (list !== null) {
				this.list = list
				// A document that came in meanwhile moves the next part: its first one is already here.
				const shown = new Set(this.documents.map(({ fileId }) => fileId))
				this.documents.push(...list.documents.filter(({ fileId }) => !shown.has(fileId)))
			}
			this.failure = failure
			this.state = failure === null ? 'ready' : 'failed'
		},

		/** Shows the next part, with the focus on its first document. */
		async more() {
			const shown = this.documents.length
			await this.ask()
			await this.$nextTick()
			this.$refs.rows?.querySelectorAll('a')[shown]?.focus()
		},
	},
}
</script>

<style scoped>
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
