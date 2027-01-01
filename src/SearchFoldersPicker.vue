<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div v-if="folders.length > 0" class="picker">
		<NcButton
			variant="tertiary"
			aria-controls="ia-search-folders"
			:aria-expanded="open"
			@click="open = !open">
			<template #icon>
				<NcIconSvgWrapper :path="mdiFolderOutline" />
			</template>
			<span class="picker__label">
				Buscar en: {{ says }}
				<NcIconSvgWrapper :path="open ? mdiChevronUp : mdiChevronDown" inline />
			</span>
		</NcButton>
		<fieldset v-show="open" id="ia-search-folders">
			<legend class="hidden-visually">
				Carpetas en las que buscar
			</legend>
			<p class="ia-hint">
				Si no eliges ninguna, busco en todas, en tus archivos y en lo que comparten contigo.
			</p>
			<div class="picker__list">
				<NcCheckboxRadioSwitch
					v-for="folder in folders"
					:key="folder.id"
					:modelValue="modelValue.includes(folder.id)"
					@update:modelValue="pick(folder.id, $event)">
					{{ folderName(folder.path) }}
				</NcCheckboxRadioSwitch>
			</div>
		</fieldset>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { ocsGet } from './api.js'
import { mdiChevronDown, mdiChevronUp, mdiFolderOutline } from './icons.js'
import { folderName } from './search.js'

/** «Buscar en»: the team folders to search a Question in, of those the person can open and «IA» uses. Nothing where there is none. */
export default {
	name: 'SearchFoldersPicker',
	components: { NcButton, NcCheckboxRadioSwitch, NcIconSvgWrapper },
	props: {
		/** The ids of those picked; none is all that the person can open. */
		modelValue: { type: Array, required: true },
	},

	emits: ['update:modelValue'],
	setup: () => ({ folderName, mdiChevronDown, mdiChevronUp, mdiFolderOutline }),
	data: () => ({ folders: [], open: false }),
	computed: {
		says() {
			const picked = this.modelValue.length
			return picked === 0 ? 'todas mis carpetas' : `${picked} ${picked === 1 ? 'carpeta' : 'carpetas'}`
		},
	},

	async created() {
		try {
			this.folders = (await ocsGet('search/folders')).folders
		} catch (error) {
			// Without them, a Question is searched in all.
			console.error('ia: the folders to search in did not load', error.response?.status)
		}
	},

	methods: {
		pick(id, picked) {
			this.$emit('update:modelValue', picked ? [...this.modelValue, id] : this.modelValue.filter((one) => one !== id))
		},
	},
}
</script>

<style scoped>
.picker {
	/* Close to the question it is for. */
	margin-block: calc(var(--default-grid-baseline) * -4) calc(var(--default-grid-baseline) * 6);
}

.picker__label {
	display: flex;
	gap: var(--default-grid-baseline);
	align-items: center;
}

.picker fieldset {
	margin: 0;
	padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 4);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container);
}

.picker__list {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(min(100%, calc(var(--default-grid-baseline) * 63)), 1fr));
	column-gap: calc(var(--default-grid-baseline) * 5);
	align-items: start;
	overflow-wrap: anywhere;
}
</style>
