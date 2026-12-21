<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ia-volume">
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
		<template v-if="live">
			<div
				class="ia-meter"
				role="meter"
				aria-label="Nivel de sonido"
				aria-valuemin="0"
				aria-valuemax="100"
				:aria-valuenow="Math.round(recording.level * 100)">
				<div :style="{ transform: `scaleX(${recording.level})` }" />
			</div>
			<p class="ia-hint" role="status">
				{{ recording.word }}
			</p>
		</template>
	</div>
</template>

<script>
import { recording, setVolume } from './escriba.js'

/**
 * «Volumen del micrófono»: a slider from 0 to 200 % that this browser remembers; while «live», a level bar and a word
 * for the level of the signal after the volume («Muy bajo», «Bien», «Muy alto: se satura»).
 */
export default {
	name: 'EscribaMicrophone',

	props: {
		live: { type: Boolean, default: false },
	},

	setup: () => ({ recording, setVolume }),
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
</style>
