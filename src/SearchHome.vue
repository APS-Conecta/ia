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
		<!-- The sources take the row: the answer goes beside them, or under them where there is no room. -->
		<div v-if="state === 'done' && sources.length > 0" class="ia-answer">
			<SearchSources :sources="sources" :selected="selected" @read="$emit('read', $event)" />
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
import SearchSources from './SearchSources.vue'
import { ocsPost, refusal } from './api.js'
import { mdiMagnify, mdiOpenInNew, mdiTextBoxOutline } from './icons.js'

/** What a person does here, before their first Question. */
const STEPS = [
	{ icon: mdiMagnify, name: 'Pregunta', text: 'Con tus palabras.' },
	{ icon: mdiTextBoxOutline, name: 'Lee la fuente', text: 'Verás la cita exacta.' },
	{ icon: mdiOpenInNew, name: 'Abre el archivo', text: 'Confirma la respuesta.' },
]

/** «Buscar en documentos»: a Question, and its Answer sources. */
export default {
	name: 'SearchHome',
	components: { NcButton, NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard, NcTextField, SearchSources },
	props: {
		/** The Answer source whose text the panel shows, or null. */
		selected: { type: Object, default: null },
	},

	emits: ['read'],
	setup: () => ({ STEPS, mdiMagnify }),
	data: () => ({ question: '', state: 'start', sources: [], failure: null, asked: 0 }),
	methods: {
		async ask() {
			const asked = ++this.asked
			this.state = 'loading'
			// The panel's source goes with the answer it was in.
			this.$emit('read', null)
			let state = 'done'
			let sources = []
			let failure = null
			try {
				sources = (await ocsPost('search', { question: this.question })).passages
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
				this.sources = sources.map((source, index) => ({ ...source, number: index + 1 }))
			}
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
.ia-answer {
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

.ia-answer {
	grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--default-grid-baseline) * 105)), 1fr));
}
</style>
