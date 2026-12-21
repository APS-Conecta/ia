<template>
	<div class="ia-page">
		<h2>Nueva acta</h2>
		<p class="ia-lead">
			Completa lo que no se dice en la reunión. Lo demás se escribe desde la grabación.
		</p>
		<NcNoteCard v-if="running !== null" type="warning" heading="Hay una grabación en curso">
			{{ running.message }}
			<a :href="`#escriba/${running.id}`">Ir a la grabación</a>
		</NcNoteCard>
		<div class="ia-form">
			<NcNoteCard v-if="previousActas === null" type="warning">
				No se pudieron cargar tus actas anteriores. Completa el encabezado a mano o recarga la página.
			</NcNoteCard>
			<template v-else-if="previousActas.length > 0">
				<NcSelect
					:modelValue="previousActa"
					inputLabel="Acta anterior"
					placeholder="Ninguna"
					:options="previousActas"
					:clearable="false"
					@update:modelValue="carry" />
				<p class="ia-hint">
					Copia su encabezado y su destino, y te ofrece sus pendientes y acuerdos para la Tabla.
				</p>
			</template>
			<NcNoteCard v-if="refused !== null" type="error">
				{{ refused }}
			</NcNoteCard>
			<NcNoteCard v-for="notice in notices" :key="notice" type="warning">
				{{ notice }}
			</NcNoteCard>
			<NcTextField
				v-model="title"
				label="Título o tipo de reunión"
				placeholder="Por ejemplo: Consejo técnico"
				:maxlength="200" />
			<NcTextField
				v-model="place"
				label="Lugar"
				placeholder="Por ejemplo: Sala de reuniones, segundo piso"
				:maxlength="200" />
			<NcTextField
				v-model="presides"
				label="Preside"
				placeholder="Nombre — Cargo"
				:maxlength="200" />
			<NcTextArea
				v-model="attendees"
				label="Asistentes"
				placeholder="Una persona por línea: Nombre — Cargo"
				:maxlength="4000"
				resize="vertical" />
			<NcTextArea
				v-model="excused"
				label="Se excusan"
				placeholder="Una persona por línea: Nombre — Cargo (motivo)"
				:maxlength="4000"
				resize="vertical" />
			<NcTextArea
				v-model="tabla"
				label="Tabla (opcional)"
				placeholder="Un tema por línea"
				:maxlength="4000"
				resize="vertical" />
			<p class="ia-hint">
				Si la dejas vacía, la IA arma la Tabla con los temas que se trataron.
			</p>
			<ul v-if="offered.length > 0" aria-label="Para agregar a la Tabla">
				<li v-for="item in offered" :key="item" class="ia-chips">
					<span>{{ item }}</span>
					<NcButton variant="tertiary" @click="add(item)">
						Agregar a la Tabla
					</NcButton>
				</li>
			</ul>
			<NcSelect
				v-model="destination"
				inputLabel="Destino"
				:options="destinations"
				:clearable="false"
				placeholder="Ningún destino elegido" />
			<p class="ia-hint">
				El acta queda en la carpeta «Actas» del destino, o en el destino si ya se llama así.
				<template v-if="destination !== null">
					Su encabezado dirá «{{ header }}».
				</template>
				<a href="#escriba/destinos">Administrar destinos</a>
			</p>
			<NcNoteCard v-if="failed" type="error">
				No se pudieron cargar tus destinos. Recarga la página; si vuelve a ocurrir, avisa al administrador.
			</NcNoteCard>
			<NcSelect
				v-model="microphone"
				inputLabel="Micrófono"
				:options="microphoneOptions"
				:reduce="(option) => option.id"
				:clearable="false" />
			<EscribaMicrophone />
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
import EscribaMicrophone from './EscribaMicrophone.vue'
import { ocsGet, ocsPost, refusal } from './api.js'
import { DEFAULT_MICROPHONE, listen, MICROPHONE_KEY, MICROPHONE_REFUSED, microphones, record, recording, release, remember, remembered } from './escriba.js'
import { mdiMicrophone } from './icons.js'
import { when } from './reviews.js'

/** The label the Acta's header row gives each Destination kind (ActaFile writes the row), and the order the select lists the kinds in. */
const KIND_LABELS = { programa: 'Programa', sector: 'Sector', unidad: 'Unidad', equipo: 'Equipo', instancia: 'Instancia' }
const KINDS = Object.keys(KIND_LABELS)

/**
 * «Nueva acta»: the Meeting's header (its title, then Lugar, Preside, Asistentes, «Se excusan» and
 * the Tabla, each optional and copied into the Acta as typed), one of the Destinations they can create files in,
 * grouped by kind (the one of their latest Meeting chosen), the microphone and the consent, then «Comenzar grabación». An Acta anterior,
 * one of the person's Actas that has a file, fills in its header and Destination and offers its
 * Pendientes and Acuerdos, each added to the Tabla on request. A person records one Meeting at a
 * time: while this page records one, or the server refused the start for one recording elsewhere,
 * it links to that one.
 */
export default {
	name: 'EscribaNew',
	components: { EscribaMicrophone, NcButton, NcCheckboxRadioSwitch, NcIconSvgWrapper, NcNoteCard, NcSelect, NcTextArea, NcTextField },
	setup: () => ({ mdiMicrophone, recording }),
	data: () => ({
		title: '',
		place: '',
		presides: '',
		attendees: '',
		excused: '',
		tabla: '',
		destinations: [],
		destination: null,
		failed: false,
		microphone: remembered(MICROPHONE_KEY, ''),
		microphoneOptions: [DEFAULT_MICROPHONE],
		consent: false,
		starting: false,
		elsewhere: null,
		// The Meetings that can be the Acta anterior (null when they did not load), the one chosen,
		// what it offers for the Tabla, the headings it lost and why it was refused.
		previousActas: [],
		previousActa: null,
		offered: [],
		notices: [],
		refused: null,
	}),

	computed: {
		/** The header row the Destination chosen gives the Acta, as «Programa: Cardiovascular». */
		header() {
			return `${KIND_LABELS[this.destination.kind]}: ${this.destination.name}`
		},

		/** The Meeting the person is recording, as { id, message }, or null. */
		running() {
			if (recording.meeting !== null) {
				return { id: recording.meeting, message: `Ya estás grabando «${recording.title}». Este equipo graba una reunión a la vez: termínala antes de comenzar otra.` }
			}
			return this.elsewhere
		},

		/**
		 * What still keeps «Comenzar grabación» disabled, or null. Only this page's own recording
		 * does: after a refusal for a Meeting recorded elsewhere, the server decides again.
		 */
		missing() {
			if (recording.meeting !== null) {
				return 'Termina la grabación en curso para comenzar otra.'
			}
			if (recording.test !== null) {
				return 'Espera a que termine la prueba del micrófono.'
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

	watch: {
		microphone(id) {
			remember(MICROPHONE_KEY, id)
		},
	},

	async mounted() {
		try {
			// Only a Destination the person can create files in is offered, grouped by kind, the first one chosen; NcSelect shows each one's label.
			this.destinations = (await ocsGet('destinations')).destinations.filter((destination) => destination.writable)
				.sort((a, b) => KINDS.indexOf(a.kind) - KINDS.indexOf(b.kind))
				.map((destination) => ({ ...destination, label: destination.path }))
			this.destination = this.destinations[0] ?? null
		} catch (error) {
			console.error('ia: the Destinations did not load', error)
			this.failed = true
		}
		try {
			// NcSelect shows an option's `label`.
			const { meetings } = await ocsGet('meetings')
			// The latest Meeting's Destination is the one to start on, unless an Acta anterior has been chosen meanwhile.
			const latest = meetings.reduce((one, meeting) => (one === null || meeting.startedAt > one.startedAt ? meeting : one), null)
			if (this.previousActa === null) {
				this.destination = this.destinations.find((destination) => destination.folder === latest?.folder) ?? this.destination
			}
			this.previousActas = meetings.filter((meeting) => meeting.acta !== null)
				.map((meeting) => ({ ...meeting, label: `${meeting.title} (${when(meeting.startedAt)})` }))
		} catch (error) {
			console.error('ia: the Meetings did not load', error)
			this.previousActas = null
		}
		try {
			this.microphoneOptions = await microphones()
			// A microphone that is gone is not offered: the default stands in.
			if (!this.microphoneOptions.some((option) => option.id === this.microphone)) {
				this.microphone = ''
			}
		} catch (error) {
			console.error('ia: the microphones could not be listed', error)
		}
	},

	methods: {
		/**
		 * Takes the header, the Destination and the offered items of the Acta anterior $meeting.
		 *
		 * @param meeting
		 */
		async carry(meeting) {
			try {
				const { carryOver } = await ocsGet(`meetings/${meeting.id}/carry-over`)
				Object.assign(this, {
					previousActa: meeting,
					title: carryOver.title,
					place: carryOver.place,
					presides: carryOver.presides,
					attendees: carryOver.attendees,
					// The Destination whose folder is the Acta anterior's, or the one already chosen.
					destination: this.destinations.find((destination) => destination.folder === carryOver.folder?.id) ?? this.destination,
					offered: carryOver.items,
					notices: carryOver.notices,
					refused: null,
				})
			} catch (error) {
				this.refused = refusal(error) ?? 'No se pudo leer el acta anterior. Vuelve a intentarlo en un momento.'
			}
		},

		/**
		 * Adds the offered $item to the Tabla as its last line.
		 *
		 * @param item
		 */
		add(item) {
			this.tabla = this.tabla.trim() === '' ? item : `${this.tabla.trimEnd()}\n${item}`
			this.offered = this.offered.filter((one) => one !== item)
		},

		async start() {
			this.starting = true
			try {
				await listen(this.microphone)
			} catch (error) {
				console.error('ia: the microphone could not be used', error)
				showError(MICROPHONE_REFUSED)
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
				await record(meeting.id, meeting.title)
				window.location.hash = `#escriba/${meeting.id}`
			} catch (error) {
				release()
				// The server refuses a second Meeting with the one the person is recording elsewhere.
				const elsewhere = error?.response?.status === 409 ? error.response.data.ocs.data : null
				if (elsewhere !== null) {
					this.elsewhere = { id: elsewhere.meeting, message: elsewhere.message }
				} else {
					showError(refusal(error) ?? 'No se pudo comenzar la grabación. Vuelve a intentarlo en un momento.')
				}
				this.starting = false
			}
		},
	},
}
</script>
