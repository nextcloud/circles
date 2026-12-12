/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import TeamCreationWizard from './TeamCreationWizard.vue'

const { createTeam, push, fetchCreationStoragePools } = vi.hoisted(() => ({
	createTeam: vi.fn(),
	push: vi.fn(),
	fetchCreationStoragePools: vi.fn(),
}))

vi.mock('../api.ts', () => ({ fetchCreationStoragePools }))
vi.mock('../store.ts', () => ({
	useTeamsStore: () => ({ createTeam, searchMemberCandidates: vi.fn(async () => []) }),
}))
vi.mock('@nextcloud/initial-state', () => ({ loadState: (_app: string, _key: string, fallback: unknown) => fallback }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn(), showWarning: vi.fn() }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push }) }))
vi.mock('../../logger.ts', () => ({ logger: { error: vi.fn() } }))

function mountWizard() {
	return shallowMount(TeamCreationWizard, {
		global: {
			stubs: {
				NcDialog: { name: 'NcDialog', props: ['buttons'], template: '<div><slot /></div>' },
				NcButton: { name: 'NcButton', emits: ['click'], template: '<button @click="$emit(\'click\')"><slot /></button>' },
			},
		},
	})
}

describe('team creation storage pool', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		createTeam.mockResolvedValue({ id: 'new-team' })
		fetchCreationStoragePools.mockResolvedValue({ defaultPoolId: 'default', pools: [], folderQuotaExceeded: false })
	})

	it('warns only when the new team folder would exceed the storage pool', async () => {
		const fitting = mountWizard()
		await flushPromises()
		expect(fitting.findComponent({ name: 'NcNoteCard' }).exists()).toBe(false)
		fitting.unmount()

		fetchCreationStoragePools.mockResolvedValueOnce({ defaultPoolId: 'default', pools: [], folderQuotaExceeded: true })
		const exceeding = mountWizard()
		await flushPromises()
		expect(exceeding.findComponent({ name: 'NcNoteCard' }).exists()).toBe(true)

		await exceeding.get('button').trigger('click')
		exceeding.getComponent({ name: 'NcCheckboxRadioSwitch' }).vm.$emit('update:modelValue', false)
		await flushPromises()
		expect(exceeding.findComponent({ name: 'NcNoteCard' }).exists()).toBe(false)
		exceeding.unmount()
	})

	it('does not offer pool selection and lets the server choose the most permissive pool', async () => {
		const wrapper = mountWizard()
		await wrapper.get('button').trigger('click')
		await flushPromises()
		expect(wrapper.findComponent({ name: 'NcSelect' }).exists()).toBe(false)

		wrapper.getComponent({ name: 'NcTextField' }).vm.$emit('update:modelValue', 'Design')
		await flushPromises()
		wrapper.getComponent({ name: 'NcDialog' }).vm.$emit('submit')
		await flushPromises()
		wrapper.getComponent({ name: 'NcDialog' }).vm.$emit('submit')
		await flushPromises()

		expect(createTeam).toHaveBeenCalledWith('Design', true, '', expect.any(Function))
		expect(push).toHaveBeenCalledWith({ name: 'team', params: { teamId: 'new-team' } })
		wrapper.unmount()
	})
})
