<template>
	<div class="ia-page">
		<h2>Destinos</h2>
		<p class="ia-lead">
			Las carpetas donde se guardan tus actas. La predeterminada aparece elegida en cada acta nueva, y puedes cambiarla al comenzar.
		</p>
		<div class="ia-chips">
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
			No se pudieron cargar tus destinos. Recarga la página; si vuelve a ocurrir, avisa al administrador.
		</NcNoteCard>
		<NcEmptyContent
			v-else-if="destinations.length === 0"
			name="Todavía no tienes destinos"
			description="Con «Agregar destino» eliges una carpeta donde puedas crear archivos.">
			<template #icon>
				<NcIconSvgWrapper :path="mdiFolderOutline" />
			</template>
		</NcEmptyContent>
		<ul v-else aria-label="Mis destinos">
			<NcListItem
				v-for="destination in destinations"
				:key="destination.id"
				:name="destination.path ?? 'Una carpeta que ya no puedes abrir'"
				href="#escriba/destinos"
				:details="destination.default ? 'Predeterminado' : ''"
				:actions-aria-label="`Acciones de ${destination.path ?? 'este destino'}`"
				:active="false"
				forceDisplayActions
				forceMenu>
				<template #icon>
					<NcIconSvgWrapper :path="mdiFolderOutline" />
				</template>
				<template #actions>
					<NcActionButton v-if="!destination.default" @click="makeDefault(destination.id)">
						<template #icon>
							<NcIconSvgWrapper :path="mdiStarOutline" />
						</template>
						Usar como predeterminado
					</NcActionButton>
					<NcActionButton @click="remove(destination.id)">
						<template #icon>
							<NcIconSvgWrapper :path="mdiClose" />
						</template>
						Quitar de mis destinos
					</NcActionButton>
				</template>
			</NcListItem>
		</ul>
		<NcNoteCard type="info" heading="Quién puede leer las actas">
			Cada acta queda con los permisos de su carpeta: quien puede abrir la carpeta puede leer y corregir el acta. Quitar un destino no mueve ni borra las actas que ya tiene.
		</NcNoteCard>
	</div>
</template>

<script>
import { showError } from '@nextcloud/dialogs'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { ocsDelete, ocsGet, ocsPost, ocsPut, refusal } from './api.js'
import { mdiClose, mdiFolderOutline, mdiPlus, mdiStarOutline } from './icons.js'
import { pickFolder } from './page.js'

/** «Destinos»: the person's Destinations, one the default; they add one with the folder picker, change the default and remove one. */
export default {
	name: 'EscribaDestinations',
	components: { NcActionButton, NcButton, NcEmptyContent, NcIconSvgWrapper, NcListItem, NcLoadingIcon, NcNoteCard },
	setup: () => ({ mdiClose, mdiFolderOutline, mdiPlus, mdiStarOutline }),
	data: () => ({ state: 'loading', destinations: [] }),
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
			const folder = await pickFolder('Elegir el destino')
			if (folder === null) {
				return
			}
			await this.change(async () => {
				await ocsPost('destinations', { folder: Number(folder.id) })
				return (await ocsGet('destinations')).destinations
			}, 'No se pudo agregar el destino. Vuelve a intentarlo en un momento.')
		},

		async makeDefault(id) {
			await this.change(async () => (await ocsPut(`destinations/${id}/default`, {})).destinations, 'No se pudo cambiar el destino predeterminado. Vuelve a intentarlo en un momento.')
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
