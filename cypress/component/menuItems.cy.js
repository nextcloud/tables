/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import {
	areMenuItemsValid,
	canIndent,
	canMove,
	dragItemOver,
	fromMenu,
	indentItem,
	isValidMenuLink,
	menuChanges,
	menuItemErrors,
	moveItem,
	newMenuItem,
	newStartPageItem,
	outdentItem,
	removeItem,
	retarget,
} from '../../src/shared/utils/menuItems.js'

/**
 * @param {string} key the item's key, also used as its title
 * @param {string|null} parentKey the key of its group, or null at the top level
 * @return {object} a link item of the editor's list
 */
function item(key, parentKey = null) {
	return { ...newMenuItem([]), key, title: key, url: 'https://example.org/' + key, parentKey }
}

/**
 * @param {string} key the group's key, also used as its title
 * @return {object} a group of the editor's list
 */
function group(key) {
	return { ...newMenuItem([], 'group'), key, title: key }
}

/**
 * The list as "key" for a top-level item and "group>key" for an item in a group.
 *
 * @param {Array<object>} items the list
 * @return {Array<string>} the shape of the list
 */
function shape(items) {
	return items.map(entry => entry.parentKey === null ? entry.key : entry.parentKey + '>' + entry.key)
}

// Group A with its item a1, then B and C at the top level
const menu = () => [group('A'), item('a1', 'A'), item('B'), item('C')]

const nodes = {
	20: { id: 20, node_type: 0, node_id: 40 },
	21: { id: 21, node_type: 1, node_id: 41 },
}

describe('menu items', () => {
	it('accepts only the links the server accepts', () => {
		expect(isValidMenuLink('https://example.org/docs')).to.equal(true)
		expect(isValidMenuLink('www.example.org')).to.equal(false)
		expect(isValidMenuLink('https://')).to.equal(false)
		expect(isValidMenuLink('javascript://example.com/%0Aalert(1)')).to.equal(false)
		expect(isValidMenuLink('https://example.org/' + 'x'.repeat(2000))).to.equal(false)
	})

	it('requires a title of a group only, a target and a good link', () => {
		const none = { title: false, description: false, target: false, url: false }
		expect(menuItemErrors({ ...item('A'), title: ' ' })).to.deep.equal(none)
		expect(menuItemErrors({ ...group('A'), title: ' ' }).title).to.equal(true)
		expect(menuItemErrors({ ...item('A'), title: 'x'.repeat(201) }).title).to.equal(true)
		expect(menuItemErrors({ ...item('A'), description: 'x'.repeat(2001) }).description).to.equal(true)
		expect(menuItemErrors({ ...newMenuItem([], 'view') }).target).to.equal(true)
		expect(menuItemErrors({ ...item('A'), url: 'www.example.org' }).url).to.equal(true)
		expect(menuItemErrors(newStartPageItem())).to.deep.equal(none)
		expect(areMenuItemsValid(menu())).to.equal(true)
		expect(areMenuItemsValid([...menu(), { ...item('D'), url: '' }])).to.equal(false)
	})

	it('moves a group together with its items', () => {
		expect(shape(moveItem(menu(), 2, -1))).to.deep.equal(['B', 'A', 'A>a1', 'C'])
		expect(canMove(menu(), 0, -1)).to.equal(false)
		expect(canMove(menu(), 1, 1)).to.equal(false, 'a1 is the only item of A')
	})

	it('nests only into the group above, and groups stay at the top level', () => {
		expect(canIndent(menu(), 2)).to.equal(true)
		expect(shape(indentItem(menu(), 2))).to.deep.equal(['A', 'A>a1', 'A>B', 'C'])
		expect(canIndent([item('A'), item('B')], 1)).to.equal(false, 'A is not a group')
		expect(canIndent([group('A'), group('B')], 1)).to.equal(false, 'B is a group')
	})

	it('puts an item out of a group after the group\'s last item', () => {
		expect(shape(outdentItem([group('A'), item('a1', 'A'), item('a2', 'A'), item('B')], 1))).to.deep.equal(['A', 'A>a2', 'a1', 'B'])
	})

	it('moves the items of a removed group to the top level', () => {
		expect(shape(removeItem(menu(), 0))).to.deep.equal(['a1', 'B', 'C'])
	})

	it('drags an item into a group and a group past the items of another', () => {
		const items = [group('A'), item('a1', 'A'), group('B'), item('b1', 'B')]

		const moved = dragItemOver(items, 1, 3)
		expect(shape(moved.items)).to.deep.equal(['A', 'B', 'B>b1', 'B>a1'])
		expect(moved.draggedIndex).to.equal(3)
		expect(shape(dragItemOver(items, 2, 1).items)).to.deep.equal(['A', 'A>a1', 'B', 'B>b1'])
		expect(dragItemOver(items, 0, 1)).to.equal(null, 'a group cannot be dropped on its own item')
	})

	it('lets the items of a group go when it gets a target', () => {
		const items = retarget(menu(), 0, { kind: 'page', pageId: 3 })

		expect(shape(items)).to.deep.equal(['A', 'a1', 'B', 'C'])
		expect(items[0]).to.deep.include({ kind: 'page', pageId: 3 })
	})

	it('reads a stored menu with its kinds and groups', () => {
		const items = fromMenu([
			{ id: 5, parentId: null, title: 'Docs', icon: null, description: null, target: null },
			{ id: 7, parentId: 5, title: null, icon: 'book', description: 'Help', target: { url: 'https://example.org' } },
			{ id: 8, parentId: null, title: null, icon: null, description: null, target: { nodeRelId: 21 } },
			{ id: 9, parentId: null, title: null, icon: null, description: null, target: { pageId: 3 } },
		], { nodes })

		expect(shape(items)).to.deep.equal(['m5', 'm5>m7', 'm8', 'm9'])
		expect(items.map(entry => entry.kind)).to.deep.equal(['group', 'url', 'view', 'page'])
		expect(items[1]).to.deep.include({ id: 7, title: '', icon: 'book', description: 'Help' })
		expect(items[2]).to.deep.include({ nodeType: 1, nodeId: 41 })
	})

	describe('saving', () => {
		const stored = [
			{ id: 5, parentId: null, title: 'Docs', icon: null, description: null, target: null },
			{ id: 7, parentId: 5, title: null, icon: null, description: null, target: { url: 'https://example.org' } },
			{ id: 8, parentId: null, title: null, icon: null, description: null, target: { nodeRelId: 20 } },
		]
		const edited = () => fromMenu(stored, { nodes })

		it('asks nothing but the order of an unchanged menu', () => {
			const changes = menuChanges(stored, edited(), nodes)

			expect([changes.deletes, changes.updates, changes.creates]).to.deep.equal([[], [], []])
			expect(changes.order({})).to.deep.equal([{ id: 5, parentId: null }, { id: 7, parentId: 5 }, { id: 8, parentId: null }])
		})

		it('deletes, changes and adds single items and orders the new ones too', () => {
			const items = edited()
			items[1] = { ...items[1], title: 'Site', url: 'https://example.com ' }
			items.splice(2, 1, { ...newMenuItem([], 'view'), key: 'n', nodeType: 1, nodeId: 41, parentKey: 'm5' })

			const changes = menuChanges(stored, items, nodes)

			expect(changes.deletes).to.deep.equal([8])
			expect(changes.updates).to.deep.equal([{ id: 7, data: { title: 'Site', target: { url: 'https://example.com' } } }])
			expect(changes.creates).to.deep.equal([{ key: 'n', data: { title: '', icon: '', description: '', target: { nodeRelId: 21 } } }])
			expect(changes.order({ n: 9 })).to.deep.equal([{ id: 5, parentId: null }, { id: 7, parentId: 5 }, { id: 9, parentId: 5 }])
		})

		it('replaces an item that turns into a group or out of one', () => {
			const items = retarget(retarget(edited(), 0, { kind: 'url' }), 2, { kind: 'group' }).map(entry => entry.key === 'm5' ? { ...entry, url: 'https://example.org/a' } : entry.key === 'm8' ? { ...entry, title: 'Links' } : entry)

			const changes = menuChanges(stored, items, nodes)

			expect(changes.deletes).to.deep.equal([5, 8])
			expect(changes.creates.map(({ key, data }) => [key, data.target])).to.deep.equal([['m5', { url: 'https://example.org/a' }], ['m8', null]])
			expect(changes.order({ m5: 15, m8: 18 })).to.deep.equal([{ id: 15, parentId: null }, { id: 7, parentId: null }, { id: 18, parentId: null }])
		})

		it('leaves out what the server removed, and what left the application', () => {
			const items = edited()

			const changes = menuChanges(stored.slice(1), items, {})

			expect(changes.deletes).to.deep.equal([8])
			expect(changes.order({})).to.deep.equal([{ id: 7, parentId: null }])
		})

		it('takes the start page item of a new application for the one the server made', () => {
			const made = [{ id: 3, parentId: null, title: null, icon: null, description: null, target: { pageId: 12 } }]

			const changes = menuChanges(made, [{ ...newStartPageItem(), title: 'Home' }], {})
			expect(changes.updates).to.deep.equal([{ id: 3, data: { title: 'Home' } }])
			expect(changes.deletes).to.deep.equal([])

			expect(menuChanges(made, [], {}).deletes).to.deep.equal([3])
		})
	})
})
