<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ia-page">
		<h2>Buscar en documentos</h2>
		<template v-if="turns.length > 0">
			<div class="ia-chips">
				<NcButton variant="secondary" @click="startOver">
					<template #icon>
						<NcIconSvgWrapper :path="mdiPlus" />
					</template>
					Nueva pregunta
				</NcButton>
			</div>
			<div ref="turns">
				<SearchTurn
					v-for="turn in turns"
					:key="turn.id"
					:asked="turn"
					:selected="selected"
					:admin="admin"
					@read="$emit('read', $event)" />
			</div>
		</template>
		<form v-if="state !== 'opening'" class="ia-ask" @submit.prevent="ask">
			<label for="ia-question">{{ turns.length === 0 ? '¿Qué necesitas saber?' : 'Sigue preguntando sobre este tema' }}</label>
			<p v-if="kept !== null" class="ia-hint">
				{{ kept.length === 0 ? 'Ya no puedo buscar en las carpetas que elegiste.' : `Buscar en: ${kept.map(folderName).join(', ')}` }}
			</p>
			<div class="ia-ask__row">
				<NcTextField
					id="ia-question"
					ref="question"
					v-model="question"
					labelOutside />
				<NcButton type="submit" variant="primary">
					<template #icon>
						<NcIconSvgWrapper :path="mdiMagnify" />
					</template>
					Buscar
				</NcButton>
			</div>
		</form>
		<!-- Outside the form: there, Enter on a folder would ask. -->
		<SearchFoldersPicker v-if="state !== 'opening' && turns.length === 0" v-model="picked" />

		<template v-if="state === 'start'">
			<p v-for="line in night" :key="line" class="ia-night">
				<NcIconSvgWrapper :path="mdiClockOutline" />
				<span class="ia-hint">{{ line }}</span>
			</p>
		</template>
		<section v-if="state === 'start' && saved.topics?.length > 0">
			<h3>Retoma una pregunta</h3>
			<ul aria-label="Retoma una pregunta">
				<NcListItem
					v-for="one in saved.topics.slice(0, 3)"
					:key="one.id"
					:name="one.question"
					:href="`#buscar/${one.id}`"
					:details="dayText(one.askedAt)"
					@click="openHere($event, `#buscar/${one.id}`)" />
			</ul>
		</section>
		<ol v-if="state === 'start'" class="ia-steps">
			<li v-for="(step, index) in STEPS" :key="step.name">
				<NcIconSvgWrapper :path="step.icon" :size="26" />
				<div>
					<strong>{{ index + 1 }}. {{ step.name }}.</strong>
					<div>{{ step.text }}</div>
				</div>
			</li>
		</ol>
		<div class="ia-status" role="status">
			<NcLoadingIcon v-if="state === 'loading'" name="Buscando" :size="44" />
			<NcLoadingIcon v-else-if="state === 'opening'" name="Abriendo tu pregunta" :size="44" />
			<span v-else-if="state === 'done' && !turns.at(-1).count" class="hidden-visually">{{ found === 1 ? '1 fuente' : `${found} fuentes` }}</span>
		</div>
		<NcNoteCard v-if="state === 'failed'" type="error">
			{{ failure }}
		</NcNoteCard>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import SearchFoldersPicker from './SearchFoldersPicker.vue'
import SearchTurn from './SearchTurn.vue'
import { ocsGet, ocsPost, refusal } from './api.js'
import { mdiClockOutline, mdiMagnify, mdiOpenInNew, mdiPlus, mdiTextBoxOutline } from './icons.js'
import { openHere } from './page.js'
import { dayText, folderName, goTo, loadTopics, nightLines, saved } from './search.js'

/** What a person does here, before their first Question. */
const STEPS = [
	{ icon: mdiMagnify, name: 'Pregunta', text: 'Con tus palabras.' },
	{ icon: mdiTextBoxOutline, name: 'Lee la fuente', text: 'Verás la cita exacta.' },
	{ icon: mdiOpenInNew, name: 'Abre el archivo', text: 'Confirma la respuesta.' },
]

/** «Buscar en documentos»: the Questions of a Topic, one under the other, and where to ask the next one. */
export default {
	name: 'SearchHome',
	components: { NcButton, NcIconSvgWrapper, NcListItem, NcLoadingIcon, NcNoteCard, NcTextField, SearchFoldersPicker, SearchTurn },
	props: {
		/** The Answer source whose text the panel shows, or null. */
		selected: { type: Object, default: null },
		/** The Topic to open, by its first Question's id, or null for the start. */
		topic: { type: Number, default: null },
		/** Whether the person administers «IA»; null until it is known. */
		admin: { type: Boolean, default: false },
	},

	emits: ['read'],
	setup: () => ({ STEPS, dayText, folderName, mdiClockOutline, mdiMagnify, mdiPlus, openHere, saved }),
	/**
	 * picked: the ids of the team folders to search the next Topic in, none for all that is theirs; night: what the start
	 * says of the documents that wait for it.
	 */
	data: () => ({ question: '', picked: [], night: [], state: 'start', turns: [], failure: null, asked: 0 }),
	computed: {
		/** How many Answer sources the last Question found. */
		found() {
			return this.turns.at(-1).passages.length
		},

		/** The paths of the Topic's folders that are left, or null when it is searched in all that is theirs. */
		kept() {
			return this.turns.at(-1)?.folders ?? null
		},
	},

	watch: {
		topic: 'open',
	},

	created() {
		this.open()
	},

	unmounted() {
		// What still comes is dropped.
		this.asked++
	},

	methods: {
		/** Shows the Topic the page's address names, or the start. */
		async open() {
			const asked = ++this.asked
			this.turns = []
			this.question = ''
			this.picked = []
			if (this.topic === null) {
				this.state = 'start'
				loadTopics()
				this.loadNight()
				return
			}
			this.state = 'opening'
			let turns = []
			let failure = null
			try {
				turns = (await ocsGet(`topics/${this.topic}`)).questions
			} catch (error) {
				console.error('ia: a topic did not open', error.response?.status)
				failure = refusal(error) ?? 'No se pudo abrir tu pregunta. Vuelve a intentarlo en un momento.'
			}
			// A topic that comes after another one was asked for is dropped.
			if (asked !== this.asked) {
				return
			}
			this.turns = turns
			this.failure = failure
			this.state = failure === null ? 'done' : 'failed'
			if (failure === null) {
				await this.$nextTick()
				goTo(this.$refs.turns.firstElementChild)
			}
		},

		/** Reads what waits for the night, once the start is drawn: the question doesn't wait for it. */
		async loadNight() {
			const asked = this.asked
			this.night = []
			await this.$nextTick()
			let night = []
			try {
				night = nightLines(await ocsGet('search/waiting'))
			} catch (error) {
				console.error('ia: what waits for the night did not load', error.response?.status)
			}
			// What comes after a question was asked or the start was opened again is dropped.
			if (asked === this.asked) {
				this.night = night
			}
		},

		async ask() {
			const asked = ++this.asked
			const text = this.question
			this.state = 'loading'
			// The panel closes: the new Question is what comes into view.
			this.$emit('read', null)
			let state = 'done'
			let question = null
			let failure = null
			try {
				question = await ocsPost('search', { question: text, topic: this.turns[0]?.id, folders: this.picked.length === 0 ? null : this.picked })
			} catch (error) {
				// The status alone: the error holds the question.
				console.error('ia: a search failed', error.response?.status)
				state = 'failed'
				failure = refusal(error) ?? 'No se pudo buscar. Espera un momento y vuelve a intentarlo.'
			}
			// An answer that comes after another question was asked is dropped.
			if (asked !== this.asked) {
				return
			}
			if (question !== null) {
				this.turns.push(question)
			}
			this.state = state
			this.failure = failure
			// Whoever is already writing the next one goes on.
			if (question !== null && this.question === text) {
				this.question = ''
				await this.$nextTick()
				goTo(this.$refs.turns.lastElementChild)
			}
		},

		startOver() {
			this.$emit('read', null)
			if (this.topic === null) {
				this.open()
			} else {
				window.location.hash = '#buscar'
			}
			this.$refs.question.focus()
		},
	},
}
</script>

<style scoped>
.ia-ask {
	margin-block: calc(var(--default-grid-baseline) * 4) calc(var(--default-grid-baseline) * 6);
}

.ia-ask label {
	display: block;
	margin-block-end: calc(var(--default-grid-baseline) * 2);
	font-weight: bold;
}

.ia-ask p {
	margin-block-end: calc(var(--default-grid-baseline) * 2);
	overflow-wrap: anywhere;
}

.ia-ask__row {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
}

.ia-ask__row > :first-child {
	flex: 1 1 calc(var(--default-grid-baseline) * 50);
	width: auto;
}

.ia-night {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
	overflow-wrap: anywhere;
}

.ia-steps,
.ia-status > * {
	margin-block-start: calc(var(--default-grid-baseline) * 6);
}

.ia-steps {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 4);
	grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--default-grid-baseline) * 50)), 1fr));
	padding: calc(var(--default-grid-baseline) * 4);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container);
	list-style: none;
}

.ia-steps li {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 3);
	align-items: center;
}
</style>
