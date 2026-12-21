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
		<NcEmptyContent
			v-else-if="meetings.length === 0"
			name="Todavía no grabas ninguna reunión"
			description="Con «Nueva acta» grabas una reunión y ves su texto aparecer por partes.">
			<template #icon>
				<NcIconSvgWrapper :path="mdiMicrophoneMessage" />
			</template>
		</NcEmptyContent>
		<template v-else>
			<NcSelect
				v-if="teams.length > 1"
				v-model="team"
				inputLabel="Equipo"
				:options="teams"
				:clearable="false" />
			<section v-for="block in blocks" :key="block.name">
				<h3>{{ block.name }}</h3>
				<ul :aria-label="block.name">
					<NcListItem
						v-for="meeting in block.meetings"
						:key="meeting.id"
						:name="meeting.title"
						:href="`#escriba/${meeting.id}`"
						:details="STATES[meeting.state]"
						@click="open($event, meeting)">
						<template #icon>
							<NcIconSvgWrapper :path="mdiMicrophone" />
						</template>
						<template #subname>
							{{ subname(meeting) }}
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
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { ocsGet } from './api.js'
import { endsAlone, finalizedText, keptFor, STATES } from './escriba.js'
import { mdiMicrophone, mdiMicrophoneMessage, mdiPlus } from './icons.js'
import { openHere } from './page.js'
import { when } from './reviews.js'

/** The home list's blocks, in order, and the states each one shows. */
const BLOCKS = [
	{ name: 'Ahora', states: ['recording', 'paused', 'interrupted'] },
	{ name: 'En curso', states: ['transcribing', 'writing'] },
	{ name: 'Listas para revisar', states: ['ready'] },
	{ name: 'Finalizadas', states: ['finalizada'] },
]
/** The states whose Meeting opens in the sidebar (EscribaSidebar), not on a page of its own. */
const IN_SIDEBAR = ['ready', 'finalizada']
/** The filter's option that shows every Meeting. */
const ALL = { id: 'all', label: 'Todos los equipos' }

/**
 * «Escriba Virtual»'s home: «Nueva acta» and the person's Meetings, by state, newest first; a
 * ready or Finalizada Acta opens in the sidebar, the others on their own page. A team's option of the
 * filter covers all its Destinations; an Instancia has its own option.
 */
export default {
	name: 'EscribaHome',
	components: { NcButton, NcEmptyContent, NcIconSvgWrapper, NcListItem, NcLoadingIcon, NcNoteCard, NcSelect },
	props: {
		/** Moves on each time a Meeting changes in the sidebar: the list loads again. */
		version: { type: Number, default: 0 },
	},

	emits: ['open'],
	setup: () => ({ mdiMicrophone, mdiMicrophoneMessage, mdiPlus, STATES }),
	data: () => ({ state: 'loading', meetings: [], destinations: [], team: ALL }),
	computed: {
		/** The filter's options: «Todos los equipos», then one per team and per Instancia the Meetings' Destinations belong to. */
		teams() {
			const options = new Map(this.meetings.map((meeting) => this.option(meeting)).filter((option) => option !== null).map((option) => [option.id, option]))
			return [ALL, ...options.values()]
		},

		shown() {
			return this.team.id === ALL.id ? this.meetings : this.meetings.filter((meeting) => this.option(meeting)?.id === this.team.id)
		},

		blocks() {
			return BLOCKS.map((block) => ({ name: block.name, meetings: this.shown.filter((meeting) => block.states.includes(meeting.state)) }))
				.filter((block) => block.meetings.length > 0)
		},
	},

	watch: {
		version() {
			this.load()
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		/**
		 * The filter option $meeting belongs to: its team, or its Destination for an Instancia; null when its Destination is gone.
		 *
		 * @param meeting
		 */
		option(meeting) {
			const destination = this.destinations.find((one) => one.folder === meeting.folder)
			if (destination === undefined) {
				return null
			}
			return destination.team === null ? { id: `destination:${destination.id}`, label: destination.name } : { id: `team:${destination.team.id}`, label: destination.team.name }
		},

		async load() {
			try {
				// The Destinations are for the filter: when they do not load, the list shows every Meeting.
				this.destinations = await ocsGet('destinations').then((answer) => answer.destinations, (error) => {
					console.error('ia: the Destinations did not load', error)
					return []
				})
				this.meetings = (await ocsGet('meetings')).meetings
				if (!this.teams.some((option) => option.id === this.team.id)) {
					this.team = ALL
				}
				this.state = 'ready'
			} catch (error) {
				console.error('ia: the Meetings did not load', error)
				this.state = 'failed'
			}
		},

		open(event, meeting) {
			if (!IN_SIDEBAR.includes(meeting.state)) {
				openHere(event, `#escriba/${meeting.id}`)
				return
			}
			event.preventDefault()
			this.$emit('open', meeting.id)
		},

		/**
		 * When the Meeting started; for an Interrumpida one when it ends by itself, and for a ready or Finalizada Acta what became of its Recording.
		 *
		 * @param meeting
		 */
		subname(meeting) {
			const started = when(meeting.startedAt)
			if (meeting.state === 'interrupted') {
				return `${started} · ${endsAlone(meeting)}`
			}
			if (meeting.state === 'ready') {
				return `${started} · La grabación se borra ${keptFor(meeting)} o al finalizar.`
			}
			return meeting.state === 'finalizada' ? `${started} · ${finalizedText(meeting)}` : started
		},
	},
}
</script>
