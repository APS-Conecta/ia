<template>
	<div class="ia-page">
		<NcEmptyContent v-if="state === 'missing'" name="No encontramos esa reunión.">
			<template #icon>
				<NcIconSvgWrapper :path="mdiMicrophoneMessage" />
			</template>
		</NcEmptyContent>
		<NcLoadingIcon v-else-if="meeting === null" :size="44" />
		<template v-else>
			<h2>{{ meeting.title }}</h2>
			<p class="ia-lead">
				Comenzó el {{ when(meeting.startedAt) }} · {{ STATES[meeting.state] }}
			</p>
			<div v-if="here || meeting.state === 'recording' || meeting.state === 'paused'" class="ia-form">
				<template v-if="here">
					<p class="ia-chips">
						<strong>{{ recording.paused ? 'En pausa' : (recording.muted ? 'Grabando · silenciado' : 'Grabando') }}</strong>
						<span role="timer" aria-label="Tiempo grabado">{{ clock(recording.seconds) }}</span>
					</p>
					<EscribaMicrophone live />
					<NcNoteCard v-if="recording.paused" type="info" heading="En pausa">
						Lo que se diga mientras está en pausa no se graba ni queda en el acta.
					</NcNoteCard>
					<NcNoteCard v-if="recording.held" type="warning" heading="Sin conexión: guardando en este equipo">
						La grabación sigue. Las partes esperan en este equipo y se envían solas cuando vuelva la conexión. No cierres esta pestaña.
					</NcNoteCard>
					<p v-if="isMobile" class="ia-hint">
						En un teléfono, deja la pantalla encendida: si se bloquea, la grabación se detiene. Escriba Virtual la mantiene encendida mientras graba.
					</p>
				</template>
				<p v-if="!here && silenced" class="ia-chips">
					<strong>Grabando · silenciado</strong>
				</p>
				<div class="ia-chips">
					<template v-if="here">
						<NcButton
							v-if="recording.paused"
							variant="secondary"
							:disabled="switching"
							@click="toggle(resume)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiPlay" />
							</template>
							Reanudar
						</NcButton>
						<template v-else>
							<NcButton
								variant="secondary"
								:disabled="switching"
								@click="toggle(pause)">
								<template #icon>
									<NcIconSvgWrapper :path="mdiPause" />
								</template>
								Pausar
							</NcButton>
							<NcButton
								variant="secondary"
								:disabled="switching"
								@click="toggle(recording.muted ? unmute : mute)">
								<template #icon>
									<NcIconSvgWrapper :path="recording.muted ? mdiMicrophone : mdiMicrophoneOff" />
								</template>
								{{ recording.muted ? 'Activar sonido' : 'Silenciar' }}
							</NcButton>
						</template>
					</template>
					<NcButton variant="error" @click="confirming = true">
						<template #icon>
							<NcIconSvgWrapper :path="mdiStop" />
						</template>
						Terminar reunión
					</NcButton>
				</div>
			</div>
			<div v-else-if="meeting.state === 'interrupted'" class="ia-form">
				<NcNoteCard type="warning" heading="La grabación se interrumpió">
					Lo que alcanzó a enviarse está guardado. Continúa la grabación en esta misma reunión, o termínala y se escribe el acta con lo grabado.
				</NcNoteCard>
				<p v-if="recording.meeting !== null" class="ia-hint">
					Termina la grabación en curso para continuar esta.
				</p>
				<div class="ia-chips">
					<NcButton variant="primary" :disabled="recording.meeting !== null || switching" @click="goOn">
						<template #icon>
							<NcIconSvgWrapper :path="mdiMicrophone" />
						</template>
						Continuar grabación
					</NcButton>
					<NcButton variant="secondary" @click="confirming = true">
						<template #icon>
							<NcIconSvgWrapper :path="mdiStop" />
						</template>
						Terminar y escribir el acta
					</NcButton>
				</div>
			</div>
			<section v-if="current >= 0">
				<h3>El acta</h3>
				<ol class="ia-steps" aria-label="Avance del acta">
					<li
						v-for="(step, i) in steps"
						:key="step"
						:aria-current="i === current ? 'step' : null"
						:class="{ 'ia-hint': i > current }">
						{{ step }}
					</li>
				</ol>
			</section>
			<NcNoteCard v-if="waiting >= BEHIND" type="info" heading="El texto va atrasado">
				El servidor está ocupado y el texto va {{ waiting }} partes atrás. La grabación está completa: el texto se pone al día solo.
			</NcNoteCard>
			<section>
				<h3>Transcripción en vivo</h3>
				<p class="ia-hint">
					Aparece por partes, unos segundos después de cada pausa. No dice quién habló.
				</p>
				<ol class="ia-transcript" aria-label="Transcripción en vivo">
					<li v-for="line in lines" :key="line.key">
						<span class="ia-hint">{{ clock(line.offset / 1000) }}</span>
						<span v-if="line.mark" class="ia-hint">{{ line.mark }}</span>
						<span v-else-if="line.state === 'failed'" class="ia-hint">No se pudo transcribir esta parte.</span>
						<span v-else>{{ line.text }}</span>
					</li>
					<li v-if="waiting > 0" class="ia-hint">
						procesando…
					</li>
				</ol>
			</section>
		</template>
		<NcDialog
			v-if="confirming && meeting.state === 'interrupted' && !here"
			name="¿Terminar la reunión?"
			message="Se escribe el acta con lo que alcanzó a grabarse."
			:buttons="[{ label: 'Seguir después' }, { label: 'Terminar y escribir el acta', variant: 'error', callback: end }]"
			@closing="confirming = false" />
		<NcDialog
			v-else-if="confirming"
			name="¿Terminar la reunión?"
			message="Se detiene la grabación y se transcriben las últimas partes."
			:buttons="[{ label: 'Seguir grabando' }, { label: 'Terminar reunión', variant: 'error', callback: end }]"
			@closing="confirming = false" />
	</div>
</template>

<script>
import { showError } from '@nextcloud/dialogs'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import EscribaMicrophone from './EscribaMicrophone.vue'
import { ocsGet, ocsPost, refusal } from './api.js'
import { clock, endMeeting, listen, MICROPHONE_REFUSED, mute, pause, record, recording, release, resume, STATES, unmute } from './escriba.js'
import { mdiMicrophone, mdiMicrophoneMessage, mdiMicrophoneOff, mdiPause, mdiPlay, mdiStop } from './icons.js'
import { when } from './reviews.js'

/** Seconds between two looks at the Meeting's Pieces. */
const POLL = 3
/** Pieces waiting for their text from which the text is running behind: one is always on its way. */
const BEHIND = 2
/** The states an ended Meeting goes through until its Acta is saved, in order. */
const STEPS = ['transcribing', 'writing', 'ready']

/**
 * One Meeting: while this page records it, the time heard, the microphone's level, «Pausar» or
 * «Reanudar» and «Silenciar» or «Activar sonido», on a phone's width the warning that a locked screen stops recording, and while
 * Pieces wait in this browser for the connection, that they do; while it records or is paused,
 * «Terminar reunión»; while it is Interrumpida and this page does not record it, «Continuar
 * grabación» (unless this page records another) and «Terminar y escribir el acta»; once it has
 * ended, the steps to its Acta, the one it is at marked; and its Pieces' texts as they arrive, the
 * Pieces still waiting shown as «procesando…».
 */
export default {
	name: 'EscribaMeeting',
	components: { EscribaMicrophone, NcButton, NcDialog, NcEmptyContent, NcIconSvgWrapper, NcLoadingIcon, NcNoteCard },
	props: {
		id: { type: Number, required: true },
	},

	setup: () => ({ BEHIND, clock, isMobile: useIsMobile(), mdiMicrophone, mdiMicrophoneMessage, mdiMicrophoneOff, mdiPause, mdiPlay, mdiStop, mute, pause, recording, resume, STATES, unmute, when }),
	data: () => ({ state: 'loading', meeting: null, pieces: [], confirming: false, switching: false, timer: null, stopped: false }),
	computed: {
		/** Whether this page records the Meeting. */
		here() {
			return recording.meeting === this.id
		},

		/** Where the Meeting is among STEPS; -1 while it records. */
		current() {
			return STEPS.indexOf(this.meeting.state)
		},

		steps() {
			return ['Transcribiendo', 'Redactando el acta', `Guardada en ${this.meeting.acta?.folder ?? 'tu carpeta'}`]
		},

		settled() {
			return this.pieces.filter((piece) => piece.state !== 'transcribing')
		},

		/** Whether the Meeting's last muted stretch is still open: its device sends no sound. */
		silenced() {
			return this.meeting.muted.at(-1)?.duration === null
		},

		/** The live list: the settled Pieces and the muted stretches with their marks, in recording time. */
		lines() {
			return [
				...this.settled.map((piece) => ({ ...piece, key: `piece-${piece.sequence}` })),
				...this.meeting.muted.map((stretch) => ({ ...stretch, key: `muted-${stretch.offset}` })),
			].sort((a, b) => a.offset - b.offset)
		},

		/** The Pieces cut and not yet back as text: those this page cut, or those the server holds. */
		waiting() {
			return (this.here ? recording.cut - recording.refused : this.pieces.length) - this.settled.length
		},

		/** The sequence number up to which every Piece is settled: the next look asks only for those after it. */
		since() {
			const unsettled = this.pieces.findIndex((piece) => piece.state === 'transcribing')
			const known = unsettled === -1 ? this.pieces : this.pieces.slice(0, unsettled)
			return known.at(-1)?.sequence ?? -1
		},
	},

	mounted() {
		this.load()
	},

	unmounted() {
		this.stopped = true
		clearTimeout(this.timer)
	},

	methods: {
		async load() {
			const since = this.since
			try {
				const { meeting } = await ocsGet(`meetings/${this.id}?since=${since}`)
				this.pieces = [...this.pieces.filter((piece) => piece.sequence <= since), ...meeting.pieces]
				this.meeting = meeting
			} catch (error) {
				if (error?.response?.status === 404) {
					this.state = 'missing'
					return
				}
				console.error('ia: the Meeting did not load', error)
			}
			// A look answered after the view has left starts no other.
			if (this.stopped) {
				return
			}
			this.timer = setTimeout(this.load, POLL * 1000)
		},

		/**
		 * Pauses or resumes, by $change: the Meeting shows its new state.
		 *
		 * @param change
		 */
		async toggle(change) {
			this.switching = true
			try {
				this.meeting.state = (await change()).state
			} catch (error) {
				showError(refusal(error) ?? 'No se pudo cambiar la grabación. Vuelve a intentarlo en un momento.')
			} finally {
				this.switching = false
			}
		},

		/** «Continuar grabación»: with the browser's default microphone, records on into this Meeting. */
		async goOn() {
			this.switching = true
			try {
				await listen()
			} catch (error) {
				console.error('ia: the microphone could not be used', error)
				showError(MICROPHONE_REFUSED)
				this.switching = false
				return
			}
			try {
				const { meeting } = await ocsPost(`meetings/${this.id}/continue`)
				await record(meeting.id, meeting.title, meeting.pieces)
				this.meeting = meeting
			} catch (error) {
				release()
				showError(refusal(error) ?? 'No se pudo continuar la grabación. Vuelve a intentarlo en un momento.')
			} finally {
				this.switching = false
			}
		},

		async end() {
			try {
				await endMeeting(this.id)
				window.location.hash = '#escriba'
			} catch (error) {
				showError(refusal(error) ?? 'No se pudo terminar la reunión. Vuelve a intentarlo en un momento.')
			}
		},
	},
}
</script>

<style scoped>
.ia-steps li[aria-current] {
	font-weight: bold;
}

.ia-transcript {
	padding: 0;
	list-style: none;
}

.ia-transcript li {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 3);
	padding-block: calc(var(--default-grid-baseline) * 2);
	border-bottom: 1px solid var(--color-border);
}
</style>
