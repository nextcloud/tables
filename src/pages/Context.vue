<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="row main-context-view">
		<div v-if="loading" class="icon-loading loading-placeholder" />

		<div v-else-if="activeContext">
			<div class="content context">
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

			<div :id="pagePanelId"
				role="tabpanel"
				:aria-labelledby="selectedPageId !== null ? pageTabId(selectedPageId) : undefined">
				<template v-if="activePageId !== null">
					<GridPage v-if="activePage"
						ref="gridPage"
						:key="activePage.id"
						:context="activeContext"
						:page="activePage"
						:can-edit="canManage"
						@saved="page => activePage = page"
						@edit-details="openPageForm"
						@delete="deletePage" />
					<div v-else-if="pageLoading" class="icon-loading" />
					<ErrorMessage v-else :message="t('tables', 'This page could not be found')" />
				</template>

				<div v-else class="resources">
					<div v-for="resource in contextResources" :key="resource.key">
						<div v-if="!resource.isView" class="resource">
							<TableWrapper v-model:view-setting="resourceViewSettings[resource.key]" :table="resource" :columns="columns[resource.key]"
								:rows="rows[resource.key]" @create-column="createColumn(false, resource)"
								@import-scheme="openImportSchemeModal(resource)"
								@import="openImportModal(resource, false)" @download-csv="downloadCSV(resource, false)"
								@download-filtered-csv="rows => downloadFilteredCSV(rows, resource, false)" />
						</div>
						<div v-else-if="resource.isView" class="resource">
							<CustomView v-model:view-setting="resourceViewSettings[resource.key]" :view="resource" :columns="columns[resource.key]"
								:rows="rows[resource.key]" @create-column="createColumn(true, resource)"
								@import="openImportModal(resource, true)" @download-csv="downloadCSV(resource, true)"
								@download-filtered-csv="rows => downloadFilteredCSV(rows, resource, true)" />
						</div>
					</div>
				</div>
			</div>
		</div>

		<ErrorMessage v-else-if="errorMessage" :message="errorMessage" />

		<ContextPageForm :show-modal="pageFormOpen"
			:page="pageBeingEdited"
			:pending="pageFormPending"
			@close="closePageForm"
			@submit="submitPageForm" />
		<MainModals />
	</div>
</template>

<script>
import MainModals from '../modules/modals/Modals.vue'
import { mapState, mapActions, storeToRefs } from 'pinia'
import { NcIconSvgWrapper } from '@nextcloud/vue'
import TableWrapper from '../modules/main/sections/TableWrapper.vue'
import CustomView from '../modules/main/sections/View.vue'
import { emit } from '@nextcloud/event-bus'
import { NODE_TYPE_TABLE, NODE_TYPE_VIEW } from '../shared/constants.ts'
import exportTableMixin from '../shared/components/ncTable/mixins/exportTableMixin.js'
import svgHelper from '../shared/components/ncIconPicker/mixins/svgHelper.js'
import { useTablesStore } from '../store/store.js'
import { useDataStore } from '../store/data.js'
import ErrorMessage from '../modules/main/partials/ErrorMessage.vue'
import ContextPageBar from '../modules/grid/ContextPageBar.vue'
import GridPage from '../modules/grid/GridPage.vue'
import ContextPageForm from '../modules/modals/ContextPageForm.vue'
import { contextPages, isStartPage, pageTabId, pageTitle } from '../modules/grid/gridLayout.js'
import permissionsMixin from '../shared/components/ncTable/mixins/permissionsMixin.js'
import displayError, { getNotFoundError, getGenericLoadError } from '../shared/utils/displayError.js'
import { getDialogBuilder, showError } from '@nextcloud/dialogs'

export default {
	components: {
		MainModals,
		NcIconSvgWrapper,
		ErrorMessage,
		TableWrapper,
		CustomView,
		ContextPageBar,
		GridPage,
		ContextPageForm,
	},

	mixins: [exportTableMixin, svgHelper, permissionsMixin],
	setup() {
		const store = useDataStore()
		const { getColumns, getRows } = storeToRefs(store)
		return { getColumns, getRows }
	},

	data() {
		return {
			loading: true,
			icon: null,
			resourceViewSettings: {},
			context: null,
			contextResources: [],
			errorMessage: null,
			loadedSignature: null,
			isReloading: false,
			reloadPending: false,
			activePage: null,
			pageLoading: false,
			pageFormOpen: false,
			pageFormPending: false,
			pagePanelId: 'context-page-panel',
			pageBeingEdited: null,
		}
	},

	computed: {
		...mapState(useTablesStore, ['tables', 'contexts', 'activeContextId', 'views', 'activeContext']),
		// The grid page in the route; null on the start page
		activePageId() {
			return this.$route.params.pageId ? parseInt(this.$route.params.pageId) : null
		},
		// The page shown: the grid page in the route, else the start page
		selectedPageId() {
			if (this.activePageId !== null) {
				return this.activePageId
			}
			return contextPages(this.activeContext).find(isStartPage)?.id ?? null
		},
		canManage() {
			return this.ownsContext(this.activeContext)
		},
		rows() {
			const rows = {}
			if (this.context && this.context.nodes) {
				for (const [, node] of Object.entries(this.context.nodes)) {
					if (parseInt(node.node_type) === NODE_TYPE_TABLE) {
						const rowId = this.getKey(false, node.node_id)
						rows[rowId] = this.getRows(false, node.node_id)
					} else if (parseInt(node.node_type) === NODE_TYPE_VIEW) {
						const rowId = this.getKey(true, node.node_id)
						rows[rowId] = this.getRows(true, node.node_id)
					}
				}
			}
			return rows

		},

		columns() {
			const columns = {}
			if (this.context && this.context.nodes) {
				for (const [, node] of Object.entries(this.context.nodes)) {
					if (parseInt(node.node_type) === NODE_TYPE_TABLE) {
						const columnId = this.getKey(false, node.node_id)
						columns[columnId] = this.getColumns(false, node.node_id)
					} else if (parseInt(node.node_type) === NODE_TYPE_VIEW) {
						const columnId = this.getKey(true, node.node_id)
						columns[columnId] = this.getColumns(true, node.node_id)
					}

				}
			}
			return columns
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
		activePageId(pageId, previousPageId) {
			if (pageId !== null) {
				this.loadActivePage()
			} else if (previousPageId !== null) {
				// The start page resources are only loaded while the start page is shown
				this.reload()
			}
		},
		'context.iconName': {
			async handler(value) {
				this.icon = value ? await this.getContextIcon(value) : ''
			},
			immediate: true,
		},
	},

	created() {
		// Counts the page loads, so a load that a newer one overtook leaves the page alone
		this.pageRequest = 0
	},

	async mounted() {
		emit('toggle-navigation', {
			open: false,
		})
		await this.reload()
	},

	methods: {
		pageTabId,
		...mapActions(useTablesStore, ['loadContext', 'validateExportAccess', 'loadContextTable', 'loadContextView', 'loadContextPage', 'createContextPage', 'updateContextPage', 'deleteContextPage']),
		...mapActions(useDataStore, ['loadColumnsFromBE', 'loadRowsFromBE', 'loadRelationsFromBE']),
		contextSignature() {
			const ctx = this.activeContext
			return ctx ? `${ctx.id}:${Object.keys(ctx.nodes || {}).sort().join(',')}` : null
		},
		async reload() {
			if (!this.activeContextId) {
				return
			}

			// A reload asked for while one runs follows it, so it sees the latest application
			if (this.isReloading) {
				this.reloadPending = true
				return
			}
			this.isReloading = true
			// The same application is refreshed in place, so an edit of its page goes on
			const quiet = this.context !== null && parseInt(this.context.id) === parseInt(this.activeContextId) && !this.errorMessage
			if (!quiet) {
				this.loading = true
				this.contextResources = []
				this.resourceViewSettings = {}
			}
			const resources = []
			const viewSettings = {}

			try {
				await this.loadContext({ id: this.activeContextId })
				const index = this.contexts.findIndex(c => parseInt(c.id) === parseInt(this.activeContextId))
				this.context = this.contexts[index]

				if (!this.context) {
					this.errorMessage = t('tables', 'This application could not be found')
					return
				}

				this.loadedSignature = this.contextSignature()

				this.icon = await this.getContextIcon(this.activeContext.iconName)

				if (this.activePageId !== null) {
					await this.loadActivePage()
				} else if (this.context && this.context.pages) {
					const pages = Object.values(this.context.pages)
					const startPage = pages.find(p => p.page_type === 'startpage')

					if (startPage && startPage.content) {
						const sortedContent = Object.values(startPage.content).sort((a, b) => a.order - b.order)

						for (const content of sortedContent) {
							const node = this.context.nodes[content.node_rel_id]
							if (!node) continue

							try {
								const nodeType = parseInt(node.node_type)
								if (nodeType === NODE_TYPE_TABLE) {

									await this.loadContextTable({ id: node.node_id })
									const table = this.tables.find(table => table.id === node.node_id)
									if (table) {
										await this.loadColumnsFromBE({
											view: null,
											tableId: table.id,
										})
										await this.loadRowsFromBE({
											viewId: null,
											tableId: table.id,
										})
										await this.loadRelationsFromBE({
											tableId: table.id,
										})
										table.key = (table.id).toString()
										table.isView = false
										viewSettings[table.key] = this.resourceViewSettings[table.key] ?? this.createViewSetting(table)
										resources.push(table)
									}

								} else if (nodeType === NODE_TYPE_VIEW) {
									await this.loadContextView({ id: node.node_id })
									const view = this.views.find(view => view.id === node.node_id)
									if (view) {
										await this.loadColumnsFromBE({
											view,
										})
										await this.loadRowsFromBE({
											viewId: view.id,
											tableId: view.tableId,
										})
										await this.loadRelationsFromBE({
											viewId: view.id,
										})
										view.key = 'view-' + (view.id).toString()
										view.isView = true
										viewSettings[view.key] = this.resourceViewSettings[view.key] ?? this.createViewSetting(view)
										resources.push(view)
									}
								}
							} catch (err) {
								console.error(`Failed to load resource ${node.node_id}:`, err)
								this.errorMessage = t('tables', 'Some resources in this application could not be loaded')
							}
						}
					}
					this.resourceViewSettings = viewSettings
					this.contextResources = resources
					// TODO: check this
					// Fallback if no startpage or content (though unexpected for valid contexts with nodes)
					// If nodes exist but not in startpage content, they won't be shown.
					// This matches backend logic where nodes are added to startpage.
				}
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

			if (this.reloadPending) {
				this.reloadPending = false
				await this.reload()
			}
		},
		/**
		 * Loads the grid page in the route with its widgets, and the tables and views of the
		 * application so data widgets can show their titles.
		 */
		async loadActivePage() {
			const pageId = this.activePageId
			this.pageLoading = true
			// The page shown stays until it is loaded again, so its edit mode keeps its draft
			if (this.activePage?.id !== pageId) {
				this.activePage = null
			}
			const request = ++this.pageRequest
			try {
				const page = await this.loadContextPage({ contextId: this.activeContextId, pageId })
				if (request === this.pageRequest && pageId === this.activePageId) {
					this.activePage = page
				}
			} catch (e) {
				if (request !== this.pageRequest) {
					return
				}
				if (e?.response?.status !== 404) {
					displayError(e, t('tables', 'Could not load the page.'))
				} else {
					this.activePage = null
				}
			} finally {
				if (request === this.pageRequest) {
					this.pageLoading = false
				}
			}
			if (request === this.pageRequest) {
				await this.loadApplicationNodes()
			}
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
			if (this.pageBeingEdited) {
				this.$refs.gridPage?.focusPageActions()
			}
			this.pageFormOpen = false
			this.pageBeingEdited = null
		},
		/**
		 * Adds a grid page and opens it, or saves the details of the page being edited.
		 *
		 * @param {{title: string, icon: string, slug?: string, description: string}} data the page fields
		 */
		async submitPageForm(data) {
			const editing = this.pageBeingEdited
			this.pageFormPending = true
			let page
			try {
				page = editing
					? await this.updateContextPage({ contextId: this.activeContextId, pageId: editing.id, data })
					: await this.createContextPage({ contextId: this.activeContextId, data })
			} finally {
				this.pageFormPending = false
			}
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
				await getDialogBuilder(t('tables', 'Delete page'))
					.setText(t('tables', 'Delete the page "{title}" and its widgets? The tables and views stay in the application.', { title: pageTitle(page) }, undefined, { escape: false }))
					.setSeverity('warning')
					.addButton({ label: t('tables', 'Cancel'), callback: () => {} })
					.addButton({ label: t('tables', 'Delete page'), variant: 'error', callback: () => { confirmed = true } })
					.build()
					.show()
			} catch {
				// Closing the dialog keeps the page
			}
			if (confirmed && await this.deleteContextPage({ contextId: this.activeContextId, pageId: page.id })) {
				await this.$router.push({ name: 'context', params: { contextId: this.activeContextId } })
			}
		},
		createColumn(isView, element) {
			emit('tables:column:create', { isView, element })
		},
		createViewSetting(element) {
			const viewSetting = {}

			if (element?.sort?.length) {
				viewSetting.presetSorting = [...element.sort]
			}

			return viewSetting
		},
		async downloadCSV(element, isView) {
			const access = await this.validateExportAccess({
				id: element.id,
				isView,
			})

			if (!access?.ok) {
				if (access?.reason === 'NO_ACCESS') {
					showError(t('tables', 'Your access was revoked. Reload the page to update your permissions.'))
				}
				return
			}

			const rowId = this.getKey(isView, element.id)
			const colId = this.getKey(isView, element.id)
			this.downloadCsv(this.rows[rowId], this.columns[colId], element.title)
		},
		async downloadFilteredCSV(rows, element, isView) {
			const access = await this.validateExportAccess({
				id: element.id,
				isView,
			})

			if (!access?.ok) {
				if (access?.reason === 'NO_ACCESS') {
					showError(t('tables', 'Your access was revoked. Reload the page to update your permissions.'))
				}
				return
			}

			const colId = this.getKey(isView, element.id)
			this.downloadCsv(rows, this.columns[colId], element.title)
		},
		getKey(isView, id) {
			return isView ? 'view-' + id : id
		},
		openImportModal(element, isView) {
			emit('tables:modal:import', { element, isView })
		},
		openImportSchemeModal(table) {
			emit('tables:modal:table-scheme-import', { table })
		},
	},
}

</script>

<style scoped lang="scss">
.context {
	.row.first-row {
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
}

// Only the table list grows wider than the content, so the page bar and the grid pages
// keep the width of the content
.resources {
	width: max-content;
	min-width: var(--app-content-width, 100%);
}

.resource {
	margin: 40px 0;
	width: max-content;
	min-width: var(--app-content-width, 100%);

	&:deep(.row.first-row) {
		margin-inline-start: 0;
		padding-inline-start: 20px;
	}
}

:deep(h1) {
	font-size: unset;
	font-size: revert;
}
</style>
