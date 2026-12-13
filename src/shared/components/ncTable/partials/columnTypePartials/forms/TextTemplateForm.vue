<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="template-form">
		<label>
			{{ t('tables', 'Text template') }}
			<textarea v-model="template"
				rows="3"
				maxlength="8192"
				:placeholder="example"
				data-cy="calculatedTextTemplate" />
		</label>
		<p>{{ t('tables', 'Use column names in curly brackets to insert values from the same row.') }}</p>
		<div v-if="sourceColumns.length">
			<p>{{ t('tables', 'Available columns') }}</p>
			<div class="template-form__columns">
				<button v-for="source in sourceColumns"
					:key="source.id"
					type="button"
					@click="insertPlaceholder(source.title)">
					{{ placeholderFor(source.title) }}
				</button>
			</div>
		</div>
		<p>{{ t('tables', 'Calculated values are read-only and updated automatically.') }}</p>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'

export default {
	name: 'TextTemplateForm',
	props: {
		column: {
			type: Object,
			required: true,
		},
		columns: {
			type: Array,
			default: () => [],
		},
	},
	emits: ['update:custom-settings'],
	computed: {
		template: {
			get() {
				return this.column.customSettings?.template ?? ''
			},
			set(value) {
				this.$emit('update:custom-settings', { ...this.column.customSettings, template: value })
			},
		},
		example() {
			return '{' + t('tables', 'Column name') + '}'
		},
		sourceColumns() {
			return this.columns.filter(column => {
				const [type, combinedSubtype] = column.type.split('-')
				const subtype = combinedSubtype ?? column.subtype ?? ''
				return Number.isInteger(Number(column.id))
					&& Number(column.id) > 0
					&& Number(column.id) !== Number(this.column.id)
					&& (['number', 'datetime'].includes(type)
						|| (type === 'text' && ['', 'line', 'long'].includes(subtype)))
					&& !/[{}]/.test(column.title)
			})
		},
	},
	methods: {
		t,
		placeholderFor(title) {
			return '{' + title + '}'
		},
		insertPlaceholder(title) {
			this.template += this.placeholderFor(title)
		},
	},
}
</script>

<style scoped>
.template-form {
	width: 100%;
}

.template-form textarea {
	display: block;
	width: 100%;
}

.template-form__columns {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
}
</style>
