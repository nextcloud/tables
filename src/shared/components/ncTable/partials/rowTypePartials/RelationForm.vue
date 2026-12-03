<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<RowFormWrapper :title="column.title" :mandatory="isMandatory(column)" :description="column.description" :readonly="readonly">
		<NcSelect
			v-model="localValue"
			class="relation-select"
			:options="relationOptions"
			:clearable="!isMandatory(column)"
			:reduce="(option) => option.id"
			:loading="loading"
			:aria-label-combobox="t('tables', 'Select relation value')"
			:label-outside="true"
			:disabled="readonly" />
	</RowFormWrapper>
</template>

<script>
import { NcSelect } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { useDataStore } from '../../../../../store/data.js'
import { useTablesStore } from '../../../../../store/store.js'
import { mapState } from 'pinia'
import rowHelper from '../../mixins/rowHelper.js'
import RowFormWrapper from './RowFormWrapper.vue'

export default {
	name: 'RelationForm',
	components: {
		NcSelect,
		RowFormWrapper,
	},
	mixins: [rowHelper],
	props: {
		newRowSource: {
			type: Object,
			default: null,
		},
		column: {
			type: Object,
			required: true,
		},
		value: {
			type: [String, Number],
			default: null,
		},
		isCardView: {
			type: Boolean,
			default: false,
		},
	},
	emits: [
		'update:value',
	],
	data() {
		return {
			relationOptions: [],
			loading: false,
		}
	},
	computed: {
		...mapState(useTablesStore, ['activeTable', 'activeView']),
		source() {
			return this.newRowSource ?? { viewId: this.activeView?.id, tableId: this.activeTable?.id ?? this.column.tableId }
		},
		readonly() {
			return this.isCardView || this.column.readonly || this.column.viewColumnInformation?.readonly
		},
		defaultRowId() {
			if (this.newRowSource && !this.readonly && this.isMandatory(this.column)
				&& this.localValue === null && this.relationOptions.length === 1) {
				return this.relationOptions[0].id
			}
			return null
		},
		localValue: {
			get() {
				return this.value ? parseInt(this.value) : null
			},
			set(value) {
				this.$emit('update:value', value)
			},
		},
	},
	watch: {
		source: {
			immediate: true,
			async handler(source, previous, onCleanup) {
				this.relationOptions = []
				const store = useDataStore()
				if (store.publicToken || !(source.viewId || source.tableId)) {
					this.loading = false
					return
				}
				let active = true
				onCleanup(() => { active = false })
				this.loading = true
				const relations = await store.loadRelationsFromBE({ ...source, force: true })
				if (active) {
					this.relationOptions = Object.values(relations?.[this.column.id] ?? {})
					this.loading = false
				}
			},
		},
		defaultRowId(id) {
			if (id !== null) {
				this.localValue = id
			}
		},
	},
	methods: {
		t,
	},
}
</script>

<style lang="scss" scoped>
.relation-select {
	width: 100%;
	min-width: 0;
}
</style>
