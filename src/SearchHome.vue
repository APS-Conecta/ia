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
			<div ref="topic">
				<SearchTurn
					v-for="turn in turns"
					:key="turn.id"
					:asked="turn"
					:selected="selected"
					@read="$emit('read', $event)" />
			</div>
		</template>
		<form class="ia-ask" @submit.prevent="ask">
			<label for="ia-question">{{ turns.length === 0 ? '¿Qué necesitas saber?' : 'Sigue preguntando sobre este tema' }}</label>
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
			<span v-else-if="state === 'done'" class="hidden-visually">{{ found === 1 ? '1 fuente' : `${found} fuentes` }}</span>
		</div>
		<NcNoteCard v-if="state === 'failed'" type="error">
			{{ failure }}
		</NcNoteCard>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import SearchTurn from './SearchTurn.vue'
import { ocsPost, refusal } from './api.js'
import { mdiMagnify, mdiOpenInNew, mdiPlus, mdiTextBoxOutline } from './icons.js'
import { goTo } from './search.js'

/** What a person does here, before their first Question. */
const STEPS = [
	{ icon: mdiMagnify, name: 'Pregunta', text: 'Con tus palabras.' },
	{ icon: mdiTextBoxOutline, name: 'Lee la fuente', text: 'Verás la cita exacta.' },
	{ icon: mdiOpenInNew, name: 'Abre el archivo', text: 'Confirma la respuesta.' },
]

/** «Buscar en documentos»: the Questions of a Topic, one under the other, and where to ask the next one. */
export default {
	name: 'SearchHome',
	components: { NcButton, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard, NcTextField, SearchTurn },
	props: {
		/** The Answer source whose text the panel shows, or null. */
		selected: { type: Object, default: null },
	},

	emits: ['read'],
	setup: () => ({ STEPS, mdiMagnify, mdiPlus }),
	data: () => ({ question: '', state: 'start', turns: [], failure: null, asked: 0 }),
	computed: {
		/** How many Answer sources the last Question found. */
		found() {
			return this.turns.at(-1).passages.length
		},
	},

	unmounted() {
		// What still comes is dropped.
		this.asked++
	},

	methods: {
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
				question = await ocsPost('search', { question: text, topic: this.turns[0]?.id })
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
				goTo(this.$refs.topic.lastElementChild)
			}
		},

		startOver() {
			this.asked++
			this.turns = []
			this.question = ''
			this.state = 'start'
			this.$emit('read', null)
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

.ia-ask__row {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
}

.ia-ask__row > :first-child {
	flex: 1 1 calc(var(--default-grid-baseline) * 50);
	width: auto;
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
