/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { h } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import ApplicationOverview from '../../src/modules/main/sections/ApplicationOverview.vue'
import { useTablesStore } from '../../src/store/store.js'

const context = {
	id: 1,
	name: 'Intake portal',
	description: 'Requests from residents',
	owner: 'admin',
	nodes: {
		4: { id: 4, node_type: 0, node_id: 40, permissions: 1 },
		5: { id: 5, node_type: 1, node_id: 50, permissions: 1 },
		6: { id: 6, node_type: 0, node_id: 60, permissions: 1 },
	},
	pages: {
		3: { id: 3, page_type: 'startpage', title: null, icon: null },
		7: { id: 7, page_type: 'grid', title: 'Billing', icon: 'star' },
	},
	sharing: {
		11: { share_id: 11, receiver: 'bob', receiver_type: 'user', receiver_display_name: 'Bob' },
		12: { share_id: 12, receiver: 'staff', receiver_type: 'group', receiver_display_name: 'Staff' },
	},
	menuItems: [
		{ id: 21, label: 'Dashboard', targetType: 'page', targetId: 3, order: 1, parentId: null, broken: false, technicalName: 'dashboard' },
		{ id: 22, label: 'All requests', targetType: 'table', targetId: 40, order: 2, parentId: null, broken: false, technicalName: 'item_22' },
		{ id: 23, label: 'Open ones', targetType: 'view', targetId: 50, order: 3, parentId: 22, broken: false, technicalName: 'item_23' },
	],
}

/**
 * @param {boolean} canManage whether the viewer manages the application
 */
function mountOverview(canManage) {
	const pinia = createPinia()
	setActivePinia(pinia)
	const store = useTablesStore()
	store.tables = [{ id: 40, title: 'Requests', emoji: '', rowsCount: 3 }, { id: 60, title: 'Invoices', emoji: '', rowsCount: 1 }]
	store.views = [{ id: 50, title: 'Open', tableId: 40 }]
	cy.intercept('GET', '**/api/2/contexts/1/pages/3*', { ocs: { data: { id: 3, widgets: [{ id: 1, type: 'header', source: null }] } } })
	cy.intercept('GET', '**/api/2/contexts/1/pages/7*', { ocs: { data: { id: 7, widgets: [{ id: 2, type: 'data', source: { nodeRelId: 6 } }] } } })
	cy.mount(ApplicationOverview, {
		props: { context, canManage },
		global: { plugins: [pinia], stubs: { RouterLink: { render() { return h('a', this.$slots.default?.()) } } }, mixins: [{ methods: { t, n } }] },
	})
}

describe('ApplicationOverview', () => {
	it('lists the pages with their widgets and the menu in order', () => {
		mountOverview(true)

		cy.get('[data-cy="page-card"]').should('have.length', 2)
		cy.get('[data-cy="page-card"]').eq(0).should('contain.text', 'Start page').and('contain.text', '1 widget')
		cy.get('[data-cy="page-card"]').eq(1).should('contain.text', 'Billing')
		cy.get('[data-cy="context-menu-preview-item"]').should('have.length', 3)
		cy.get('[data-cy="context-menu-preview-item"]').eq(2).should('contain.text', '2.1').and('contain.text', 'View of Requests')
	})

	it('shows which tables are used where', () => {
		mountOverview(true)

		cy.get('[data-cy="context-table-row"]').should('have.length', 2)
		cy.get('[data-cy="context-table-row"]').filter(':contains("Requests")').should('contain.text', 'All requests').and('contain.text', 'Open ones')
		cy.get('[data-cy="context-table-row"]').filter(':contains("Invoices")').should('contain.text', 'Billing')
		cy.get('[data-cy="context-stats"]').should('contain.text', '2 pages').and('contain.text', '2 tables').and('contain.text', '3 members')
	})

	it('shows members and the menu editor only to those who manage the application', () => {
		mountOverview(true)
		cy.get('[data-cy="context-members-list"]').should('contain.text', 'Owner').and('contain.text', 'Bob').and('contain.text', 'Staff')
		cy.get('[data-cy="context-menu-edit"]').should('exist')

		mountOverview(false)
		cy.get('[data-cy="context-members"]').should('not.exist')
		cy.get('[data-cy="context-menu-editor"]').should('not.exist')
		cy.get('[data-cy="context-stats"]').should('not.contain.text', 'member')
	})
})
