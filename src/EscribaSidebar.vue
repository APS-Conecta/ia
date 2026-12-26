<template>
	<NcAppSidebar
		v-model:active="tab"
		:name="meeting?.title ?? ''"
		:subname="meeting === null ? '' : `${day(meeting.startedAt)} · ${times(meeting)}`"
		:loading="meeting === null && !failure"
		@close="$emit('close')">
		<template #description>
			<NcNoteCard v-if="failure" type="error">
				{{ failure }}
			</NcNoteCard>
		</template>
		<NcAppSidebarTab
			v-if="meeting"
			id="acta"
			name="Acta"
			:order="1">
			<template #icon>
				<NcIconSvgWrapper :path="mdiFileDocumentOutline" />
			</template>
			<div v-if="meeting.acta" class="ia-form">
				<div class="ia-chips">
					<NcButton :href="fileLink" variant="primary">
						<template #icon>
							<NcIconSvgWrapper :path="mdiOpenInNew" />
						</template>
						Abrir en Euro-Office
					</NcButton>
				</div>
				<p>{{ meeting.acta.folder }}/{{ meeting.acta.name }}</p>
			</div>
			<p v-else class="ia-hint">
				El archivo del acta ya no está en su carpeta.
			</p>
			<dl class="ia-facts">
				<dt>Estado</dt>
				<dd>{{ STATES[meeting.state] }}</dd>
				<dt>Fecha</dt>
				<dd>{{ day(meeting.startedAt) }}</dd>
				<dt>Horario</dt>
				<dd>{{ times(meeting) }} h.</dd>
			</dl>
			<NcNoteCard v-if="meeting.state === 'finalizada'" type="success">
				{{ finalizedText(meeting) }} El archivo sigue en su carpeta y se puede corregir.
			</NcNoteCard>
			<template v-else-if="meeting.state === 'ready'">
				<NcNoteCard type="warning" :heading="`La grabación se borra ${keptFor(meeting)}`">
					Se borran {{ keptFor(meeting) }}, o antes, cuando finalices el acta. Hasta entonces puedes escuchar partes o rehacer el acta.
				</NcNoteCard>
				<h3>¿Quedó mal el acta?</h3>
				<p class="ia-hint">
					«Rehacer acta» escribe otra vez el acta desde la transcripción en un archivo nuevo junto al actual. El archivo actual y sus correcciones no se tocan.
				</p>
				<div class="ia-chips">
					<NcButton variant="secondary" @click="asking = 'redo'">
						<template #icon>
							<NcIconSvgWrapper :path="mdiRefresh" />
						</template>
						Rehacer acta
					</NcButton>
					<NcButton variant="secondary" @click="asking = 'finalize'">
						<template #icon>
							<NcIconSvgWrapper :path="mdiCheckCircleOutline" />
						</template>
						Finalizar
					</NcButton>
				</div>
				<NcDialog
					v-if="asking === 'redo'"
					name="¿Rehacer el acta?"
					message="La IA escribe otra vez el acta desde la transcripción, en un archivo nuevo junto al actual. El archivo actual y sus correcciones no se tocan."
					:buttons="[{ label: 'Cancelar' }, { label: 'Rehacer acta', variant: 'primary', callback: redo }]"
					@closing="asking = null" />
				<NcDialog
					v-if="asking === 'finalize'"
					name="¿Finalizar el acta?"
					:message="`Se borran la grabación y la transcripción de esta reunión. El acta queda en ${meeting.acta?.folder ?? 'su carpeta'} y se puede seguir corrigiendo en Euro-Office. No se puede deshacer: después ya no podrás escuchar partes ni rehacer el acta.`"
					:buttons="[{ label: 'Cancelar' }, { label: 'Finalizar y borrar la grabación', variant: 'primary', callback: finalize }]"
					@closing="asking = null" />
			</template>
		</NcAppSidebarTab>
		<NcAppSidebarTab
			v-if="meeting?.state === 'ready'"
			id="transcripcion"
			name="Transcripción"
			:order="2">
			<template #icon>
				<NcIconSvgWrapper :path="mdiTextBoxOutline" />
			</template>
			<p class="ia-hint">
				Toca una parte para escucharla. La transcripción no dice quién habló.
			</p>
			<ul class="ia-pieces" aria-label="Transcripción">
				<li v-for="line in transcriptLines(meeting.pieces, meeting.muted)" :key="line.key">
					<p v-if="line.mark" class="ia-hint ia-mark">
						{{ clock(line.offset / 1000) }} {{ line.mark }}
					</p>
					<NcButton
						v-else
						variant="tertiary"
						alignment="start"
						wide
						:pressed="playing === line.sequence"
						@click="play(line)">
						<template #icon>
							<NcIconSvgWrapper :path="mdiPlay" />
						</template>
						{{ clock(line.offset / 1000) }} {{ line.state === 'done' ? line.text : 'No se pudo transcribir esta parte.' }}
					</NcButton>
				</li>
			</ul>
		</NcAppSidebarTab>
	</NcAppSidebar>
</template>

<script>
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcAppSidebarTab from '@nextcloud/vue/components/NcAppSidebarTab'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { ocsBlob, ocsGet, ocsPost, refusal } from './api.js'
import { clock, finalizedText, keptFor, STATES, transcriptLines } from './escriba.js'
import { mdiCheckCircleOutline, mdiFileDocumentOutline, mdiOpenInNew, mdiPlay, mdiRefresh, mdiTextBoxOutline } from './icons.js'

/**
 * «10:05», a time of day as the Acta's Horario says it.
 *
 * @param seconds
 */
const time = (seconds) => new Date(seconds * 1000).toLocaleTimeString('es-CL', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })

/**
 * A ready or Finalizada Acta, for its Secretario de actas: «Abrir en Euro-Office», where its file
 * is and when the Meeting ran; while it is ready, until when its Recording is kept, «Rehacer acta»,
 * «Finalizar» and its Transcript with its muted stretches, each Piece of which plays from the Recording.
 */
export default {
	name: 'EscribaSidebar',
	components: { NcAppSidebar, NcAppSidebarTab, NcButton, NcDialog, NcIconSvgWrapper, NcNoteCard },
	props: {
		/** The Meeting's id. */
		id: { type: Number, required: true },
	},

	emits: ['close', 'changed'],
	setup: () => ({ STATES, clock, finalizedText, keptFor, mdiCheckCircleOutline, mdiFileDocumentOutline, mdiOpenInNew, mdiPlay, mdiRefresh, mdiTextBoxOutline, transcriptLines }),
	data: () => ({ tab: 'acta', meeting: null, failure: null, asking: null, playing: null, asked: null, audio: null, closed: false }),
	computed: {
		fileLink() {
			return generateUrl(`/f/${this.meeting.acta.fileId}`)
		},
	},

	async mounted() {
		try {
			this.meeting = (await ocsGet(`meetings/${this.id}`)).meeting
		} catch (error) {
			console.error('ia: an Acta did not load', error)
			this.failure = 'No se pudo cargar esta acta. Recarga la página.'
		}
	},

	unmounted() {
		this.closed = true
		this.stop()
	},

	methods: {
		/**
		 * «viernes, 27 de noviembre de 2026».
		 *
		 * @param seconds
		 */
		day(seconds) {
			return new Date(seconds * 1000).toLocaleDateString('es-CL', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
		},

		/**
		 * «10:05 a 11:20», when the Meeting started and ended.
		 *
		 * @param meeting
		 */
		times(meeting) {
			return `${time(meeting.startedAt)} a ${time(meeting.endedAt)}`
		},

		/**
		 * Plays the Piece from the Recording, and stops the one playing.
		 *
		 * @param piece
		 */
		async play(piece) {
			this.stop()
			// The Piece this click asked for: a later click on another Piece changes it.
			this.asked = piece.sequence
			try {
				const blob = await ocsBlob(`meetings/${this.id}/pieces/${piece.sequence}`)
				// Audio that arrives after the sidebar has closed, or after another Piece was asked for, plays nowhere.
				if (this.closed || this.asked !== piece.sequence) {
					return
				}
				this.audio = new Audio(URL.createObjectURL(blob))
				this.audio.addEventListener('ended', this.stop)
				await this.audio.play()
				this.playing = piece.sequence
			} catch (error) {
				console.error('ia: a Piece did not play', error)
				this.stop()
				showError('No se pudo reproducir esta parte.')
			}
		},

		stop() {
			if (this.audio !== null) {
				this.audio.pause()
				URL.revokeObjectURL(this.audio.src)
				this.audio = null
			}
			this.playing = null
		},

		async redo() {
			try {
				await ocsPost(`meetings/${this.id}/redo`)
				showSuccess('Rehaciendo el acta en un archivo nuevo. Te avisaremos cuando esté lista.')
				this.$emit('changed')
				this.$emit('close')
			} catch (error) {
				showError(refusal(error) ?? 'No se pudo rehacer el acta. Vuelve a intentarlo en un momento.')
			}
		},

		async finalize() {
			try {
				const { meeting } = await ocsPost(`meetings/${this.id}/finalize`)
				this.stop()
				this.tab = 'acta'
				this.meeting = meeting
				showSuccess('Acta finalizada. Se borraron la grabación y la transcripción.')
				this.$emit('changed')
			} catch (error) {
				showError(refusal(error) ?? 'No se pudo finalizar el acta. Vuelve a intentarlo en un momento.')
			}
		},
	},
}
</script>

<style scoped>
.ia-facts {
	display: grid;
	grid-template-columns: auto minmax(0, 1fr);
	gap: calc(var(--default-grid-baseline) * 1) calc(var(--default-grid-baseline) * 4);
}

.ia-facts dt {
	color: var(--color-text-maxcontrast);
}

.ia-pieces {
	padding: 0;
	list-style: none;
}

/* A muted stretch's time starts under the Pieces' times, past their icon. */
.ia-mark {
	padding-block: calc(var(--default-grid-baseline) * 2);
	padding-inline-start: var(--default-clickable-area);
}

/* A Piece's text wraps instead of being cut. */
.ia-pieces :deep(.button-vue__text) {
	white-space: normal;
	text-align: start;
}
</style>
