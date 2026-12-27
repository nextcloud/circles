/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect } from '@playwright/test'
import { randomUUID } from 'node:crypto'
import { userTest as test } from '../support/fixtures.ts'

const CIRCLES_API = '/ocs/v2.php/apps/circles/circles'
const OCS_HEADERS = { 'OCS-APIRequest': 'true', Accept: 'application/json' }

test.describe('Team settings deep link', () => {
	test('opens the settings dialog from its URL', async ({ page }) => {
		// The fixture user owns the team, so may open its settings.
		const name = `Settings ${randomUUID()}`
		const created = await page.request.post(CIRCLES_API, {
			headers: OCS_HEADERS,
			data: { name, createTeamFolder: false },
		})
		expect(created.ok()).toBeTruthy()
		const teamId = (await created.json()).ocs.data.id as string

		try {
			await page.goto(`apps/circles/teams/team/${teamId}/settings`)

			const dialog = page.getByRole('dialog', { name: 'Team settings' })
			await expect(dialog).toBeVisible()
			await expect(page).toHaveURL(/[?&]settings=1/)

			// Closing the dialog leaves the user on the team's first tab.
			await page.keyboard.press('Escape')
			await expect(dialog).toBeHidden()
			await expect(page).not.toHaveURL(/settings/)
			await expect(page).toHaveURL(new RegExp(`/team/${teamId}/`))
		} finally {
			await page.request.delete(`${CIRCLES_API}/${encodeURIComponent(teamId)}`, { headers: OCS_HEADERS })
		}
	})
})
