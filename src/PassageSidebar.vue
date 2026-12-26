<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcAppSidebar
		ref="sidebar"
		:name="source.name"
		:subname="`Fuente ${source.number}`"
		@opened="showQuote"
		@close="$emit('close')">
		<div class="ia-passage">
			<p class="ia-hint">
				{{ whereText(source) }}
			</p>
			<NcNoteCard v-if="failure" type="error">
				{{ failure }}
			</NcNoteCard>
			<NcLoadingIcon v-else-if="text === null" name="Cargando el texto" :size="44" />
			<p v-else class="ia-passage__text">
				{{ text.before }}<mark ref="quote">{{ text.quote }}</mark>{{ text.after }}
			</p>
		</div>
	</NcAppSidebar>
</template>

<script>
import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { ocsGet, refusal } from './api.js'
import { whereText } from './search.js'

/** «Leer aquí»: an Answer source's quote, marked in the text around it. */
export default {
	name: 'PassageSidebar',
	components: { NcAppSidebar, NcLoadingIcon, NcNoteCard },
	props: {
		/** The Answer source, with its number. */
		source: { type: Object, required: true },
	},

	emits: ['close'],
	setup: () => ({ whereText }),
	data: () => ({ text: null, failure: null }),
	watch: {
		source() {
			// Another source while the panel is open: the focus comes here again.
			this.opener = document.activeElement
			this.$refs.sidebar.focus()
			this.load()
		},
	},

	created() {
		// NcAppSidebar takes the focus, and gives it back only when it stays mounted.
		this.opener = document.activeElement
	},

	mounted() {
		window.addEventListener('keydown', this.closeOnEscape)
		this.load()
	},

	unmounted() {
		window.removeEventListener('keydown', this.closeOnEscape)
		this.opener.focus()
	},

	methods: {
		/**
		 * NcAppSidebar closes with Escape at a phone's width alone.
		 *
		 * @param event
		 */
		closeOnEscape(event) {
			if (event.key === 'Escape') {
				this.$emit('close')
			}
		},

		async load() {
			const source = this.source
			this.text = null
			this.failure = null
			let text = null
			let failure = null
			try {
				text = await ocsGet(`passages/${source.fileId}/${source.position}?etag=${encodeURIComponent(source.etag)}`)
			} catch (error) {
				console.error('ia: the text around a quote did not load', error)
				failure = refusal(error) ?? 'No se pudo cargar el texto. Vuelve a intentarlo en un momento.'
			}
			// The text of a source that is no longer the one shown is dropped.
			if (source !== this.source) {
				return
			}
			this.text = text
			this.failure = failure
			await this.$nextTick()
			this.showQuote()
		},

		/** Once its text is here, and once the panel is open: opening focuses its heading, which scrolls back to the top. */
		showQuote() {
			this.$refs.quote?.scrollIntoView({ block: 'center' })
		},
	},
}
</script>

<style scoped>
.ia-passage {
	padding: calc(var(--default-grid-baseline) * 4);
	overflow-wrap: anywhere;
}

.ia-passage__text {
	margin-block-start: calc(var(--default-grid-baseline) * 3);
	white-space: pre-line;
}

.ia-passage mark {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}
</style>
