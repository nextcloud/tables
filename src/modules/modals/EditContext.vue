<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog v-if="showModal" :name="t('tables', 'Edit application')" size="normal" data-cy="editContextModal"
		@closing="actionCancel">
		<div class="modal__content" data-cy="editContextModal">
			<div class="row">
				<div class="col-4 mandatory">
					{{ t('tables', 'Title') }}
				</div>
				<div class="col-4" style="display: inline-flex;">
					<NcIconPicker :close-on-select="true" @select="setIcon">
						<NcButton type="tertiary" :aria-label="t('tables', 'Select an icon for application')"
							:title="t('tables', 'Select icon')" @click.prevent>
							<template #icon>
								<NcIconSvgWrapper :svg="icon.svg" />
							</template>
						</NcButton>
					</NcIconPicker>
					<input v-model="title" :class="{ missing: errorTitle }" type="text" data-cy="editContextTitle"
						:placeholder="t('tables', 'Title of the application')">
				</div>
			</div>
			<div class="col-4 row space-T">
				<div class="col-4">
					{{ t('tables', 'Description') }}
				</div>
				<input v-model="description" type="text" data-cy="editContextDes"
					:placeholder="t('tables', 'Description of the application')">
			</div>
			<div class="col-4 row space-T">
				<div class="col-4">
					{{ t('tables', 'Resources') }}
				</div>
				<NcContextResource v-model:resources="resources" v-model:receivers="receivers" />
			</div>
			<div v-if="menuItems !== null" class="col-4 row space-T">
				<div class="col-4">
					{{ t('tables', 'Menu') }}
				</div>
				<MenuItemsEditor ref="menuItemsEditor" v-model:items="menuItems" :context="localContext" />
			</div>
			<div class="row space-T">
				<NcActionCheckbox :model-value="showInNavigationDefault" @change="changeDisplayMode">
					{{ t('tables', 'Show in app list') }}
				</NcActionCheckbox>
				<p class="nav-display-subtext">
					{{ t('tables', 'This can be overridden by a per-account preference') }}
				</p>
			</div>
			<div class="row space-T">
				<div class="fix-col-4 space-T justify-between">
					<NcButton v-if="!prepareDeleteContext" type="error" @click="prepareDeleteContext = true">
						{{ t('tables', 'Delete') }}
					</NcButton>
					<NcButton v-if="prepareDeleteContext" :wide="true" type="error" @click="actionDeleteContext">
						{{ t('tables', 'I really want to delete this application!') }}
					</NcButton>
					<div class="right-additional-button">
						<NcButton v-if="ownsContext(localContext)" data-cy="transferContextSubmitBtn"
							@click="actionTransfer">
							{{ t('tables', 'Transfer application') }}
						</NcButton>
						<NcButton type="primary" data-cy="editContextSubmitBtn" @click="submit">
							{{ t('tables', 'Save') }}
						</NcButton>
					</div>
				</div>
			</div>
		</div>
	</NcDialog>
</template>

<script>
import { NcDialog, NcButton, NcIconSvgWrapper, NcActionCheckbox } from '@nextcloud/vue'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { getCurrentUser } from '@nextcloud/auth'
import '@nextcloud/dialogs/style.css'
import { mapState, mapActions } from 'pinia'
import NcContextResource from '../../shared/components/ncContextResource/NcContextResource.vue'
import MenuItemsEditor from '../../shared/components/ncContextResource/MenuItemsEditor.vue'
import { areMenuItemsValid, fromMenuItems, toMenuItemPayload } from '../../shared/utils/menuItems.js'
import NcIconPicker from '../../shared/components/ncIconPicker/NcIconPicker.vue'
import { NODE_TYPE_TABLE, NODE_TYPE_VIEW, PERMISSION_READ, PERMISSION_CREATE, PERMISSION_UPDATE, PERMISSION_DELETE, NAV_ENTRY_MODE } from '../../shared/constants.ts'
import svgHelper from '../../shared/components/ncIconPicker/mixins/svgHelper.js'
import permissionBitmask from '../../shared/components/ncContextResource/mixins/permissionBitmask.js'
import { emit } from '@nextcloud/event-bus'
import permissionsMixin from '../../shared/components/ncTable/mixins/permissionsMixin.js'
import { useTablesStore } from '../../store/store.js'

export default {
	name: 'EditContext',
	components: {
		NcDialog,
		NcButton,
		NcIconPicker,
		NcIconSvgWrapper,
		NcContextResource,
		MenuItemsEditor,
		NcActionCheckbox,
	},
	mixins: [svgHelper, permissionBitmask, permissionsMixin],
	props: {
		showModal: {
			type: Boolean,
			default: false,
		},
		contextId: {
			type: Number,
			default: null,
		},
	},
	emits: [
		'close',
	],
	data() {
		return {
			title: '',
			icon: {
				name: 'equalizer',
				svg: null,
			},
			description: '',
			errorTitle: false,
			resources: [],
			receivers: [],
			// null while the menu of the application is not loaded, so saving leaves it as it is
			menuItems: null,
			PERMISSION_READ,
			PERMISSION_CREATE,
			PERMISSION_UPDATE,
			PERMISSION_DELETE,
			prepareDeleteContext: false,
			showInNavigationDefault: false,
		}
	},
	computed: {
		...mapState(useTablesStore, ['getContext', 'tables', 'views', 'activeContextId']),
		localContext() {
			return this.getContext(this.contextId)
		},
	},
	watch: {
		title() {
			if (this.title && this.title.length >= 200) {
				showError(t('tables', 'The title character limit is 200 characters. Please use a shorter title.'))
				this.title = this.title.slice(0, 199)
			}
		},
		contextId() {
			if (this.contextId) {
				const context = this.getContext(this.contextId)
				this.title = context.name
				this.setIcon(this.localContext.iconName)
				this.description = context.description
				this.resources = context ? this.getContextResources(context) : []
				this.receivers = context ? this.getContextReceivers(context) : []
				this.showInNavigationDefault = this.getNavDisplay(context)
				this.loadMenu()
			}
		},
	},
	methods: {
		...mapActions(useTablesStore, ['updateContext', 'removeContext', 'loadContext']),
		/**
		 * Fills the menu editor. The list of applications comes without menus, so the
		 * application is loaded once more when its menu is missing.
		 */
		async loadMenu() {
			const contextId = this.contextId
			this.menuItems = null
			if (!Array.isArray(this.localContext?.menuItems)) {
				try {
					await this.loadContext({ id: contextId })
				} catch {
					// loadContext reported the error; saving then leaves the menu as it is
					return
				}
			}
			if (contextId === this.contextId && Array.isArray(this.localContext?.menuItems)) {
				this.menuItems = fromMenuItems(this.localContext.menuItems)
			}
		},
		async setIcon(iconName) {
			this.icon.name = iconName
			this.icon.svg = await this.getContextIcon(iconName)
		},
		actionCancel() {
			this.reset()
			this.$emit('close')
		},
		async submit() {
			// Show every menu error now, and never send a menu the server would refuse
			this.$refs.menuItemsEditor?.touchAll()
			if (this.menuItems !== null && !areMenuItemsValid(this.menuItems)) {
				return
			}
			if (this.title === '') {
				showError(t('tables', 'Cannot update application. Title is missing.'))
				this.errorTitle = true
			} else {
				const dataResources = this.resources.map(resource => {
					return {
						id: parseInt(resource.id),
						type: parseInt(resource.nodeType),
						permissions: this.getPermissionBitmaskFromBools(true /* ensure read permission is always true */, resource.permissionCreate, resource.permissionUpdate, resource.permissionDelete),
					}
				})
				const data = {
					name: this.title,
					iconName: this.icon.name,
					description: this.description,
					nodes: dataResources,
				}
				if (this.menuItems !== null) {
					data.menuItems = this.menuItems.map(item => toMenuItemPayload(item, this.menuItems))
				}
				const context = this.getContext(this.contextId)
				// adding share to oneself to have navigation display control
				this.receivers.push(
					{
						id: getCurrentUser().uid,
						displayName: getCurrentUser().uid,
						icon: 'icon-user',
						isUser: true,
						key: 'user-' + getCurrentUser().uid,
					})
				const displayMode = this.showInNavigationDefault ? 'NAV_ENTRY_MODE_ALL' : 'NAV_ENTRY_MODE_HIDDEN'
				const res = await this.updateContext({ id: this.contextId, data, previousReceivers: Object.values(context.sharing), receivers: this.receivers, displayMode: NAV_ENTRY_MODE[displayMode] })
				if (res) {
					showSuccess(t('tables', 'Updated application "{contextTitle}".', { contextTitle: this.title }))
					this.actionCancel()
				}
			}
		},
		reset() {
			const context = this.getContext(this.contextId)
			this.title = ''
			this.errorTitle = false
			this.icon.name = 'equalizer'
			this.description = ''
			this.resources = context ? this.getContextResources(context) : []
			this.receivers = context ? this.getContextReceivers(context) : []
			this.prepareDeleteContext = false
			this.showInNavigationDefault = this.getNavDisplay(context)
			this.menuItems = null
		},
		getNavDisplay(context) {
			const shares = Object.keys(context.sharing || {})
			if (shares.length) {
				const displayMode = context.sharing[shares[0]].display_mode_default
				return displayMode !== 0
			}
			return false
		},
		getContextReceivers(context) {
			let sharing = Object.values(context.sharing)
			sharing = sharing.filter((share) => !(getCurrentUser().uid === share.receiver && share.receiver_type === 'user'))
			const receivers = sharing.map((share) => {
				return {
					id: share.receiver,
					displayName: share.receiver_display_name,
					icon: share.receiver_type === 'user' ? 'icon-user' : 'icon-group',
					isUser: share.receiver_type === 'user',
					key: share.receiver_type + '-' + share.receiver,
				}
			})
			return receivers
		},
		getPermissionFromBitmask(bitmask, permission) {
			return !!(bitmask & permission)
		},
		getContextResources(context) {
			const resources = []
			if (context && context.pages) {
				const pages = Object.values(context.pages)
				const startPage = pages.find(p => p.page_type === 'startpage')

				if (startPage && startPage.content) {
					const sortedContent = Object.values(startPage.content).sort((a, b) => a.order - b.order)

					for (const content of sortedContent) {
						const node = context.nodes[content.node_rel_id]
						if (!node) continue

						if (parseInt(node.node_type) === NODE_TYPE_TABLE || parseInt(node.node_type) === NODE_TYPE_VIEW) {
							const element = parseInt(node.node_type) === NODE_TYPE_TABLE ? this.tables.find(t => t.id === node.node_id) : this.views.find(v => v.id === node.node_id)
							if (element) {
								const elementKey = parseInt(node.node_type) === NODE_TYPE_TABLE ? 'table-' : 'view-'
								const resource = {
									title: element.title,
									emoji: element.emoji,
									key: `${elementKey}` + element.id,
									nodeType: parseInt(node.node_type) === NODE_TYPE_TABLE ? NODE_TYPE_TABLE : NODE_TYPE_VIEW,
									id: (element.id).toString(),
									permissionRead: this.getPermissionFromBitmask(node.permissions, PERMISSION_READ),
									permissionCreate: this.getPermissionFromBitmask(node.permissions, PERMISSION_CREATE),
									permissionUpdate: this.getPermissionFromBitmask(node.permissions, PERMISSION_UPDATE),
									permissionDelete: this.getPermissionFromBitmask(node.permissions, PERMISSION_DELETE),
								}
								resources.push(resource)
							}
						}
					}
				}
			}
			return resources
		},
		async actionDeleteContext() {
			this.prepareDeleteContext = false
			const context = this.getContext(this.contextId)
			const res = await this.removeContext({ context, receivers: context.sharing })
			if (res) {
				showSuccess(t('tables', 'Application "{context}" removed.', { context: this.title }))
				// if the active context was deleted, go to startpage
				if (this.contextId === this.activeContextId) {
					await this.$router.push('/').catch(err => err)
				}
				this.actionCancel()
			}

		},
		changeDisplayMode() {
			this.showInNavigationDefault = !this.showInNavigationDefault
		},
		actionTransfer() {
			emit('tables:context:edit', null)
			emit('tables:context:transfer', this.localContext)
		},
	},
}
</script>
<style lang="scss" scoped>
.right-additional-button {
	display: inline-flex;
}

.right-additional-button>button {
	margin-inline-start: calc(var(--default-grid-baseline) * 3);
}

:deep(.element-description) {
	padding-inline: 0 !important;
	max-width: 100%;
}

.nav-display-subtext {
	color: var(--color-text-maxcontrast)
}

li {
	list-style: none;
}
</style>
