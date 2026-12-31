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
			<p v-if="answer.statements.length > 0" class="ia-written">
				<template v-for="(statement, index) in answer.statements" :key="index">
					{{ statement.text }}
					<NcButton
						v-for="number in statement.sources"
						:key="number"
						size="small"
						variant="secondary"
						@click="$emit('read', number)">
						Fuente {{ number }}
					</NcButton>
				</template>
			</p>
			<NcNoteCard v-if="answer.note" type="warning" class="ia-written">
				{{ answer.note.text }}
				<NcButton
					v-for="number in answer.note.sources"
					:key="number"
					size="small"
					variant="secondary"
					@click="$emit('read', number)">
					Fuente {{ number }}
				</NcButton>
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
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import WrittenByAi from './WrittenByAi.vue'
import { mdiContentCopy } from './icons.js'
import { underWay } from './reviews.js'
import { lineText } from './search.js'

/** A Question's Answer: where it stands, then what the Model wrote, each statement with its sources, and its note on an older one. */
export default {
	name: 'SearchAnswer',
	components: { NcButton, NcIconSvgWrapper, NcNoteCard, WrittenByAi },
	props: {
		/** The Answer: its state, how many go before it, its statements, and its note or null. */
		answer: { type: Object, required: true },
		/** Whether the last look at it failed. */
		lost: { type: Boolean, default: false },
	},

	emits: ['read'],
	setup: () => ({ lineText, mdiContentCopy, underWay }),
	methods: {
		async copy() {
			try {
				const { statements, note } = this.answer
				await navigator.clipboard.writeText([statements.map(({ text }) => text).join(''), note?.text].filter(Boolean).join('\n'))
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

.ia-written .button-vue {
	display: inline-flex;
	vertical-align: middle;
}
</style>
