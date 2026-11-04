<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row main-context-view">
		<div v-if="loading" class="icon-loading" />

		<div v-else-if="activeContext" :class="{ 'context--standalone': isStandalone }">
			<div v-if="isMenuRoute && !isStandalone" class="context__breadcrumb" data-cy="context-breadcrumb">
				<NcButton variant="tertiary" data-cy="context-menu-overview" @click="$router.push('/application/' + activeContext.id)">
					<template #icon>
						<ChevronLeft :size="20" />
					</template>
					{{ activeContext.name }}
				</NcButton>
				<span class="context__breadcrumb-separator" aria-hidden="true">/</span>
				<span class="context__breadcrumb-current">{{ selectedMenuItem ? selectedMenuItem.displayTitle : '' }}</span>
				<NcButton variant="secondary"
					:href="applicationUrl"
					target="_blank"
					rel="noopener"
					class="context__breadcrumb-open"
					data-cy="context-open-application">
					<template #icon>
						<OpenInNew :size="20" />
					</template>
					{{ t('tables', 'Open application') }}
				</NcButton>
			</div>

			<ApplicationOverview v-if="isOverview"
				:context="activeContext"
				:icon="icon"
				:can-manage="canManage" />

			<div v-else-if="!isMenuRoute && !isStandalone" class="content context">
				<div class="row first-row">
					<h1 class="context__title" data-cy="context-title">
						<NcIconSvgWrapper :svg="icon" :size="32" style="display: inline-block;" />&nbsp; {{
							activeContext.name }}
					</h1>
				</div>
				<div class="row space-L context__description">
					{{ activeContext.description }}
				</div>
				<ContextPageBar :context="activeContext"
					:selected-page-id="selectedPageId"
					:panel-id="pagePanelId"
					:can-manage="canManage"
					@select="openPage"
					@add-page="openPageForm(null)" />
			</div>

			<NcEmptyContent v-if="isMenuRoute && !menuTarget"
				:name="t('tables', 'This menu item points at nothing')"
				:description="t('tables', 'The page, view or table it opened no longer exists, or you have no access to it.')"
				data-cy="context-menu-target-missing" />
			<div v-else-if="menuTarget && menuTarget.data" class="context__menu-target" data-cy="context-menu-target">
				<DataWidget :key="menuTarget.data.type + '-' + menuTarget.data.id" :target="menuTarget.data" />
			</div>
			<div v-else-if="!isOverview"
				:id="pagePanelId"
				:role="showsPageBar ? 'tabpanel' : undefined"
				:aria-labelledby="showsPageBar && selectedPageId !== null ? 'context-page-tab-' + selectedPageId : undefined">
				<GridPage v-if="activePage"
					:key="activePage.id"
					:context="activeContext"
					:page="activePage"
					:can-edit="canManage && !isStandalone"
					:start-in-edit-mode="$route.query.edit === '1'"
					@saved="page => activePage = page"
					@edit-details="openPageForm"
					@delete="deletePage">
					<template #actions>
						<NcActionButton :close-after-click="true"
							data-cy="context-overview-link"
							@click="$router.push('/application/' + activeContext.id + '/overview')">
							<template #icon>
								<CogOutline :size="20" />
							</template>
							{{ t('tables', 'Manage application') }}
						</NcActionButton>
					</template>
				</GridPage>
				<div v-else-if="pageLoading" class="icon-loading" />
				<ErrorMessage v-else :message="t('tables', 'This page could not be found')" />
			</div>
		</div>

		<ErrorMessage v-else-if="errorMessage" :message="errorMessage" />

		<ContextPageForm :show-modal="pageFormOpen"
			:page="pageBeingEdited"
			@close="closePageForm"
			@submit="submitPageForm" />
		<MainModals />
	</div>
</template>

<script>
import MainModals from '../modules/modals/Modals.vue'
import { mapState, mapActions } from 'pinia'
import { NcActionButton, NcButton, NcEmptyContent, NcIconSvgWrapper } from '@nextcloud/vue'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'
import ChevronLeft from 'vue-material-design-icons/ChevronLeft.vue'
import CogOutline from 'vue-material-design-icons/CogOutline.vue'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import { emit } from '@nextcloud/event-bus'
import { NODE_TYPE_TABLE, NODE_TYPE_VIEW } from '../shared/constants.ts'
import svgHelper from '../shared/components/ncIconPicker/mixins/svgHelper.js'
import { useTablesStore } from '../store/store.js'
import ErrorMessage from '../modules/main/partials/ErrorMessage.vue'
import ContextPageBar from '../modules/grid/ContextPageBar.vue'
import GridPage from '../modules/grid/GridPage.vue'
import DataWidget from '../modules/grid/widgets/DataWidget.vue'
import ApplicationOverview from '../modules/main/sections/ApplicationOverview.vue'
import { menuItemRoute } from '../shared/utils/menuItems.js'
import ContextPageForm from '../modules/modals/ContextPageForm.vue'
import { contextPages, isStartPage } from '../modules/grid/gridLayout.js'
import permissionsMixin from '../shared/components/ncTable/mixins/permissionsMixin.js'
import displayError, { getNotFoundError, getGenericLoadError } from '../shared/utils/displayError.js'
import { showConfirmation } from '@nextcloud/dialogs'

export default {
	components: {
		MainModals,
		NcButton,
		NcActionButton,
		NcEmptyContent,
		NcIconSvgWrapper,
		ChevronLeft,
		CogOutline,
		OpenInNew,
		DataWidget,
		ApplicationOverview,
		ErrorMessage,
		ContextPageBar,
		GridPage,
		ContextPageForm,
	},

	mixins: [svgHelper, permissionsMixin],

	data() {
		return {
			loading: true,
			icon: null,
			context: null,
			errorMessage: null,
			loadedSignature: null,
			isReloading: false,
			activePage: null,
			pageLoading: false,
			pageFormOpen: false,
			pageBeingEdited: null,
			standaloneContextId: loadState('tables', 'contextId', null),
			openedFirstMenuItem: false,
		}
	},

	computed: {
		...mapState(useTablesStore, ['contexts', 'activeContextId', 'activeContext', 'menus']),
		activeMenu() {
			return this.menus[this.activeContext?.id] ?? null
		},
		/**
		 * The page shown: the grid page in the route, the page the menu item in the route opens,
		 * else the start page. Null for a menu item that opens no page.
		 *
		 * @return {number|null}
		 */
		selectedPageId() {
			if (this.$route.params.pageId) {
				return parseInt(this.$route.params.pageId)
			}
			if (this.isMenuRoute) {
				return this.menuTarget?.pageId ?? null
			}
			if (this.isOverview) {
				return null
			}
			return contextPages(this.activeContext).find(isStartPage)?.id ?? null
		},
		// Opened on its own, at /apps/tables/app/{id}, the application's menu is the navigation
		isStandalone() {
			return this.standaloneContextId !== null
		},
		showsPageBar() {
			return !this.isMenuRoute && !this.isStandalone
		},
		applicationUrl() {
			return window.location.origin + generateUrl('/apps/tables/app/' + this.activeContext?.id)
		},
		// The overview, where the application is managed inside Tables
		isOverview() {
			return this.$route.name === 'contextOverview' && !this.isStandalone
		},
		isMenuRoute() {
			return !!this.$route.params.itemId
		},
		selectedMenuItem() {
			const itemId = parseInt(this.$route.params.itemId)
			return itemId ? (this.activeMenu ?? []).find(item => item.id === itemId) ?? null : null
		},
		/**
		 * What the menu item in the route opens: a page of the application, or a table or view.
		 * Null when the item is unknown, a group or a link.
		 *
		 * @return {{pageId: number}|{data: {type: string, id: number}}|null}
		 */
		menuTarget() {
			const item = this.selectedMenuItem
			if (item?.target?.pageId) {
				return this.activeContext?.pages?.[item.target.pageId] ? { pageId: item.target.pageId } : null
			}
			const node = item?.target?.nodeRelId ? this.activeContext?.nodes?.[item.target.nodeRelId] : null
			return node ? { data: { type: node.node_type === NODE_TYPE_VIEW ? 'view' : 'table', id: node.node_id } } : null
		},
		pagePanelId() {
			return 'context-page-panel'
		},
		canManage() {
			return this.ownsContext(this.activeContext)
		},
	},

	watch: {

		activeContext: {
			handler() {
				if (this.errorMessage) {
					// Already showing an error, don't redirect
					return
				}
				const signature = this.contextSignature()
				if (signature === this.loadedSignature) {
					return
				}
				this.loadedSignature = signature
				this.reload()
			},
		},
		selectedPageId(pageId, previousPageId) {
			if (pageId !== previousPageId) {
				this.loadActivePage()
			}
		},
		activeMenu() {
			this.openFirstMenuItem()
		},
		'context.iconName': {
			async handler(value) {
				this.icon = value ? await this.getContextIcon(value) : ''
			},
			immediate: true,
		},
	},

	async mounted() {
		// An application opened on its own shows its menu in the navigation, which stays open
		if (!this.isStandalone) {
			emit('toggle-navigation', {
				open: false,
			})
		}
		await this.reload()
		this.openFirstMenuItem()
	},

	methods: {
		...mapActions(useTablesStore, ['loadContext', 'loadMenu', 'loadContextTable', 'loadContextView', 'loadContextPage', 'createContextPage', 'updateContextPage', 'deleteContextPage']),
		/**
		 * An application opened on its own starts on its first menu item that is not a link. Only
		 * once, so its start page stays reachable afterwards.
		 */
		openFirstMenuItem() {
			if (!this.isStandalone || this.openedFirstMenuItem || this.$route.params.itemId || this.$route.params.pageId || !this.activeContext) {
				return
			}
			const first = (this.activeMenu ?? []).find(item => menuItemRoute(item, this.activeContext.id) !== null)
			if (first) {
				this.openedFirstMenuItem = true
				this.$router.replace(menuItemRoute(first, this.activeContext.id)).catch(() => {})
			}
		},
		contextSignature() {
			const ctx = this.activeContext
			return ctx ? `${ctx.id}:${Object.keys(ctx.nodes || {}).sort().join(',')}` : null
		},
		async reload() {
			if (!this.activeContextId) {
				return
			}

			if (this.isReloading) {
				return
			}
			this.isReloading = true
			this.loading = true

			try {
				await this.loadContext({ id: this.activeContextId })
				await this.loadMenu(this.activeContextId)
				const index = this.contexts.findIndex(c => parseInt(c.id) === parseInt(this.activeContextId))
				this.context = this.contexts[index]

				if (!this.context) {
					this.errorMessage = t('tables', 'This application could not be found')
					return
				}

				this.loadedSignature = this.contextSignature()

				this.icon = await this.getContextIcon(this.activeContext.iconName)

				await this.loadActivePage()
			} catch (e) {
				if (e.message === 'NOT_FOUND') {
					this.errorMessage = getNotFoundError('application')
				} else {
					this.errorMessage = getGenericLoadError('application')
					displayError(e, this.errorMessage)
				}
			} finally {
				this.loading = false
				this.isReloading = false
			}
		},
		/**
		 * Loads the page shown with its widgets, and the tables and views of the application
		 * so data widgets can show their titles.
		 */
		async loadActivePage() {
			const pageId = this.selectedPageId
			if (pageId === null) {
				return
			}
			this.pageLoading = true
			this.activePage = null
			try {
				const page = await this.loadContextPage({ contextId: this.activeContextId, pageId })
				if (pageId === this.selectedPageId) {
					this.activePage = page
				}
			} catch (e) {
				if (e?.response?.status !== 404) {
					displayError(e, t('tables', 'Could not load the page.'))
				}
			} finally {
				this.pageLoading = false
			}
			await this.loadApplicationNodes()
		},
		/**
		 * Puts the tables and views of the application in the store, without their rows.
		 */
		async loadApplicationNodes() {
			for (const node of Object.values(this.activeContext?.nodes ?? {})) {
				try {
					if (parseInt(node.node_type) === NODE_TYPE_TABLE) {
						await this.loadContextTable({ id: node.node_id })
					} else if (parseInt(node.node_type) === NODE_TYPE_VIEW) {
						await this.loadContextView({ id: node.node_id })
					}
				} catch {
					// A table or view that cannot be loaded is shown by id in the widget dialog
				}
			}
		},
		/**
		 * Opens a page from the page bar.
		 *
		 * @param {object} page a page of the application
		 */
		openPage(page) {
			if (isStartPage(page)) {
				this.$router.push({ name: 'context', params: { contextId: this.activeContextId } })
			} else {
				this.$router.push({ name: 'contextPage', params: { contextId: this.activeContextId, pageId: page.id } })
			}
		},
		/**
		 * @param {object|null} page the grid page to edit, or null to add one
		 */
		openPageForm(page) {
			this.pageBeingEdited = page
			this.pageFormOpen = true
		},
		closePageForm() {
			this.pageFormOpen = false
			this.pageBeingEdited = null
		},
		/**
		 * Adds a grid page and opens it, or saves the details of the page being edited.
		 *
		 * @param {{title: string, icon: string, technicalName?: string, description: string}} data the page fields
		 */
		async submitPageForm(data) {
			const editing = this.pageBeingEdited
			const page = editing
				? await this.updateContextPage({ contextId: this.activeContextId, pageId: editing.id, data })
				: await this.createContextPage({ contextId: this.activeContextId, data })
			if (!page) {
				return
			}
			this.closePageForm()
			if (editing) {
				this.activePage = page
				return
			}
			await this.$router.push({ name: 'contextPage', params: { contextId: this.activeContextId, pageId: page.id } })
		},
		/**
		 * Deletes a grid page after confirmation and goes back to the start page.
		 *
		 * @param {object} page the page to delete
		 */
		async deletePage(page) {
			let confirmed = false
			try {
				confirmed = await showConfirmation({
					name: t('tables', 'Delete page'),
					text: t('tables', 'Delete the page "{title}" and its widgets? The tables and views stay in the application.', { title: page.title }),
					labelConfirm: t('tables', 'Delete page'),
					labelReject: t('tables', 'Cancel'),
					severity: 'warning',
				})
			} catch {
				// Closing the dialog keeps the page
			}
			if (confirmed && await this.deleteContextPage({ contextId: this.activeContextId, pageId: page.id })) {
				await this.$router.push({ name: 'context', params: { contextId: this.activeContextId } })
			}
		},
	},
}

</script>

<style scoped lang="scss">
.context {
	.row.first-row {
		display: flex;
		align-items: center;
		position: sticky;
		inset-inline-start: 0;
		top: 0;
		z-index: 15;
		background-color: var(--color-main-background);
		width: var(--app-content-width, 100%);
	}

	&__title {
		display: inline-flex;
	}

	&__overview-link {
		margin-inline: auto calc(4 * var(--default-grid-baseline));
	}

	&__description {
		margin: calc(3 * var(--default-grid-baseline, 4px));
		max-width: 790px;
		// Lines up with the page tabs and the widget texts
		margin-inline-start: calc(32px + 3 * var(--default-grid-baseline));
	}

	&:deep(.icon-vue) {
		min-width: 32px;
		min-height: 32px;
	}

	&__breadcrumb {
		position: sticky;
		top: 0;
		z-index: 15;
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: calc(2 * var(--default-grid-baseline));
		padding-block: calc(2 * var(--default-grid-baseline));
		padding-inline: calc(var(--default-clickable-area) + 4 * var(--default-grid-baseline)) calc(4 * var(--default-grid-baseline));
		border-bottom: 1px solid var(--color-border);
		background-color: var(--color-main-background);
	}

	&__breadcrumb-separator {
		color: var(--color-text-maxcontrast);
	}

	&__breadcrumb-current {
		font-weight: bold;
	}

	&__breadcrumb-open {
		margin-inline-start: auto;
	}

	&__menu-target {
		width: var(--app-content-width, 100%);
		padding-block: calc(2 * var(--default-grid-baseline));
	}
}

.context--standalone {
	// Leaves room for the navigation toggle over the top start corner of the content
	padding-inline-start: var(--default-clickable-area);
}

.main-context-view {
	width: max-content;
	min-width: var(--app-content-width, 100%);
}

:deep(h1) {
	font-size: unset;
	font-size: revert;
}
</style>
