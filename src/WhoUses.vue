<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<p v-if="groups === null" class="everybody">
			Por ahora la usa todo el personal.
		</p>
		<template v-else>
			<p class="ia-hint">
				El resto del personal no la ve en su menú.
			</p>
			<!-- The focus comes here when the button that had it goes with its group. -->
			<ul
				ref="list"
				tabindex="-1"
				class="ia-chips groups"
				aria-label="Quiénes usan «IA»">
				<li v-for="group in groups" :key="group.id" :title="group.name">
					<NcChip
						:text="group.name"
						:variant="removable(group) ? 'primary' : 'secondary'"
						:noClose="!removable(group)"
						:ariaLabelClose="`Quitar ${group.name}`"
						@close="remove(group)" />
				</li>
				<li><NcChip text="Administración" noClose /></li>
			</ul>
		</template>
		<GroupPicker
			v-if="whoUses.allowed"
			:modelValue="[]"
			label="Abrir a otro grupo"
			:without="['admin', ...ids()]"
			@update:modelValue="([group]) => add(group)" />
		<p v-else class="ia-hint only-read">
			<NcIconSvgWrapper :path="mdiLockOutline" inline />
			Lo cambian Dirección, Subdirección y Administración.
		</p>
		<NcDialog
			v-if="first"
			name="¿Limitar «IA» a este grupo?"
			:message="`Desde ahora la usan solo ${first.name} y Administración. El resto del personal deja de verla en su menú, hasta que agregues sus grupos.`"
			:buttons="[{ label: 'Cancelar' }, { label: 'Limitar «IA»', variant: 'primary', callback: () => start(first) }]"
			@closing="first = null" />
	</div>
</template>

<script>
import { showError, showSuccess, showUndo } from '@nextcloud/dialogs'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import GroupPicker from './GroupPicker.vue'
import { ocsPut, refusal } from './api.js'
import { mdiLockOutline } from './icons.js'

/**
 * «Quiénes usan «IA»»: the groups that use it beside Nextcloud's admins, for whoever may change them with a way to add one
 * and to remove those that aren't fixed. The first group of a server without a list closes «IA» to everybody else, so it
 * is asked about, and has no «Deshacer».
 */
export default {
	name: 'WhoUses',
	components: { GroupPicker, NcChip, NcDialog, NcIconSvgWrapper },
	props: {
		/** The list as the server gave it: { groups, allowed }, its groups null while there is none. */
		whoUses: { type: Object, required: true },
	},

	setup: () => ({ mdiLockOutline }),
	/** groups: as the server last kept them; first: the group that would start the list; saved: once the last save is over; toast: the last «Deshacer». */
	data() {
		return { groups: this.whoUses.groups, first: null, saved: Promise.resolve(), toast: null }
	},

	beforeUnmount() {
		this.toast?.hideToast()
	},

	methods: {
		ids() {
			return (this.groups ?? []).map((group) => group.id)
		},

		removable(group) {
			return this.whoUses.allowed && !group.fixed
		},

		async start(group) {
			if (await this.save((ids) => [...ids, group.id])) {
				showSuccess('Guardado')
			}
		},

		async add(group) {
			if (this.groups === null) {
				this.first = group
			} else if (await this.save((ids) => [...ids, group.id])) {
				this.offerUndo(`${group.name} ya usa «IA».`, (ids) => ids.filter((id) => id !== group.id))
			}
		},

		async remove(group) {
			if (await this.save((ids) => ids.filter((id) => id !== group.id))) {
				this.$refs.list?.focus({ preventScroll: true })
				this.offerUndo(`${group.name} ya no usa «IA».`, (ids) => [...ids, group.id])
			}
		},

		offerUndo(text, change) {
			this.toast?.hideToast()
			this.toast = showUndo(text, () => this.save(change))
		},

		/**
		 * Saves the list as $change makes it from the ids on it, after the save before: each sends the whole list. Answers
		 * whether the server took it.
		 *
		 * @param change
		 */
		save(change) {
			this.saved = this.saved.then(async () => {
				try {
					this.groups = (await ocsPut('admin/ia-groups', { groups: change(this.ids()) })).whoUses.groups
					return true
				} catch (error) {
					showError(refusal(error) ?? 'No se pudo guardar. Inténtalo de nuevo.')
					return false
				}
			})
			return this.saved
		},
	},
}
</script>

<style scoped>
.everybody,
.groups {
	margin-block: calc(var(--default-grid-baseline) * 3);
}

.groups li {
	/* A long name is cut at the card's edge. */
	max-width: 100%;
}

.groups :deep(.nc-chip--primary button) {
	/* NcChip leaves its button in the page's text colour. */
	color: var(--color-primary-element-text);
}

.groups:focus {
	/* Only the page puts the focus here. */
	outline: none;
}

.only-read {
	display: flex;
	gap: var(--default-grid-baseline);
	align-items: center;
	margin-block-start: calc(var(--default-grid-baseline) * 3);
}
</style>
