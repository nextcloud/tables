// SPDX-License-Identifier: AGPL-3.0-or-later
import { chromium, expect } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import assert from 'node:assert/strict'

const { UPDATE_TEST_URL, UPDATE_TEST_USER, UPDATE_TEST_PASSWORD, UPDATE_TEST_CONTAINER, UPDATE_TEST_OLD_APP, UPDATE_TEST_NEW_APP } = process.env
assert.ok(UPDATE_TEST_URL && UPDATE_TEST_USER && UPDATE_TEST_PASSWORD && UPDATE_TEST_CONTAINER && UPDATE_TEST_OLD_APP && UPDATE_TEST_NEW_APP, 'Configure disposable update test instance and both unpacked app directories')
assert.match(UPDATE_TEST_CONTAINER, /^tables-update-ci-/)
const app = '/var/www/html/custom_apps/tables'
const docker = (...args) => execFileSync('docker', args, { stdio: 'pipe' }).toString()
const occ = (...args) => docker('exec', '-u', 'www-data', UPDATE_TEST_CONTAINER, 'php', '/var/www/html/occ', ...args)
function install(source) {
	if (docker('exec', UPDATE_TEST_CONTAINER, 'sh', '-c', 'test -d '+app+' && echo installed || true').trim() === 'installed') occ('app:disable', 'tables')
	docker('exec', UPDATE_TEST_CONTAINER, 'mkdir', '-p', '/var/www/html/custom_apps')
	docker('exec', UPDATE_TEST_CONTAINER, 'rm', '-rf', app)
	docker('cp', source + '/.', UPDATE_TEST_CONTAINER + ':' + app)
	docker('exec', UPDATE_TEST_CONTAINER, 'chown', '-R', 'www-data:www-data', app)
	console.log(occ('app:enable', 'tables'))
	console.log(occ('upgrade'))
	console.log(occ('status'))
	const version = docker('exec', UPDATE_TEST_CONTAINER, 'php', '-r', `echo simplexml_load_file('${app}/appinfo/info.xml')->version;`).trim()
	assert.equal(occ('config:app:get', 'tables', 'installed_version').trim(), version, 'Installed app version must match deployed code')
	docker('exec', UPDATE_TEST_CONTAINER, 'sh', '-c', 'cd ' + app + ' && sha256sum -c BUILD-ASSETS.sha256')
}
const profile = mkdtempSync(join(tmpdir(), 'tables-update-profile-'))
let browser
try {
	install(UPDATE_TEST_OLD_APP)
	browser = await chromium.launchPersistentContext(profile, { headless: true })
	const page = browser.pages()[0]
	const base = UPDATE_TEST_URL.replace(/\/$/, '')
	await page.goto(base + '/login')
	await page.locator('input[name="user"]').fill(UPDATE_TEST_USER)
	await page.locator('input[name="password"]').fill(UPDATE_TEST_PASSWORD)
	await page.locator('button[type="submit"], input[type="submit"]').first().click()
	await page.waitForURL(url => !url.pathname.endsWith('/login'))
	async function load() {
		const response = await page.goto(base + '/apps/tables')
		assert.equal(response?.status(), 200, 'Tables must be available after upgrade: ' + await page.title())
		await page.locator('[data-cy="navigationCreateTableIcon"]').waitFor()
		return await page.locator('script[src*="tables-main"]').evaluateAll(nodes => nodes.map(n => n.src))
	}
	const before = await load()
	await page.locator('[data-cy="navigationCreateTableIcon"]').click()
	await page.locator('[data-cy="createTableModal"] input[type="text"]').fill('Upgrade regression')
	await page.locator('.tile').filter({ hasText: /Custom table|Benutzerdefinierte Tabelle|Eigene Tabelle/ }).click()
	await page.locator('[data-cy="createTableModal"]').getByRole('button', { name: /Create table|Tabelle erstellen/ }).click()
	await page.getByRole('heading', { name: 'Upgrade regression' }).waitFor()
	async function openColumn(first) {
		if (first) await page.getByRole('button', { name: /Create column|Spalte erstellen/ }).click()
		else {
			await page.locator('[data-cy="customTableAction"] button').click()
			await page.locator('[data-cy="dataTableCreateColumnBtn"]').click()
		}
	}
	await openColumn(true)
	await page.locator('[data-cy="columnTypeFormInput"]').fill('Source')
	await page.locator('[data-cy="createColumnSaveBtn"]').click()
	await page.locator('[data-cy="createRowBtn"]').click()
	await page.locator('[data-cy="createRowModal"] [data-cy="Source"] input').fill('Anna')
	await page.locator('[data-cy="createRowSaveButton"]').click()
	await expect(page.locator('tbody td').filter({ hasText: /^Anna$/ })).toBeVisible()
	await openColumn(false)
	await page.locator('[data-cy="columnTypeFormInput"]').fill('Company')
	const defaultField = () => page.locator('.modal-container .create-column .row > .fix-col-4').filter({ hasText: /^(Default|Standardwert|Standard)$/ }).locator('..').locator('input')
	await defaultField().fill('Nord')
	await page.locator('[data-cy="createColumnSaveBtn"]').click()
	await openColumn(false)
	await page.locator('[data-cy="columnTypeFormInput"]').fill('Display')
	await page.locator('[data-cy="createColumnCalculatedTextSwitch"]').click()
	await page.locator('[data-cy="calculatedTextTemplate"]').fill('{Source} - {Company}')
	await page.locator('[data-cy="createColumnSaveBtn"]').click()
	await expect(page.locator('tbody td').filter({ hasText: /^Anna - Nord$/ })).toBeVisible()
	const tableUrl = page.url()
	assert.equal(before.length, 1)
	await load()
	install(UPDATE_TEST_NEW_APP)
	// CLI and Apache have separate PHP caches. Restart the server after
	// replacing app code, as in a production deployment. Keep the browser
	// context, cookies and HTTP cache untouched.
	docker('restart', UPDATE_TEST_CONTAINER)
	const statusUrl = new URL('/status.php', base).href
	let ready = false
	for (let attempt = 0; attempt < 60; attempt++) {
		try {
			const response = await fetch(statusUrl)
			const status = await response.json()
			if (response.ok && status.installed && !status.maintenance && !status.needsDbUpgrade) {
				ready = true
				break
			}
		} catch {
			// Apache is still starting.
		}
		await new Promise(resolve => setTimeout(resolve, 1000))
	}
	assert.ok(ready, 'Web server must report a completed upgrade')
	const after = await load()
	assert.equal(after.length, 1)
	assert.notEqual(after[0], before[0], 'App upgrade must change the entrypoint cache key in the same browser')
	console.log('Verified entrypoint cache key change:', { before, after })
	await page.goto(tableUrl)
	await expect(page.locator('tbody td').filter({ hasText: /^Anna - Nord$/ })).toBeVisible()
	await openColumn(false)
	await expect(page.locator('[data-cy="createColumnCalculatedTextSwitch"]')).toContainText('Berechneter Text')
	await page.locator('[data-cy="createColumnCalculatedTextSwitch"]').click()
	await expect(page.locator('.template-form')).toContainText('Textvorlage')
	// Close the localization-check dialog completely before opening the
	// column action menu. Nextcloud actions need not have button semantics.
	await page.keyboard.press('Escape')
	await page.locator('.modal-container .create-column').waitFor({ state: 'hidden' })
	await page.locator('.toast-success, [class*="toast_success"]').first().waitFor({ state: 'hidden', timeout: 20000 })
	await page.locator('table th .clickable').filter({ hasText: /^Company$/ }).click()
	const editAction = page.locator('[aria-label="Edit column"], [aria-label="Spalte bearbeiten"]')
	try {
		await editAction.waitFor({ state: 'visible' })
	} catch (error) {
		console.log('Visible action labels:', await page.locator('[aria-label]:visible').evaluateAll(nodes => nodes.map(node => node.getAttribute('aria-label'))))
		throw error
	}
	await editAction.click()
	await expect(defaultField()).toHaveValue('Nord')
	await defaultField().fill('Sued')
	await page.locator('.modal-container').getByRole('button', { name: /^(Save|Speichern)$/ }).click()
	await expect(page.locator('tbody td').filter({ hasText: /^Anna - Sued$/ })).toBeVisible()
	await expect(page.locator('tbody td').filter({ hasText: /^Anna - Nord$/ })).toHaveCount(0)
	console.log({ before, after })
} finally {
	await browser?.close()
	rmSync(profile, { recursive: true, force: true })
}
