<template>
	<section>
		<NcNoteCard type="info">
			Estas listas vienen de tu calendario, no del modelo.
		</NcNoteCard>
		<h3>{{ ahead ? 'Tus próximas reuniones' : 'Tus reuniones' }}</h3>
		<p v-if="meetings.length === 0" class="ia-hint">
			{{ ahead ? 'No tienes reuniones próximas en tus calendarios.' : 'No tienes reuniones en tus calendarios para este período.' }}
		</p>
		<ul v-else>
			<NcListItem
				v-for="meeting in meetings"
				:key="meeting.id"
				:name="meeting.title || 'Reunión sin título'"
				:details="meeting.calendar">
				<template #icon>
					<NcIconSvgWrapper :path="mdiCalendarOutline" />
				</template>
				<template #subname>
					{{ meetingText(meeting) }}
				</template>
			</NcListItem>
		</ul>
	</section>
</template>

<script>
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { meetingText } from './bulletins.js'
import { mdiCalendarOutline } from './icons.js'

/**
 * A person's Personal list: their meetings, from data, not the Model. It lists no documents for
 * their Cargo: a Reading's Cargos are not shown (APS-Conecta/ia#51).
 */
export default {
	name: 'PersonalList',
	components: { NcIconSvgWrapper, NcListItem, NcNoteCard },
	props: {
		meetings: { type: Array, required: true },
		/** «Para ti»'s view: only what is ahead, the meetings not yet ended. */
		ahead: { type: Boolean, default: false },
	},

	setup: () => ({ mdiCalendarOutline, meetingText }),
}
</script>
