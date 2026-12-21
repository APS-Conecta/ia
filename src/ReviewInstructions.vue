<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
	<NcDialog
		name="Revisar con IA"
		:buttons="buttons"
		@closed="$emit('close', chosen)">
		<NcTextArea
			v-model="text"
			label="Qué más revisar (opcional)"
			placeholder="Por ejemplo: comprueba que tenga fecha de vigencia y responsables."
			:maxlength="1000"
			:rows="4"
			resize="vertical" />
	</NcDialog>
</template>

<script>
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'

/**
 * Asks what else a manual Review should check. Closes with that text ('' for none), or with nothing
 * when the person cancels.
 */
export default {
	name: 'ReviewInstructions',
	components: { NcDialog, NcTextArea },
	emits: ['close'],
	data() {
		return {
			text: '',
			chosen: undefined,
			buttons: [
				{ label: 'Cancelar' },
				{ label: 'Revisar', variant: 'primary', callback: () => { this.chosen = this.text } },
			],
		}
	},
}
</script>
