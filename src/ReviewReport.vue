<template>
	<div class="ia-page">
		<h2>{{ review?.name ?? 'Revisión' }}</h2>

		<NcLoadingIcon v-if="state === 'loading'" :size="44" />
		<NcNoteCard v-else-if="state === 'gone'" type="warning">
			Esta revisión ya no está: puede que ya no puedas abrir el archivo. <a href="#revisiones">Volver a «Revisiones»</a>
		</NcNoteCard>
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudo cargar la revisión. Recarga la página; si vuelve a ocurrir, avisa al administrador.
		</NcNoteCard>
		<template v-else>
			<p class="ia-lead">
				{{ review.origin === 'manual' ? 'Revisión pedida por ti' : 'Revisión automática' }} · {{ when(review.requestedAt) }}
			</p>
			<p v-if="review.instructions && review.origin === 'manual'" class="ia-hint">
				Tus instrucciones: «{{ review.instructions }}»
			</p>
			<p v-else-if="review.instructions" class="ia-hint">
				{{ review.origin === 'flow' ? 'La regla de Flujo' : 'El grupo editor' }} pidió revisar además: «{{ review.instructions }}»
			</p>
			<div class="ia-chips">
				<NcButton :href="fileLink" variant="secondary">
					<template #icon>
						<NcIconSvgWrapper :path="mdiOpenInNew" />
					</template>
					Abrir el documento
				</NcButton>
				<NcButton v-if="!underWay(review) && review.origin === 'manual'" variant="tertiary" @click="again">
					<template #icon>
						<NcIconSvgWrapper :path="mdiRefresh" />
					</template>
					Revisar de nuevo
				</NcButton>
			</div>

			<div v-if="underWay(review)" class="ia-chips" role="status">
				<NcLoadingIcon v-if="moving(review)" :size="20" />
				<span>{{ progress(review) }}</span>
			</div>
			<NcNoteCard v-else-if="review.state === 'failed'" type="error" heading="La revisión falló">
				<p v-if="review.origin === 'manual'">
					El modelo no pudo terminarla. Pide «Revisar de nuevo» más tarde; si vuelve a fallar, avisa al administrador.
				</p>
				<p v-else>
					No se pudo terminar. Se revisará de nuevo cuando el archivo cambie; si vuelve a fallar, avisa al administrador.
				</p>
				<p class="ia-hint">
					Detalle: {{ review.error }}
				</p>
			</NcNoteCard>
			<template v-else>
				<div class="ia-chips">
					<WrittenByAi />
					<NcChip
						v-for="(count, kind) in counts"
						:key="kind"
						:text="`${count} ${count === 1 ? KINDS[kind].label.toLowerCase() : KINDS[kind].many}`"
						:variant="KINDS[kind].variant"
						noClose />
				</div>
				<NcNoteCard type="info">
					{{ review.origin === 'manual'
						? 'Solo tú ves esta revisión, mientras puedas abrir el archivo.'
						: 'La ven todos los que pueden abrir el archivo. Se revisa de nuevo, fuera de horario, cada vez que cambia.' }}
				</NcNoteCard>
				<NcEmptyContent
					v-if="review.findings.length === 0"
					name="La revisión no encontró qué corregir"
					description="No vio errores, faltas ni partes poco claras.">
					<template #icon>
						<NcIconSvgWrapper :path="mdiCheckCircleOutline" />
					</template>
				</NcEmptyContent>
				<section v-else>
					<div v-for="(finding, index) in review.findings" :key="index" class="ia-finding">
						<div class="ia-chips">
							<NcChip :text="KINDS[finding.kind].label" :variant="KINDS[finding.kind].variant" noClose />
							<span class="ia-hint">{{ finding.where }}</span>
						</div>
						<blockquote v-if="finding.quote">
							«{{ finding.quote }}»
						</blockquote>
						<p>{{ finding.text }}</p>
						<div class="ia-suggestion">
							<NcIconSvgWrapper :path="mdiCheckCircleOutline" :size="18" />
							<div><strong>Sugerencia:</strong> {{ finding.fix }}</div>
						</div>
					</div>
				</section>
				<p class="ia-hint">
					El documento no se modificó. Aplica los cambios tú en el editor.
				</p>
			</template>
		</template>
	</div>
</template>

<script>
import { showError } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import WrittenByAi from './WrittenByAi.vue'
import { ocsGet, ocsPost, refusal } from './api.js'
import { mdiCheckCircleOutline, mdiOpenInNew, mdiRefresh } from './icons.js'
import { KINDS, moving, progress, underWay, when } from './reviews.js'

/** Seconds between two looks at a Review still under way. */
const POLL = 5

/** One Review's report: its findings, each with where it is and a fix, marked as written by AI. */
export default {
	name: 'ReviewReport',
	components: { NcButton, NcChip, NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard, WrittenByAi },
	props: {
		id: { type: Number, required: true },
	},

	setup: () => ({ KINDS, mdiCheckCircleOutline, mdiOpenInNew, mdiRefresh, moving, progress, underWay, when }),
	data: () => ({ state: 'loading', review: null, timer: null }),
	computed: {
		fileLink() {
			return generateUrl(`/f/${this.review.fileId}`)
		},

		counts() {
			const counts = {}
			for (const finding of this.review.findings ?? []) {
				counts[finding.kind] = (counts[finding.kind] ?? 0) + 1
			}
			return counts
		},
	},

	mounted() {
		this.load()
	},

	unmounted() {
		clearTimeout(this.timer)
	},

	methods: {
		async load() {
			try {
				this.review = (await ocsGet(`reviews/${this.id}`)).review
				this.state = 'ready'
			} catch (error) {
				this.state = error?.response?.status === 404 ? 'gone' : 'failed'
				if (this.state === 'failed') {
					console.error('ia: the Review did not load', error)
				}
				return
			}
			if (moving(this.review)) {
				this.timer = setTimeout(this.load, POLL * 1000)
			}
		},

		async again() {
			try {
				this.review = (await ocsPost(`reviews/${this.id}/again`)).review
				this.load()
			} catch (error) {
				showError(refusal(error) ?? 'No se pudo pedir la revisión. Inténtalo de nuevo.')
			}
		},
	},
}
</script>
