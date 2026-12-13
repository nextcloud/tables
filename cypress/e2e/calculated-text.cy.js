/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

describe('Calculated text columns', () => {

	for (const [language, label, templateLabel] of [
		['de', 'Berechneter Text', 'Textvorlage'],
		['de_DE', 'Berechneter Text', 'Textvorlage'],
		['en', 'Calculated text', 'Text template'],
	]) {
		it('Localizes calculated column controls for ' + language, () => {
			cy.createRandomUser().then(user => {
				cy.ocsRequest({ userId: 'admin', password: 'admin' }, {
					method: 'PUT',
					url: new URL('/ocs/v2.php/cloud/users/' + user.userId, Cypress.config('baseUrl')).href,
					body: { key: 'language', value: language },
				})
				cy.login(user)
			})
			cy.visit('apps/tables')
			cy.document().its('documentElement.lang').should('match', language === 'en' ? /^en(?:[-_]|$)/ : /^de(?:[-_]|$)/)
			cy.get('[data-cy="navigationCreateTableIcon"]').click({ force: true })
			cy.get('[data-cy="createTableModal"] input[type="text"]').clear().type('Localization test')
			cy.get('.tile').contains(language === 'en' ? 'Custom table' : /Benutzerdefinierte Tabelle|Eigene Tabelle/).click({ force: true })
			cy.get('[data-cy="createTableModal"]').contains('button', language === 'en' ? 'Create table' : 'Tabelle erstellen').click()
			cy.contains('h1', 'Localization test').should('be.visible')
			cy.contains('button', language === 'en' ? 'Create column' : 'Spalte erstellen').click()
			cy.get('[data-cy="createColumnCalculatedTextSwitch"]').contains(label).should('be.visible').click()
			cy.get('.template-form').should('contain.text', templateLabel)
			cy.get('[data-cy="calculatedTextTemplate"]').should('be.visible')
		})
	}

	it('Backfills existing rows and recalculates read-only results after row and template edits', () => {
		cy.createRandomUser().then(user => cy.login(user))
		cy.visit('apps/tables')
		cy.createTable('Calculated text test')
		cy.createTextLineColumn('Source', '', '', true)
		cy.get('[data-cy="createRowBtn"]').click()
		cy.get('[data-cy="createRowModal"] input').first().clear().type('Anna')
		cy.get('[data-cy="createRowSaveButton"]').click()
		cy.contains('tbody td', 'Anna').should('be.visible')

		cy.openCreateColumnModal(false)
		cy.get('[data-cy="columnTypeFormInput"]').clear().type('Display')
		cy.get('[data-cy="createColumnCalculatedTextSwitch"]').contains('Calculated text').click()
		cy.get('[data-cy="calculatedTextTemplate"]').should('be.visible')
		cy.contains('.template-form button', '{Source}').click()
		cy.get('[data-cy="calculatedTextTemplate"]').type('!')
		cy.intercept('POST', '**/apps/tables/api/1/columns').as('createCalculatedColumn')
		cy.get('[data-cy="createColumnSaveBtn"]').click()
		cy.wait('@createCalculatedColumn').then(({ response }) => {
			expect(response.statusCode).to.eq(200)
			expect(response.body.subtype).to.eq('template')
			expect(response.body.title).to.eq('Display')
		})
		cy.contains('table th', 'Display').should('exist')
		cy.contains('tbody td', 'Anna!').should('be.visible')

		cy.contains('tbody tr', 'Anna!').find('[data-cy="rowActionMenu"] button').first().click()
		cy.contains('.v-popper__popper button, [role="menuitem"]', 'Edit row').should('be.visible').click()
		// TextLineForm uses a native input without an explicit type attribute.
		cy.get('[data-cy="editRowModal"] input').should('have.length', 1).and('have.value', 'Anna')
		cy.get('[data-cy="editRowModal"] input').clear().type('Berta')
		cy.get('[data-cy="editRowSaveButton"]').click()
		cy.contains('tbody td', 'Berta!').should('be.visible')
		cy.get('[data-cy="createRowBtn"]').click()
		cy.get('[data-cy="createRowModal"] [data-cy="Display"]').should('not.exist')
		cy.get('[data-cy="createRowModal"] [data-cy="Source"] input').should('have.length', 1).clear().type('Clara')
		cy.get('[data-cy="createRowSaveButton"]').click()
		cy.contains('tbody td', 'Clara!').should('be.visible')

		// Wait for row-save notifications to stop covering the column editor.
		cy.get('.toast-success, [class*="toast_success"]', { timeout: 20000 }).should('not.exist')
		cy.contains('table th .clickable', 'Display').click()
		cy.get('[aria-label="Edit column"]').should('be.visible').click()
		cy.get('[data-cy="calculatedTextTemplate"]').should('have.value', '{Source}!').clear()
		cy.get('[data-cy="calculatedTextTemplate"]').type('Hello {Source}', { parseSpecialCharSequences: false })
		cy.contains('.modal-container button', 'Save').click()
		cy.contains('tbody td', 'Hello Berta').should('be.visible')
		cy.contains('tbody td', 'Hello Clara').should('be.visible')
		cy.contains('tbody td', 'Berta!').should('not.exist')
		cy.contains('tbody td', 'Clara!').should('not.exist')
		cy.reload()
		cy.contains('tbody td', 'Hello Berta').should('be.visible')
		cy.contains('tbody td', 'Hello Clara').should('be.visible')

		// Add a source after rows and the calculated column already exist.
		cy.createTextLineColumn('Company', 'Nord', '', false)
		cy.get('.toast-success, [class*="toast_success"]', { timeout: 20000 }).should('not.exist')
		cy.contains('table th .clickable', 'Display').click()
		cy.get('[aria-label="Edit column"]').should('be.visible').click()
		cy.get('[data-cy="calculatedTextTemplate"]').clear().type('{Source} - {Company}', { parseSpecialCharSequences: false })
		cy.contains('.modal-container button', 'Save').click()
		cy.contains('tbody td', 'Berta - Nord').should('be.visible')
		cy.contains('tbody td', 'Clara - Nord').should('be.visible')

		// Persist an explicit value on one row; leave the other row sparse.
		cy.contains('tbody tr', 'Berta - Nord').find('[data-cy="rowActionMenu"] button').first().click()
		cy.contains('.v-popper__popper button, [role="menuitem"]', 'Edit row').should('be.visible').click()
		cy.get('[data-cy="editRowModal"] [data-cy="Company"] input').clear().type('Test AG')
		cy.get('[data-cy="editRowSaveButton"]').click()
		cy.contains('tbody td', 'Berta - Test AG').should('be.visible')
		cy.contains('tbody td', 'Clara - Nord').should('be.visible')

		const changeDefault = (previous, next, projection = 'table') => {
			cy.get('.toast-success, [class*="toast_success"]', { timeout: 20000 }).should('not.exist')
			cy.contains('table th .clickable', 'Company').click()
			cy.get('[aria-label="Edit column"]').should('be.visible').click()
			cy.contains('.modal-container .create-column .row > .fix-col-4', /^Default$/).parent().find('input').should('have.length', 1).and('have.value', previous).clear()
			if (next) {
				cy.contains('.modal-container .create-column .row > .fix-col-4', /^Default$/).parent().find('input').type(next)
			}
			cy.intercept('PUT', '**/apps/tables/api/1/columns/*').as('updateDefault')
			cy.intercept('GET', '**/apps/tables/row/' + projection + '/*').as('refreshCalculatedRows')
			cy.contains('.modal-container button', 'Save').click()
			cy.wait('@updateDefault').its('response.statusCode').should('eq', 200)
			cy.wait('@refreshCalculatedRows').its('response.statusCode').should('eq', 200)
		}
		// Prime the view and table caches before changing the shared column.
		cy.get('.toast-success, [class*="toast_success"]', { timeout: 20000 }).should('not.exist')
		cy.createView('Calculated projection')
		cy.loadView('Calculated projection')
		cy.contains('tbody td', 'Berta - Test AG').should('be.visible')
		cy.contains('tbody td', 'Clara - Nord').should('be.visible')
		cy.createTable('Unrelated calculated test table')
		cy.createTextLineColumn('Unrelated', '', '', true)
		cy.get('[data-cy="createRowBtn"]').click()
		cy.get('[data-cy="createRowModal"] input').first().type('Independent row')
		cy.get('[data-cy="createRowSaveButton"]').click()
		cy.contains('tbody td', 'Independent row').should('be.visible')
		cy.loadTable('Calculated text test')
		cy.contains('tbody td', 'Clara - Nord').should('be.visible')
		changeDefault('Nord', 'Sued')
		cy.contains('tbody td', 'Clara - Sued').should('be.visible')
		cy.contains('tbody td', 'Clara - Nord').should('not.exist')
		cy.loadView('Calculated projection')
		cy.contains('tbody td', 'Berta - Test AG').should('be.visible')
		cy.contains('tbody td', 'Clara - Sued').should('be.visible')
		cy.contains('tbody td', 'Clara - Nord').should('not.exist')
		// Also require immediate refresh when editing the active view itself.
		changeDefault('Sued', 'West', 'view')
		cy.contains('tbody td', 'Berta - Test AG').should('be.visible')
		cy.contains('tbody td', 'Clara - West').should('be.visible')
		cy.contains('tbody td', 'Clara - Sued').should('not.exist')
		cy.loadTable('Unrelated calculated test table')
		cy.contains('tbody td', 'Independent row').should('be.visible')
		cy.contains('tbody td', 'Clara - West').should('not.exist')
		cy.loadTable('Calculated text test')
		cy.contains('tbody td', 'Berta - Test AG').should('be.visible')
		cy.contains('tbody td', 'Clara - West').should('be.visible')
		cy.contains('tbody td', 'Clara - Nord').should('not.exist')

		// Use a delimiter to make the empty default unambiguous in the DOM.
		cy.get('.toast-success, [class*="toast_success"]', { timeout: 20000 }).should('not.exist')
		cy.contains('table th .clickable', 'Display').click()
		cy.get('[aria-label="Edit column"]').should('be.visible').click()
		cy.get('[data-cy="calculatedTextTemplate"]').clear().type('{Source} - ({Company})', { parseSpecialCharSequences: false })
		cy.contains('.modal-container button', 'Save').click()
		cy.contains('tbody td', 'Clara - (West)').should('be.visible')
		changeDefault('West', '')
		cy.contains('tbody td', 'Berta - (Test AG)').should('be.visible')
		cy.contains('tbody td', 'Clara - ()').should('be.visible')
		cy.contains('tbody td', 'Clara - (West)').should('not.exist')
		cy.reload()
		cy.contains('tbody td', 'Berta - (Test AG)').should('be.visible')
		cy.contains('tbody td', 'Clara - ()').should('be.visible')

		// Referenced source columns cannot be deleted.
		cy.intercept('DELETE', '**/apps/tables/api/1/columns/*').as('deleteReferencedColumn')
		cy.removeColumn('Company')
		cy.wait('@deleteReferencedColumn').its('response.statusCode').should('be.gte', 400)
		cy.contains('table th', 'Company').should('exist')
		cy.contains('tbody td', 'Berta - (Test AG)').should('be.visible')
		cy.contains('tbody td', 'Clara - ()').should('be.visible')
	})
})
