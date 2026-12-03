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
			<div class="ia-chips">
				<NcIconSvgWrapper :path="mdiFolderOutline" />
				<span>{{ folder?.name ?? 'Ningún destino elegido' }}</span>
				<NcButton variant="secondary" @click="pick">
					{{ folder ? 'Cambiar destino' : 'Elegir destino' }}
				</NcButton>
			</div>
			<p class="ia-hint">
				La carpeta donde quedará el acta.
			</p>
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
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { ocsPost, refusal } from './api.js'
import { listen, record, recording, release } from './escriba.js'
import { mdiFolderOutline, mdiMicrophone } from './icons.js'
import { pickFolder } from './page.js'

/** «Nueva acta»: the Meeting's title, its Destination and the consent, then «Comenzar grabación». */
export default {
	name: 'EscribaNew',
	components: { NcButton, NcCheckboxRadioSwitch, NcIconSvgWrapper, NcNoteCard, NcTextField },
	setup: () => ({ mdiFolderOutline, mdiMicrophone, recording }),
	data: () => ({ title: '', folder: null, consent: false, starting: false }),
	computed: {
		/** What still keeps «Comenzar grabación» disabled, or null. */
		missing() {
			if (recording.meeting !== null) {
				return 'Termina la grabación en curso para comenzar otra.'
			}
			if (this.title.trim() === '') {
				return 'Falta el título.'
			}
			if (this.folder === null) {
				return 'Falta elegir el destino.'
			}
			if (!this.consent) {
				return 'Falta confirmar que informaste la grabación.'
			}
			return null
		},
	},
	methods: {
		async pick() {
			this.folder = await pickFolder('Elegir el destino') ?? this.folder
		},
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
				const { meeting } = await ocsPost('meetings', { title: this.title, folder: Number(this.folder.id), consent: this.consent })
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
