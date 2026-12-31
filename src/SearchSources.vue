<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section aria-label="Dónde lo dice">
		<div class="ia-sources__title">
			<h4>Dónde lo dice</h4>
			<NcButton variant="secondary" class="ia-sources__answer" @click="$emit('answer')">
				Ir a la respuesta
			</NcButton>
		</div>
		<p class="ia-hint">
			Pulsa <strong>Abrir archivo</strong> para ver el documento completo.
		</p>
		<ol class="ia-sources">
			<li v-for="source in sources" :key="source.number" :class="{ 'ia-sources__selected': source.question === selected?.question && source.number === selected.number }">
				<div class="ia-chips">
					<NcChip :text="`Fuente ${source.number}`" variant="primary" noClose />
					<strong>{{ source.name }}</strong>
					<NcChip
						v-if="source.age === 'newest'"
						text="Más reciente"
						variant="success"
						noClose />
					<NcChip
						v-else-if="source.age === 'older'"
						text="Anterior"
						variant="warning"
						noClose />
					<NcChip v-if="source.scanned" text="Escaneado" noClose />
				</div>
				<blockquote>{{ source.quote }}</blockquote>
				<div class="ia-chips">
					<span class="ia-hint">{{ whereText(source) }}</span>
					<div class="ia-chips">
						<NcButton variant="secondary" :aria-label="`Leer aquí: Fuente ${source.number}`" @click="$emit('read', source)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiTextBoxOutline" />
							</template>
							Leer aquí
						</NcButton>
						<!-- In another tab: this one keeps the question, its sources and its answer. -->
						<NcButton
							variant="primary"
							:aria-label="`Abrir archivo: Fuente ${source.number}`"
							:href="generateUrl(`/f/${source.fileId}`)"
							target="_blank">
							<template #icon>
								<NcIconSvgWrapper :path="mdiOpenInNew" />
							</template>
							Abrir archivo
						</NcButton>
					</div>
				</div>
			</li>
		</ol>
	</section>
</template>

<script>
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiOpenInNew, mdiTextBoxOutline } from './icons.js'
import { whereText } from './search.js'

/** A Question's Answer sources, best first, each with «Leer aquí» and «Abrir archivo»; when its Answer has a note, which is the newest and which is older. */
export default {
	name: 'SearchSources',
	components: { NcButton, NcChip, NcIconSvgWrapper },
	props: {
		/** The Answer sources, each with its Question's id and its number. */
		sources: { type: Array, required: true },
		/** The one whose text the panel shows, or null. */
		selected: { type: Object, default: null },
	},

	emits: ['answer', 'read'],
	setup: () => ({ generateUrl, mdiOpenInNew, mdiTextBoxOutline, whereText }),
}
</script>

<style scoped>
.ia-sources__title {
	display: flex;
	flex-wrap: wrap;
	column-gap: calc(var(--default-grid-baseline) * 3);
	align-items: end;
	justify-content: space-between;
}

/* Where the answer stands beside the sources: SearchTurn's two columns and their gap. */
@container (min-width: 856px) {
	.ia-sources__title .ia-sources__answer {
		display: none;
	}
}

.ia-sources {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 3);
	margin-block-start: calc(var(--default-grid-baseline) * 3);
	list-style: none;
}

.ia-sources li {
	min-width: 0;
	padding: calc(var(--default-grid-baseline) * 4);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container);
	overflow-wrap: anywhere;
}

.ia-sources .ia-sources__selected {
	border-color: var(--color-primary-element);
	box-shadow: inset 0 0 0 1px var(--color-primary-element);
}

/* Four lines, as they are in the file: «Leer aquí» shows the rest. */
.ia-sources blockquote {
	display: -webkit-box;
	margin-block: calc(var(--default-grid-baseline) * 3);
	overflow: hidden;
	-webkit-box-orient: vertical;
	-webkit-line-clamp: 4;
	font-size: 1.1em;
	white-space: pre-line;
}

.ia-sources .ia-hint {
	flex: 1 1 calc(var(--default-grid-baseline) * 40);
}
</style>
