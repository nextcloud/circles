/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type * as L10n from '@nextcloud/l10n'

import { enableAutoUnmount, flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import TeamOverviewView from './TeamOverviewView.vue'
import { fetchTeamDashboardLayout, saveTeamDashboardLayout } from '../api.ts'
import { useTeamResourcesStore } from '../resourcesStore.ts'

const replace = vi.hoisted(() => vi.fn())
const mountTeamDashboard = vi.fn<NonNullable<Window['OCA']['TeamDashboard']>['mount']>()
const unmountDashboard = vi.fn()
enableAutoUnmount(afterEach)
vi.mock('vue-router', () => ({ useRouter: () => ({ replace }) }))
vi.mock('@nextcloud/l10n', async (importOriginal) => ({ ...await importOriginal<typeof L10n>(), t: (_app: string, text: string) => text }))
vi.mock('../api.ts', () => ({
	fetchTeamDashboardLayout: vi.fn(),
	saveTeamDashboardLayout: vi.fn(),
}))

const layout = { widgetIds: null, canEdit: true, available: true }

function render() {
	const pinia = createPinia()
	setActivePinia(pinia)
	const store = useTeamResourcesStore()
	Object.assign(store.slot('team-a'), { pagesChecked: true, orderChecked: true })
	const wrapper = shallowMount(TeamOverviewView, {
		props: { teamId: 'team-a' },
		global: {
			plugins: [pinia],
			stubs: { NcEmptyContent: { props: ['name'], template: '<div>{{ name }}</div>' } },
		},
	})
	return { wrapper, store }
}

describe('TeamOverviewView', () => {
	beforeEach(() => {
		vi.resetAllMocks()
		mountTeamDashboard.mockReturnValue(unmountDashboard)
		vi.stubGlobal('OCA', { ...window.OCA, TeamDashboard: { mount: mountTeamDashboard } })
		vi.mocked(fetchTeamDashboardLayout).mockResolvedValue(layout)
	})

	afterEach(() => vi.unstubAllGlobals())

	it('mounts the active team and cleans up on team switches and when leaving the view', async () => {
		const unmountFirst = vi.fn()
		mountTeamDashboard.mockReturnValueOnce(unmountFirst)
		const { wrapper } = render()
		await flushPromises()
		const [first, firstOptions] = mountTeamDashboard.mock.calls[0]!
		expect(firstOptions.teamId).toBe('team-a')

		await wrapper.setProps({ teamId: 'team-b' })
		const [second, secondOptions] = mountTeamDashboard.mock.calls[1]!
		expect(unmountFirst).toHaveBeenCalledOnce()
		expect(second).not.toBe(first)
		expect(secondOptions.teamId).toBe('team-b')
		expect(unmountDashboard).not.toHaveBeenCalled()

		wrapper.unmount()
		expect(unmountDashboard).toHaveBeenCalledOnce()
	})

	it('provides the shared layout and handles saves through the team store', async () => {
		const { wrapper, store } = render()
		await flushPromises()
		const [, { loadLayout, saveLayout }] = mountTeamDashboard.mock.calls[0]!
		expect(await loadLayout()).toEqual(layout)
		vi.mocked(saveTeamDashboardLayout).mockResolvedValue({ widgetIds: ['pages'], canEdit: true })
		await saveLayout(['pages'])
		expect(saveTeamDashboardLayout).toHaveBeenCalledWith('team-a', ['pages'])
		expect(store.forTeam('team-a').dashboard?.widgetIds).toEqual(['pages'])
		wrapper.unmount()
	})

	it('tears down the embed and redirects when Dashboard becomes unavailable', async () => {
		const { wrapper } = render()
		await flushPromises()
		const [, { onUnavailable }] = mountTeamDashboard.mock.calls[0]!
		onUnavailable()
		await flushPromises()
		expect(unmountDashboard).toHaveBeenCalledOnce()
		expect(replace).toHaveBeenCalledWith({ name: 'team-folder', params: { teamId: 'team-a' } })
		wrapper.unmount()
	})

	it('does not render and redirects a direct link when Dashboard is disabled', async () => {
		vi.stubGlobal('OCA', { ...window.OCA, TeamDashboard: undefined })
		vi.mocked(fetchTeamDashboardLayout).mockResolvedValue({ ...layout, available: false })
		const { wrapper } = render()
		await flushPromises()
		expect(mountTeamDashboard).not.toHaveBeenCalled()
		expect(replace).toHaveBeenCalledWith({ name: 'team-folder', params: { teamId: 'team-a' } })
		wrapper.unmount()
	})

	it('shows an error instead of mounting when the bundle is missing', async () => {
		vi.stubGlobal('OCA', { ...window.OCA, TeamDashboard: undefined })
		const { wrapper } = render()
		await flushPromises()
		expect(mountTeamDashboard).not.toHaveBeenCalled()
		expect(wrapper.text()).toContain('Could not load widgets')
		wrapper.unmount()
	})
})
