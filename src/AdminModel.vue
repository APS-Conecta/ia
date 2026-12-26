<template>
	<div>
		<NcNoteCard v-if="modelSwitch.offList" type="warning">
			{{ models.model }} ya no está en la lista de modelos aprobados. Sigue respondiendo, pero {{ modelSwitch.allowed ? 'elige otro de la lista' : 'pide a un administrador de Nextcloud que elija otro' }}.
		</NcNoteCard>
		<NcNoteCard v-if="gpuUnused" type="warning" heading="La tarjeta gráfica del servidor no se está usando">
			Las respuestas de «IA» tardan más de lo que podrían, porque el modelo corre en el procesador. Pide a quien mantiene el servidor que revise el controlador de la tarjeta.
		</NcNoteCard>
		<dl class="models">
			<dt>Modelo</dt>
			<dd>{{ inUse ? `${inUse.name} (${inUse.model})` : (models.model || 'Sin configurar') }}</dd>
			<dt>Modelo de voz</dt>
			<dd>{{ models.speech || 'Sin configurar' }}</dd>
		</dl>

		<NcNoteCard v-if="pending" type="info" :heading="`Cambiando a ${change.name}`">
			<label v-if="change.step === 'download'">
				{{ `Descargando: ${gb(size * change.progress / 100)} de ${gb(size)} GB` }}
				<NcProgressBar :value="change.progress" size="medium" />
			</label>
			<p v-else>
				{{ change.step === 'check' ? 'Comprobando que responde…' : 'Empieza en menos de 5 minutos.' }}
			</p>
			<p class="muted">
				El modelo en uso sigue trabajando hasta que el nuevo responda. Mientras se comprueba, el trabajo en fila puede esperar unos minutos. Puedes cerrar esta página.
			</p>
		</NcNoteCard>
		<NcNoteCard
			v-else-if="change"
			type="error"
			heading="No se cambió el modelo"
			:text="`${change.name}: ${change.error} Sigue en uso ${inUse?.name ?? models.model}.`" />

		<p v-if="modelSwitch.offered.length === 0" class="muted">
			Este servidor no ofrece otro modelo para elegir aquí.
		</p>
		<template v-else>
			<ul class="offered" aria-label="Modelos para este servidor">
				<li v-for="model in modelSwitch.offered" :key="model.model">
					<div class="model">
						<strong>{{ model.name }}</strong>
						<span class="muted">{{ `${model.model} · ${gb(model.downloadGb)} GB de descarga` }}</span>
					</div>
					<strong v-if="model.model === models.model">En uso</strong>
					<NcButton
						v-else-if="modelSwitch.allowed"
						:aria-label="`Usar este modelo: ${model.name}`"
						:disabled="pending || starting"
						@click="start(model.model)">
						Usar este modelo
					</NcButton>
				</li>
			</ul>
			<p v-if="!modelSwitch.allowed" class="muted">
				Solo los administradores de Nextcloud cambian el modelo.
			</p>
		</template>
		<p v-for="model in modelSwitch.replaced" :key="model" class="muted">
			{{ `${model} se borra cuando termine el trabajo que ya empezó con él.` }}
		</p>
	</div>
</template>

<script>
import { showError, showSuccess } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar'
import { ocsGet, ocsPost, refusal } from './api.js'

/** Milliseconds between two looks at a switch under way. */
const EVERY = 5_000

const gb = (size) => size.toLocaleString('es-CL', { maximumFractionDigits: 1 })

/**
 * «Configuración» › «General» › «Modelo»: the Model in use, the ones this server offers and, for
 * Nextcloud's admins, the switch to one of them, which a background job makes. It follows a switch
 * under way until it ends, whoever started it, and tells its parent each answer with `changed`.
 */
export default {
	name: 'AdminModel',
	components: { NcButton, NcNoteCard, NcProgressBar },
	props: {
		/** The names of the Model and the Speech model in use. */
		models: { type: Object, required: true },
		/** What this server offers and the switch under way (IaModelSwitch). */
		modelSwitch: { type: Object, required: true },
	},

	emits: ['changed'],
	setup: () => ({ gb }),
	data: () => ({ starting: false, timer: null, asked: 0, gpuUnused: false }),
	computed: {
		inUse() {
			return this.modelSwitch.offered.find(({ model }) => model === this.models.model)
		},

		change() {
			return this.modelSwitch.switch
		},

		pending() {
			return this.change !== null && this.change.error === null
		},

		size() {
			return this.modelSwitch.offered.find(({ model }) => model === this.change.model)?.downloadGb ?? 0
		},
	},

	watch: {
		'models.model': { immediate: true, handler: 'askGpu' },
		pending: {
			immediate: true,
			handler(pending) {
				clearTimeout(this.timer)
				if (pending) {
					this.timer = setTimeout(this.follow, EVERY)
				}
			},
		},
	},

	beforeUnmount() {
		++this.asked
		clearTimeout(this.timer)
	},

	methods: {
		async askGpu(model) {
			const { unused } = await ocsGet('admin/gpu').catch(() => ({ unused: false }))
			// A switch may have ended since.
			if (model === this.models.model) {
				this.gpuUnused = unused
			}
		},

		async start(model) {
			this.starting = true
			++this.asked
			try {
				this.$emit('changed', await ocsPost('admin/model', { model }))
			} catch (error) {
				showError(refusal(error) ?? 'No se pudo cambiar el modelo. Inténtalo de nuevo.')
			} finally {
				this.starting = false
			}
		},

		async follow() {
			const { model, name } = this.change
			const mine = ++this.asked
			let settings = null
			try {
				settings = await ocsGet('admin/settings')
			} catch (error) {
				// The next look may work: Nextcloud itself may be restarting.
				console.error('ia: the Model switch did not load', error)
			}
			if (mine !== this.asked) {
				return
			}
			if (settings) {
				this.$emit('changed', settings)
			}
			if (!settings || settings.modelSwitch.switch?.error === null) {
				this.timer = setTimeout(this.follow, EVERY)
			} else if (settings.models.model === model) {
				showSuccess(`Listo: «IA» usa ${name}.`)
			}
		},
	},
}
</script>

<style scoped>
.muted {
	color: var(--color-text-maxcontrast);
}

.models {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 4);
}

.models dd {
	margin: 0;
	overflow-wrap: anywhere;
}

.offered li {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	align-items: center;
	justify-content: space-between;
	padding: calc(var(--default-grid-baseline) * 2) 0;
	border-bottom: 1px solid var(--color-border);
}

.model {
	display: flex;
	flex-direction: column;
	min-width: 0;
	overflow-wrap: anywhere;
}
</style>
