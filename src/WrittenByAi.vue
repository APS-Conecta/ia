<template>
	<NcChip
		text="Escrito por IA"
		variant="primary"
		:iconPath="mdiCreation"
		noClose />
</template>

<script>
import NcChip from '@nextcloud/vue/components/NcChip'
import { mdiCreation } from './icons.js'

/** The «Escrito por IA» chip, on a Review's findings, an Edition's Resumen, a Reading's summary and an Answer. */
export default {
	name: 'WrittenByAi',
	components: { NcChip },
	setup: () => ({ mdiCreation }),
}
</script>
