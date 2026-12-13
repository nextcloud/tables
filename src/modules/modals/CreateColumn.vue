<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog v-if="showModal"
		:name="t('tables', 'Create column')"
		size="large"
		@closing="actionCancel">
		<div class="modal__content create-column">
			<div class="row">
				<div class="fix-col-2">
					<MainForm v-model:description="column.description"
						v-model:mandatory="column.mandatory"
						v-model:technical-name="column.technicalName"
						v-model:title="column.title"
						v-model:custom-settings="column.customSettings"
						v-model:selected-views="column.selectedViews"
						:title-missing-error="titleMissingError"
						:technical-name-invalid-error="technicalNameInvalidError"
						:width-invalid-error="widthInvalidError" />
				</div>
				<div class="fix-col-2" style="display: block">
					<div class="row no-padding-on-mobile space-L">
						<div class="col-4 mandatory space-T" :class="{error: typeMissingError}">
							{{ t('tables', 'Type') }}
						</div>
						<div class="col-4">
							<ColumnTypeSelection v-model:column-id="combinedType" />
						</div>
					</div>

					<!-- type specific parameter -------------------------------- -->

					<div v-if="column.type === 'text' && column.subtype !== 'link'" class="row no-padding-on-mobile space-L">
						<div class="col-4 typeSelections space-B space-T space-L">
							<NcCheckboxRadioSwitch v-model="column.subtype" value="line" name="textTypeSelection" type="radio">
								{{ t('tables', 'Text line') }}
							</NcCheckboxRadioSwitch>
							<NcCheckboxRadioSwitch v-if="!textAppAvailable" v-model="column.subtype" value="long" name="textTypeSelection" type="radio">
								{{ t('tables', 'Simple text') }}
							</NcCheckboxRadioSwitch>
							<NcCheckboxRadioSwitch v-if="textAppAvailable" v-model="column.subtype" value="rich" name="textTypeSelection" type="radio">
								{{ t('tables', 'Rich text') }}
							</NcCheckboxRadioSwitch>
							<div data-cy="createColumnCalculatedTextSwitch">
								<NcCheckboxRadioSwitch v-model="column.subtype" value="template" name="textTypeSelection" type="radio">
									{{ t('tables', 'Calculated text') }}
								</NcCheckboxRadioSwitch>
							</div>
						</div>
					</div>

					<div v-if="column.type === 'selection'" class="row no-padding-on-mobile space-L">
						<div class="col-4 typeSelections space-B space-T space-L">
							<NcCheckboxRadioSwitch v-model="combinedType" value="selection" name="selectionTypeSelection" type="radio">
								{{ t('tables', 'Single selection') }}
							</NcCheckboxRadioSwitch>
							<div data-cy="createColumnMultipleSelectionSwitch">
								<NcCheckboxRadioSwitch v-model="combinedType" value="selection-multi" name="selectionTypeSelection" type="radio">
									{{ t('tables', 'Multiple selection') }}
								</NcCheckboxRadioSwitch>
							</div>
							<div data-cy="createColumnYesNoSwitch">
								<NcCheckboxRadioSwitch v-model="combinedType" value="selection-check" name="selectionTypeSelection" type="radio">
									{{ t('tables', 'Yes/No') }}
								</NcCheckboxRadioSwitch>
							</div>
						</div>
					</div>

					<div v-if="column.type === 'datetime'" class="row no-padding-on-mobile space-L">
						<div class="col-4 typeSelections space-B space-T space-L">
							<div data-cy="createColumnDateSwitch">
								<NcCheckboxRadioSwitch v-model="combinedType" value="datetime-date" name="datetimeTypeSelection" type="radio">
									{{ t('tables', 'Date') }}
								</NcCheckboxRadioSwitch>
							</div>
							<div data-cy="createColumnTimeSwitch">
								<NcCheckboxRadioSwitch v-model="combinedType" value="datetime-time" name="datetimeTypeSelection" type="radio">
									{{ t('tables', 'Time') }}
								</NcCheckboxRadioSwitch>
							</div>
							<div data-cy="createColumnDateAndTimeSwitch">
								<NcCheckboxRadioSwitch v-model="combinedType" value="datetime" name="datetimeTypeSelection" type="radio">
									{{ t('tables', 'Date and time') }}
								</NcCheckboxRadioSwitch>
							</div>
						</div>
					</div>
					<div class="row no-padding-on-mobile space-L" :data-cy="getColumnForm">
						<component :is="getColumnForm" :column="column"
							v-bind="column.subtype === 'template' ? { columns: sourceColumns } : {}"
							@update:custom-settings="onUpdateCustomSettings" />
					</div>
				</div>
			</div>
			<div class="row space-T">
				<div class="fix-col-4 end">
					<div class="padding-right">
						<NcCheckboxRadioSwitch v-model="addNewAfterSave" type="switch">
							{{ t('tables', 'Add more') }}
						</NcCheckboxRadioSwitch>
					</div>
					<button class="primary" data-cy="createColumnSaveBtn" @click="actionConfirm()">
						{{ t('tables', 'Save') }}
					</button>
				</div>
			</div>
		</div>
	</NcDialog>
</template>

<script>
import NumberForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/NumberForm.vue'
import NumberStarsForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/NumberStarsForm.vue'
import NumberProgressForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/NumberProgressForm.vue'
import TextTemplateForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/TextTemplateForm.vue'
import TextLineForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/TextLineForm.vue'
import TextLinkForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/TextLinkForm.vue'
import TextLongForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/TextLongForm.vue'
import SelectionCheckForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/SelectionCheckForm.vue'
import MainForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/MainForm.vue'
import DatetimeForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/DatetimeForm.vue'
import DatetimeDateForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/DatetimeDateForm.vue'
import DatetimeTimeForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/DatetimeTimeForm.vue'
import { NcDialog, NcCheckboxRadioSwitch } from '@nextcloud/vue'
import SelectionForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/SelectionForm.vue'
import SelectionMultiForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/SelectionMultiForm.vue'
import { showError, showInfo, showSuccess, showWarning } from '@nextcloud/dialogs'
import '@nextcloud/dialogs/style.css'
import ColumnTypeSelection from '../main/partials/ColumnTypeSelection.vue'
import TextRichForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/TextRichForm.vue'
import { ColumnTypes } from '../../shared/components/ncTable/mixins/columnHandler.js'
import UsergroupForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/UsergroupForm.vue'
import RelationForm from '../../shared/components/ncTable/partials/columnTypePartials/forms/RelationForm.vue'
import { useTablesStore } from '../../store/store.js'
import { useDataStore } from '../../store/data.js'
import { mapActions } from 'pinia'
import {
	COLUMN_WIDTH_MAX,
	COLUMN_WIDTH_MIN,
} from '../../shared/constants.js'
import { normalizeTechnicalName, isTechnicalNameValid } from '../../shared/utils/columnUtils.js'
import { normalizeImagePreviewSize } from '../../shared/utils/imagePreviewSize.js'

export default {
	name: 'CreateColumn',
	components: {
		ColumnTypeSelection,
		NcDialog,
		NumberForm,
		TextLineForm,
		TextTemplateForm,
		TextLinkForm,
		TextLongForm,
		TextRichForm,
		MainForm,
		NumberStarsForm,
		NumberProgressForm,
		SelectionCheckForm,
		DatetimeDateForm,
		DatetimeForm,
		DatetimeTimeForm,
		NcCheckboxRadioSwitch,
		SelectionForm,
		SelectionMultiForm,
		UsergroupForm,
		RelationForm,
	},
	props: {
		showModal: {
			type: Boolean,
			default: false,
		},
		isView: {
			type: Boolean,
			default: false,
		},
		element: {
			type: Object,
			default: null,
		},
		isCustomSave: {
			type: Boolean,
			default: false,
		},
		preset: {
			type: Object,
			default: null,
		},
	},
	emits: [
		'close',
		'save',
	],
	data() {
		return {
			column: {
				type: 'text',
				subtype: 'line',
				title: '',
				description: '',
				numberPrefix: '',
				numberSuffix: '',
				selectedViews: [],
				technicalName: '',
				mandatory: false,
				numberDefault: null,
				numberMin: 0,
				numberMax: 100,
				numberDecimals: 2,
				textDefault: '',
				textAllowedPattern: '',
				textMaxLength: null,
				textUnique: false,
				selectionOptions: null,
				selectionDefault: null,
				datetimeDefault: '',
				usergroupDefault: null,
				usergroupMultipleItems: false,
				usergroupSelectUsers: true,
				usergroupSelectGroups: false,
				usergroupSelectTeams: false,
				showUserStatus: false,
				customSettings: {},
			},
			textAppAvailable: !!window.OCA?.Text?.createEditor,
			addNewAfterSave: false,
			typeMissingError: false,
			widthInvalidError: false,
			titleMissingError: false,
			technicalNameInvalidError: false,
			typeOptions: [
				{ id: 'text', label: t('tables', 'Text') },
				{ id: 'text-link', label: t('tables', 'Link') },

				{ id: 'number', label: t('tables', 'Number') },
				{ id: 'number-stars', label: t('tables', 'Stars rating') },
				{ id: 'number-progress', label: t('tables', 'Progress bar') },

				{ id: 'selection', label: t('tables', 'Selection') },

				{ id: 'datetime', label: t('tables', 'Date and time') },
				{ id: 'usergroup', label: t('tables', 'Users and groups') },
				{ id: 'relation', label: t('tables', 'Relation') },
			],
		}
	},
	computed: {
		combinedType: {
			get() {
				return this.column.type ? this.column.type + ((this.column.subtype) ? ('-' + this.column.subtype) : '') : null
			},
			set(newValue) {
				if (newValue) {
					const types = newValue.split('-')
					this.column.type = types[0]
					this.column.subtype = types[1] || ''
				}
			},
		},
		sourceColumns() {
			return useDataStore().getColumns(this.isView, this.element?.id)
		},
		getColumnForm() {
			const form = this.snakeToCamel(this.combinedType) + 'Form'
			if (this.$options.components && this.$options.components[form]) {
				return form
			} else {
				throw Error('Form ' + form + ' does not exist')
			}
		},
		type() {
			return this.column.type
		},
	},
	watch: {
		combinedType() {
			this.reset(false, false)
			if (this.preset) {
				for (const key in this.preset) {
					if (['type', 'subtype'].includes(key)) {
						continue
					}
					if (Object.hasOwn(this.column, key)) {
						this.column[key] = this.preset[key]
					}
				}
			}
		},
		preset: {
			handler() {
				if (this.preset) {
					const combinedType = this.preset.type + (this.preset.subtype ? `-${this.preset.subtype}` : '')
					if (combinedType !== this.combinedType) {
						this.combinedType = combinedType
					} else {
						for (const key in this.preset) {
							if (Object.hasOwn(this.column, key)) {
								this.column[key] = this.preset[key]
							}
						}
					}
				}
			},
			deep: true,
		},
		showModal() {
			if (this.showModal) {
				this.$nextTick(() => {
					this.$el?.querySelector?.('input')?.focus()
				})
			}
		},
	},
	methods: {
		...mapActions(useTablesStore, ['reloadViewsOfTable']),
		...mapActions(useDataStore, ['insertNewColumn']),
		snakeToCamel(str) {
			str = str.toLowerCase().replace(/([-_][a-z])/g, group =>
				group
					.toUpperCase()
					.replace('_', '')
					.replace('-', ''),
			)
			return str.charAt(0).toUpperCase() + str.slice(1)
		},
		async actionConfirm() {
			const title = this.column.title?.trim() ?? ''
			if (!title) {
				showInfo(t('tables', 'Please insert a title for the new column.'))
				this.titleMissingError = true
			} else if (!this.isTechnicalNameValid()) {
				showError(t('tables', 'Cannot save column. Technical name must start with a lowercase letter and only contain lowercase letters, numbers, and underscores.'))
				this.technicalNameInvalidError = true
			} else if (this.column.customSettings?.width
				&& (this.column.customSettings?.width < COLUMN_WIDTH_MIN || this.column.customSettings?.width > COLUMN_WIDTH_MAX)) {
				showError(t('tables', 'Cannot save column. Column width must be between {min} and {max}.', { min: COLUMN_WIDTH_MIN, max: COLUMN_WIDTH_MAX }))
				this.widthInvalidError = true
			} else if (this.column.type === null) {
				this.titleMissingError = false
				showInfo(t('tables', 'You need to select a type for the new column.'))
				this.typeMissingError = true
			} else if (this.column.subtype === 'template' && !this.column.customSettings?.template?.trim()) {
				showInfo(t('tables', 'Please enter a text template.'))
			} else if (this.column.type === ColumnTypes.Relation && !this.column.customSettings?.relationType) {
				showInfo(t('tables', 'Please select a relation type.'))
			} else if (this.column.type === ColumnTypes.Relation && !this.column.customSettings?.targetId) {
				showInfo(t('tables', 'Please select a target.'))
			} else if (this.column.type === ColumnTypes.Relation && !this.column.customSettings?.labelColumn) {
				showInfo(t('tables', 'Please select a label for relation selection.'))
			} else {
				this.column.title = title
				this.$emit('save', this.prepareSubmitData())
				if (this.isCustomSave) {
					this.reset()
					this.$emit('close')
					return
				}
				await this.sendNewColumnToBE()
				if (this.addNewAfterSave) {
					this.reset(true, true, false)
				} else {
					this.reset()
					this.$emit('close')
				}
			}
		},
		actionCancel() {
			this.reset()
			this.$emit('close')
		},
		onUpdateCustomSettings(customSettings) {
			this.column.customSettings = { ...this.column.customSettings, ...customSettings }
		},
		prepareSubmitData() {
			const technicalName = this.normalizeTechnicalName(this.column.technicalName)
			const data = {
				type: this.column.type,
				subtype: this.column.subtype,
				title: this.column.title,
				technicalName,
				description: this.column.description,
				selectedViewIds: this.column.selectedViews.map(view => view.id),
				mandatory: this.column.mandatory,
				viewId: this.isView ? this.element.id : null,
				tableId: !this.isView ? this.element.id : null,
				customSettings: { width: this.column.customSettings.width },
			}
			if (this.column.subtype === 'template') {
				data.customSettings.template = this.column.customSettings.template
				data.mandatory = false
			}
			if (this.combinedType === ColumnTypes.TextLine) {
				data.textUnique = this.column.textUnique
			}

			if (this.combinedType === ColumnTypes.TextLine || this.combinedType === ColumnTypes.TextLong) {
				data.textDefault = this.column.textDefault
				data.textMaxLength = this.column.textMaxLength
			} else if (this.combinedType === ColumnTypes.TextRich) {
				data.textDefault = this.column.textDefault
			} else if (this.combinedType === ColumnTypes.TextLink) {
				data.textAllowedPattern = this.column.textAllowedPattern
				data.customSettings.showPreview = !!this.column.customSettings?.showPreview
				if (data.customSettings.showPreview || this.column.customSettings?.imagePreviewSize !== undefined) {
					data.customSettings.imagePreviewSize = normalizeImagePreviewSize(this.column.customSettings?.imagePreviewSize)
				}
			} else if (this.column.type === 'selection') {
				data.selectionDefault = typeof this.column.selectionDefault !== 'string' ? JSON.stringify(this.column.selectionDefault) : this.column.selectionDefault
				if (this.column.subtype !== 'check') {
					data.selectionOptions = JSON.stringify(this.column.selectionOptions)
				}
			} else if (this.column.type === 'datetime') {
				data.datetimeDefault = this.column.datetimeDefault ? this.column.subtype === 'date' ? 'today' : 'now' : ''
			} else if (this.column.type === 'usergroup') {
				data.usergroupDefault = JSON.stringify(this.column.usergroupDefault)
				data.usergroupMultipleItems = this.column.usergroupMultipleItems
				data.usergroupSelectUsers = this.column.usergroupSelectUsers
				data.usergroupSelectGroups = this.column.usergroupSelectGroups
				data.usergroupSelectTeams = this.column.usergroupSelectTeams
				data.usergroupShowUserStatus = this.column.showUserStatus
			} else if (this.column.type === 'number') {
				data.numberDefault = this.column.numberDefault
				if (this.column.subtype === '') {
					data.numberDecimals = this.column.numberDecimals
					data.numberMin = this.column.numberMin
					data.numberMax = this.column.numberMax
					data.numberPrefix = this.column.numberPrefix
					data.numberSuffix = this.column.numberSuffix
				}
			} else if (this.column.type === ColumnTypes.Relation) {
				data.customSettings.relationType = this.column.customSettings.relationType
				data.customSettings.targetId = this.column.customSettings.targetId
				data.customSettings.labelColumn = this.column.customSettings.labelColumn
			}
			return data
		},
		async sendNewColumnToBE() {
			try {
				const data = this.prepareSubmitData()
				const res = await this.insertNewColumn({
					isView: this.isView,
					elementId: this.element.id,
					data,
				})

				if (res) {
					showSuccess(t('tables', 'The column "{column}" was created.', { column: this.column.title }))
				} else {
					showWarning(t('tables', 'Sorry, something went wrong.'))
					console.debug('axios error', res)
				}

				await this.reloadViewsOfTable({
					tableId: this.isView ? this.element.tableId : this.element.id,
				})
			} catch (e) {
				console.error(e)
				showError(t('tables', 'Could not create new column.'))
			}
		},
		reset(mainForm = true, type = true, selectedViews = true) {
			this.column = {
				type: this.column.type,
				subtype: this.column.subtype,
				title: this.column.title,
				technicalName: this.column.technicalName,
				description: this.column.description,
				selectedViews: this.column.selectedViews,
				mandatory: this.column.mandatory,
				numberPrefix: null,
				numberSuffix: null,
				numberDefault: null,
				numberMin: 0,
				numberMax: 100,
				numberDecimals: 2,
				textDefault: '',
				textAllowedPattern: '',
				textMaxLength: null,
				textUnique: false,
				selectionOptions: null,
				selectionDefault: null,
				datetimeDefault: '',
				usergroupDefault: null,
				usergroupMultipleItems: false,
				usergroupSelectUsers: true,
				usergroupSelectGroups: false,
				usergroupSelectTeams: false,
				showUserStatus: false,
				customSettings: {},
			}
			if (mainForm) {
				this.column.title = ''
				this.column.technicalName = ''
				this.column.description = ''
				this.column.mandatory = false
			}
			if (type) {
				this.column.type = 'text'
				this.column.subtype = 'line'
			}
			if (selectedViews) {
				this.column.selectedViews = []
			}
			this.titleMissingError = false
			this.technicalNameInvalidError = false
			this.widthInvalidError = false
			this.typeMissingError = false
		},
		normalizeTechnicalName(technicalName) {
			return normalizeTechnicalName(technicalName)
		},
		isTechnicalNameValid() {
			return isTechnicalNameValid(this.column.technicalName)
		},
	},
}
</script>
<style lang="scss" scoped>

.padding-right {
	padding-inline-end: calc(var(--default-grid-baseline) * 3);
}

.typeSelections {
	display: inline-flex;
	flex-wrap: wrap;
}

.typeSelections span {
	padding-inline-end: 21px;
}

.multiSelectOptionLabel {
	padding-inline-start: calc(var(--default-grid-baseline) * 1);
}

</style>
