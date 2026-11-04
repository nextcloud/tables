/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import MenuItemIcon from '../../src/shared/components/MenuItemIcon.vue'
import { menuItemRoute, menuTree } from '../../src/shared/utils/menuItems.js'

describe('MenuItemIcon', () => {
	it('shows an icon for what an item without an icon opens', () => {
		cy.mount(MenuItemIcon, { props: { item: { target: { url: 'https://example.org' }, icon: null } } })
		cy.get('.open-in-new-icon').should('exist')
		cy.mount(MenuItemIcon, { props: { item: { target: { nodeRelId: 3 }, icon: null } } })
		cy.get('.table-icon').should('exist')
		cy.mount(MenuItemIcon, { props: { item: { target: null, icon: null } } })
		cy.get('.folder-outline-icon').should('exist')
	})
})

describe('menu routes', () => {
	it('routes an item by its id and leaves links and groups out', () => {
		expect(menuItemRoute({ id: 4, target: { pageId: 2 } }, 9)).to.equal('/application/9/menu/4')
		expect(menuItemRoute({ id: 5, target: { url: 'https://example.org' } }, 9)).to.equal(null)
		expect(menuItemRoute({ id: 6, target: null }, 9)).to.equal(null)
	})

	it('builds the tree in menu order with items under their group', () => {
		const tree = menuTree([
			{ id: 1, parentId: null },
			{ id: 4, parentId: 1 },
			{ id: 3, parentId: null },
		])
		expect(tree.map(({ item, children }) => [item.id, children.map(child => child.id)])).to.deep.equal([[1, [4]], [3, []]])
	})
})
