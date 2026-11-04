/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { APIRequestContext } from '@playwright/test'
import { test, expect } from '../support/fixtures'
import { ocsRequest, type TestUser } from '../support/api'

test.use({ viewport: { width: 1600, height: 1000 } })

const API = '/ocs/v2.php/apps/tables/api/2'

/**
 * Creates an application with a table, which its start page shows below a header, a grid page with a header,
 * and a menu that opens the start page, the grid page, the table and an external link, through the API.
 *
 * @param request the request context of the test user
 * @param user the test user
 * @param name name of the application
 */
async function createApplicationWithMenu(request: APIRequestContext, user: TestUser, name: string) {
	const tableResponse = await ocsRequest(request, user, { method: 'POST', url: '/index.php/apps/tables/api/1/tables', data: { title: name + ' cases' } })
	const tableId = (await tableResponse.json()).id
	const contextResponse = await ocsRequest(request, user, {
		method: 'POST',
		url: `${API}/contexts?format=json`,
		data: { name, iconName: 'star', nodes: [{ id: tableId, type: 0, permissions: 1 }] },
	})
	const contextId = (await contextResponse.json()).ocs.data.id
	const details = await ocsRequest(request, user, { method: 'GET', url: `${API}/contexts/${contextId}?format=json` })
	const nodeRelId = Number(Object.keys((await details.json()).ocs.data.nodes)[0])
	const pageResponse = await ocsRequest(request, user, { method: 'POST', url: `${API}/contexts/${contextId}/pages?format=json`, data: { title: 'Front page' } })
	const frontPageId = (await pageResponse.json()).ocs.data.id
	await ocsRequest(request, user, {
		method: 'PATCH',
		url: `${API}/contexts/${contextId}/pages/${frontPageId}?format=json`,
		data: { widgets: [{ type: 'header', settings: { heading: 'Welcome on the front page' }, gridX: 0, gridY: 0, gridWidth: 12, gridHeight: 2 }] },
	})
	const addItem = async (data: object) => (await (await ocsRequest(request, user, { method: 'POST', url: `${API}/menu?format=json`, data: { contextId, ...data } })).json()).ocs.data.id
	const frontPageItem = await addItem({ target: { pageId: frontPageId } })
	await addItem({ title: 'Cases', target: { nodeRelId } })
	await addItem({ title: 'Handbook', target: { url: 'https://docs.nextcloud.com' } })
	return { contextId, frontPageId, frontPageItem, tableTitle: name + ' cases' }
}

test.describe('Applications', () => {
	test('An application opened on its own shows its menu and opens what each item points at', async ({ userPage: { page, user } }) => {
		const { contextId, tableTitle } = await createApplicationWithMenu(page.request, user, 'standalone application')

		await page.goto(`/index.php/apps/tables/app/${contextId}`)

		await expect(page.locator('[data-cy="application-nav-header"]')).toContainText('standalone application')
		const items = page.locator('[data-cy="application-nav-item"]')
		await expect(items).toHaveCount(4)
		// The first menu item is the start page: the start page with its widgets and the application's table
		await expect(page).toHaveURL(/\/menu\/\d+$/)
		await expect(page.locator('.header-widget')).toContainText('standalone application', { timeout: 30000 })
		await expect(page.locator('[data-cy="gridWidget"]').getByRole('heading', { name: tableTitle })).toBeVisible({ timeout: 30000 })
		// The page bar is for designing inside Tables; opened on its own, the menu is the navigation
		await expect(page.locator('[data-cy="contextPageBar"]')).toHaveCount(0)
		await expect(page.locator('[data-cy="navigationCreateTableIcon"]')).toHaveCount(0)
		await expect(page.locator('[data-cy="application-nav-overview"]')).toHaveCount(0)
		// Pages are designed inside Tables; the application on its own only shows them
		await expect(page.locator('[data-cy="gridPageEdit"]')).toHaveCount(0)

		await items.filter({ hasText: 'Front page' }).getByRole('link').click()
		await expect(page).toHaveURL(/\/menu\/\d+$/)
		await expect(page.getByText('Welcome on the front page')).toBeVisible()
		await expect(page.locator('[data-cy="gridWidget"]').getByRole('heading', { name: tableTitle })).toHaveCount(0)

		await items.filter({ hasText: 'Cases' }).getByRole('link').click()
		await expect(page).toHaveURL(/\/menu\/\d+$/)
		await expect(page.locator('h1', { hasText: tableTitle })).toBeVisible()

		await expect(items.filter({ hasText: 'Handbook' }).getByRole('link')).toHaveAttribute('href', 'https://docs.nextcloud.com')
	})

	test('Inside Tables a menu item opens below a breadcrumb back to the application', async ({ userPage: { page, user } }) => {
		const { contextId, frontPageItem } = await createApplicationWithMenu(page.request, user, 'breadcrumb application')

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/menu/${frontPageItem}`)

		const breadcrumb = page.locator('[data-cy="context-breadcrumb"]')
		await expect(breadcrumb).toContainText('breadcrumb application')
		await expect(breadcrumb).toContainText('Front page')
		await expect(page.getByText('Welcome on the front page')).toBeVisible()
		await expect(page.locator('[data-cy="context-open-application"]')).toHaveAttribute('href', new RegExp(`/apps/tables/app/${contextId}$`))

		await page.locator('[data-cy="context-menu-overview"]').click()
		await expect(page).toHaveURL(new RegExp(`/application/${contextId}$`))
		await expect(page.locator('[data-cy="contextPageLink"]', { hasText: 'Front page' })).toBeVisible()
	})

	test('A menu item goes with its page, and its route then points at nothing', async ({ userPage: { page, user } }) => {
		const { contextId, frontPageId, frontPageItem } = await createApplicationWithMenu(page.request, user, 'removed item application')
		await ocsRequest(page.request, user, { method: 'DELETE', url: `${API}/contexts/${contextId}/pages/${frontPageId}?format=json` })

		await page.goto(`/index.php/apps/tables/app/${contextId}`)
		await expect(page.locator('[data-cy="application-nav-item"]')).toHaveCount(3)
		await expect(page.locator('[data-cy="application-nav-item"]').filter({ hasText: 'Front page' })).toHaveCount(0)

		await page.goto(`/index.php/apps/tables/#/application/${contextId}/menu/${frontPageItem}`)
		await expect(page.locator('[data-cy="context-menu-target-missing"]')).toBeVisible()
	})

	test('A group holds its items in the navigation', async ({ userPage: { page, user } }) => {
		const { contextId } = await createApplicationWithMenu(page.request, user, 'group application')
		const menu = (await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/menu?contextId=${contextId}&format=json` })).json()).ocs.data
		const group = (await (await ocsRequest(page.request, user, { method: 'POST', url: `${API}/menu?format=json`, data: { contextId, title: 'More' } })).json()).ocs.data
		const links = menu.filter((item: { target: { url?: string } }) => item.target.url)
		const order = [
			...menu.filter((item: { target: { url?: string } }) => !item.target.url).map((item: { id: number }) => ({ id: item.id, parentId: null })),
			{ id: group.id, parentId: null },
			...links.map((item: { id: number }) => ({ id: item.id, parentId: group.id })),
		]
		await ocsRequest(page.request, user, { method: 'PUT', url: `${API}/menu/order?format=json`, data: { contextId, items: order } })

		await page.goto(`/index.php/apps/tables/app/${contextId}`)

		const groupItem = page.locator('[data-cy="application-nav-item"]').filter({ hasText: 'More' })
		await expect(groupItem.locator('[data-cy="application-nav-item"]').filter({ hasText: 'Handbook' }).getByRole('link')).toHaveAttribute('href', 'https://docs.nextcloud.com')
	})

	test('An application whose menu does not open its start page keeps it in the navigation', async ({ userPage: { page, user } }) => {
		const { contextId, tableTitle } = await createApplicationWithMenu(page.request, user, 'no start item application')
		const menu = (await (await ocsRequest(page.request, user, { method: 'GET', url: `${API}/menu?contextId=${contextId}&format=json` })).json()).ocs.data
		for (const item of menu.filter((entry: { target: { url?: string } }) => !entry.target.url)) {
			await ocsRequest(page.request, user, { method: 'DELETE', url: `${API}/menu/${item.id}?format=json` })
		}

		await page.goto(`/index.php/apps/tables/app/${contextId}`)

		await expect(page.locator('[data-cy="application-nav-overview"]')).toContainText('no start item application')
		await expect(page.locator('[data-cy="gridWidget"]').getByRole('heading', { name: tableTitle })).toBeVisible({ timeout: 30000 })
	})
})
