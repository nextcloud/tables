<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="menu-items-editor" data-cy="menuItemsEditor">
		<p class="menu-items-editor__help">
			{{ t('tables', 'Drag an entry or use its move buttons to change the order. A group holds the entries below it, one level deep. An entry without a title shows the title of what it opens.') }}
		</p>
		<ul v-if="items.length > 0" class="menu-items-editor__list">
			<li v-for="(item, index) in items"
				:key="item.key"
				class="menu-items-editor__item"
				:class="{ 'menu-items-editor__item--child': item.parentKey !== null, 'menu-items-editor__item--dragging': draggedIndex === index }"
				:aria-label="itemName(item)"
				:draggable="handleIndex === index"
				data-cy="menuItemRow"
				@dragstart="dragStart(index, $event)"
				@dragover.prevent="dragOver(index)"
				@dragend="dragEnd">
				<span class="menu-items-editor__handle"
					aria-hidden="true"
					:title="t('tables', 'Drag to move')"
					@pointerdown="holdHandle(index)">
					<DragHorizontalVariant :size="20" />
				</span>
				<NcIconPicker :close-on-select="true" @select="iconName => update(index, { icon: iconName })">
					<NcButton variant="tertiary"
						:aria-label="t('tables', 'Choose an icon for {label}', { label: itemName(item) }, undefined, { escape: false })"
						:title="t('tables', 'Choose an icon')"
						data-cy="menuItemIcon">
						<template #icon>
							<NamedIcon :name="item.icon">
								<DotsHorizontalCircleOutline :size="20" />
							</NamedIcon>
						</template>
					</NcButton>
				</NcIconPicker>
				<NcTextField :model-value="item.title"
					class="menu-items-editor__field"
					:label="t('tables', 'Title')"
					:placeholder="targetTitle(item)"
					:error="shownErrors[index].title"
					:helper-text="shownErrors[index].title ? titleError(item) : ''"
					data-cy="menuItemTitle"
					@blur="touch(item)"
					@update:model-value="value => update(index, { title: value })" />
				<NcSelect :model-value="targetOption(item)"
					class="menu-items-editor__target"
					:input-label="t('tables', 'Opens')"
					:options="item.opensNewStartPage ? [targetOption(item)] : targetOptions"
					:disabled="item.opensNewStartPage === true"
					:clearable="false"
					:searchable="true"
					:error="shownErrors[index].target"
					:helper-text="shownErrors[index].target ? t('tables', 'Choose what the entry opens') : ''"
					label="label"
					data-cy="menuItemTarget"
					@update:model-value="option => setTarget(index, option)" />
				<NcTextField v-if="item.kind === 'url'"
					class="menu-items-editor__field"
					:model-value="item.url ?? ''"
					:label="t('tables', 'Link')"
					:error="shownErrors[index].url"
					:helper-text="shownErrors[index].url ? t('tables', 'Enter an address that starts with http:// or https://') : ''"
					placeholder="https://"
					data-cy="menuItemLink"
					@blur="touch(item)"
					@update:model-value="value => update(index, { url: value })" />
				<NcTextField :model-value="item.description ?? ''"
					class="menu-items-editor__description"
					:label="t('tables', 'Description')"
					:error="shownErrors[index].description"
					:helper-text="shownErrors[index].description ? t('tables', 'Use at most 2000 characters') : ''"
					data-cy="menuItemDescription"
					@blur="touch(item)"
					@update:model-value="value => update(index, { description: value })" />
				<div class="menu-items-editor__row-actions">
					<NcButton :disabled="!canMove(items, index, -1)"
						:aria-label="t('tables', 'Move {label} up', { label: itemName(item) }, undefined, { escape: false })"
						:title="t('tables', 'Move up')"
						variant="tertiary"
						data-cy="menuItemMoveUp"
						@click="emitItems(moveItem(items, index, -1))">
						<template #icon>
							<ArrowUp :size="20" />
						</template>
					</NcButton>
					<NcButton :disabled="!canMove(items, index, 1)"
						:aria-label="t('tables', 'Move {label} down', { label: itemName(item) }, undefined, { escape: false })"
						:title="t('tables', 'Move down')"
						variant="tertiary"
						data-cy="menuItemMoveDown"
						@click="emitItems(moveItem(items, index, 1))">
						<template #icon>
							<ArrowDown :size="20" />
						</template>
					</NcButton>
					<NcButton v-if="item.parentKey === null && item.kind !== 'group'"
						:disabled="!canIndent(items, index)"
						:aria-label="t('tables', 'Move {label} into the group above', { label: itemName(item) }, undefined, { escape: false })"
						:title="t('tables', 'Move into the group above')"
						variant="tertiary"
						data-cy="menuItemIndent"
						@click="emitItems(indentItem(items, index))">
						<template #icon>
							<FormatIndentIncrease :size="20" />
						</template>
					</NcButton>
					<NcButton v-else-if="item.parentKey !== null"
						:aria-label="t('tables', 'Move {label} to the top level', { label: itemName(item) }, undefined, { escape: false })"
						:title="t('tables', 'Move to the top level')"
						variant="tertiary"
						data-cy="menuItemOutdent"
						@click="emitItems(outdentItem(items, index))">
						<template #icon>
							<FormatIndentDecrease :size="20" />
						</template>
					</NcButton>
					<NcButton :aria-label="t('tables', 'Remove {label}', { label: itemName(item) }, undefined, { escape: false })"
						:title="t('tables', 'Remove menu item')"
						variant="tertiary"
						data-cy="menuItemRemove"
						@click="emitItems(removeItem(items, index))">
						<template #icon>
							<TrashCanOutline :size="20" />
						</template>
					</NcButton>
				</div>
			</li>
		</ul>
		<p v-else class="menu-items-editor__empty">
			{{ t('tables', 'No menu items yet') }}
		</p>
		<NcButton variant="secondary" data-cy="menuItemAdd" @click="emitItems([...items, newMenuItem(items)])">
			<template #icon>
				<Plus :size="20" />
			</template>
			{{ t('tables', 'Add menu item') }}
		</NcButton>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcButton, NcSelect, NcTextField } from '@nextcloud/vue'
import ArrowDown from 'vue-material-design-icons/ArrowDown.vue'
import ArrowUp from 'vue-material-design-icons/ArrowUp.vue'
import DotsHorizontalCircleOutline from 'vue-material-design-icons/DotsHorizontalCircleOutline.vue'
import DragHorizontalVariant from 'vue-material-design-icons/DragHorizontalVariant.vue'
import FormatIndentDecrease from 'vue-material-design-icons/FormatIndentDecrease.vue'
import FormatIndentIncrease from 'vue-material-design-icons/FormatIndentIncrease.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import TrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import NamedIcon from '../ncIconPicker/NamedIcon.vue'
import NcIconPicker from '../ncIconPicker/NcIconPicker.vue'
import {
	canIndent,
	canMove,
	dragItemOver,
	indentItem,
	menuItemErrors,
	moveItem,
	newMenuItem,
	outdentItem,
	removeItem,
	retarget,
} from '../../utils/menuItems.js'
import { contextPages, pageTitle } from '../../../modules/grid/gridLayout.js'
import { NODE_TYPE_TABLE } from '../../constants.ts'

/**
 * Edits the ordered menu of an application. An item opens a page of the application, one of its
 * tables or views, or a link, or it is a group that holds the items below it: one level of
 * nesting. Every item carries an icon, a description and an optional title. The list operations
 * live in utils/menuItems.js.
 */
export default {
	name: 'MenuItemsEditor',
	components: {
		ArrowDown,
		ArrowUp,
		NcButton,
		NamedIcon,
		NcIconPicker,
		NcSelect,
		NcTextField,
		DotsHorizontalCircleOutline,
		DragHorizontalVariant,
		FormatIndentDecrease,
		FormatIndentIncrease,
		Plus,
		TrashCanOutline,
	},
	props: {
		items: {
			type: Array,
			default: () => ([]),
		},
		// The application being edited, for its pages; null while it is created
		context: {
			type: Object,
			default: null,
		},
		// The tables and views of the application, as the resource picker of the dialog holds them
		resources: {
			type: Array,
			default: () => ([]),
		},
	},
	emits: ['update:items'],
	data() {
		return {
			draggedIndex: null,
			// Only a drag that starts on the handle moves a row, so text in the fields stays selectable
			handleIndex: null,
			// Rows the user has left a field of; only their errors show, so a new row does not start red
			touchedKeys: {},
		}
	},
	computed: {
		/**
		 * What an item can open: a page of the application, a table or view of the application,
		 * a link, or nothing, as a group.
		 *
		 * @return {Array<object>} the options of the target select
		 */
		targetOptions() {
			const pages = contextPages(this.context).map(page => ({
				id: 'page-' + page.id,
				kind: 'page',
				pageId: page.id,
				title: pageTitle(page),
				label: t('tables', '{title} (page)', { title: pageTitle(page) }, undefined, { escape: false }),
			}))
			const nodes = this.resources.map(resource => {
				const isTable = parseInt(resource.nodeType) === NODE_TYPE_TABLE
				const title = (resource.emoji ? resource.emoji + ' ' : '') + resource.title
				return {
					id: (isTable ? 'table-' : 'view-') + resource.id,
					kind: isTable ? 'table' : 'view',
					nodeType: parseInt(resource.nodeType),
					nodeId: parseInt(resource.id),
					title,
					label: isTable
						? t('tables', '{title} (table)', { title }, undefined, { escape: false })
						: t('tables', '{title} (view)', { title }, undefined, { escape: false }),
				}
			})
			return [
				...pages,
				...nodes,
				{ id: 'url', kind: 'url', title: '', label: t('tables', 'External link') },
				{ id: 'group', kind: 'group', title: '', label: t('tables', 'Group of entries') },
			]
		},
		/**
		 * What is missing or wrong in every item, by position.
		 *
		 * @return {Array<{title: boolean, description: boolean, target: boolean, url: boolean}>} the errors of each item
		 */
		errors() {
			return this.items.map(item => menuItemErrors(item))
		},
		/**
		 * The errors shown in the fields: those of rows the user has touched.
		 *
		 * @return {Array<{title: boolean, description: boolean, target: boolean, url: boolean}>} the visible errors of each item
		 */
		shownErrors() {
			const none = { title: false, description: false, target: false, url: false }
			return this.items.map((item, index) => this.touchedKeys[item.key] ? this.errors[index] : none)
		},
	},
	methods: {
		canIndent,
		canMove,
		indentItem,
		moveItem,
		newMenuItem,
		outdentItem,
		removeItem,
		/**
		 * The name of an item for screen readers, also while it has no title of its own.
		 *
		 * @param {object} item an item of the menu
		 * @return {string} the title it shows, or a placeholder
		 */
		itemName(item) {
			return item.title.trim() || this.targetTitle(item) || t('tables', 'new menu item')
		},
		/**
		 * The title an item shows without one of its own: the title of what it opens.
		 *
		 * @param {object} item an item of the menu
		 * @return {string} the title of its target, or an empty text
		 */
		targetTitle(item) {
			if (item.kind === 'url') {
				return item.url
			}
			return this.targetOption(item)?.title ?? ''
		},
		/**
		 * @param {object} item an item of the menu
		 * @return {string} why its title is refused
		 */
		titleError(item) {
			return item.kind === 'group' ? t('tables', 'Give the group a title') : t('tables', 'Use at most 200 characters')
		},
		/**
		 * The option of the target select that matches an item.
		 *
		 * @param {object} item an item of the menu
		 * @return {object|null} the selected option, or null when its target is not offered
		 */
		targetOption(item) {
			if (item.opensNewStartPage) {
				return { id: 'page-start', kind: 'page', title: t('tables', 'Start page'), label: t('tables', 'Start page of the application') }
			}
			return this.targetOptions.find(option => option.kind === item.kind
				&& (option.pageId ?? null) === item.pageId
				&& (option.nodeType ?? null) === item.nodeType
				&& (option.nodeId ?? null) === item.nodeId) ?? null
		},
		/**
		 * Hands the changed list to the parent.
		 *
		 * @param {Array<object>} items the new list
		 */
		emitItems(items) {
			this.$emit('update:items', items)
		},
		/**
		 * Changes some fields of one item.
		 *
		 * @param {number} index position of the item
		 * @param {object} changes the fields to change
		 */
		update(index, changes) {
			this.emitItems(this.items.map((item, i) => i === index ? { ...item, ...changes } : item))
		},
		/**
		 * Points an item at the chosen target.
		 *
		 * @param {number} index position of the item
		 * @param {object|null} option the chosen option
		 */
		setTarget(index, option) {
			const item = this.items[index]
			if (!option || item.opensNewStartPage) {
				return
			}
			this.touch(item)
			this.emitItems(retarget(this.items, index, option))
		},
		/**
		 * Marks a row as touched, so its errors show from now on.
		 *
		 * @param {object} item an item of the menu
		 */
		touch(item) {
			if (!this.touchedKeys[item.key]) {
				this.touchedKeys = { ...this.touchedKeys, [item.key]: true }
			}
		},
		/**
		 * Marks every row as touched, so all errors show, for example when the dialog is submitted.
		 */
		touchAll() {
			this.touchedKeys = Object.fromEntries(this.items.map(item => [item.key, true]))
		},
		/**
		 * Makes a row draggable while its handle is held. Releasing the pointer anywhere, or the
		 * browser cancelling it, makes the row plain again, so its fields keep selecting text.
		 *
		 * @param {number} index position of the item
		 */
		holdHandle(index) {
			this.handleIndex = index
			const release = () => {
				window.removeEventListener('pointerup', release)
				window.removeEventListener('pointercancel', release)
				// A drag that already started keeps going; dragEnd resets its own state
				if (this.draggedIndex === null) {
					this.handleIndex = null
				}
			}
			window.addEventListener('pointerup', release)
			window.addEventListener('pointercancel', release)
		},
		/**
		 * Starts dragging a row.
		 *
		 * @param {number} index position of the item
		 * @param {DragEvent} event the drag event
		 */
		dragStart(index, event) {
			this.draggedIndex = index
			if (event?.dataTransfer) {
				event.dataTransfer.effectAllowed = 'move'
			}
		},
		/**
		 * Moves the dragged row to where it is dragged over.
		 *
		 * @param {number} index position of the item it is dragged over
		 */
		dragOver(index) {
			if (this.draggedIndex === null) {
				return
			}
			const result = dragItemOver(this.items, this.draggedIndex, index)
			if (result === null) {
				return
			}
			this.draggedIndex = result.draggedIndex
			this.emitItems(result.items)
		},
		/**
		 * Ends a drag.
		 */
		dragEnd() {
			this.draggedIndex = null
			this.handleIndex = null
		},
	},
}
</script>

<style lang="scss" scoped>
.menu-items-editor {
	// The dialog's labels float left, so the editor must start on its own line
	clear: both;
	width: 100%;
	min-width: 0;

	&__help {
		color: var(--color-text-maxcontrast);
		margin: 0 0 calc(2 * var(--default-grid-baseline));
	}

	&__list {
		margin-bottom: calc(2 * var(--default-grid-baseline));
	}

	&__item {
		display: flex;
		flex-wrap: wrap;
		align-items: flex-end;
		gap: calc(2 * var(--default-grid-baseline));
		padding: calc(2 * var(--default-grid-baseline)) 0;
		border-bottom: 1px solid var(--color-border);
		list-style: none;

		&--child {
			padding-inline-start: calc(9 * var(--default-grid-baseline));
			border-inline-start: 2px solid var(--color-primary-element-light);
		}

		&--dragging {
			opacity: 0.5;
		}
	}

	&__handle {
		display: inline-flex;
		align-items: center;
		justify-content: center;
		width: var(--default-clickable-area);
		height: var(--default-clickable-area);
		color: var(--color-text-maxcontrast);
		cursor: grab;
	}

	&__field {
		flex: 1 1 160px;
		min-width: 0;
	}

	&__target {
		flex: 1 1 200px;
		min-width: 0;
	}

	&__description {
		flex: 1 1 100%;
		min-width: 0;
	}

	&__row-actions {
		display: flex;
		gap: var(--default-grid-baseline);
	}

	&__empty {
		color: var(--color-text-maxcontrast);
		margin-bottom: calc(2 * var(--default-grid-baseline));
	}
}
</style>
