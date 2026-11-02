<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="data-widget" :class="{ 'data-widget--untitled': !showTitle }">
		<p v-if="!target && editable" class="data-widget__empty" data-cy="dataWidgetPickSource">
			{{ t('tables', 'Pick a table or view in the widget settings') }}
		</p>
		<NcEmptyContent v-else-if="!target"
			class="data-widget__no-source"
			:name="t('tables', 'No table or view to show')"
			data-cy="dataWidgetNoSource">
			<template #icon>
				<TableOff :size="20" />
			</template>
		</NcEmptyContent>
		<NcLoadingIcon v-else-if="loading" :size="32" class="data-widget__loading" />
		<p v-else-if="!element" class="data-widget__empty" data-cy="dataWidgetLoadFailed">
			{{ t('tables', 'This table or view could not be loaded') }}
		</p>
		<template v-else>
			<CustomView v-if="isView"
				:show-title="showTitle"
				:view="element"
				:columns="columns"
				:rows="rows"
				:view-setting="viewSetting"
				collapse-description
				@create-column="createColumn"
				@import="openImportModal"
				@download-csv="downloadCSV(rows)"
				@download-filtered-csv="downloadCSV"
				@update:view-setting="setting => viewSetting = setting" />
			<TableWrapper v-else
				:show-title="showTitle"
				:table="element"
				:columns="columns"
				:rows="rows"
				:view-setting="viewSetting"
				collapse-description
				@create-column="createColumn"
				@import="openImportModal"
				@import-scheme="openImportSchemeModal"
				@download-csv="downloadCSV(rows)"
				@download-filtered-csv="downloadCSV"
				@update:view-setting="setting => viewSetting = setting" />
		</template>
	</div>
</template>

<script>
import { NcEmptyContent, NcLoadingIcon } from '@nextcloud/vue'
import TableOff from 'vue-material-design-icons/TableOff.vue'
import { mapActions, mapState, storeToRefs } from 'pinia'
import { emit } from '@nextcloud/event-bus'
import { showError } from '@nextcloud/dialogs'
import TableWrapper from '../../main/sections/TableWrapper.vue'
import CustomView from '../../main/sections/View.vue'
import { useTablesStore } from '../../../store/store.js'
import { useDataStore } from '../../../store/data.js'
import exportTableMixin from '../../../shared/components/ncTable/mixins/exportTableMixin.js'
import { presetViewSetting } from '../../../shared/utils/viewSetting.js'

/**
 * Shows the rows of one table or view of the application on a grid page, with the
 * components the start page uses.
 */
export default {
	name: 'DataWidget',
	components: {
		NcEmptyContent,
		NcLoadingIcon,
		TableOff,
		TableWrapper,
		CustomView,
	},
	mixins: [exportTableMixin],
	props: {
		// The table or view to show, as {type: 'table'|'view', id}; null when the widget has none,
		// also when its table or view left the application
		target: {
			type: Object,
			default: null,
		},
		// The prompt to pick a target only shows while the page is edited
		editable: {
			type: Boolean,
			default: false,
		},
		// False inside a widget card, which shows the title of the table or view itself
		showTitle: {
			type: Boolean,
			default: true,
		},
	},
	setup() {
		const store = useDataStore()
		const { getColumns, getRows, hasRows } = storeToRefs(store)
		return { getColumns, getRows, hasRows }
	},
	data() {
		return {
			loading: false,
			loadFailed: false,
			viewSetting: {},
			// The table or view the view setting was started for
			seededFor: null,
		}
	},
	computed: {
		...mapState(useTablesStore, ['tables', 'views']),
		isView() {
			return this.target?.type === 'view'
		},
		targetId() {
			return this.target?.id ?? null
		},
		targetKey() {
			return this.targetId ? this.target.type + '-' + this.targetId : null
		},
		element() {
			if (!this.targetId || this.loadFailed) {
				return null
			}
			return this.isView
				? this.views.find(view => view.id === this.targetId) ?? null
				: this.tables.find(table => table.id === this.targetId) ?? null
		},
		columns() {
			return this.getColumns(this.isView, this.targetId) ?? []
		},
		rows() {
			return this.getRows(this.isView, this.targetId) ?? []
		},
	},
	watch: {
		target: {
			deep: true,
			handler() {
				this.load()
			},
		},
		// A loaded table or view starts in the sorting it is saved with. Loading it again keeps
		// what the viewer searched, filtered and sorted; only a change of its saved sorting
		// is taken over.
		element() {
			this.seedViewSetting()
		},
		'element.sort'(sort, previous) {
			if (this.seededFor !== this.targetKey || JSON.stringify(sort ?? []) === JSON.stringify(previous ?? [])) {
				return
			}
			const { presetSorting, ...viewSetting } = this.viewSetting
			this.viewSetting = { ...viewSetting, ...presetViewSetting(this.element) }
		},
	},
	created() {
		// Counts the loads, so a load that a newer one overtook leaves the state alone
		this.loadRequest = 0
	},
	mounted() {
		this.seedViewSetting()
		this.load()
	},
	methods: {
		...mapActions(useTablesStore, ['loadContextTable', 'loadContextView', 'validateExportAccess']),
		...mapActions(useDataStore, ['loadColumnsFromBE', 'loadRowsFromBE', 'loadRelationsFromBE']),
		/**
		 * Loads the table or view with its columns, rows and relations.
		 */
		async load() {
			const request = ++this.loadRequest
			this.loadFailed = false
			if (!this.targetId) {
				this.loading = false
				return
			}
			// What the store already has stays on screen while it is fetched again
			this.loading = !this.element || !this.hasRows(this.isView, this.targetId)
			try {
				if (this.isView) {
					await this.loadContextView({ id: this.targetId })
					const view = this.views.find(view => view.id === this.targetId)
					if (view) {
						await this.loadColumnsFromBE({ view })
						await this.loadRowsFromBE({ viewId: view.id, tableId: view.tableId })
						await this.loadRelationsFromBE({ viewId: view.id })
					}
				} else {
					await this.loadContextTable({ id: this.targetId })
					await this.loadColumnsFromBE({ view: null, tableId: this.targetId })
					await this.loadRowsFromBE({ viewId: null, tableId: this.targetId })
					await this.loadRelationsFromBE({ tableId: this.targetId })
				}
			} catch {
				// The store already reported the error
				if (request === this.loadRequest) {
					this.loadFailed = true
				}
			} finally {
				if (request === this.loadRequest) {
					this.loading = false
				}
			}
		},
		/**
		 * Starts the view setting of the shown table or view, once for each.
		 */
		seedViewSetting() {
			if (!this.element || this.seededFor === this.targetKey) {
				return
			}
			this.seededFor = this.targetKey
			this.viewSetting = presetViewSetting(this.element)
		},
		/**
		 * Asks the app to open the create column dialog for the shown table or view.
		 */
		createColumn() {
			emit('tables:column:create', { isView: this.isView, element: this.element })
		},
		/**
		 * Asks the app to open the import dialog for the shown table or view.
		 */
		openImportModal() {
			emit('tables:modal:import', { element: this.element, isView: this.isView })
		},
		/**
		 * Asks the app to open the scheme import dialog for the shown table.
		 */
		openImportSchemeModal() {
			emit('tables:modal:table-scheme-import', { table: this.element })
		},
		/**
		 * Downloads rows of the shown table or view as CSV, after checking the user may still read it.
		 *
		 * @param {Array} rows the rows to download
		 */
		async downloadCSV(rows) {
			const access = await this.validateExportAccess({ id: this.element.id, isView: this.isView })
			if (!access?.ok) {
				if (access?.reason === 'NO_ACCESS') {
					showError(t('tables', 'Your access was revoked. Reload the page to update your permissions.'))
				}
				return
			}
			this.downloadCsv(rows, this.columns, this.element.title)
		},
	},
}
</script>

<style lang="scss" scoped>
.data-widget {
	height: 100%;
	overflow: auto;

	&__loading {
		margin: calc(4 * var(--default-grid-baseline)) auto;
	}

	&__empty {
		padding: calc(3 * var(--default-grid-baseline));
		color: var(--color-text-maxcontrast);
	}

	&__no-source {
		margin-top: calc(4 * var(--default-grid-baseline));
	}

	:deep(h1) {
		font-size: unset;
		font-size: revert;
	}

	// The title bar of the table lines up with the widget instead of the page
	:deep(.row.first-row) {
		margin-inline-start: 0;
		padding-inline-start: 20px;
	}

	// The sticky parts of the table leave room for the title of the table or view
	&--untitled {
		:deep(.options.row) {
			top: 0;
		}

		:deep(.sticky) {
			top: 30px;
		}

		:deep(thead) {
			top: 48px;
		}
	}
}
</style>
