/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive, ref } from 'vue'
import TeamPage from './TeamPage.vue'

const { dispatch, push, joinCircle, loadTeam, showError, getCircle } = vi.hoisted(() => ({
	dispatch: vi.fn(),
	push: vi.fn(),
	joinCircle: vi.fn(),
	loadTeam: vi.fn(),
	showError: vi.fn(),
	getCircle: vi.fn(),
}))
vi.mock('vuex', () => ({ useStore: () => ({ dispatch, getters: { getCircle } }) }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push }) }))
vi.mock('../resourcesStore.ts', () => ({ useTeamResourcesStore: () => ({ loadTeam, loadAppNavigation: vi.fn(), unloadTeam: vi.fn() }) }))
vi.mock('../team-page/services/circles.ts', () => ({ joinCircle }))
vi.mock('@nextcloud/dialogs', () => ({ showError }))
vi.mock('../../logger.ts', () => ({ logger: { error: vi.fn() } }))
vi.mock('@nextcloud/l10n', async (importOriginal) => ({
	...(await importOriginal<object>()),
	t: (_app: string, text: string) => text,
}))

function mountPage(overrides = {}, isInStore = ref(true)) {
	const circle = reactive({ isMember: false, isPendingMember: false, canJoin: true, displayName: 'Design', ...overrides })
	getCircle.mockImplementation(() => isInStore.value ? circle : undefined)
	const wrapper = shallowMount(TeamPage, {
		props: { teamId: 'design' },
		global: {
			mocks: { $route: { path: '/team/design' } },
			stubs: {
				NcDialog: { name: 'NcDialog', props: ['noClose'], template: '<div role="dialog"><slot /><slot name="actions" /></div>' },
				NcButton: { props: ['disabled'], template: '<button :disabled="disabled"><slot name="icon" /><slot /></button>' },
				RouterView: { template: '<div data-test="team-content" />' },
			},
		},
	})
	return { wrapper, circle }
}

beforeEach(() => vi.resetAllMocks())

describe('TeamPage join dialog', () => {
	it('offers to join a discoverable team without loading member resources', async () => {
		const { wrapper } = mountPage()
		await flushPromises()
		expect(wrapper.get('[role="dialog"]').text()).toContain('Would you like to join?')
		expect(wrapper.find('[data-test="team-content"]').exists()).toBe(false)
		expect(loadTeam).not.toHaveBeenCalled()
		expect(dispatch).toHaveBeenCalledExactlyOnceWith('getCircles')
		expect(showError).not.toHaveBeenCalled()
		wrapper.unmount()
	})

	it('loads the details and members when a member opens a team that is not in the store yet', async () => {
		const isInStore = ref(false)
		dispatch.mockImplementation(async (action: string) => {
			if (action === 'getCircles') {
				isInStore.value = true
			}
		})
		const { wrapper } = mountPage({ isMember: true }, isInStore)
		await flushPromises()
		expect(dispatch.mock.calls).toEqual([
			['getCircles'],
			['getCircle', 'design'],
			['getCircleMembers', { circleId: 'design' }],
		])
		expect(wrapper.find('[data-test="team-content"]').exists()).toBe(true)
		wrapper.unmount()
	})

	it('returns to the teams overview on cancel or dismissal', async () => {
		const { wrapper } = mountPage()
		await wrapper.get('button').trigger('click')
		expect(push).toHaveBeenCalledWith({ name: 'home' })
		push.mockClear()
		wrapper.findComponent({ name: 'NcDialog' }).vm.$emit('update:open', false)
		expect(push).toHaveBeenCalledWith({ name: 'home' })
		expect(joinCircle).not.toHaveBeenCalled()
		wrapper.unmount()
	})

	it('shows loading and blocks cancellation until joining opens the team page', async () => {
		const { promise, resolve: finish } = Promise.withResolvers<void>()
		joinCircle.mockReturnValue(promise)
		const { wrapper, circle } = mountPage()
		await flushPromises()
		await wrapper.findAll('button')[1]!.trigger('click')
		expect(wrapper.findAll('button').every((button) => button.attributes('disabled') !== undefined)).toBe(true)
		expect(wrapper.findComponent({ name: 'NcLoadingIcon' }).exists()).toBe(true)
		wrapper.findComponent({ name: 'NcDialog' }).vm.$emit('update:open', false)
		expect(push).not.toHaveBeenCalled()
		dispatch.mockImplementation(async () => {
			circle.isMember = true
		})
		finish()
		await flushPromises()
		expect(joinCircle).toHaveBeenCalledExactlyOnceWith('design')
		expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
		expect(wrapper.find('[data-test="team-content"]').exists()).toBe(true)
		expect(loadTeam).toHaveBeenCalledWith('design', false)
		wrapper.unmount()
	})

	it('keeps the dialog retryable when joining fails', async () => {
		joinCircle.mockRejectedValue(new Error('Failed'))
		const { wrapper } = mountPage()
		await wrapper.findAll('button')[1]!.trigger('click')
		await flushPromises()
		expect(showError).toHaveBeenCalledWith('Unable to join the team')
		expect(wrapper.find('[role="dialog"]').exists()).toBe(true)
		expect(wrapper.findAll('button')[1]!.attributes('disabled')).toBeUndefined()
		wrapper.unmount()
	})

	it.each([
		{ isMember: true },
		{ isPendingMember: true },
		{ canJoin: false },
	])('does not offer joining for %j', async (state) => {
		const { wrapper } = mountPage(state)
		await flushPromises()
		expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
		wrapper.unmount()
	})

	it('shows pending approval instead of opening member content after a join request', async () => {
		const { wrapper, circle } = mountPage()
		dispatch.mockImplementation(async () => {
			circle.isPendingMember = true
		})
		await wrapper.findAll('button')[1]!.trigger('click')
		await flushPromises()
		expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
		expect(wrapper.find('[data-test="team-content"]').exists()).toBe(false)
		expect(loadTeam).not.toHaveBeenCalled()
		wrapper.unmount()
	})
})
