<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="count">
		<p class="total">
			<strong>{{ number(count.total) }}</strong> {{ counted }}
		</p>
		<ul v-if="count.teams.length > 0" aria-label="Por equipo">
			<li v-for="team in count.teams" :key="team.id">
				<span>{{ team.name }}</span>
				<!-- Only for the eye: the number says it. -->
				<span class="bar" aria-hidden="true"><span :style="{ width: `${team.count / count.teams[0].count * 100}%` }" /></span>
				<strong>{{ number(team.count) }}</strong>
			</li>
		</ul>
		<div class="ia-chips">
			<span class="ia-hint">{{ count.folders === null ? 'Cuenta los documentos de las carpetas de equipo que puedes abrir.' : 'Cuenta los documentos de las carpetas que elegiste.' }}</span>
			<NcButton variant="primary" :href="list">
				<template #icon>
					<NcIconSvgWrapper :path="mdiFileDocumentOutline" />
				</template>
				Ver la lista
			</NcButton>
		</div>
		<LeftOutFolders start="Sin contar" :folders="leftOut" :admin="admin" />
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import LeftOutFolders from './LeftOutFolders.vue'
import { listAddress, ONE, TYPES } from './documents.js'
import { mdiFileDocumentOutline } from './icons.js'
import { number } from './page.js'

/** How many documents a question that asks for it counts, in all and by team, with the way to their list. The Model wrote nothing of it. */
export default {
	name: 'SearchCount',
	components: { LeftOutFolders, NcButton, NcIconSvgWrapper },
	props: {
		/** What is counted and how many there are, as the server says it. */
		count: { type: Object, required: true },
		/** The paths of the team folders left out. */
		leftOut: { type: Array, required: true },
		/** Whether the person administers «IA». */
		admin: { type: Boolean, default: false },
	},

	setup: () => ({ mdiFileDocumentOutline, number }),
	computed: {
		/** «actas de Farmacia de 2026». A team whose folder they can't open any more has no name. */
		counted() {
			const { total, type, team, year } = this.count
			return [total === 1 ? ONE[type] : TYPES[type].toLowerCase(), team?.name, year].filter(Boolean).join(' de ')
		},

		/** The address of the list that the number counts. */
		list() {
			return listAddress({ ...this.count, team: this.count.team?.id })
		},
	},
}
</script>

<style scoped>
.count {
	display: grid;
	grid-template-columns: minmax(0, 1fr);
	gap: calc(var(--default-grid-baseline) * 4);
	max-width: calc(var(--default-grid-baseline) * 215);
	padding: calc(var(--default-grid-baseline) * 4);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container);
}

.total {
	font-size: 1.3em;
}

.total strong {
	margin-inline-end: var(--default-grid-baseline);
	font-size: 2.6em;
	line-height: 1.2;
}

.count ul {
	display: grid;
	grid-template-columns: minmax(0, 1fr) minmax(0, 2fr) auto;
	gap: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
}

/* Every team's in the same columns, so that the bars compare. */
.count li {
	display: grid;
	grid-template-columns: subgrid;
	grid-column: 1 / -1;
	align-items: center;
}

.count li > strong {
	text-align: end;
}

.bar > span {
	display: block;
	height: calc(var(--default-grid-baseline) * 3);
	background: var(--color-primary-element);
	border-radius: var(--border-radius-element);
}

.count .ia-chips > .ia-hint {
	flex: 1 1 calc(var(--default-grid-baseline) * 50);
}
</style>
