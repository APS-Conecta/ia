<template>
	<NcSettingsSection name="Dónde se guardan las actas" description="Ves las carpetas que puedes abrir.">
		<div v-if="canAdd" class="ia-chips">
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
			:description="canAdd ? 'Con «Agregar destino» eliges una carpeta donde puedas crear archivos.' : 'Quien administra «IA» los agrega.'">
			<template #icon>
				<NcIconSvgWrapper :path="mdiFolderOutline" />
			</template>
		</NcEmptyContent>
		<template v-else>
			<section v-for="group in groups" :key="group.title">
				<h3>{{ group.title }}</h3>
				<ul :aria-label="group.title">
					<NcListItem
						v-for="destination in group.destinations"
						:key="destination.id"
						:name="destination.name"
						href="#configuracion/escriba"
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
			Quienes administran «IA», la dirección y la subdirección administran los destinos que pueden abrir; la jefatura de cada equipo, los de su equipo. Los demás ven la lista sin cambiarla.
		</NcNoteCard>
		<NcNoteCard type="info" heading="Quién puede leer las actas">
			Cada acta queda con los permisos de su carpeta: quien puede abrir la carpeta puede leer y corregir el acta. Quitar un destino no mueve ni borra las actas que ya tiene.
		</NcNoteCard>

		<NcDialog
			v-if="renaming !== null"
			name="Cambiar nombre"
			:buttons="[{ label: 'Cancelar' }, { label: 'Guardar', variant: 'primary', callback: rename }]"
			@closing="renaming = null">
			<NcTextField v-model="renaming.name" label="Nombre del destino" />
		</NcDialog>
	</NcSettingsSection>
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
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { ocsDelete, ocsGet, ocsPost, ocsPut, refusal } from './api.js'
import { mdiClose, mdiFolderOutline, mdiPencilOutline, mdiPlus } from './icons.js'
import { pickFolder } from './page.js'

/** The Destinations' groups, in the order «Dónde se guardan las actas» lists them, by the kind the server answers. */
const GROUPS = { equipo: 'Dirección y Subdirección', programa: 'Programas', sector: 'Sectores', unidad: 'Unidades', instancia: 'Instancias' }

/**
 * «Dónde se guardan las actas»: the Destinations the person can open, by kind. Whoever manages a Destination renames and removes it, and adds one with the folder picker.
 */
export default {
	name: 'EscribaDestinations',
	components: { NcActionButton, NcButton, NcDialog, NcEmptyContent, NcIconSvgWrapper, NcListItem, NcLoadingIcon, NcNoteCard, NcSettingsSection, NcTextField },
	props: { admin: { type: Boolean, default: false } },
	setup: () => ({ mdiClose, mdiFolderOutline, mdiPencilOutline, mdiPlus }),
	data: () => ({ state: 'loading', destinations: [], canAdd: false, renaming: null }),
	computed: {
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
			const answer = await ocsGet('destinations')
			this.destinations = answer.destinations
			this.canAdd = answer.canAdd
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
