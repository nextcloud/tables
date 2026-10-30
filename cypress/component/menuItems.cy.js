/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import {
	areMenuItemsValid,
	canIndent,
	canMove,
	dragItemOver,
	indentItem,
	isValidMenuLink,
	menuItemErrors,
	moveItem,
	newDashboardItem,
	opensNewStartPage,
	outdentItem,
	parentOfPosition,
	removeItem,
	retarget,
	fromMenuItems,
	toMenuItemPayload,
} from '../../src/shared/utils/menuItems.js'

/**
 * An item of the editor's list.
 *
 * @param {string} key the item's key, also used as its label
 * @param {string|null} parentKey the key of its parent, or null at the top level
 * @return {object} the item
 */
function item(key, parentKey = null) {
	return { key, label: key, icon: null, targetType: 'url', targetId: null, url: 'https://example.org/' + key, technicalName: null, parentKey }
}

/**
 * The list as "key" for a top-level item and "parent>key" for a child, to read the shape at a glance.
 *
 * @param {Array<object>} items the list
 * @return {Array<string>} the shape of the list
 */
function shape(items) {
	return items.map(entry => entry.parentKey === null ? entry.key : entry.parentKey + '>' + entry.key)
}

// A with its child a1, then B and C at the top level
const menu = () => [item('A'), item('a1', 'A'), item('B'), item('C')]

describe('menu items', () => {
	it('sends a child with the position of its parent', () => {
		const items = menu()

		expect(toMenuItemPayload(items[1], items).parentIndex).to.equal(0)
		expect(toMenuItemPayload(items[2], items).parentIndex).to.equal(null)
		expect(toMenuItemPayload(items[2], items).targetId).to.equal(null)
	})

	it('accepts only the links the server accepts', () => {
		expect(isValidMenuLink('https://example.org/docs')).to.equal(true)
		expect(isValidMenuLink('http://example.org')).to.equal(true)
		expect(isValidMenuLink('www.example.org')).to.equal(false)
		expect(isValidMenuLink('https://')).to.equal(false)
		expect(isValidMenuLink('javascript://example.com/%0Aalert(1)')).to.equal(false)
		expect(isValidMenuLink('https://example.org/' + 'x'.repeat(2000))).to.equal(false)
	})

	it('marks an item without a label, without a target or with a bad link', () => {
		expect(menuItemErrors({ ...item('A'), label: '  ' }).label).to.equal(true)
		expect(menuItemErrors({ ...item('A'), targetType: 'view', targetId: null }).target).to.equal(true)
		expect(menuItemErrors({ ...item('A'), url: 'www.example.org' }).url).to.equal(true)
		expect(menuItemErrors(item('A'))).to.deep.equal({ label: false, description: false, target: false, url: false })
		expect(areMenuItemsValid(menu())).to.equal(true)
		expect(areMenuItemsValid([...menu(), { ...item('D'), url: '' }])).to.equal(false)
	})

	it('moves a top-level item together with its children', () => {
		expect(shape(moveItem(menu(), 2, -1))).to.deep.equal(['B', 'A', 'A>a1', 'C'])
		expect(shape(moveItem(menu(), 0, 1))).to.deep.equal(['B', 'A', 'A>a1', 'C'])
		expect(canMove(menu(), 0, -1)).to.equal(false)
		expect(canMove(menu(), 1, 1)).to.equal(false, 'a1 is the only child of A')
	})

	it('nests one level deep and only under the top-level item above', () => {
		expect(canIndent(menu(), 0)).to.equal(false, 'nothing above A')
		expect(canIndent(menu(), 2)).to.equal(true)
		expect(shape(indentItem(menu(), 2))).to.deep.equal(['A', 'A>a1', 'A>B', 'C'])
		expect(canIndent([item('A'), item('B'), item('b1', 'B')], 1)).to.equal(false, 'B has a child itself')
	})

	it('puts an outdented child after the last child of its parent', () => {
		const items = [item('A'), item('a1', 'A'), item('a2', 'A'), item('B')]

		expect(shape(outdentItem(items, 1))).to.deep.equal(['A', 'A>a2', 'a1', 'B'])
	})

	it('moves the children of a removed item to the top level', () => {
		expect(shape(removeItem(menu(), 0))).to.deep.equal(['a1', 'B', 'C'])
		expect(shape(removeItem(menu(), 1))).to.deep.equal(['A', 'B', 'C'])
	})

	it('knows which parent a position belongs to', () => {
		const rest = [item('A'), item('a1', 'A'), item('B')]

		expect(parentOfPosition(rest, 0)).to.equal(null)
		expect(parentOfPosition(rest, 1)?.key).to.equal('A')
		expect(parentOfPosition(rest, 2)?.key).to.equal('A')
		expect(parentOfPosition(rest, 3)).to.equal(null)
	})

	it('drags a child into another parent and a top-level block past children', () => {
		const items = [item('A'), item('a1', 'A'), item('B'), item('b1', 'B')]

		const childMoved = dragItemOver(items, 1, 3)
		expect(shape(childMoved.items)).to.deep.equal(['A', 'B', 'B>b1', 'B>a1'])
		expect(childMoved.draggedIndex).to.equal(3)

		const blockMoved = dragItemOver(items, 2, 1)
		expect(shape(blockMoved.items)).to.deep.equal(['A', 'A>a1', 'B', 'B>b1'], 'B cannot land between A and its child')

		expect(dragItemOver(items, 0, 1)).to.equal(null, 'a block cannot be dropped on its own child')
		expect(dragItemOver(items, 2, 2)).to.equal(null)
	})

	it('starts the menu with a dashboard item that opens the new start page', () => {
		const dashboard = newDashboardItem('Dashboard')
		const items = [dashboard, item('A'), item('B')]

		expect(opensNewStartPage(dashboard)).to.equal(true)
		expect(menuItemErrors(dashboard)).to.deep.equal({ label: false, description: false, target: false, url: false })
		expect(menuItemErrors({ ...dashboard, label: ' ' }).label).to.equal(true)
		expect(areMenuItemsValid(items)).to.equal(true)

		const payload = toMenuItemPayload({ ...dashboard, label: 'Overview' }, items)
		expect(payload.targetType).to.equal('page')
		expect(payload.targetId).to.equal(null)
		expect(payload.label).to.equal('Overview')
		expect(payload.technicalName).to.equal('dashboard')
	})

	it('moves and removes the dashboard item like any other item', () => {
		const items = [newDashboardItem('Dashboard'), item('A'), item('B')]

		expect(shape(removeItem(items, 0))).to.deep.equal(['A', 'B'])
		expect(canMove(items, 0, 1)).to.equal(true)
		expect(shape(moveItem(items, 0, 1))).to.deep.equal(['A', 'dashboard', 'B'])
		expect(canMove(items, 1, -1)).to.equal(true)
		expect(shape(moveItem(items, 1, -1))).to.deep.equal(['A', 'dashboard', 'B'])
		expect(shape(dragItemOver(items, 0, 2).items)).to.deep.equal(['A', 'B', 'dashboard'])
		expect(shape(dragItemOver(items, 2, 0).items)).to.deep.equal(['B', 'dashboard', 'A'])

		const moved = moveItem(items, 0, 1)
		const nested = indentItem(moved, 1)
		expect(canIndent(moved, 1)).to.equal(true)
		expect(shape(nested)).to.deep.equal(['A', 'A>dashboard', 'B'])
		const payload = toMenuItemPayload(nested[1], nested)
		expect([payload.targetType, payload.targetId, payload.parentIndex]).to.deep.equal(['page', null, 0])
	})

	it('nests items under the dashboard item like under any other', () => {
		const items = [newDashboardItem('Dashboard'), item('A')]

		const nested = indentItem(items, 1)
		expect(shape(nested)).to.deep.equal(['dashboard', 'dashboard>A'])
		expect(toMenuItemPayload(nested[1], nested).parentIndex).to.equal(0)
		expect(shape(outdentItem(nested, 1))).to.deep.equal(['dashboard', 'A'])
	})

	it('passes a page item from the server through as it is', () => {
		const page = { key: 'p', label: 'Overview', icon: null, targetType: 'page', targetId: 12, url: null, technicalName: 'overview', parentKey: null }
		const items = [page, item('A')]

		expect(menuItemErrors(page)).to.deep.equal({ label: false, description: false, target: false, url: false })
		expect(areMenuItemsValid(items)).to.equal(true)
		expect(toMenuItemPayload(page, items)).to.deep.equal({
			label: 'Overview',
			icon: null,
			description: null,
			targetType: 'page',
			targetId: 12,
			url: null,
			technicalName: 'overview',
			parentIndex: null,
		})
		expect(opensNewStartPage(page)).to.equal(false)
		expect(shape(moveItem(items, 0, 1))).to.deep.equal(['A', 'p'])
		// without an id, only the dashboard item of a new application is valid
		expect(menuItemErrors({ ...page, targetId: null }).target).to.equal(true)
	})

	it('reads a stored menu into the editor with children after their parent', () => {
		const items = fromMenuItems([
			{ id: 7, label: 'Docs', icon: 'book', description: 'Help', targetType: 'url', targetId: null, url: 'https://example.org', technicalName: 'docs', order: 2, parentId: 5, broken: false },
			{ id: 5, label: 'Tasks', icon: null, description: null, targetType: 'table', targetId: 40, url: null, technicalName: 'item_5', order: 1, parentId: null, broken: false },
			{ id: 9, label: 'Gone', icon: null, description: null, targetType: 'view', targetId: 3, url: null, technicalName: 'item_9', order: 3, parentId: null, broken: true },
		])

		expect(shape(items)).to.deep.equal(['m5', 'm5>m7', 'm9'])
		expect(items[1]).to.deep.include({ description: 'Help', icon: 'book' })
		expect(items[2].broken).to.equal(true)
		expect(toMenuItemPayload(items[1], items)).to.deep.include({ parentIndex: 0, description: 'Help', technicalName: 'docs' })
		expect(toMenuItemPayload(items[0], items).description).to.equal(null)
	})

	it('drops an automatic name when an item gets another target, and keeps a chosen one', () => {
		const stored = { ...item('A'), targetType: 'view', targetId: 3, technicalName: 'item_9', broken: true }

		expect(retarget(stored, { targetType: 'table', targetId: 4 })).to.deep.include({ targetType: 'table', targetId: 4, technicalName: null, broken: false })
		expect(retarget({ ...stored, technicalName: 'tasks' }, { targetType: 'page', targetId: 2 }).technicalName).to.equal('tasks')
	})

	it('refuses a description longer than the server takes', () => {
		expect(menuItemErrors({ ...item('A'), description: 'x'.repeat(2001) }).description).to.equal(true)
	})
})
