<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSelect
		:modelValue="modelValue"
		:inputLabel="label"
		placeholder="Agregar un grupo…"
		label="name"
		:options="found.filter((group) => !without.includes(group.id))"
		:loading="searching"
		:filterable="false"
		multiple
		@search="search"
		@update:modelValue="$emit('update:modelValue', $event)" />
</template>

<script>
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { ocsGet } from './api.js'

/** Some of the suite's groups, for those who administer «IA»: searched on the server as the person types. */
export default {
	name: 'GroupPicker',
	components: { NcSelect },
	props: {
		/** The groups chosen, each { id, name }. */
		modelValue: { type: Array, required: true },
		label: { type: String, required: true },
		/** The ids of the groups not to offer. */
		without: { type: Array, default: () => [] },
	},

	emits: ['update:modelValue'],
	data: () => ({ found: [], searching: false }),
	mounted() {
		this.search('')
	},

	methods: {
		async search(text) {
			this.searching = true
			try {
				this.found = (await ocsGet(`admin/groups?search=${encodeURIComponent(text)}`)).groups
			} catch (error) {
				console.error('ia: the groups did not load', error)
			} finally {
				this.searching = false
			}
		},
	},
}
</script>
