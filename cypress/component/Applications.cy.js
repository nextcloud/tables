/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { h } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { translate as t, translatePlural as n } from '@nextcloud/l10n'
import { useTablesStore } from '../../src/store/store.js'

// The page imports the app's modals, which use the global translation functions when loaded
window.t = t
window.n = n
let Applications

/**
 * @param {Array} contexts the applications in the store
 */
function mountPage(contexts) {
	const pinia = createPinia()
	setActivePinia(pinia)
	useTablesStore().contexts = contexts
	cy.mount(Applications, {
		global: {
			plugins: [pinia],
			stubs: { RouterLink: { props: ['to'], render() { return h('a', { 'data-to': this.to }, this.$slots.default?.()) } }, MainModals: true },
			mixins: [{ methods: { t, n } }],
		},
	})
}

describe('Applications', () => {
	before(() => {
		cy.wrap(import('../../src/pages/Applications.vue'), { timeout: 60000 }).then(module => { Applications = module.default })
	})

	it('lists every application by name with its pages and menu, linking to its overview', () => {
		mountPage([
			{ id: 2, name: 'Zoo', iconName: 'star', description: '', pages: { 1: {}, 2: {} }, menuItems: [] },
			{ id: 1, name: 'Archive', iconName: 'book', description: 'Old cases', pages: { 3: {} }, menuItems: [{ id: 5 }] },
		])

		cy.get('[data-cy="application-card"]').should('have.length', 2)
		cy.get('[data-cy="application-card"]').eq(0).should('contain.text', 'Archive').and('contain.text', 'Old cases')
			.and('contain.text', '1 page').and('contain.text', '1 menu item').and('have.attr', 'data-to', '/application/1/overview')
		cy.get('[data-cy="application-card"]').eq(1).should('contain.text', '2 pages').and('contain.text', '0 menu items')
	})

	it('says so when there are no applications yet', () => {
		mountPage([])

		cy.contains('No applications yet')
		cy.get('[data-cy="application-card"]').should('not.exist')
	})
})
