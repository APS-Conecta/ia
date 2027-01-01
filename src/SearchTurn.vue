<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- The focus comes here when the Question is asked. -->
	<section class="ia-turn" :aria-label="question.question" tabindex="-1">
		<h3>{{ question.question }}</h3>
		<p v-if="question.searched !== question.question" class="ia-hint">
			Busqué: {{ question.searched }}
		</p>
		<!-- Only what asking answered says it: a later look at the Question doesn't. -->
		<p v-if="asked.wordsOnly" class="ia-hint">
			Busqué solo por las palabras que usaste. Prueba con las que usaría el documento.
		</p>
		<SearchCount
			v-if="question.count"
			:count="question.count"
			:leftOut="question.leftOut"
			:admin="admin" />
		<NcEmptyContent
			v-else-if="sources.length === 0"
			name="0 resultados en tus documentos"
			description="Prueba con otras palabras. Puede que «IA» todavía no haya leído todos los documentos.">
			<template #icon>
				<NcIconSvgWrapper :path="mdiMagnify" />
			</template>
			<template #action>
				<LeftOutFolders v-bind="leftOut" />
			</template>
		</NcEmptyContent>
		<template v-else>
			<LeftOutFolders v-bind="leftOut" />
			<!-- The answer goes beside the sources, or under them where there is no room. -->
			<div class="ia-answer">
				<div>
					<SearchSources
						:sources="sources"
						:selected="selected"
						@answer="goTo($refs.answer.$el)"
						@read="$emit('read', $event)" />
					<SearchAnswer
						ref="answer"
						:answer="question.answer"
						:lost="lost"
						@read="$emit('read', sources[$event - 1])" />
				</div>
			</div>
		</template>
	</section>
</template>

<script>
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import LeftOutFolders from './LeftOutFolders.vue'
import SearchAnswer from './SearchAnswer.vue'
import SearchCount from './SearchCount.vue'
import SearchSources from './SearchSources.vue'
import { ocsGet } from './api.js'
import { mdiMagnify } from './icons.js'
import { POLL, underWay } from './reviews.js'
import { goTo } from './search.js'

/** A Question of a Topic: the words searched when they are not its own, that only they were searched when it was so, its Answer sources, the folders left out, and its Answer, looked at until it is written; or the documents it counts. */
export default {
	name: 'SearchTurn',
	components: { LeftOutFolders, NcEmptyContent, NcIconSvgWrapper, SearchAnswer, SearchCount, SearchSources },
	props: {
		/** The Question, as asking it answered. */
		asked: { type: Object, required: true },
		/** The Answer source whose text the panel shows, or null. */
		selected: { type: Object, default: null },
		/** Whether the person administers «IA». */
		admin: { type: Boolean, default: false },
	},

	emits: ['read'],
	setup: () => ({ goTo, mdiMagnify }),
	data() {
		return { question: this.asked, lost: false, timer: null }
	},

	computed: {
		sources() {
			return this.question.passages.map((source, index) => ({ ...source, question: this.question.id, number: index + 1 }))
		},

		leftOut() {
			return { start: 'No se buscó en', folders: this.question.leftOut, admin: this.admin }
		},
	},

	created() {
		this.lookLater()
	},

	unmounted() {
		clearTimeout(this.timer)
		this.timer = null
	},

	methods: {
		/** Looks at the Question again in a while, if its Answer is under way. */
		lookLater() {
			if (underWay(this.question.answer)) {
				this.timer = setTimeout(this.look, POLL * 1000)
			}
		},

		async look() {
			let question = null
			try {
				question = await ocsGet(`questions/${this.question.id}`)
			} catch (error) {
				console.error('ia: a look at an answer failed', error.response?.status)
			}
			// The Question left the page meanwhile.
			if (this.timer === null) {
				return
			}
			this.lost = question === null
			if (question !== null) {
				const moved = this.question.passages.some(({ fileId, position }, index) => question.passages[index]?.fileId !== fileId || question.passages[index].position !== position)
				if (moved && this.selected?.question === question.id) {
					// The panel shows one of this Question's: it may not open any more, and the others' numbers change.
					this.$emit('read', null)
				}
				this.question = question
			}
			this.lookLater()
		},
	},
}
</script>

<style scoped>
.ia-turn {
	/* Below NcAppNavigation's toggle, which stays over the page's top corner. */
	scroll-margin-block-start: calc(var(--default-clickable-area) + var(--default-grid-baseline) * 4);
	overflow-wrap: anywhere;
	/* Only the page puts the focus here, and its question at the top says where it is. */
	outline: none;
}

/* The Topic's first Question, with the page's title and «Nueva pregunta» above it. */
.ia-turn:first-child {
	scroll-margin-block-start: calc(var(--default-clickable-area) * 6);
}

.ia-turn + .ia-turn {
	margin-block-start: calc(var(--default-grid-baseline) * 8);
	border-block-start: 1px solid var(--color-border);
}

/* What SearchSources measures to know whether the answer stands beside it. */
.ia-answer {
	container-type: inline-size;
}

.ia-answer > div {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--default-grid-baseline) * 105)), 1fr));
	gap: calc(var(--default-grid-baseline) * 4);
}
</style>
