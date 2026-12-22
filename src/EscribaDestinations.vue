<template>
	<div class="ia-page">
		<h2>Configuración</h2>
		<h3>Destinos del establecimiento</h3>
		<p class="ia-lead">
			Las carpetas donde se guardan las actas del establecimiento. Ves las que puedes abrir.
		</p>
		<div v-if="manager" class="ia-chips">
			<NcButton variant="primary" :disabled="state !== 'ready'" @click="add">
				<template #icon>
					<NcIconSvgWrapper :path="mdiPlus" />
				</template>
				Agregar destino
			</NcButton>
		</div>
		<p class="ia-hint">
			Cada acta queda en la carpeta «Actas» del destino, que se crea con la primera acta; si el destino ya se llama «Actas», queda en él.
		</p>

		<NcLoadingIcon v-if="state === 'loading'" :size="44" />
		<NcNoteCard v-else-if="state === 'failed'" type="error">
			No se pudieron cargar los destinos. Recarga la página; si vuelve a ocurrir, avisa al administrador.
		</NcNoteCard>
		<NcEmptyContent
			v-else-if="destinations.length === 0"
			name="Todavía no hay destinos que puedas abrir"
			:description="manager ? 'Con «Agregar destino» eliges una carpeta donde puedas crear archivos.' : 'Quien administra «IA» los agrega.'">
			<template #icon>
				<NcIconSvgWrapper :path="mdiFolderOutline" />
			</template>
		</NcEmptyContent>
		<template v-else>
			<section v-for="group in groups" :key="group.title">
				<h4>{{ group.title }}</h4>
				<ul :aria-label="group.title">
					<NcListItem
						v-for="destination in group.destinations"
						:key="destination.id"
						:name="destination.name"
						href="#escriba/configuracion"
						:actions-aria-label="`Acciones de ${destination.path}`"
						:active="false"
						forceDisplayActions
						forceMenu>
						<template #icon>
							<NcIconSvgWrapper :path="mdiFolderOutline" />
						</template>
						<template #subname>
							{{ destination.path }}
						</template>
						<template v-if="destination.manages" #actions>
							<NcActionButton @click="renaming = { id: destination.id, name: destination.name }">
								<template #icon>
									<NcIconSvgWrapper :path="mdiPencilOutline" />
								</template>
								Cambiar nombre
							</NcActionButton>
							<NcActionButton @click="remove(destination.id)">
								<template #icon>
									<NcIconSvgWrapper :path="mdiClose" />
								</template>
								Quitar destino
							</NcActionButton>
						</template>
					</NcListItem>
				</ul>
			</section>
		</template>
		<NcNoteCard type="info" heading="Quién los administra">
			Quienes administran «IA», la dirección y la subdirección administran todos los destinos; la jefatura de cada equipo administra los de su equipo. Los demás ven la lista sin cambiarla.
		</NcNoteCard>
		<NcNoteCard type="info" heading="Quién puede leer las actas">
			Cada acta queda con los permisos de su carpeta: quien puede abrir la carpeta puede leer y corregir el acta. Quitar un destino no mueve ni borra las actas que ya tiene.
		</NcNoteCard>

		<h3>Este equipo</h3>
		<p class="ia-hint">
			El micrófono y el volumen se guardan solo en este navegador; no se envían al servidor.
		</p>
		<EscribaMicrophone />

		<NcDialog
			v-if="renaming !== null"
			name="Cambiar nombre"
			:buttons="[{ label: 'Cancelar' }, { label: 'Guardar', variant: 'primary', callback: rename }]"
			@closing="renaming = null">
			<NcTextField v-model="renaming.name" label="Nombre del destino" />
		</NcDialog>
	</div>
</template>

<script>
import { showError } from '@nextcloud/dialogs'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import EscribaMicrophone from './EscribaMicrophone.vue'
import { ocsDelete, ocsGet, ocsPost, ocsPut, refusal } from './api.js'
import { mdiClose, mdiFolderOutline, mdiPencilOutline, mdiPlus } from './icons.js'
import { pickFolder } from './page.js'

/** The Destinations' groups, in the order «Configuración» lists them, by the kind the server answers. */
const GROUPS = { equipo: 'Dirección y Subdirección', programa: 'Programas', sector: 'Sectores', unidad: 'Unidades', instancia: 'Instancias' }

/**
 * «Configuración»: the Destinations the person can open, by kind, and «Este equipo» (the microphone and volume of this
 * browser). Whoever manages a Destination renames and removes it, and adds one with the folder picker.
 */
export default {
	name: 'EscribaDestinations',
	components: { EscribaMicrophone, NcActionButton, NcButton, NcDialog, NcEmptyContent, NcIconSvgWrapper, NcListItem, NcLoadingIcon, NcNoteCard, NcTextField },
	props: { admin: { type: Boolean, default: false } },
	setup: () => ({ mdiClose, mdiFolderOutline, mdiPencilOutline, mdiPlus }),
	data: () => ({ state: 'loading', destinations: [], renaming: null }),
	computed: {
		/** Whether the person manages a Destination, or is an admin (who manages every one). */
		manager() {
			return this.admin || this.destinations.some((destination) => destination.manages)
		},

		/** The Destinations by kind, the kinds none has left out. */
		groups() {
			return Object.entries(GROUPS)
				.map(([kind, title]) => ({ title, destinations: this.destinations.filter((destination) => destination.kind === kind) }))
				.filter((group) => group.destinations.length > 0)
		},

		/**
		 * Where the folder picker opens: a jefatura's team folder (the shortest path of what they manage); an admin, or
		 * a manager of Destinations that share no folder, starts at the root.
		 */
		pickerStart() {
			const managed = this.destinations.filter((destination) => destination.manages)
			const shortest = managed.map((destination) => destination.path).sort((a, b) => a.length - b.length)[0]
			const together = managed.every(({ path }) => path === shortest || path.startsWith(shortest + '/'))
			return this.admin || !together ? undefined : shortest
		},
	},

	async mounted() {
		try {
			this.destinations = (await ocsGet('destinations')).destinations
			this.state = 'ready'
		} catch (error) {
			console.error('ia: the Destinations did not load', error)
			this.state = 'failed'
		}
	},

	methods: {
		async add() {
			const folder = await pickFolder('Elegir el destino', this.pickerStart)
			if (folder === null) {
				return
			}
			await this.change(async () => {
				await ocsPost('destinations', { folder: Number(folder.id) })
				return (await ocsGet('destinations')).destinations
			}, 'No se pudo agregar el destino. Vuelve a intentarlo en un momento.')
		},

		async rename() {
			const { id, name } = this.renaming
			try {
				const { destination } = await ocsPut(`destinations/${id}`, { name })
				this.destinations = this.destinations.map((one) => (one.id === id ? destination : one))
			} catch (error) {
				showError(refusal(error) ?? 'No se pudo cambiar el nombre. Vuelve a intentarlo en un momento.')
			}
		},

		async remove(id) {
			await this.change(async () => (await ocsDelete(`destinations/${id}`)).destinations, 'No se pudo quitar el destino. Vuelve a intentarlo en un momento.')
		},

		/**
		 * Shows the Destinations $call answers, or the reason it was refused, else $failed.
		 *
		 * @param call
		 * @param failed
		 */
		async change(call, failed) {
			try {
				this.destinations = await call()
			} catch (error) {
				showError(refusal(error) ?? failed)
			}
		},
	},
}
</script>
