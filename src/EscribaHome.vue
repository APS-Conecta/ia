<template>
	<div class="ia-page">
		<h2>Escriba Virtual</h2>
		<p class="ia-lead">
			Graba una reunión en la sala y recibe su acta en tu carpeta de actas.
		</p>
		<div class="ia-chips">
			<NcButton variant="primary" href="#escriba/nueva">
				<template #icon>
					<NcIconSvgWrapper :path="mdiPlus" />
				</template>
				Nueva acta
			</NcButton>
		</div>

		<NcLoadingIcon v-if="state === 'loading'" :size="44" />
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudieron cargar tus reuniones. Recarga la página; si vuelve a ocurrir, avisa al administrador.
		</NcNoteCard>
		<NcEmptyContent v-else-if="meetings.length === 0"
			name="Todavía no grabas ninguna reunión"
			description="Con «Nueva acta» grabas una reunión y ves su texto aparecer por partes.">
			<template #icon>
				<NcIconSvgWrapper :path="mdiMicrophoneMessage" />
			</template>
		</NcEmptyContent>
		<template v-else>
			<section v-for="block in blocks" :key="block.name">
				<h3>{{ block.name }}</h3>
				<ul :aria-label="block.name">
					<NcListItem v-for="meeting in block.meetings"
						:key="meeting.id"
						:name="meeting.title"
						:href="`#escriba/${meeting.id}`"
						:details="STATES[meeting.state]"
						@click="openHere($event, `#escriba/${meeting.id}`)">
						<template #icon>
							<NcIconSvgWrapper :path="mdiMicrophone" />
						</template>
						<template #subname>
							{{ when(meeting.startedAt) }}
						</template>
					</NcListItem>
				</ul>
			</section>
			<p class="ia-hint">
				Solo tú ves esta lista.
			</p>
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
import { ocsGet } from './api.js'
import { STATES } from './escriba.js'
import { mdiMicrophone, mdiMicrophoneMessage, mdiPlus } from './icons.js'
import { openHere } from './page.js'
import { when } from './reviews.js'

/** The home list's blocks, in order, and the states each one shows. */
const BLOCKS = [
	{ name: 'Ahora', states: ['recording', 'paused', 'interrupted'] },
	{ name: 'En curso', states: ['transcribing', 'writing'] },
	{ name: 'Listas para revisar', states: ['ready'] },
]

/** «Escriba Virtual»'s home: «Nueva acta» and the person's Meetings, by state, newest first. */
export default {
	name: 'EscribaHome',
	components: { NcButton, NcEmptyContent, NcIconSvgWrapper, NcListItem, NcLoadingIcon, NcNoteCard },
	setup: () => ({ mdiMicrophone, mdiMicrophoneMessage, mdiPlus, openHere, STATES, when }),
	data: () => ({ state: 'loading', meetings: [] }),
	computed: {
		blocks() {
			return BLOCKS.map((block) => ({ name: block.name, meetings: this.meetings.filter((meeting) => block.states.includes(meeting.state)) }))
				.filter((block) => block.meetings.length > 0)
		},
	},
	async mounted() {
		try {
			this.meetings = (await ocsGet('meetings')).meetings
			this.state = 'ready'
		} catch (error) {
			console.error('ia: the Meetings did not load', error)
			this.state = 'failed'
		}
	},
}
</script>
