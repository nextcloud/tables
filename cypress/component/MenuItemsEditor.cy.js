/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import MenuItemsEditor from '../../src/shared/components/ncContextResource/MenuItemsEditor.vue'
import { fromMenu } from '../../src/shared/utils/menuItems.js'

const context = {
	id: 1,
	owner: 'admin',
	nodes: { 20: { id: 20, node_type: 0, node_id: 40 } },
	pages: {
		3: { id: 3, page_type: 'startpage', title: null },
		5: { id: 5, page_type: 'grid', title: 'Board' },
	},
}

const resources = [{ id: '40', nodeType: 0, title: 'Tasks', emoji: '' }]

const items = () => fromMenu([
	{ id: 6, parentId: null, title: 'Reports', icon: null, description: null, target: null },
	{ id: 7, parentId: null, title: null, icon: null, description: null, target: { nodeRelId: 20 } },
], context)

/**
 * @param {Array} list the items to edit
 */
function mountEditor(list) {
	cy.mount(MenuItemsEditor, { props: { items: list, context, resources } }).then(({ wrapper }) => {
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
	it('shows the title of the target as placeholder of an item without a title', () => {
		mountEditor(items())

		cy.get('[data-cy="menuItemRow"]').eq(1).find('input[data-cy="menuItemTitle"]').should('have.attr', 'placeholder', 'Tasks')
	})

	it('offers the pages and resources of the application, a link and a group', () => {
		mountEditor(items())

		cy.get('[data-cy="menuItemRow"]').eq(1).find('[data-cy="menuItemTarget"] input').click()
		cy.get('.vs__dropdown-menu li').should('contain', 'Tasks (table)').and('contain', 'External link').and('contain', 'Group of entries')
		cy.get('.vs__dropdown-menu li').contains('Board (page)').click()
		lastItems().then(list => expect(list[1]).to.deep.include({ kind: 'page', pageId: 5, nodeId: null }))
	})

	it('moves an item into the group above, but offers that for no group', () => {
		mountEditor(items())

		cy.get('[data-cy="menuItemRow"]').eq(0).find('[data-cy="menuItemIndent"]').should('not.exist')
		cy.get('[data-cy="menuItemRow"]').eq(1).find('[data-cy="menuItemIndent"]').click()
		lastItems().then(list => expect(list[1].parentKey).to.equal('m6'))
	})

	it('adds an empty link item', () => {
		mountEditor([])

		cy.get('[data-cy="menuItemAdd"]').click()
		lastItems().then(list => expect(list[0]).to.deep.include({ kind: 'url', title: '', description: '' }))
	})
})
