/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

test.use({ viewport: { width: 1600, height: 1000 } })

const API = '/ocs/v2.php/apps/tables/api/2'

async function createEmptyApplication(request: APIRequestContext, user: TestUser, name: string, data: object = {}) {
	const response = await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts?format=json`, data: { name, iconName: 'star', ...data } })
	return (await response.json()).ocs.data.id
}

test.describe('Application overview', () => {
	test('The overview lists the pages; a page added there gets a menu entry and opens in edit mode', async ({ userPage: { page, user } }) => {
		const contextId = await createEmptyApplication(page.request, user, 'overview application')

		await page.goto(`/index.php/apps/tables/#/application/${contextId}`)
		await page.locator('[data-cy="context-overview-link"]').click()
		await expect(page).toHaveURL(new RegExp(`/application/${contextId}/overview$`))

		const cards = page.locator('[data-cy="page-card"]')
		await expect(cards).toHaveCount(1)
		await expect(cards.first()).toContainText('Start page')
		// The header the start page starts with
		await expect(cards.first()).toContainText('1 widget')

		await page.locator('[data-cy="context-add-page"]').getByRole('button').first().click()
		await page.getByRole('menuitem', { name: 'Page with widgets' }).click()
		const form = page.getByRole('dialog', { name: 'Add page' })
		await form.getByRole('textbox', { name: 'Title' }).fill('Intake home')
		await form.getByRole('textbox', { name: 'Description' }).fill('Where new requests come in')
		await page.locator('[data-cy="contextPageSubmit"]').click()

		await expect(page).toHaveURL(/\/application\/\d+\/page\/\d+\?edit=1$/)
		await expect(page.locator('[data-cy="gridPageTitle"]')).toContainText('Intake home')
		await expect(page.locator('[data-cy="gridPageSave"]')).toBeVisible()

		await page.locator('[data-cy="gridPageCancel"]').click()
		await page.locator('[data-cy="context-overview-link"]').click()
		await expect(cards.filter({ hasText: 'Intake home' })).toContainText('Page with widgets')
		await expect(page.locator('[data-cy="context-menu-preview-item"]').filter({ hasText: 'Intake home' })).toBeVisible()

		const menu = (await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data.menuItems
		expect(menu.map((item: { label: string, targetType: string }) => [item.label, item.targetType])).toEqual([['Dashboard', 'page'], ['Intake home', 'page']])
	})

	test('A menu entry is reordered with its buttons, sits under another one and keeps its place after a reload', async ({ userPage: { page, user } }) => {
		const contextId = await createEmptyApplication(page.request, user, 'nested menu application')
		await page.goto(`/index.php/apps/tables/#/application/${contextId}/overview`)

		await page.locator('[data-cy="context-menu-edit"]').click()
		for (const [label, url] of [['Handbook', 'https://docs.nextcloud.com'], ['Forum', 'https://help.nextcloud.com']]) {
			await page.locator('[data-cy="menuItemAdd"]').click()
			const row = page.locator('[data-cy="menuItemRow"]').last()
			await row.getByRole('textbox', { name: 'Label' }).fill(label)
			await row.getByRole('textbox', { name: 'Link' }).fill(url)
		}

		// Without a pointer: move Forum above Handbook, then put Handbook under it
		const rows = page.locator('[data-cy="menuItemRow"]')
		await rows.nth(2).locator('[data-cy="menuItemMoveUp"]').click()
		await expect(rows.nth(1).getByRole('textbox', { name: 'Label' })).toHaveValue('Forum')
		await rows.nth(2).locator('[data-cy="menuItemIndent"]').click()
		await expect(rows.nth(2).locator('[data-cy="menuItemOutdent"]')).toBeVisible()

		const saveResponse = page.waitForResponse(response => response.url().includes('/apps/tables/api/2/contexts/') && response.request().method() === 'PUT')
		await page.locator('[data-cy="context-menu-save"]').click()
		expect((await saveResponse).status()).toBe(200)

		await page.reload()
		const items = page.locator('[data-cy="context-menu-preview-item"]')
		await expect(items).toHaveCount(3)
		await expect(items.nth(0)).toContainText('Dashboard')
		await expect(items.nth(1)).toContainText('Forum')
		await expect(items.nth(2)).toContainText('2.1')
		await expect(items.nth(2)).toContainText('Handbook')
	})

	test('The overview lists the tables the application uses, its members and its counts', async ({ userPage: { page, user } }) => {
		const requests = await (await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'Requests' } })).json()
		const invoices = await (await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'Invoices' } })).json()
		const contextId = await createEmptyApplication(page.request, user, 'used tables application', {
			nodes: [{ id: invoices.id, type: 0, permissions: 1 }],
			menuItems: [
				{ label: 'All requests', targetType: 'table', targetId: requests.id },
				{ label: 'Docs', targetType: 'url', url: 'https://docs.nextcloud.com' },
			],
		})
		const context = (await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })).json()).ocs.data
		const nodeRelId = Number(Object.values(context.nodes).find((node: { node_id: number }) => Number(node.node_id) === invoices.id).id)
		const billingPageId = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Billing' } })).json()).ocs.data.id
		await ocsRequest(page.request, user, {
			method: 'PATCH',
			url: `${API}/contexts/${contextId}/pages/${billingPageId}?format=json`,
			data: { widgets: [{ type: 'data', gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 5, source: { nodeRelId } }] },
		})

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/overview`)

		const stats = page.locator('[data-cy="context-stats"]')
		await expect(stats).toContainText('2 pages')
		await expect(stats).toContainText('2 tables')
		await expect(stats).toContainText('1 member')
		await expect(page.locator('[data-cy="context-table-row"]').filter({ hasText: 'Requests' })).toContainText('All requests')
		await expect(page.locator('[data-cy="context-table-row"]').filter({ hasText: 'Invoices' })).toContainText('Billing')
		await expect(page.locator('[data-cy="context-members-list"]')).toContainText('Owner')
	})

	test('An application with many pages gets a filter for them', async ({ userPage: { page, user } }) => {
		const contextId = await createEmptyApplication(page.request, user, 'many pages application')
		for (const title of ['Intake', 'Planning', 'Reports', 'Archive', 'Invoices', 'Contacts', 'Settings']) {
			await ocsRequest(page.request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title } })
		}

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/overview`)
		await expect(page.locator('[data-cy="page-card"]')).toHaveCount(8)
		await page.getByRole('textbox', { name: 'Filter pages' }).fill('voic')

		await expect(page.locator('[data-cy="page-card"]')).toHaveCount(1)
		await expect(page.locator('[data-cy="page-card"]')).toContainText('Invoices')
	})
})
