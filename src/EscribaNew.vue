<template>
	<div class="ia-page">
		<h2>Nueva acta</h2>
		<p class="ia-lead">
			Completa lo que no se dice en la reunión. Lo demás se escribe desde la grabación.
		</p>
		<NcNoteCard v-if="recording.meeting !== null" type="warning" heading="Hay una grabación en curso">
			Ya estás grabando «{{ recording.title }}». Este equipo graba una reunión a la vez: termínala antes de comenzar otra.
			<a :href="`#escriba/${recording.meeting}`">Ir a la grabación</a>
		</NcNoteCard>
		<div class="ia-form">
			<NcTextField v-model="title"
				label="Título o tipo de reunión"
				placeholder="Por ejemplo: Consejo técnico"
				:maxlength="200" />
			<NcTextField v-model="place"
				label="Lugar"
				placeholder="Por ejemplo: Sala de reuniones, segundo piso"
				:maxlength="200" />
			<NcTextField v-model="presides"
				label="Preside"
				placeholder="Nombre — Cargo"
				:maxlength="200" />
			<NcTextArea v-model="attendees"
				label="Asistentes"
				placeholder="Una persona por línea: Nombre — Cargo"
				:maxlength="4000"
				resize="vertical" />
			<NcTextArea v-model="excused"
				label="Se excusan"
				placeholder="Una persona por línea: Nombre — Cargo (motivo)"
				:maxlength="4000"
				resize="vertical" />
			<NcTextArea v-model="tabla"
				label="Tabla (opcional)"
				placeholder="Un tema por línea"
				:maxlength="4000"
				resize="vertical" />
			<p class="ia-hint">
				Si la dejas vacía, la IA arma la Tabla con los temas que se trataron.
			</p>
			<NcSelect v-model="destination"
				input-label="Destino"
				:options="destinations"
				:clearable="false"
				placeholder="Ningún destino elegido" />
			<p class="ia-hint">
				El acta queda en la carpeta «Actas» del destino, o en el destino si ya se llama así.
				<a href="#escriba/destinos">Administrar destinos</a>
			</p>
			<NcNoteCard v-if="failed" type="error">
				No se pudieron cargar tus destinos. Recarga la página; si vuelve a ocurrir, avisa al administrador.
			</NcNoteCard>
			<NcCheckboxRadioSwitch v-model="consent">
				Informé a los asistentes que la reunión será grabada.
			</NcCheckboxRadioSwitch>
			<p class="ia-hint">
				La grabación queda solo en este servidor.
			</p>
			<div class="ia-chips">
				<NcButton variant="primary" :disabled="missing !== null || starting" @click="start">
					<template #icon>
						<NcIconSvgWrapper :path="mdiMicrophone" />
					</template>
					Comenzar grabación
				</NcButton>
				<span class="ia-hint">{{ missing ?? 'Listo para grabar.' }}</span>
			</div>
		</div>
	</div>
</template>

<script>
import { showError } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { ocsGet, ocsPost, refusal } from './api.js'
import { listen, record, recording, release } from './escriba.js'
import { mdiMicrophone } from './icons.js'

/**
 * «Nueva acta»: the Meeting's header (its title, then Lugar, Preside, Asistentes, «Se excusan» and
 * the Tabla, each optional and copied into the Acta as typed), one of the person's Destinations
 * (the default first) and the consent, then «Comenzar grabación».
 */
export default {
	name: 'EscribaNew',
	components: { NcButton, NcCheckboxRadioSwitch, NcIconSvgWrapper, NcNoteCard, NcSelect, NcTextArea, NcTextField },
	setup: () => ({ mdiMicrophone, recording }),
	data: () => ({ title: '', place: '', presides: '', attendees: '', excused: '', tabla: '', destinations: [], destination: null, failed: false, consent: false, starting: false }),
	computed: {
		/** What still keeps «Comenzar grabación» disabled, or null. */
		missing() {
			if (recording.meeting !== null) {
				return 'Termina la grabación en curso para comenzar otra.'
			}
			if (this.title.trim() === '') {
				return 'Falta el título.'
			}
			if (this.destination === null) {
				return 'Falta elegir el destino.'
			}
			if (!this.consent) {
				return 'Falta confirmar que informaste la grabación.'
			}
			return null
		},
	},
	async mounted() {
		try {
			// A Destination whose folder the person can no longer open is not offered; NcSelect shows each one's label.
			this.destinations = (await ocsGet('destinations')).destinations.filter((destination) => destination.path !== null)
				.map((destination) => ({ ...destination, label: destination.path + (destination.default ? ' (predeterminado)' : '') }))
			this.destination = this.destinations.find((destination) => destination.default) ?? null
		} catch (error) {
			console.error('ia: the Destinations did not load', error)
			this.failed = true
		}
	},
	methods: {
		async start() {
			this.starting = true
			try {
				await listen()
			} catch (error) {
				console.error('ia: the microphone could not be used', error)
				showError('No se pudo usar el micrófono. Permite que esta página lo use y vuelve a intentarlo.')
				this.starting = false
				return
			}
			try {
				const { meeting } = await ocsPost('meetings', {
					title: this.title,
					place: this.place,
					presides: this.presides,
					attendees: this.attendees,
					excused: this.excused,
					tabla: this.tabla,
					folder: this.destination.folder,
					consent: this.consent,
				})
				record(meeting.id, meeting.title)
				window.location.hash = `#escriba/${meeting.id}`
			} catch (error) {
				release()
				showError(refusal(error) ?? 'No se pudo comenzar la grabación. Vuelve a intentarlo en un momento.')
				this.starting = false
			}
		},
	},
}
</script>
