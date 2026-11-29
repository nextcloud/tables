/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import ImportPreview from '../../src/modules/modals/ImportPreview.vue'

const previewData = {
	columns: [{ title: 'Name', type: 'text', subtype: 'line' }],
	rows: [['Alice']],
}

describe('Import preview', () => {
	it('loads existing columns from the targeted view even when a table is active', () => {
		cy.intercept('GET', '**/apps/tables/api/1/views/20/columns', { body: [] }).as('viewColumns')
		cy.intercept('GET', '**/apps/tables/api/1/tables/20/columns', { body: [] }).as('tableColumns')

		cy.mount(ImportPreview, {
			props: {
				previewData,
				element: { id: 20, title: 'Target view' },
				isElementView: true,
				createMissingColumns: false,
			},
		})

		cy.wait('@viewColumns')
		cy.get('@tableColumns.all').should('have.length', 0)
	})

	it('loads existing columns from the targeted table', () => {
		cy.intercept('GET', '**/apps/tables/api/1/views/20/columns', { body: [] }).as('viewColumns')
		cy.intercept('GET', '**/apps/tables/api/1/tables/20/columns', { body: [] }).as('tableColumns')

		cy.mount(ImportPreview, {
			props: {
				previewData,
				element: { id: 20, title: 'Target table' },
				isElementView: false,
				createMissingColumns: false,
			},
		})

		cy.wait('@tableColumns')
		cy.get('@viewColumns.all').should('have.length', 0)
	})
})
