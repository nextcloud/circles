/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { TeamResources } from '../resourcesStore.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import TeamLandingView from './TeamLandingView.vue'

const settled: Partial<TeamResources> = {
	pages: [],
	tabOrder: ['home'],
	orderChecked: true,
	pagesChecked: true,
}

vi.mock('../resourcesStore.ts', () => ({
	useTeamResourcesStore: () => ({ forTeam: () => settled }),
}))

const stub = { template: '<div />' }

describe('TeamLandingView', () => {
	it('forwards to the first tab and keeps the query', async () => {
		const router = createRouter({
			history: createMemoryHistory(),
			routes: [
				{ name: 'team', path: '/team/:teamId', component: TeamLandingView, props: true },
				{ name: 'team-home', path: '/team/:teamId/home', component: stub },
				{ name: 'team-folder', path: '/team/:teamId/folder', component: stub },
			],
		})
		await router.push('/team/team-1?settings=1')

		mount({ template: '<router-view />' }, {
			global: {
				plugins: [router],
				stubs: { NcLoadingIcon: true },
			},
		})
		await flushPromises()

		expect(router.currentRoute.value.name).toBe('team-home')
		expect(router.currentRoute.value.params.teamId).toBe('team-1')
		expect(router.currentRoute.value.query).toEqual({ settings: '1' })
	})
})
