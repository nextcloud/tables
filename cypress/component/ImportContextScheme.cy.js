/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import ImportContextScheme from '../../src/modules/modals/ImportContextScheme.vue'

const MENU_SWITCH = '[data-cy="importSchemeMenu"]'
const SUBMIT = '[data-cy="importSchemeSubmit"]'
const REFUSAL_MESSAGE = 'The menu keeps an item that opens the start page. It can be moved and renamed, not deleted or pointed elsewhere.'

const scheme = { name: 'Intake', icon: 'star', description: '', nodes: [], menu: [{ title: 'Docs', target: { url: 'https://example.org' } }] }

describe('Import application scheme', () => {
	it('does not import while the menu of the preview is refused', () => {
		previewWith(REFUSAL_MESSAGE)

		cy.get(SUBMIT).should('be.disabled')
		cy.get(MENU_SWITCH).click({ force: true })
		cy.get(SUBMIT).should('not.be.disabled')
	})

	it('allows the import when the preview refuses nothing', () => {
		previewWith(null)

		cy.get(SUBMIT).should('not.be.disabled')
	})

	it('shows the reason the server gives for a refused import', () => {
		cy.intercept('POST', '**/scheme/import', { statusCode: 400, body: { ocs: { meta: { status: 'failure', statuscode: 400, message: '' }, data: { message: REFUSAL_MESSAGE } } } })
		previewWith(null)

		cy.get(SUBMIT).click()
		cy.contains(REFUSAL_MESSAGE).should('exist')
		cy.contains('unknown errors').should('not.exist')
	})
})

/**
 * Mounts the dialog, selects a scheme file and opens its preview.
 *
 * @param {string|null} refusal the refusal the preview of the menu carries
 */
function previewWith(refusal) {
	cy.intercept('POST', '**/scheme/preview-changes', {
		statusCode: 200,
		body: {
			ocs: {
				meta: { status: 'ok', statuscode: 200, message: 'OK' },
				data: {
					name: { from: 'Intake', to: 'Intake' },
					icon: { from: 'star', to: 'star' },
					description: { from: '', to: '' },
					nodes: { from: [], to: [] },
					addTables: {},
					modifyTables: {},
					menu: { from: [], to: [{ parent: null, title: 'Docs', displayTitle: 'Docs', icon: null, description: null, target: { url: 'https://example.org' } }], skipped: [], refusal },
				},
			},
		},
	})
	cy.mount(ImportContextScheme, { props: { showModal: true, contextId: 5 } })
	cy.get('input[type=file]').selectFile({ contents: Cypress.Buffer.from(JSON.stringify(scheme)), fileName: 'scheme.json', mimeType: 'application/json' }, { force: true })
	cy.contains('button', 'Preview').click()
	cy.get(MENU_SWITCH).should('exist')
}
