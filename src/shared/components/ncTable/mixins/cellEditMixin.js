/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { showError } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { mapActions } from 'pinia'
import { useDataStore } from '../../../../store/data.js'

export default {
	props: {
		column: {
			type: Object,
			required: true,
		},
		rowId: {
			type: Number,
			required: true,
		},
		value: {
			required: true,
		},
		elementId: {
			type: Number,
			default: null,
		},
		isView: {
			type: Boolean,
			default: true,
		},
		canEdit: {
			type: Boolean,
			default: true,
		},
	},

	data() {
		return {
			isEditing: false,
			editValue: this.value,
			localLoading: false,
		}
	},

	methods: {
		...mapActions(useDataStore, ['updateRow', 'updatePublicRow']),

		canEditCell() {
			if (this.column.type === 'text-template' || (this.column.type === 'text' && this.column.subtype === 'template')) {
				return false
			}
			// Prevent editing if row editing is globally disabled
			if (!this.canEdit) {
				return false
			}

			// Prevent editing for meta columns
			if (this.column.id < 0) {
				return false
			}

			// Prevent editing for readonly columns
			if (this.isView && this.column?.viewColumnInformation?.readonly) {
				return false
			}

			return true
		},

		startEditing() {
			if (!this.canEditCell()) {
				return false
			}
			this.editValue = this.value
			this.isEditing = true
			this.$nextTick(() => {
				this.$refs.input?.focus()
			})
		},

		async updateCellValue(newValue) {
			// Prevent multiple executions
			if (this.localLoading) {
				return false
			}

			this.localLoading = true

			const data = [{
				columnId: this.column.id,
				value: newValue,
			}]

			const token = useDataStore().publicToken
			const res = token
				? await this.updatePublicRow({ token, rowId: this.rowId, data })
				: await this.updateRow({ id: this.rowId, isView: this.isView, elementId: this.elementId, data })

			if (!res) {
				showError(t('tables', 'Could not update cell'))
				return false
			} else {
				this.$emit('update:value', newValue)
				return true
			}
		},

		cancelEdit() {
			this.isEditing = false
			this.editValue = this.value
		},
	},
}
