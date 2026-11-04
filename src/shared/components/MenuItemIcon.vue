<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NamedIcon :name="item.icon" :size="size">
		<FolderOutline v-if="!item.target" :size="size" />
		<OpenInNew v-else-if="item.target.url" :size="size" />
		<TableIcon v-else-if="item.target.nodeRelId" :size="size" />
		<ViewDashboardOutline v-else :size="size" />
	</NamedIcon>
</template>

<script>
import FolderOutline from 'vue-material-design-icons/FolderOutline.vue'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import TableIcon from 'vue-material-design-icons/Table.vue'
import ViewDashboardOutline from 'vue-material-design-icons/ViewDashboardOutline.vue'
import NamedIcon from './ncIconPicker/NamedIcon.vue'

/**
 * The icon of a menu entry: the icon chosen for it, else one for what it opens.
 */
export default {
	name: 'MenuItemIcon',
	components: {
		FolderOutline,
		NamedIcon,
		OpenInNew,
		TableIcon,
		ViewDashboardOutline,
	},
	props: {
		item: {
			type: Object,
			required: true,
		},
		size: {
			type: Number,
			default: 20,
		},
	},
}
</script>
