/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Locator, Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ensureNavigationOpen } from '../support/commands'
import { ocsRequest } from '../support/api'

type MenuItem = { label: string, targetType: string, targetId: number | null, technicalName: string }

/**
 * Opens the create application dialog.
 *
 * @param page the page of the signed in user
 * @return the dialog
 */
async function openCreateDialog(page: Page): Promise<Locator> {
	await page.goto('/index.php/apps/tables')
	await ensureNavigationOpen(page)
	await page.getByRole('button', { name: /^Create application$/ }).first().click()
	const modal = page.locator('[data-cy="createContextModal"]')
	await expect(modal).toBeVisible()
	return modal
}

/**
 * Submits the create application dialog.
 *
 * @param page the page of the signed in user
 * @param title the title of the new application
 * @return the created application as the API returns it
 */
async function createApplication(page: Page, title: string) {
	await page.locator('[data-cy="createContextTitle"]').fill(title)
	const created = page.waitForResponse(response => response.url().includes('/api/2/contexts') && response.request().method() === 'POST')
	await page.locator('[data-cy="createContextSubmitBtn"]').click()
	const context = (await (await created).json()).ocs.data
	const startPageId = Number(Object.keys(context.pages).find(id => (context.pages[id].pageType ?? context.pages[id].page_type) === 'startpage'))
	const menu = context.menuItems.map((item: MenuItem) => [item.label, item.targetType, item.targetId, item.technicalName])
	return { context, startPageId, menu }
}

test.describe('Application menu', () => {
	test('A new application gets a dashboard item that opens its start page', async ({
		userPage: { page },
	}) => {
		const contextTitle = 'test application dashboard'
		const modal = await openCreateDialog(page)

		// The dashboard item comes first; it opens the start page and can be renamed and moved
		const rows = modal.locator('[data-cy="menuItemRow"]')
		const firstRow = rows.first()
		await expect(firstRow.getByRole('textbox', { name: 'Label' })).toHaveValue('Dashboard')
		await expect(firstRow.getByRole('combobox', { name: 'Opens' })).toBeDisabled()
		await expect(firstRow.locator('[data-cy="menuItemRemove"]')).toBeVisible()
		await firstRow.getByRole('textbox', { name: 'Label' }).fill('Overview')

		await modal.locator('[data-cy="menuItemAdd"]').click()
		const secondRow = rows.nth(1)
		await secondRow.getByRole('textbox', { name: 'Label' }).fill('Docs')
		await secondRow.getByRole('textbox', { name: 'Link' }).fill('https://example.org/docs')
		await secondRow.getByRole('textbox', { name: 'Description' }).fill('How we work')
		await secondRow.locator('[data-cy="menuItemMoveUp"]').click()
		await expect(rows.first().getByRole('textbox', { name: 'Label' })).toHaveValue('Docs')

		const { context, startPageId, menu } = await createApplication(page, contextTitle)
		expect(menu).toEqual([
			['Docs', 'url', null, expect.stringMatching(/^item_\d+$/)],
			['Overview', 'page', startPageId, 'dashboard'],
		])
		expect(context.menuItems[0].description).toBe('How we work')
		expect(context.menuItems[1].broken).toBe(false)

		// The dashboard item opens the start page of the application
		await page.goto('/index.php/apps/tables/#/application/' + context.id)
		await expect(page.locator('h1').filter({ hasText: contextTitle }).first()).toBeVisible()
	})

	test('The dashboard item can be removed in the dialog', async ({
		userPage: { page },
	}) => {
		const modal = await openCreateDialog(page)
		const rows = modal.locator('[data-cy="menuItemRow"]')
		await expect(rows).toHaveCount(1)
		await rows.first().locator('[data-cy="menuItemRemove"]').click()
		await expect(rows).toHaveCount(0)

		// The menu is stored as submitted, and the application still has its start page
		const contextTitle = 'test application without dashboard'
		const { context, startPageId, menu } = await createApplication(page, contextTitle)
		expect(menu).toEqual([])
		expect(startPageId).toBeGreaterThan(0)

		await page.goto('/index.php/apps/tables/#/application/' + context.id)
		await expect(page.locator('h1').filter({ hasText: contextTitle }).first()).toBeVisible()
	})

	test('The menu of an application can be edited: pages, nesting and broken items', async ({
		userPage: { page, user },
	}) => {
		const api = '/ocs/v2.php/apps/tables/api/2'
		const table = (await (await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'menu edit table' } })).json()).id
		const view = (await (await ocsRequest(page.request, user, { method: 'POST', url: `/index.php/apps/tables/api/1/tables/${table}/views`, data: { title: 'menu edit view' } })).json()).id
		const created = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${api}/contexts?format=json`,
			data: {
				name: 'menu edit app',
				iconName: 'star',
				description: '',
				nodes: [{ id: table, type: 0, permissions: 1 }],
				menuItems: [
					{ label: 'Tasks', targetType: 'table', targetId: table },
					{ label: 'Open view', targetType: 'view', targetId: view },
				],
			},
		})
		const contextId = (await created.json()).ocs.data.id
		await ocsRequest(page.request, user, { method: 'POST', url: `${api}/contexts/${contextId}/pages?format=json`, data: { title: 'Board' } })
		await ocsRequest(page.request, user, { method: 'DELETE', url: `/index.php/apps/tables/api/1/views/${view}` })

		await page.goto('/index.php/apps/tables/#/application/' + contextId)
		await expect(page.locator('h1').filter({ hasText: 'menu edit app' }).first()).toBeVisible({ timeout: 30000 })
		await ensureNavigationOpen(page)
		const navItem = page.locator('[data-cy="navigationContextItem"]').filter({ hasText: 'menu edit app' }).first()
		await navItem.hover()
		await navItem.getByRole('button', { name: /Actions|Open menu/i }).first().click({ force: true })
		await page.locator('[data-cy="navigationContextEditBtn"]').click()

		const modal = page.locator('[data-cy="editContextModal"]').first()
		const rows = modal.locator('[data-cy="menuItemRow"]')
		await expect(rows).toHaveCount(2)
		await expect(rows.nth(1).locator('[data-cy="menuItemBroken"]')).toBeVisible()

		// Point the broken item at the new page, and put it under the first item
		await rows.nth(1).locator('[data-cy="menuItemTarget"] input').click()
		await page.locator('.vs__dropdown-menu li').filter({ hasText: 'Board (page)' }).click()
		await expect(rows.nth(1).locator('[data-cy="menuItemBroken"]')).toHaveCount(0)
		await rows.nth(1).locator('[data-cy="menuItemIndent"]').click()

		const saved = page.waitForResponse(r => r.url().includes(`/api/2/contexts/${contextId}`) && r.request().method() === 'PUT')
		await modal.locator('[data-cy="editContextSubmitBtn"]').click()
		const menu = (await (await saved).json()).ocs.data.menuItems
		expect(menu.map((item: MenuItem & { parentId: number | null }) => [item.label, item.targetType, item.parentId === null])).toEqual([
			['Tasks', 'table', true],
			['Open view', 'page', false],
		])
		expect(menu[1].broken).toBe(false)
		expect(menu[1].parentId).toBe(menu[0].id)
	})
})
