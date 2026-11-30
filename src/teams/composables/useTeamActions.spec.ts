/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type Circle from '../team-page/models/circle.ts'

import { beforeEach, describe, expect, it, vi } from 'vitest'

const getCurrentUser = vi.hoisted(() => vi.fn())

vi.mock('@nextcloud/auth', () => ({ getCurrentUser }))
vi.mock('@nextcloud/dialogs', () => ({ showConfirmation: vi.fn(), showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../store.ts', () => ({ useTeamsStore: vi.fn() }))
vi.mock('../../logger.ts', () => ({ logger: { error: vi.fn() } }))

const { canCreateTeamCalendar } = await import('./useTeamActions.ts')

/**
 * @param props - The circle flags under test
 */
function circle(props: { isOwner: boolean, isPersonal: boolean }): Circle {
	return props as unknown as Circle
}

describe('canCreateTeamCalendar', () => {
	beforeEach(() => {
		getCurrentUser.mockReturnValue({ isAdmin: false })
	})

	it('allows the owner of a regular team', () => {
		expect(canCreateTeamCalendar(circle({ isOwner: true, isPersonal: false }))).toBe(true)
	})

	it('denies other members', () => {
		expect(canCreateTeamCalendar(circle({ isOwner: false, isPersonal: false }))).toBe(false)
	})

	it('denies personal teams', () => {
		expect(canCreateTeamCalendar(circle({ isOwner: true, isPersonal: true }))).toBe(false)
	})

	it('allows server admins', () => {
		getCurrentUser.mockReturnValue({ isAdmin: true })

		expect(canCreateTeamCalendar(circle({ isOwner: false, isPersonal: false }))).toBe(true)
	})

	it('denies while the team is loading', () => {
		expect(canCreateTeamCalendar(undefined)).toBe(false)
	})
})
