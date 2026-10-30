/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import MenuItemsEditor from '../../src/shared/components/ncContextResource/MenuItemsEditor.vue'
import { useTablesStore } from '../../src/store/store.js'
import { fromMenuItems } from '../../src/shared/utils/menuItems.js'

const context = {
	id: 1,
	owner: 'admin',
	pages: {
		3: { id: 3, page_type: 'startpage', title: null },
		5: { id: 5, page_type: 'grid', title: 'Board' },
	},
}

const stored = [
	{ id: 7, label: 'Tasks', icon: null, description: null, targetType: 'table', targetId: 40, url: null, technicalName: 'item_7', order: 1, parentId: null, broken: false },
	{ id: 8, label: 'Gone', icon: null, description: null, targetType: 'view', targetId: 3, url: null, technicalName: 'item_8', order: 2, parentId: null, broken: true },
]

/**
 * @param {Array} items the items to edit
 */
function mountEditor(items) {
	cy.mount(MenuItemsEditor, { props: { items, context } }).then(({ wrapper }) => {
		const store = useTablesStore()
		store.tables = [{ id: 40, title: 'Tasks', emoji: '', ownership: 'admin', isShared: false }]
		store.views = []
		cy.wrap(wrapper).as('wrapper')
	})
}

/**
 * @return {Cypress.Chainable<Array>} the last list the editor emitted
 */
function lastItems() {
	return cy.get('@wrapper').then(wrapper => {
		const emitted = wrapper.emitted('update:items')
		return emitted[emitted.length - 1][0]
	})
}

describe('MenuItemsEditor', () => {
	it('marks an item whose target is gone', () => {
		mountEditor(fromMenuItems(stored))

		cy.get('[data-cy="menuItemRow"]').should('have.length', 2)
		cy.get('[data-cy="menuItemRow"]').eq(0).find('[data-cy="menuItemBroken"]').should('not.exist')
		cy.get('[data-cy="menuItemRow"]').eq(1).find('[data-cy="menuItemBroken"]').should('be.visible')
	})

	it('offers the pages of the application as targets and drops the automatic name of a retargeted item', () => {
		mountEditor(fromMenuItems(stored))

		cy.get('[data-cy="menuItemRow"]').eq(1).find('[data-cy="menuItemTarget"] input').click()
		cy.get('.vs__dropdown-menu li').contains('Board (page)').click()
		lastItems().then(items => {
			expect(items[1]).to.deep.include({ targetType: 'page', targetId: 5, technicalName: null, broken: false })
		})
	})

	it('nests an item under the one above and edits its description', () => {
		mountEditor(fromMenuItems(stored))

		cy.get('[data-cy="menuItemRow"]').eq(1).find('[data-cy="menuItemIndent"]').click()
		lastItems().then(items => expect(items[1].parentKey).to.equal('m7'))
		cy.get('[data-cy="menuItemRow"]').eq(0).find('[data-cy="menuItemDescription"]').type('A')
		lastItems().then(items => expect(items[0].description).to.equal('A'))
	})

	it('adds an empty link item that shows its errors once touched', () => {
		mountEditor([])

		cy.get('[data-cy="menuItemAdd"]').click()
		lastItems().then(items => {
			expect(items).to.have.length(1)
			expect(items[0]).to.deep.include({ targetType: 'url', description: '' })
		})
	})
})
