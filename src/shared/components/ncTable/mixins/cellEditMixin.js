/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { showError } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { mapActions } from 'pinia'
import { useDataStore } from '../../../../store/data.js'

/**
 * @param {object} column The column of the cell
 * @param {object} options Editing context
 * @param {boolean} options.canEdit Whether rows can be edited at all
 * @param {boolean} options.isView Whether the cell is shown in a view
 * @return {boolean}
 */
export function isCellEditable(column, { canEdit, isView }) {
	if (!canEdit || column.id < 0) {
		return false
	}
	return !(isView && column?.viewColumnInformation?.readonly)
}

export default {
	emits: ['editing'],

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

	watch: {
		isEditing(isEditing) {
			this.$emit('editing', isEditing)
		},
	},

	methods: {
		...mapActions(useDataStore, ['updateRow', 'updatePublicRow']),

		canEditCell() {
			return isCellEditable(this.column, this)
		},

		/**
		 * Start editing on a double click or keyboard activation, so a single mouse click only selects or follows links
		 *
		 * @param {MouseEvent} event The click event
		 * @param {(event: MouseEvent) => void} start The handler that starts editing
		 */
		editOnDoubleClick(event, start) {
			if (event.detail !== 1) {
				start(event)
			}
		},

		handleStartEditing() {
			this.startEditing()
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
