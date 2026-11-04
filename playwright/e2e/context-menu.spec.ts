/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext, Locator, Page } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ensureNavigationOpen } from '../support/commands'
import { ocsRequest } from '../support/api'

const api = '/ocs/v2.php/apps/tables/api/2'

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
 * Submits the create application dialog and waits for the menu to be saved.
 *
 * @param page the page of the signed in user
 * @param title the title of the new application
 * @return the id of the new application
 */
async function createApplication(page: Page, title: string): Promise<number> {
	await page.locator('[data-cy="createContextTitle"]').fill(title)
	const created = page.waitForResponse(response => response.url().includes('/api/2/contexts') && response.request().method() === 'POST')
	const ordered = page.waitForResponse(response => response.url().includes('/api/2/menu/order'))
	await page.locator('[data-cy="createContextSubmitBtn"]').click()
	const contextId = (await (await created).json()).ocs.data.id
	expect((await ordered).ok()).toBe(true)
	return contextId
}

/**
 * @param request the request context of the page
 * @param user the signed in user
 * @param contextId the application
 * @return the menu as the API returns it
 */
async function menuOf(request: APIRequestContext, user: Parameters<typeof ocsRequest>[1], contextId: number) {
	return (await (await ocsRequest(request, user, { method: 'GET', url: `${api}/menu?contextId=${contextId}&format=json` })).json()).ocs.data
}

test.describe('Application menu', () => {
	test('A new application gets an item for its start page, and more can be added', async ({
		userPage: { page, user },
	}) => {
		const modal = await openCreateDialog(page)
		const rows = modal.locator('[data-cy="menuItemRow"]')
		await expect(rows.first().getByRole('combobox', { name: 'Opens' })).toBeDisabled()
		await rows.first().getByRole('textbox', { name: 'Title' }).fill('Overview')

		await modal.locator('[data-cy="menuItemAdd"]').click()
		await rows.nth(1).getByRole('textbox', { name: 'Link' }).fill('https://example.org/docs')
		await rows.nth(1).getByRole('textbox', { name: 'Description' }).fill('How we work')
		await rows.nth(1).locator('[data-cy="menuItemMoveUp"]').click()
		await expect(rows.first().getByRole('textbox', { name: 'Link' })).toHaveValue('https://example.org/docs')

		const contextId = await createApplication(page, 'test application start item')

		const menu = await menuOf(page.request, user, contextId)
		expect(menu.map((item: { title: string | null, description: string | null }) => [item.title, item.description])).toEqual([
			[null, 'How we work'],
			['Overview', null],
		])
		expect(menu[0].target).toEqual({ url: 'https://example.org/docs' })
		expect(menu[1].target.pageId).toBeGreaterThan(0)
	})

	test('The start page item can be removed in the dialog', async ({
		userPage: { page, user },
	}) => {
		const modal = await openCreateDialog(page)
		await modal.locator('[data-cy="menuItemRow"]').first().locator('[data-cy="menuItemRemove"]').click()
		await expect(modal.locator('[data-cy="menuItemRow"]')).toHaveCount(0)

		const contextId = await createApplication(page, 'test application without start item')

		expect(await menuOf(page.request, user, contextId)).toEqual([])
		await page.goto('/index.php/apps/tables/#/application/' + contextId)
		await expect(page.locator('h1').filter({ hasText: 'test application without start item' }).first()).toBeVisible()
	})

	test('The menu of an application can be edited: targets, groups, and resources that leave', async ({
		userPage: { page, user },
	}) => {
		const table = (await (await ocsRequest(page.request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: 'menu edit table' } })).json()).id
		const created = await ocsRequest(page.request, user, {
			method: 'POST',
			url: `${api}/contexts?format=json`,
			data: { name: 'menu edit app', iconName: 'star', description: '', nodes: [{ id: table, type: 0, permissions: 1 }] },
		})
		const contextId = (await created.json()).ocs.data.id
		await ocsRequest(page.request, user, { method: 'POST', url: `${api}/contexts/${contextId}/pages?format=json`, data: { title: 'Board' } })

		await page.goto('/index.php/apps/tables/#/application/' + contextId)
		await expect(page.locator('h1').filter({ hasText: 'menu edit app' }).first()).toBeVisible({ timeout: 30000 })

		const openDialog = async () => {
			await ensureNavigationOpen(page)
			const navItem = page.locator('[data-cy="navigationContextItem"]').filter({ hasText: 'menu edit app' }).first()
			await navItem.hover()
			await navItem.getByRole('button', { name: /Actions|Open menu/i }).first().click({ force: true })
			await page.locator('[data-cy="navigationContextEditBtn"]').click()
			return page.locator('[data-cy="editContextModal"]').first()
		}
		const save = async (modal: Locator) => {
			const ordered = page.waitForResponse(response => response.url().includes('/api/2/menu/order'))
			await modal.locator('[data-cy="editContextSubmitBtn"]').click()
			expect((await ordered).ok()).toBe(true)
		}
		const chooseTarget = async (row: Locator, option: string) => {
			await row.locator('[data-cy="menuItemTarget"] input').click()
			await page.locator('.vs__dropdown-menu li').filter({ hasText: option }).click()
		}

		// A group holding a page, and a table next to it
		let modal = await openDialog()
		const rows = modal.locator('[data-cy="menuItemRow"]')
		await expect(rows).toHaveCount(1)
		await modal.locator('[data-cy="menuItemAdd"]').click()
		await chooseTarget(rows.nth(1), 'Group of entries')
		await rows.nth(1).getByRole('textbox', { name: 'Title' }).fill('Work')
		await modal.locator('[data-cy="menuItemAdd"]').click()
		await chooseTarget(rows.nth(2), 'Board (page)')
		await rows.nth(2).locator('[data-cy="menuItemIndent"]').click()
		await modal.locator('[data-cy="menuItemAdd"]').click()
		await chooseTarget(rows.nth(3), 'menu edit table (table)')
		await save(modal)

		const menu = await menuOf(page.request, user, contextId)
		expect(menu.map((item: { displayTitle: string, parentId: number | null }) => [item.displayTitle, item.parentId])).toEqual([
			['menu edit app', null],
			['Work', null],
			['Board', menu[1].id],
			['menu edit table', null],
		])

		// A table that leaves the application takes its item along
		modal = await openDialog()
		await expect(rows).toHaveCount(4)
		await modal.locator('[data-cy="contextResourceList"] button').filter({ hasText: 'Delete' }).click({ force: true })
		await save(modal)
		expect((await menuOf(page.request, user, contextId)).map((item: { displayTitle: string }) => item.displayTitle)).toEqual(['menu edit app', 'Work', 'Board'])
	})
})
