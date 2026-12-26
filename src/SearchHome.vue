<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ia-page">
		<h2>Buscar en documentos</h2>
		<form class="ia-ask" @submit.prevent="ask">
			<label for="ia-question">¿Qué necesitas saber?</label>
			<div class="ia-ask__row">
				<NcTextField id="ia-question" v-model="question" labelOutside />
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
			<NcEmptyContent
				v-else-if="state === 'done' && sources.length === 0"
				name="0 resultados en tus documentos"
				description="Prueba con otras palabras.">
				<template #icon>
					<NcIconSvgWrapper :path="mdiMagnify" />
				</template>
			</NcEmptyContent>
			<span v-else-if="state === 'done'" class="hidden-visually">{{ sources.length === 1 ? '1 fuente' : `${sources.length} fuentes` }}</span>
		</div>
		<NcNoteCard v-if="state === 'failed'" type="error">
			{{ failure }}
		</NcNoteCard>
		<!-- The answer goes beside the sources, or under them where there is no room. -->
		<div v-if="state === 'done' && sources.length > 0" class="ia-answer">
			<div>
				<SearchSources
					:sources="sources"
					:selected="selected"
					@answer="goToAnswer"
					@read="$emit('read', $event)" />
				<SearchAnswer
					ref="answer"
					:answer="answer"
					:lost="lost"
					@read="$emit('read', sources[$event - 1])" />
			</div>
		</div>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import SearchAnswer from './SearchAnswer.vue'
import SearchSources from './SearchSources.vue'
import { ocsGet, ocsPost, refusal } from './api.js'
import { mdiMagnify, mdiOpenInNew, mdiTextBoxOutline } from './icons.js'
import { POLL, underWay } from './reviews.js'

/** What a person does here, before their first Question. */
const STEPS = [
	{ icon: mdiMagnify, name: 'Pregunta', text: 'Con tus palabras.' },
	{ icon: mdiTextBoxOutline, name: 'Lee la fuente', text: 'Verás la cita exacta.' },
	{ icon: mdiOpenInNew, name: 'Abre el archivo', text: 'Confirma la respuesta.' },
]

/** «Buscar en documentos»: a Question, its Answer sources, and its Answer, looked at until it is written. */
export default {
	name: 'SearchHome',
	components: { NcButton, NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard, NcTextField, SearchAnswer, SearchSources },
	props: {
		/** The Answer source whose text the panel shows, or null. */
		selected: { type: Object, default: null },
	},

	emits: ['read'],
	setup: () => ({ STEPS, mdiMagnify }),
	data: () => ({ question: '', state: 'start', sources: [], answer: null, lost: false, failure: null, asked: 0, timer: null }),
	unmounted() {
		this.leave()
	},

	methods: {
		/** Drops whatever still comes for the last question; its number to know the next one's by. */
		leave() {
			clearTimeout(this.timer)
			return ++this.asked
		},

		async ask() {
			const asked = this.leave()
			this.state = 'loading'
			// The panel's source goes with the answer it was in.
			this.$emit('read', null)
			let state = 'done'
			let question = null
			let failure = null
			try {
				question = await ocsPost('search', { question: this.question })
			} catch (error) {
				// The status alone: the error holds the question.
				console.error('ia: a search failed', error.response?.status)
				state = 'failed'
				failure = refusal(error) ?? 'No se pudo buscar. Espera un momento y vuelve a intentarlo.'
			}
			// An answer that comes after another question was asked is dropped.
			if (asked === this.asked) {
				this.state = state
				this.failure = failure
				this.show(question)
			}
		},

		/**
		 * Shows a Question as the server gives it, and looks again while its Answer is under way.
		 *
		 * @param question
		 */
		show(question) {
			this.lost = false
			this.sources = (question?.passages ?? []).map((source, index) => ({ ...source, number: index + 1 }))
			this.answer = question?.answer
			if (question !== null && underWay(question.answer)) {
				this.lookLater(question.id)
			}
		},

		lookLater(id) {
			this.timer = setTimeout(() => this.look(id), POLL * 1000)
		},

		async look(id) {
			const asked = this.asked
			let question = null
			try {
				question = await ocsGet(`questions/${id}`)
			} catch (error) {
				console.error('ia: a look at an answer failed', error.response?.status)
			}
			if (asked !== this.asked) {
				return
			}
			if (question === null) {
				this.lost = true
				this.lookLater(id)
				return
			}
			if (question.passages.length < this.sources.length) {
				// The panel may show one that can't be opened any more, and the others' numbers change.
				this.$emit('read', null)
			}
			this.show(question)
		},

		goToAnswer() {
			this.$refs.answer.$el.scrollIntoView()
			this.$refs.answer.$el.focus({ preventScroll: true })
		},
	},
}
</script>

<style scoped>
.ia-ask {
	margin-block-start: calc(var(--default-grid-baseline) * 4);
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
.ia-answer > div {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 4);
}

.ia-steps,
.ia-status > * {
	margin-block-start: calc(var(--default-grid-baseline) * 6);
}

.ia-steps {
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

/* What SearchSources measures to know whether the answer stands beside it. */
.ia-answer {
	container-type: inline-size;
}

.ia-answer > div {
	grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--default-grid-baseline) * 105)), 1fr));
}
</style>
