/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import AddWidget from '../../src/modules/modals/AddWidget.vue'
import { useTablesStore } from '../../src/store/store.js'

const widgetTypes = [
	{
		type: 'header',
		title: 'Header',
		defaultWidth: 12,
		defaultHeight: 2,
		hasSource: false,
		settings: {
			heading: { type: 'string', title: 'Heading', default: '', required: true },
			textAlign: { type: 'enum', title: 'Text alignment', default: 'left', options: [{ value: 'left', label: 'Start' }, { value: 'center', label: 'Centered' }] },
		},
	},
	{ type: 'data', title: 'Table or view', defaultWidth: 12, defaultHeight: 5, hasSource: true, settings: {} },
]

const nodes = { 4: { id: 4, node_type: 0, node_id: 40, permissions: 1 } }

/**
 * @param {object} props props of the dialog besides showModal
 */
function mountDialog(props = {}) {
	cy.intercept('GET', '**/apps/tables/api/2/widget-types', { ocs: { data: widgetTypes } })
	cy.mount(AddWidget, { props: { showModal: false, nodes, ...props } }).then(({ wrapper }) => {
		const store = useTablesStore()
		store.widgetTypes = []
		store.tables = [{ id: 40, title: 'Tasks', emoji: '' }]
		cy.wrap(wrapper).as('wrapper')
		cy.wrap(wrapper.setProps({ showModal: true }))
	})
}

describe('AddWidget', () => {
	it('builds the settings form from the widget type the server serves', () => {
		mountDialog()

		cy.get('[data-cy="widgetFieldHeading"] input').should('exist')
		cy.get('[data-cy="widgetFieldTextAlign"]').should('contain.text', 'Start')
		cy.get('[data-cy="addWidgetSubmit"]').should('be.disabled')
	})

	it('hands a widget with its title, icon, description and settings to the parent', () => {
		mountDialog()

		cy.get('[data-cy="addWidgetTitle"]').type('Welcome')
		cy.get('[data-cy="addWidgetDescription"]').type('Read this first')
		cy.get('[data-cy="widgetFieldHeading"] input').type('Projects')
		cy.get('[data-cy="addWidgetSubmit"]').should('be.enabled').click()
		cy.get('@wrapper').then(wrapper => {
			expect(wrapper.emitted('submit')[0][0]).to.deep.equal({
				type: 'header',
				title: 'Welcome',
				icon: null,
				description: 'Read this first',
				settings: { heading: 'Projects', textAlign: 'left' },
				nodeRelId: null,
			})
		})
	})

	it('keeps the icon, description and settings of a widget being configured', () => {
		mountDialog({ editingWidget: { key: 'w1', id: 1, type: 'header', title: 'Hi', icon: 'star', description: 'About', settings: { heading: 'Old' }, nodeRelId: null } })

		cy.get('[data-cy="addWidgetDescription"]').should('have.value', 'About')
		cy.get('[data-cy="widgetFieldHeading"] input').should('have.value', 'Old')
		cy.get('[data-cy="iconFieldClear"]').should('exist')
		cy.get('[data-cy="addWidgetSubmit"]').click()
		cy.get('@wrapper').then(wrapper => {
			expect(wrapper.emitted('submit')[0][0]).to.deep.include({ icon: 'star', description: 'About', settings: { heading: 'Old', textAlign: 'left' } })
		})
	})

	it('asks for a table or view of the application for a data widget', () => {
		mountDialog({ editingWidget: { key: 'w2', id: 2, type: 'data', title: '', settings: {}, nodeRelId: null } })

		cy.get('[data-cy="addWidgetNode"]').should('exist')
		cy.get('[data-cy="addWidgetSubmit"]').should('be.disabled')
	})
})
