/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type Circle from '../team-page/models/circle.ts'

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { canCreateTeamFolder } from './useTeamActions.ts'

const loadState = vi.hoisted(() => vi.fn())
const getCurrentUser = vi.hoisted(() => vi.fn())

vi.mock('@nextcloud/initial-state', () => ({ loadState }))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser }))
vi.mock('@nextcloud/dialogs', () => ({
	showConfirmation: vi.fn(),
	showError: vi.fn(),
	showSuccess: vi.fn(),
}))
vi.mock('../store.ts', () => ({ useTeamsStore: vi.fn() }))

const OWNER_CIRCLE = { isOwner: true, isPersonal: false } as Circle
const MEMBER_CIRCLE = { isOwner: false, isPersonal: false } as Circle

/** Make the server report team folder provisioning as disabled. */
function disableProvisioning() {
	loadState.mockImplementation((app: string, key: string, fallback: unknown) => key === 'teamFolderProvisioningEnabled' ? false : fallback)
}

describe('canCreateTeamFolder', () => {
	beforeEach(() => {
		loadState.mockImplementation((app: string, key: string, fallback: unknown) => fallback)
		getCurrentUser.mockReturnValue({ uid: 'user-1', isAdmin: false })
	})

	it('allows only team owners while provisioning is enabled', () => {
		expect(canCreateTeamFolder(OWNER_CIRCLE)).toBe(true)
		expect(canCreateTeamFolder(MEMBER_CIRCLE)).toBe(false)
	})

	it('denies team owners while provisioning is disabled', () => {
		disableProvisioning()

		expect(canCreateTeamFolder(OWNER_CIRCLE)).toBe(false)
	})

	it('allows server admins even while provisioning is disabled', () => {
		disableProvisioning()
		getCurrentUser.mockReturnValue({ uid: 'admin', isAdmin: true })

		expect(canCreateTeamFolder(MEMBER_CIRCLE)).toBe(true)
	})
})
