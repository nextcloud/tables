/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import { createContext, ensureNavigationOpen } from '../support/commands'

test.describe('Applications list', () => {
	test('All applications are listed on one page that opens each of them', async ({ userPage: { page } }) => {
		await page.goto('/index.php/apps/tables')
		await createContext(page, 'listed application')

		// Opening the new application collapses the Tables navigation
		await ensureNavigationOpen(page)
		await page.locator('[data-cy="navigationAllApplications"] a').first().click()
		await expect(page).toHaveURL(/#\/applications$/)
		const card = page.locator('[data-cy="application-card"]').filter({ hasText: 'listed application' })
		await expect(card).toBeVisible()
		await expect(card).toContainText('1 page')
		await expect(card).toContainText('1 menu item')
		await card.click()

		await expect(page).toHaveURL(/\/application\/\d+\/overview$/)
		await expect(page.locator('[data-cy="context-title"]')).toContainText('listed application')
	})

	test('An application can be created from the list', async ({ userPage: { page } }) => {
		await page.goto('/index.php/apps/tables/#/applications')
		await page.locator('[data-cy="applications-create"]').click()
		await expect(page.locator('[data-cy="createContextModal"]')).toBeVisible()
	})
})
