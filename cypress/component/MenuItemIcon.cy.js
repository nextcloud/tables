/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import MenuItemIcon from '../../src/shared/components/MenuItemIcon.vue'
import { menuItemRoute, menuTree } from '../../src/shared/utils/menuItems.js'

describe('MenuItemIcon', () => {
	it('warns for an item whose target is gone, whatever its icon', () => {
		cy.mount(MenuItemIcon, { props: { item: { targetType: 'page', icon: 'star', broken: true } } })
		cy.get('.alert-circle-outline-icon').should('exist')
	})

	it('shows an icon for what an item without an icon opens', () => {
		cy.mount(MenuItemIcon, { props: { item: { targetType: 'url', icon: null, broken: false } } })
		cy.get('.open-in-new-icon').should('exist')
		cy.mount(MenuItemIcon, { props: { item: { targetType: 'table', icon: null, broken: false } } })
		cy.get('.table-icon').should('exist')
	})
})

describe('menu routes', () => {
	it('routes an item by its technical name and leaves links to the browser', () => {
		expect(menuItemRoute({ targetType: 'page', technicalName: 'item_4' }, 9)).to.equal('/application/9/menu/item_4')
		expect(menuItemRoute({ targetType: 'url', technicalName: 'item_5' }, 9)).to.equal(null)
	})

	it('builds the tree in menu order with children under their parent', () => {
		const tree = menuTree([
			{ id: 3, order: 2, parentId: null },
			{ id: 4, order: 3, parentId: 1 },
			{ id: 1, order: 1, parentId: null },
		])
		expect(tree.map(({ item, children }) => [item.id, children.map(child => child.id)])).to.deep.equal([[1, [4]], [3, []]])
	})
})
