/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/*
 * The menu of an application as the editor holds it: a flat, ordered list where an item in a
 * group carries the key of that group. Groups are top-level and only groups hold items, a group
 * always precedes its items, and a group that moves takes its items along. Every function
 * returns a new list.
 *
 * An item opens one thing, its `kind`: a page of the application (`pageId`), a table or view of
 * the application (`nodeType` and `nodeId`, turned into the node relation when saved), or a link
 * (`url`). An item of kind `group` opens nothing and only holds items.
 */

import { NODE_TYPE_VIEW } from '../constants.ts'

// The same limits as the server
export const MAX_TITLE_LENGTH = 200
export const MAX_URL_LENGTH = 2000
export const MAX_DESCRIPTION_LENGTH = 2000

export const START_PAGE_KEY = 'start'

/**
 * The item for the start page of an application that is being created. The server adds it with
 * the application; saving the menu then changes or removes that item.
 *
 * @return {object} the start page item
 */
export function newStartPageItem() {
	return { ...emptyItem(START_PAGE_KEY), kind: 'page', opensNewStartPage: true }
}

/**
 * The stored menu of an application as the editor holds it, in menu order.
 *
 * @param {Array} menu the items as GET /api/2/contexts/{contextId}/menu returns them
 * @param {object} context the application, for the tables and views behind its node relations
 * @return {Array} the editable list
 */
export function fromMenu(menu, context) {
	return menuTree(menu).flatMap(({ item, children }) => [item, ...children]).map(item => {
		const target = item.target ?? {}
		const node = target.nodeRelId ? context?.nodes?.[target.nodeRelId] : null
		return {
			...emptyItem('m' + item.id),
			id: item.id,
			title: item.title ?? '',
			icon: item.icon ?? null,
			description: item.description ?? '',
			kind: kindOf(target, node),
			pageId: target.pageId ?? null,
			nodeType: node ? node.node_type : null,
			nodeId: node ? node.node_id : null,
			url: target.url ?? '',
			parentKey: item.parentId === null ? null : 'm' + item.parentId,
		}
	})
}

/**
 * @param {object} target the target of a stored item, or an empty object for a group
 * @param {object|null} node the node relation it points at
 * @return {string} the kind of item in the editor
 */
function kindOf(target, node) {
	if (target.pageId) {
		return 'page'
	}
	if (target.nodeRelId) {
		return node?.node_type === NODE_TYPE_VIEW ? 'view' : 'table'
	}
	return target.url ? 'url' : 'group'
}

/**
 * The menu as a tree: top-level items with the items of each group, in menu order.
 *
 * @param {Array} menu stored items with id and parentId, in menu order
 * @return {Array<{item: object, children: Array<object>}>} the top-level items with their items
 */
export function menuTree(menu) {
	const items = menu ?? []
	return items.filter(item => item.parentId === null)
		.map(item => ({ item, children: items.filter(child => child.parentId === item.id) }))
}

/**
 * The target of an item as the API takes it.
 *
 * @param {object} item an item of the editor
 * @param {object} nodes the node relations of the application, by id
 * @return {object|null} `{pageId}`, `{nodeRelId}`, `{url}`, or null for a group
 */
export function targetOf(item, nodes) {
	switch (item.kind) {
	case 'page':
		return { pageId: item.pageId }
	case 'table':
	case 'view': {
		const relation = Object.values(nodes ?? {}).find(node => node.node_type === item.nodeType && node.node_id === item.nodeId)
		return relation ? { nodeRelId: relation.id } : null
	}
	case 'url':
		return { url: item.url.trim() }
	default:
		return null
	}
}

/**
 * The requests that make the stored menu match the edited one: deletes, changes of single items,
 * new items, and the order of the whole menu. An item the server removed in the meantime, or
 * whose table or view is no longer part of the application, is left out. An item that turns into
 * a group or out of one is replaced, because the API changes a target but never removes one, and
 * refuses a target on a group that still holds items. The start page item of a new application
 * is the item the server made for it.
 *
 * @param {Array} stored the items as the API returns them now
 * @param {Array} items the edited list, where stored items carry their id
 * @param {object} nodes the node relations of the application, by id
 * @return {{deletes: Array<number>, updates: Array<{id: number, data: object}>, creates: Array<{key: string, data: object}>, order: function(object): Array<{id: number, parentId: number|null}>}} the requests; `order` takes the ids of the new items by key
 */
export function menuChanges(stored, items, nodes) {
	const storedById = Object.fromEntries(stored.map(item => [item.id, item]))
	const startPageItem = stored.find(item => item.target?.pageId)
	const kept = items
		.map(item => item.opensNewStartPage && startPageItem ? { ...item, id: startPageItem.id, pageId: startPageItem.target.pageId } : item)
		.filter(item => (item.id === null || storedById[item.id]) && (!opensNode(item) || targetOf(item, nodes) !== null))
		.map(item => item.id !== null && (storedById[item.id].target === null) !== (item.kind === 'group') ? { ...item, id: null } : item)
		.map((item, i, list) => list.some(candidate => candidate.key === item.parentKey) ? item : { ...item, parentKey: null })
	const updates = []
	const creates = []
	for (const item of kept) {
		const data = { title: item.title.trim(), icon: item.icon ?? '', description: item.description.trim() }
		const target = targetOf(item, nodes)
		const old = storedById[item.id]
		if (!old) {
			creates.push({ key: item.key, data: { ...data, target } })
			continue
		}
		const changed = Object.fromEntries(Object.entries(data).filter(([field, value]) => value !== (old[field] ?? '')))
		if (target !== null && JSON.stringify(target) !== JSON.stringify(old.target)) {
			changed.target = target
		}
		if (Object.keys(changed).length > 0) {
			updates.push({ id: item.id, data: changed })
		}
	}
	const keptIds = new Set(kept.map(item => item.id))
	return {
		deletes: stored.map(item => item.id).filter(id => !keptIds.has(id)),
		updates,
		creates,
		order: idsByKey => {
			const idOf = key => kept.find(item => item.key === key).id ?? idsByKey[key]
			return kept.map(item => ({ id: idOf(item.key), parentId: item.parentKey === null ? null : idOf(item.parentKey) }))
		},
	}
}

/**
 * @param {object} item an item of the editor
 * @return {boolean} whether it opens a table or view
 */
function opensNode(item) {
	return item.kind === 'table' || item.kind === 'view'
}

/**
 * A new, empty top-level item.
 *
 * @param {Array} items the current list, to give the item its own key
 * @param {string} kind what the item opens
 * @return {object} the new item
 */
export function newMenuItem(items, kind = 'url') {
	// Two items added within one millisecond still get their own key
	return { ...emptyItem('new-' + Date.now() + '-' + items.length), kind }
}

/**
 * @param {string} key the key of the item
 * @return {object} an item with every field empty
 */
function emptyItem(key) {
	return { key, id: null, title: '', icon: null, description: '', kind: 'url', pageId: null, nodeType: null, nodeId: null, url: '', parentKey: null }
}

/**
 * Whether a link is an http or https address with a host, as the server requires.
 *
 * @param {string|null} url the link
 * @return {boolean} true when the server accepts it
 */
export function isValidMenuLink(url) {
	if (typeof url !== 'string' || url.length > MAX_URL_LENGTH) {
		return false
	}
	try {
		const parsed = new URL(url.trim())
		return ['http:', 'https:'].includes(parsed.protocol) && parsed.hostname !== ''
	} catch {
		return false
	}
}

/**
 * What is missing or wrong in an item, by field, with the same rules as the server. A title may
 * stay empty, except for a group: the item then shows the title of what it opens.
 *
 * @param {object} item an item from the editor
 * @return {{title: boolean, description: boolean, target: boolean, url: boolean}} true for every field that is invalid
 */
export function menuItemErrors(item) {
	const title = item.title.trim()
	const hasTarget = item.kind === 'page'
		? item.pageId > 0 || item.opensNewStartPage === true
		: !opensNode(item) || item.nodeId > 0
	return {
		title: title.length > MAX_TITLE_LENGTH || (item.kind === 'group' && title === ''),
		description: item.description.trim().length > MAX_DESCRIPTION_LENGTH,
		target: !hasTarget,
		url: item.kind === 'url' && !isValidMenuLink(item.url),
	}
}

/**
 * Whether every item of the menu can be saved.
 *
 * @param {Array} items the editable list
 * @return {boolean} true when no item has an error
 */
export function areMenuItemsValid(items) {
	return items.every(item => !Object.values(menuItemErrors(item)).includes(true))
}

/**
 * The nearest top-level item above a position, when it is a group: the only possible group.
 *
 * @param {Array} items the editable list
 * @param {number} index position of the item
 * @return {object|null} the group, or null
 */
export function groupAbove(items, index) {
	for (let i = index - 1; i >= 0; i--) {
		if (items[i].parentKey === null) {
			return items[i].kind === 'group' ? items[i] : null
		}
	}
	return null
}

/**
 * Whether an item holds other items.
 *
 * @param {Array} items the editable list
 * @param {object} item an item of the list
 * @return {boolean} true when another item sits in it
 */
export function hasChildren(items, item) {
	return items.some(candidate => candidate.parentKey === item.key)
}

/**
 * Whether an item can move into the group above it: groups stay at the top level.
 *
 * @param {Array} items the editable list
 * @param {number} index position of the item
 * @return {boolean} true when it can join the group
 */
export function canIndent(items, index) {
	return items[index].kind !== 'group' && groupAbove(items, index) !== null
}

/**
 * Moves an item into the group above it.
 *
 * @param {Array} items the editable list
 * @param {number} index position of the item
 * @return {Array} the new list, or the same list when the item cannot move
 */
export function indentItem(items, index) {
	if (!canIndent(items, index)) {
		return items
	}
	const group = groupAbove(items, index)
	return items.map((item, i) => i === index ? { ...item, parentKey: group.key } : item)
}

/**
 * Moves an item out of its group, right after the group's last item.
 *
 * @param {Array} items the editable list
 * @param {number} index position of the item
 * @return {Array} the new list
 */
export function outdentItem(items, index) {
	const result = [...items]
	const [moved] = result.splice(index, 1)
	let insertAt = result.findIndex(item => item.key === moved.parentKey) + 1
	while (insertAt < result.length && result[insertAt].parentKey === moved.parentKey) {
		insertAt++
	}
	result.splice(insertAt, 0, { ...moved, parentKey: null })
	return result
}

/**
 * Removes an item; the items of a group move to the top level instead of disappearing.
 *
 * @param {Array} items the editable list
 * @param {number} index position of the item
 * @return {Array} the new list
 */
export function removeItem(items, index) {
	const removed = items[index]
	return items
		.filter((item, i) => i !== index)
		.map(item => item.parentKey === removed.key ? { ...item, parentKey: null } : item)
}

/**
 * An item with the items of its group, as one block that moves together.
 *
 * @param {Array} items the editable list
 * @param {number} index position of the item
 * @return {Array} the item followed by its items
 */
export function blockOf(items, index) {
	const item = items[index]
	if (item.parentKey !== null) {
		return [item]
	}
	return [item, ...items.filter(candidate => candidate.parentKey === item.key)]
}

/**
 * The items an item shares its level with: the top-level items, or the items of its group.
 *
 * @param {Array} items the editable list
 * @param {object} item an item of the list
 * @return {Array} the items on the same level, in order
 */
export function siblingsOf(items, item) {
	return items.filter(candidate => candidate.parentKey === item.parentKey)
}

/**
 * Whether an item has a neighbour on its level in the given direction.
 *
 * @param {Array} items the editable list
 * @param {number} index position of the item
 * @param {number} step -1 to move up, 1 to move down
 * @return {boolean} true when it can move that way
 */
export function canMove(items, index, step) {
	const siblings = siblingsOf(items, items[index])
	return siblings[siblings.indexOf(items[index]) + step] !== undefined
}

/**
 * Swaps an item with its neighbour on the same level; a group moves with its items.
 *
 * @param {Array} items the editable list
 * @param {number} index position of the item
 * @param {number} step -1 to move up, 1 to move down
 * @return {Array} the new list, or the same list when there is no neighbour
 */
export function moveItem(items, index, step) {
	if (!canMove(items, index, step)) {
		return items
	}
	const item = items[index]
	const siblings = siblingsOf(items, item)
	const neighbour = siblings[siblings.indexOf(item) + step]
	const [first, second] = step < 0 ? [neighbour, item] : [item, neighbour]
	const firstBlock = blockOf(items, items.indexOf(first))
	const secondBlock = blockOf(items, items.indexOf(second))
	const rest = items.filter(candidate => !firstBlock.includes(candidate) && !secondBlock.includes(candidate))
	rest.splice(items.indexOf(first), 0, ...secondBlock, ...firstBlock)
	return rest
}

/**
 * The group an item inserted at a position would belong to, or null at the top level.
 *
 * @param {Array} items the list without the item being moved
 * @param {number} position where the item would be inserted
 * @return {object|null} the group at that position
 */
export function parentOfPosition(items, position) {
	const previous = items[position - 1]
	if (!previous) {
		return null
	}
	if (previous.parentKey !== null) {
		return items.find(item => item.key === previous.parentKey) ?? null
	}
	const next = items[position]
	return next && next.parentKey === previous.key ? previous : null
}

/**
 * The list while an item is dragged over another one: an item that is not a group joins the
 * group whose block it lands in, and a group stays top-level, behind the items it would land
 * between.
 *
 * @param {Array} items the editable list
 * @param {number} draggedIndex position of the dragged item
 * @param {number} overIndex position of the item it is dragged over
 * @return {{items: Array, draggedIndex: number}|null} the new list and the dragged item's new position, or null when nothing changes
 */
export function dragItemOver(items, draggedIndex, overIndex) {
	if (draggedIndex === overIndex) {
		return null
	}
	const moving = blockOf(items, draggedIndex)
	const over = items[overIndex]
	if (moving.includes(over)) {
		return null
	}
	const rest = items.filter(item => !moving.includes(item))
	let insertAt = rest.indexOf(over)
	if (overIndex > draggedIndex) {
		insertAt += 1
	}
	const head = moving[0]
	const landingGroup = parentOfPosition(rest, insertAt)
	const placed = head.kind !== 'group' && moving.length === 1
		? [{ ...head, parentKey: landingGroup?.key ?? null }]
		: moving
	if (placed === moving && landingGroup !== null) {
		while (insertAt < rest.length && rest[insertAt].parentKey !== null) {
			insertAt++
		}
	}
	rest.splice(insertAt, 0, ...placed)
	return { items: rest, draggedIndex: rest.indexOf(placed[0]) }
}

/**
 * An item pointed at another target. A group that gets a target lets its items go to the top
 * level, because only groups hold items.
 *
 * @param {Array} items the editable list
 * @param {number} index position of the item
 * @param {object} target the new `kind` with its `pageId`, `nodeType` and `nodeId`
 * @return {Array} the new list
 */
export function retarget(items, index, target) {
	const item = items[index]
	const changed = { ...item, kind: target.kind, pageId: target.pageId ?? null, nodeType: target.nodeType ?? null, nodeId: target.nodeId ?? null }
	return items.map((candidate, i) => {
		if (i === index) {
			return changed
		}
		return target.kind !== 'group' && candidate.parentKey === item.key ? { ...candidate, parentKey: null } : candidate
	})
}

/**
 * Where a menu item leads inside the app, or null for a link or a group.
 *
 * @param {object} item a stored menu item
 * @param {number|string} contextId the application the item belongs to
 * @return {string|null} the route
 */
export function menuItemRoute(item, contextId) {
	if (!item.target || item.target.url) {
		return null
	}
	return '/application/' + contextId + '/menu/' + item.id
}
