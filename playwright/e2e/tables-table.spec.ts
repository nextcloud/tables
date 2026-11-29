/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { test, expect } from '../support/fixtures'
import { createRandomUser } from '../support/api'
import { clickOnNavigationTableMenu, clickOnTableThreeDotMenu, createTable, createTextLineColumn, deleteTable, fillInValueTextLine, loadTable, openCreateRowModal } from '../support/commands'
import { login } from '../support/login'

test.describe('Manage a table', () => {

	test('Create', async ({ userPage: { page } }) => {
		await page.goto('/index.php/apps/tables')
		await expect(page.locator('.icon-loading').first()).toBeHidden()
		await page.locator('[data-cy="navigationCreateTableIcon"]').click({ force: true })

		const createModal = page.locator('.modal__content')
		await createModal.locator('input[type="text"]').clear()
		await createModal.locator('input[type="text"]').fill('to do list')
		await page.locator('.tile').filter({ hasText: 'ToDo' }).first().click({ force: true })
		await page.locator('#description-editor .tiptap.ProseMirror').waitFor({ state: 'visible' })
		await page.locator('#description-editor .tiptap.ProseMirror').click()
		await page.locator('#description-editor .tiptap.ProseMirror').fill('to Do List description')

		await page.locator('[data-cy="createTableSubmitBtn"]').scrollIntoViewIfNeeded()
		await page.locator('[data-cy="createTableSubmitBtn"]').click()

		await expect(page.getByRole('button', { name: 'Create row' })).toBeVisible()
		await expect(page.locator('h1', { hasText: 'to do list' }).first()).toBeVisible()
		await expect(page.locator('table th', { hasText: 'Task' }).first()).toBeVisible()
		await expect(page.locator('.text-editor__content p').filter({ hasText: 'to Do List description' })).toBeVisible()
	})

	test('Update description', async ({ userPage: { page } }) => {
		await page.goto('/index.php/apps/tables')
		await createTable(page, 'to do list update desc')
		await loadTable(page, 'to do list update desc')
		await expect(page.locator('.icon-loading').first()).toBeHidden()
		await clickOnNavigationTableMenu(page, 'to do list update desc', 'Table settings')

		await expect(page.locator('[data-cy="editTableModal"]')).toBeVisible()
		await page.locator('#description-editor .tiptap.ProseMirror').fill('Updated ToDo List description')
		await expect(page.locator('[data-cy="editTableSaveBtn"]')).toBeEnabled()
		await page.locator('[data-cy="editTableSaveBtn"]').click()

		await page.waitForTimeout(10)
		await expect(page.locator('.toast-success, [class*="toast_success"]').first()).toBeVisible()
		await expect(page.locator('.text-editor__content p').filter({ hasText: 'Updated ToDo List description' })).toBeVisible()
	})

	test('Delete', async ({ userPage: { page } }) => {
		await page.goto('/index.php/apps/tables')
		await createTable(page, 'New list')
		await loadTable(page, 'New list')

		await page.locator('.button-vue__text').filter({ hasText: 'Create column' }).click({ force: true })
		await page.locator('[data-cy="columnTypeFormInput"]').clear()
		await page.locator('[data-cy="columnTypeFormInput"]').fill('text line')
		await page.locator('[data-cy="TextLineForm"] input').first().fill('test')
		await page.locator('[data-cy="TextLineForm"] input').nth(1).fill('12')
		await page.locator('.modal-container button').filter({ hasText: 'Save' }).click()
		await page.waitForTimeout(10)

		await page.locator('[data-cy="createRowBtn"]').click()
		await expect(page.locator('[data-cy="createRowModal"] input').first()).toBeVisible()
		await page.locator('[data-cy="createRowModal"] input').first().clear()
		await page.locator('[data-cy="createRowModal"] input').first().fill('hello world')
		await page.locator('[data-cy="createRowSaveButton"]').click()

		await deleteTable(page, 'New list')
	})

	test('Transfer', async ({ userPage: { page }, request }) => {
		const targetUserTransfer = await createRandomUser(request)
		await page.goto('/index.php/apps/tables')
		await expect(page.locator('.icon-loading').first()).toBeHidden()
		await page.locator('[data-cy="navigationCreateTableIcon"]').click({ force: true })

		const createModal = page.locator('[data-cy="createTableModal"]')
		await createModal.locator('input[type="text"]').clear()
		await createModal.locator('input[type="text"]').fill('test table')
		await page.locator('.tile').filter({ hasText: 'ToDo' }).click({ force: true })
		await page.locator('[data-cy="createTableSubmitBtn"]').click()

		await loadTable(page, 'test table')
		await clickOnTableThreeDotMenu(page, 'Table settings')

		await expect(page.locator('[data-cy="editTableModal"]')).toBeVisible()
		await page.locator('[data-cy="editTableModal"] button').filter({ hasText: 'Change owner' }).click()
		await expect(page.locator('[data-cy="editTableModal"]')).toBeHidden()
		await expect(page.locator('[data-cy="transferTableModal"]')).toBeVisible()

		await page.locator('[data-cy="transferTableModal"] input[type="search"]').clear()
		const autocompleteResponsePromise = page.waitForResponse(r => r.url().includes('/core/autocomplete/get') && r.request().method() === 'GET')
		await page.locator('[data-cy="transferTableModal"] input[type="search"]').fill(targetUserTransfer.userId)
		const autocompleteResponse = await autocompleteResponsePromise
		expect(autocompleteResponse.ok()).toBeTruthy()

		const targetUserOption = page.locator('.vs__dropdown-menu .vs__dropdown-option').filter({ hasText: targetUserTransfer.userId }).first()
		await expect(targetUserOption).toBeVisible()
		await targetUserOption.click()

		await expect(page.locator('[data-cy="transferTableButton"]')).toBeEnabled()
		await page.locator('[data-cy="transferTableButton"]').click()

		await expect(page.locator('.toast-success, [class*="toast_success"]').first()).toBeVisible()
		await expect(page.locator('.app-navigation__list').filter({ hasText: 'test table' })).toBeHidden()

		// login as other user
		await page.context().clearCookies()
		await login(page, targetUserTransfer)
		await page.goto('/index.php/apps/tables')
		await expect(page.locator('.app-navigation__list').filter({ hasText: 'test table' })).toBeVisible()
	})

	test('Set column order in Table settings modal', async ({ userPage: { page } }) => {
		await page.goto('/index.php/apps/tables')
		await createTable(page, 'Column order test table')
		await createTextLineColumn(page, 'colFirst', '', '', true)
		await createTextLineColumn(page, 'colSecond', '', '', false)

		await clickOnTableThreeDotMenu(page, 'Table settings')

		await expect(page.locator('[data-cy="editTableModal"]')).toBeVisible()

		const columnOrderSection = page.locator('#settings-section_column-order')
		await columnOrderSection.scrollIntoViewIfNeeded()

		const columnEntries = columnOrderSection.locator('.column-entry')
		await expect(columnEntries.filter({ hasText: 'colFirst' })).toBeVisible()
		await expect(columnEntries.filter({ hasText: 'colSecond' })).toBeVisible()

		// Move colFirst down so colSecond becomes first
		const colFirstEntry = columnEntries.filter({ hasText: 'colFirst' })
		await colFirstEntry.hover()
		await colFirstEntry.getByRole('button', { name: 'Move down' }).click()

		await expect(columnEntries.nth(0)).toContainText('colSecond')
		await expect(columnEntries.nth(1)).toContainText('colFirst')

		const updateReqPromise = page.waitForResponse(
			(response) => response.url().includes('/apps/tables/api/2/tables/') && response.request().method() === 'PUT',
		)
		await page.locator('[data-cy="editTableSaveBtn"]').click()
		const updateResponse = await updateReqPromise
		expect(updateResponse.ok()).toBeTruthy()
		const body = await updateResponse.json()
		expect(body.ocs.data.columnOrder).toHaveLength(2)

		await expect(page.locator('.toast-success, [class*="toast_success"]').first()).toBeVisible()
	})

	test('Set default sort in Table settings modal', async ({ userPage: { page } }) => {
		await page.goto('/index.php/apps/tables')
		await createTable(page, 'Default sort test table')
		await createTextLineColumn(page, 'name', '', '', true)

		await openCreateRowModal(page)
		await fillInValueTextLine(page, 'name', 'alpha')
		await page.locator('[data-cy="createRowSaveButton"]').click()
		await expect(page.locator('[data-cy="createRowModal"]')).toBeHidden()

		await openCreateRowModal(page)
		await fillInValueTextLine(page, 'name', 'bravo')
		await page.locator('[data-cy="createRowSaveButton"]').click()
		await expect(page.locator('[data-cy="createRowModal"]')).toBeHidden()

		await expect(page.locator('[data-cy="customTableRow"]').first()).toContainText('alpha')

		await clickOnTableThreeDotMenu(page, 'Table settings')

		await expect(page.locator('[data-cy="editTableModal"]')).toBeVisible()

		const defaultSortSection = page.locator('#settings-section_default-sort')
		await defaultSortSection.scrollIntoViewIfNeeded()

		await defaultSortSection.getByRole('button', { name: 'Add new sorting rule' }).click()

		const sortEntry = defaultSortSection.locator('.sort-entry').first()
		await sortEntry.locator('.select-field').click()
		await page.locator('ul.vs__dropdown-menu li span[title="name"]').click()

		await expect(sortEntry.locator('.checkbox-radio-switch__input[value="ASC"]')).toBeChecked()

		await sortEntry.locator('input[value="DESC"]').click({ force: true })
		await expect(sortEntry.locator('input[value="DESC"]')).toBeChecked()

		const updateReqPromise = page.waitForResponse(
			(response) => response.url().includes('/apps/tables/api/2/tables/') && response.request().method() === 'PUT',
		)
		await page.locator('[data-cy="editTableSaveBtn"]').click()
		const updateResponse = await updateReqPromise
		expect(updateResponse.ok()).toBeTruthy()
		const body = await updateResponse.json()
		expect(body.ocs.data.sort).toHaveLength(1)
		expect(body.ocs.data.sort[0].mode).toBe('DESC')

		await expect(page.locator('.toast-success, [class*="toast_success"]').first()).toBeVisible()

		await page.reload()
		await expect(page.locator('h1').filter({ hasText: 'Default sort test table' })).toBeVisible()
		await expect(page.locator('[data-cy="customTableRow"]').first()).toContainText('bravo')
	})
})
