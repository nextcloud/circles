/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { routes } from './router.ts'

// The views are irrelevant to route resolution; keep their imports light.
vi.mock('./views/HomeView.vue', () => ({ default: { template: '<div />' } }))
vi.mock('./views/JoinInvitation.vue', () => ({ default: { template: '<div />' } }))
vi.mock('./views/PageView.vue', () => ({ default: { template: '<div />' } }))
vi.mock('./views/TeamFolderView.vue', () => ({ default: { template: '<div />' } }))
vi.mock('./views/TeamHomeView.vue', () => ({ default: { template: '<div />' } }))
vi.mock('./views/TeamLandingView.vue', () => ({ default: { template: '<div />' } }))
vi.mock('./views/TeamMembersView.vue', () => ({ default: { template: '<div />' } }))
vi.mock('./views/TeamPage.vue', () => ({ default: { template: '<router-view />' } }))

describe('team settings route', () => {
	it('redirects to the team landing with the settings query', async () => {
		const router = createRouter({ history: createMemoryHistory(), routes })

		await router.push('/team/team-1/settings')

		expect(router.currentRoute.value.name).toBe('team')
		expect(router.currentRoute.value.params.teamId).toBe('team-1')
		expect(router.currentRoute.value.query).toEqual({ settings: '1' })
	})

	it('keeps other query parameters', async () => {
		const router = createRouter({ history: createMemoryHistory(), routes })

		await router.push('/team/team-1/settings?foo=bar')

		expect(router.currentRoute.value.query).toEqual({ foo: 'bar', settings: '1' })
	})
})
