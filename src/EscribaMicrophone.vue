<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ia-form">
		<NcSelect
			v-if="!live"
			v-model="microphone"
			inputLabel="Micrófono"
			:options="microphoneOptions"
			:reduce="(option) => option.id"
			:clearable="false" />
		<label for="ia-volume">Volumen del micrófono</label>
		<div class="ia-chips">
			<input
				id="ia-volume"
				type="range"
				min="0"
				max="200"
				step="10"
				:value="recording.volume"
				:aria-valuetext="`${recording.volume} %`"
				@input="setVolume(Number($event.target.value))">
			<span aria-hidden="true">{{ recording.volume }} %</span>
		</div>
		<div v-if="!live" class="ia-chips">
			<NcButton :disabled="recording.meeting !== null || recording.test !== null" @click="testMicrophone">
				Probar
			</NcButton>
			<p v-if="recording.test !== null" class="ia-hint" role="status">
				{{ recording.test === 'recording' ? `Grabando ${TEST_SECONDS} segundos de prueba: habla normalmente` : 'Reproduciendo la prueba' }}
			</p>
		</div>
		<template v-if="live || recording.test === 'recording'">
			<div
				class="ia-meter"
				:class="{ 'ia-meter-muted': recording.muted }"
				role="meter"
				aria-label="Nivel de sonido"
				aria-valuemin="0"
				aria-valuemax="100"
				:aria-valuenow="Math.round(recording.level * 100)">
				<div :style="{ transform: `scaleX(${recording.level})` }" />
			</div>
			<p v-if="!recording.muted" class="ia-hint" role="status">
				{{ recording.word }}
			</p>
		</template>
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { DEFAULT_MICROPHONE, MICROPHONE_KEY, microphones, recording, remember, remembered, setVolume, stopTest, TEST_SECONDS, testMicrophone } from './escriba.js'

/**
 * The microphone and «Volumen del micrófono»: a microphone select (not while «live») and a slider from 0 to 200 % that this browser remembers; while «live», and while
 * «Probar» records, a level bar and a word for the level of the signal after the volume («Muy bajo», «Bien», «Muy alto: se satura»). Leaving it ends «Probar».
 */
export default {
	name: 'EscribaMicrophone',

	components: { NcButton, NcSelect },

	props: {
		live: { type: Boolean, default: false },
	},

	setup: () => ({ recording, setVolume, TEST_SECONDS, testMicrophone }),

	data: () => ({ microphone: remembered(MICROPHONE_KEY, ''), microphoneOptions: [DEFAULT_MICROPHONE] }),

	watch: {
		microphone(id) {
			remember(MICROPHONE_KEY, id)
		},
	},

	async mounted() {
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

	unmounted() {
		stopTest()
	},
}
</script>

<style scoped>
.ia-meter {
	height: calc(var(--default-grid-baseline) * 2);
	max-width: 400px;
	overflow: hidden;
	border-radius: var(--border-radius-pill);
	background: var(--color-background-darker);
}

.ia-meter > div {
	height: 100%;
	transform-origin: left;
	background: var(--color-primary-element);
}

.ia-meter-muted > div {
	background: var(--color-text-maxcontrast);
}
</style>
