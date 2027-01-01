<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- «Ir a la respuesta» brings the focus here. -->
	<section aria-label="Respuesta" tabindex="-1">
		<h4>Respuesta</h4>
		<template v-if="underWay(answer)">
			<p class="ia-hint">
				Lee las fuentes mientras tanto.
			</p>
			<p role="status">
				<strong>{{ lineText(answer) }}</strong>
			</p>
			<p v-if="lost" class="ia-hint">
				No se pudo consultar si ya está lista. Se vuelve a intentar.
			</p>
		</template>
		<NcNoteCard v-else-if="answer.state === 'failed'" type="error">
			No se pudo escribir la respuesta. Lee las fuentes, o pregunta de nuevo más tarde.
		</NcNoteCard>
		<NcNoteCard v-else-if="answer.state === 'gone'" type="warning">
			Una de sus fuentes cambió o ya no puedes abrirla. Pregunta de nuevo para tener una respuesta.
		</NcNoteCard>
		<NcNoteCard v-else-if="answer.statements.length === 0 && !answer.note" type="info" heading="Revisa las fuentes">
			«IA» no encontró en ellas la respuesta.
		</NcNoteCard>
		<template v-else>
			<div class="ia-chips">
				<WrittenByAi />
				<strong>Verifica la fuente.</strong>
			</div>
			<p v-if="sentences.length > 0" class="ia-written" :class="{ direct }">
				<template v-for="(statement, index) in sentences" :key="index">
					{{ statement.text }}
					<SourceButtons :sources="statement.sources" @read="$emit('read', $event)" />
				</template>
			</p>
			<dl v-if="details.length > 0" class="details">
				<div v-for="(detail, index) in details" :key="index">
					<dt v-if="detail.label" class="ia-written">
						{{ detail.label }}
					</dt>
					<dd class="ia-written">
						{{ detail.text }}
						<SourceButtons :sources="detail.sources" @read="$emit('read', $event)" />
					</dd>
				</div>
			</dl>
			<NcNoteCard v-if="answer.note" type="warning" class="ia-written">
				{{ answer.note.text }}
				<SourceButtons :sources="answer.note.sources" @read="$emit('read', $event)" />
			</NcNoteCard>
			<NcButton variant="tertiary" @click="copy">
				<template #icon>
					<NcIconSvgWrapper :path="mdiContentCopy" />
				</template>
				Copiar
			</NcButton>
		</template>
	</section>
</template>

<script>
import { showError, showSuccess } from '@nextcloud/dialogs'
import { h } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import WrittenByAi from './WrittenByAi.vue'
import { mdiContentCopy } from './icons.js'
import { underWay } from './reviews.js'
import { lineText } from './search.js'

/**
 * «Fuente n» for each source of a statement.
 *
 * @param root0
 * @param root0.sources
 * @param root1
 * @param root1.emit
 */
const SourceButtons = ({ sources }, { emit }) => sources.map((number) => h(NcButton, { key: number, size: 'small', variant: 'secondary', onClick: () => emit('read', number) }, () => `Fuente ${number}`))
SourceButtons.props = ['sources']
SourceButtons.emits = ['read']

/** A Question's Answer: where it stands, then what the Model wrote, its details as a list, each statement with its sources, and its note on an older one. */
export default {
	name: 'SearchAnswer',
	components: { NcButton, NcIconSvgWrapper, NcNoteCard, SourceButtons, WrittenByAi },
	props: {
		/** The Answer: its state, how many go before it, its statements, and its note or null. */
		answer: { type: Object, required: true },
		/** Whether the last look at it failed. */
		lost: { type: Boolean, default: false },
	},

	emits: ['read'],
	setup: () => ({ lineText, mdiContentCopy, underWay }),
	computed: {
		sentences() {
			return this.answer.statements.filter(({ label }) => label === null)
		},

		details() {
			return this.answer.statements.filter(({ label }) => label !== null)
		},

		/** Whether the sentences are the one that answers: it has details, or is alone, on one line. */
		direct() {
			const texts = this.sentences.map(({ text }) => text)
			return this.details.length > 0 || (!texts.slice(0, -1).some((text) => /[.!?…]$/.test(text)) && !texts.some((text) => text.includes('\n')))
		},
	},

	methods: {
		async copy() {
			try {
				const details = this.details.map(({ label, text }) => `- ${label && `${label}: `}${text}`)
				await navigator.clipboard.writeText([this.sentences.map(({ text }) => text).join(''), ...details, this.answer.note?.text].filter(Boolean).join('\n'))
				showSuccess('Respuesta copiada.')
			} catch {
				// Without HTTPS, or where the browser does not allow it.
				showError('Selecciona el texto y cópialo.')
			}
		},
	},
}
</script>

<style scoped>
/* The lines the Model wrote; the template's own breaks are spaces. */
.ia-written {
	margin-block: calc(var(--default-grid-baseline) * 3);
	font-size: 1.1em;
	line-height: 1.8;
	white-space: pre-line;
	overflow-wrap: anywhere;
}

.ia-written :deep(.button-vue) {
	display: inline-flex;
	vertical-align: middle;
}

.direct {
	font-size: 1.35em;
	font-weight: 600;
	line-height: 1.5;
}

.details {
	margin-block: calc(var(--default-grid-baseline) * 3);
	border-block-start: 1px solid var(--color-border);
}

.details > div {
	display: grid;
	gap: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 3);
	padding-block: calc(var(--default-grid-baseline) * 2);
	border-block-end: 1px solid var(--color-border);
}

.details .ia-written {
	margin: 0;
	padding: 0;
}

/* Nextcloud gives every term 130 px and its text at the end. */
.details dt {
	width: auto;
	font-weight: 700;
	text-align: start;
}

/* A detail without a label. */
.details dd:only-child {
	grid-column: 1 / -1;
}

/* Of the turn (SearchTurn): on a narrow one the label goes above its text. */
@container (min-width: 760px) {
	.details > div {
		grid-template-columns: minmax(96px, 30%) minmax(0, 1fr);
	}
}
</style>
