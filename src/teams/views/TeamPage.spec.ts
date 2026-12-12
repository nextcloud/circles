/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { expect, it, vi } from 'vitest'
import TeamPage from './TeamPage.vue'
import { fetchTeamResources, getTeamAppNavigations } from '../api.ts'
import { useTeamResourcesStore } from '../resourcesStore.ts'
import { useTeamAppsStore } from '../teamAppIntegrations/teamAppsStore.ts'

vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn() }))
vi.mock('vuex', () => ({ useStore: () => ({ getters: { getCircle: () => ({ isMember: true }) }, dispatch: vi.fn() }) }))
const router = vi.hoisted(() => ({
	currentRoute: { value: { name: 'team-app', params: { teamId: 'team', providerId: 'deck', entryId: '7' } } },
	replace: vi.fn(),
	push: vi.fn(),
}))
vi.mock('vue-router', () => ({ useRouter: () => router }))
vi.mock('../team-page/services/circles.ts', () => ({ joinCircle: vi.fn() }))
vi.mock('../api.ts', () => ({
	getTeamFolder: vi.fn(async () => null),
	fetchTeamResources: vi.fn(),
	getTeamAppNavigations: vi.fn(),
}))

function mountTeamPage() {
	vi.mocked(getTeamAppNavigations).mockResolvedValueOnce({
		entries: [{ id: 'deck-7', providerId: 'deck', entryId: '7' }],
		providers: { deck: { entries: [{ id: '7', label: 'Board', url: '/board', provider: { id: 'deck', name: 'Deck' } }], canAddResource: false } },
		providerInfo: [{ id: 'deck', name: 'Deck' }],
		errors: [],
	})
	const pinia = createPinia()
	const wrapper = shallowMount(TeamPage, {
		props: { teamId: 'team' },
		global: { plugins: [pinia], mocks: { $route: { path: '/team/team/app/deck/7' } }, stubs: { RouterView: true } },
	})
	return { wrapper, apps: useTeamAppsStore(pinia), resources: useTeamResourcesStore(pinia) }
}

it('loads app navigation while shared resources are pending and keeps it available if they fail', async () => {
	let failResources!: (error: Error) => void
	vi.mocked(fetchTeamResources).mockImplementationOnce(() => new Promise((resolve, reject) => {
		failResources = reject
	}))
	const { wrapper, apps, resources } = mountTeamPage()
	await flushPromises()
	expect(apps.entries('team').map(({ id }) => id)).toEqual(['deck-7'])

	failResources(new Error('offline'))
	await flushPromises()
	expect(resources.forTeam('team').resourcesError).toBe(true)
	expect(apps.errors('team')).toEqual([])
	expect(getTeamAppNavigations).toHaveBeenCalledOnce()
	wrapper.unmount()
})

it('stays on the current app route when its entry disappears on refresh', async () => {
	vi.mocked(fetchTeamResources).mockResolvedValue([])
	const { wrapper, apps } = mountTeamPage()
	await flushPromises()
	expect(apps.entries('team').map(({ id }) => id)).toEqual(['deck-7'])

	vi.mocked(getTeamAppNavigations).mockResolvedValueOnce({
		entries: [],
		providers: { deck: { entries: [], canAddResource: false } },
		providerInfo: [{ id: 'deck', name: 'Deck' }],
		errors: [],
	})
	await apps.refresh('team')
	expect(apps.entries('team')).toEqual([])
	expect(router.replace).not.toHaveBeenCalled()
	expect(router.push).not.toHaveBeenCalled()
	wrapper.unmount()
})
