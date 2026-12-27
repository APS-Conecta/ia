<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ia-page">
		<!-- The focus comes here when what had it is erased. -->
		<h2 ref="title" tabindex="-1">
			Tus preguntas
		</h2>
		<p class="ia-lead">
			Toca una pregunta para retomarla. Son privadas y se borran a los 90 días.
		</p>

		<NcNoteCard v-if="saved.failed" type="error">
			No se pudieron cargar tus preguntas. Vuelve a intentarlo en un momento.
		</NcNoteCard>
		<NcLoadingIcon v-else-if="saved.topics === null" name="Cargando tus preguntas" :size="44" />
		<NcEmptyContent
			v-else-if="saved.topics.length === 0"
			name="Aquí verás tus preguntas"
			description="Cada pregunta que hagas queda aquí para que la retomes.">
			<template #icon>
				<NcIconSvgWrapper :path="mdiClockOutline" />
			</template>
			<template #action>
				<NcButton href="#buscar" variant="primary">
					Hacer una pregunta
				</NcButton>
			</template>
		</NcEmptyContent>
		<template v-else>
			<div class="ia-chips">
				<NcButton variant="secondary" @click="erase()">
					<template #icon>
						<NcIconSvgWrapper :path="mdiDelete" />
					</template>
					Borrar todas
				</NcButton>
			</div>
			<section v-for="[day, topics] in days" :key="day">
				<h3>{{ day }}</h3>
				<ul :aria-label="day">
					<NcListItem
						v-for="topic in topics"
						:key="topic.id"
						:name="topic.question"
						:href="`#buscar/${topic.id}`"
						@click="openHere($event, `#buscar/${topic.id}`)">
						<template v-if="topic.followUps > 0" #subname>
							Y {{ topic.followUps }} más
						</template>
						<template #extra-actions>
							<NcButton variant="tertiary" :aria-label="`Borrar: ${topic.question}`" @click="erase(topic.id)">
								<template #icon>
									<NcIconSvgWrapper :path="mdiDelete" />
								</template>
							</NcButton>
						</template>
					</NcListItem>
				</ul>
			</section>
		</template>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { mdiClockOutline, mdiDelete } from './icons.js'
import { openHere } from './page.js'
import { dayText, eraseTopics, loadTopics, saved } from './search.js'

/** «Tus preguntas»: the person's Topics by the day of their last Question, each opened with a click or erased. */
export default {
	name: 'SearchHistory',
	components: { NcButton, NcEmptyContent, NcIconSvgWrapper, NcListItem, NcLoadingIcon, NcNoteCard },
	setup: () => ({ mdiClockOutline, mdiDelete, openHere, saved }),
	computed: {
		/** The Topics under their day, in the list's order. */
		days() {
			return Map.groupBy(saved.topics, (topic) => dayText(topic.askedAt))
		},
	},

	mounted() {
		loadTopics()
	},

	methods: {
		async erase(id = null) {
			await eraseTopics(id)
			// The list stays where it was, however long.
			this.$refs.title?.focus({ preventScroll: true })
		},
	},
}
</script>

<style scoped>
.ia-chips {
	margin-block-start: calc(var(--default-grid-baseline) * 3);
}

h2:focus {
	/* Only the page puts the focus here. */
	outline: none;
}
</style>
