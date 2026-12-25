/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { TeamPage } from '../api.ts'
import type { TeamNavigationEntryRef } from '../types.ts'

import { mdiPlus } from '@mdi/js'
import { showConfirmation, showError } from '@nextcloud/dialogs'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, reactive } from 'vue'
import { useRoute } from 'vue-router'
import TeamAppIcon from './TeamAppIcon.vue'
import TeamNavigation from './TeamNavigation.vue'

const { run, actions, errors, getCircle, createFolder, renameTeamPage, deleteTeamPage, renameResource, deleteResource, refresh, push, saveOrder, appState } = vi.hoisted(() => ({
	run: vi.fn(),
	actions: vi.fn(),
	errors: vi.fn(),
	getCircle: vi.fn(),
	createFolder: vi.fn(),
	renameTeamPage: vi.fn(),
	deleteTeamPage: vi.fn(),
	renameResource: vi.fn(),
	deleteResource: vi.fn(),
	refresh: vi.fn(),
	push: vi.fn(),
	saveOrder: vi.fn(),
	appState: { busy: false, empty: false },
}))

const resourceState = reactive({ tabOrder: [] as TeamNavigationEntryRef[], folderChecked: false, folderError: false, pagesError: false, orderError: false, pages: [] as TeamPage[], folder: null as { id: number, mountPoint?: string } | null })
const permissionState = reactive({ role: 'admin' })
const entryState = reactive({ handbook: true, calendar: true, canRename: false, canDelete: false, iconEmoji: '\u{1F4DA}', iconSvg: '', iconURL: '', providerIcon: '' })

vi.mock('@nextcloud/dialogs', () => ({ showConfirmation: vi.fn(), showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('vue-router', async () => {
	const { reactive } = await import('vue')
	const route = reactive({ params: { teamId: 'team', fileId: '', providerId: '', entryId: '' }, name: 'team-home' })
	return {
		useRoute: () => route,
		useRouter: () => ({ push }),
	}
})
vi.mock('vuex', () => ({ useStore: () => ({ getters: { getCircle } }) }))
vi.mock('../store.ts', () => ({ useTeamsStore: () => ({ getTeam: () => null }) }))
vi.mock('../api.ts', () => ({ createTeamPage: vi.fn(), renameTeamPage, deleteTeamPage }))
vi.mock('../composables/useTeamActions.ts', () => ({
	useTeamActions: (getTeam: () => unknown) => {
		getTeam()
		return {
			canManage: computed(() => ['admin', 'owner', 'moderator'].includes(permissionState.role)),
			isTeamAdmin: computed(() => ['admin', 'owner'].includes(permissionState.role)),
		}
	},
	canCreateTeamFolder: () => true,
}))
vi.mock('../resourcesStore.ts', () => ({
	useTeamResourcesStore: () => ({
		forTeam: () => resourceState,
		createFolder,
		saveOrder,
		run,
		refresh,
		refreshResource: refresh,
		renameResource,
		deleteResource,
		entries: () => appState.empty
			? []
			: [{
					id: '7',
					navigationId: 'text-7',
					label: 'Handbook',
					url: '/f/7',
					iconEmoji: entryState.iconEmoji,
					iconSvg: entryState.iconSvg,
					iconURL: entryState.iconURL,
					provider: { id: 'text', name: 'Text', icon: entryState.providerIcon },
					providerId: 'text',
					canRename: entryState.canRename,
					canDelete: entryState.canDelete,
					reference: { accessible: true, richObjectType: 'file' },
				}, {
					id: '1',
					navigationId: 'calendar-1',
					label: 'Calendar',
					provider: { id: 'calendar', name: 'Calendar' },
					providerId: 'calendar',
					url: '/apps/calendar/1',
				}].filter((entry) => entry.navigationId === 'text-7' ? entryState.handbook : entryState.calendar),
		actions,
		errors,
		get busy() { return appState.busy },
	}),
}))
vi.mock('./TeamHeader.vue', () => ({ default: { template: '<div />' } }))
vi.mock('./TeamSettingsDialog.vue', () => ({ default: { name: 'TeamSettingsDialog', props: ['open'], emits: ['update:open'], template: '<div data-settings-dialog />' } }))

enableAutoUnmount(afterEach)

describe('Teams navigation', () => {
	beforeEach(() => {
		vi.stubGlobal('OC', { appswebroots: { text: '/apps/text' } })
		run.mockReset().mockImplementation(async (action) => action.run?.())
		actions.mockReset().mockReturnValue([{ id: 'create', label: 'New', icon: '\u{1F195}' }])
		errors.mockReset().mockReturnValue([])
		getCircle.mockReset().mockReturnValue({ isMember: true })
		vi.mocked(showError).mockClear()
		vi.mocked(showConfirmation).mockReset()
		useRoute().params.teamId = 'team'
		useRoute().name = 'team-home'
		appState.busy = false
		appState.empty = false
		entryState.handbook = true
		entryState.calendar = true
		entryState.canRename = false
		entryState.canDelete = false
		entryState.iconEmoji = '\u{1F4DA}'
		entryState.iconSvg = ''
		entryState.iconURL = ''
		entryState.providerIcon = ''
		permissionState.role = 'admin'
		resourceState.tabOrder = [
			{ id: 'team-folder' },
			{ id: 'text-7', providerId: 'text', entryId: '7' },
			{ id: 'calendar-1', providerId: 'calendar', entryId: '1' },
			{ id: 'home' },
		]
		resourceState.folderChecked = false
		resourceState.orderError = false
		resourceState.folder = null
		resourceState.pages = []
		for (const mock of [renameTeamPage, deleteTeamPage, renameResource, deleteResource, createFolder, refresh, push]) {
			mock.mockReset().mockResolvedValue(undefined)
		}
		saveOrder.mockReset().mockImplementation(async (_teamId: string, entries: TeamNavigationEntryRef[]) => {
			resourceState.tabOrder = entries
		})
	})

	afterEach(() => vi.unstubAllGlobals())

	function mountNavigation() {
		return mount(TeamNavigation, {
			global: {
				stubs: {
					NcAppNavigation: { template: '<nav><slot name="search" /><slot name="list" /><slot name="footer" /></nav>' },
					NcAppNavigationCaption: { template: '<div><span v-if="$slots.actionsTriggerIcon" class="actions-trigger"><slot name="actionsTriggerIcon" /></span><slot name="actions" /></div>' },
					NcAppNavigationItem: {
						name: 'NcAppNavigationItem',
						props: ['name', 'href', 'to', 'target', 'rel', 'editable'],
						template: '<section :aria-label="name" :data-href="href" :data-to="to ? JSON.stringify(to) : undefined" :data-target="target" :data-rel="rel"><slot name="icon" /><slot name="counter" /><slot name="actions" /></section>',
					},
					NcActionButton: { props: { closeAfterClick: Boolean }, template: '<button :data-close-after-click="closeAfterClick"><slot name="icon" /><slot /></button>' },
					NcActionSeparator: { template: '<hr>' },
					NcIconSvgWrapper: true,
					NcTextField: { props: ['modelValue'], emits: ['update:modelValue'], template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />' },
				},
			},
		})
	}

	it('shows reload guidance when navigation fails before providers are known', () => {
		resourceState.orderError = true
		const wrapper = mountNavigation()
		expect(wrapper.text()).toContain('Could not load team navigation. Reload the page to try again.')
	})

	it('offers supported resource actions to admins and confirms deletion', async () => {
		entryState.canRename = true
		entryState.canDelete = true
		useRoute().name = 'team-app'
		useRoute().params.providerId = 'text'
		useRoute().params.entryId = '7'
		const wrapper = mountNavigation()
		const item = wrapper.findAllComponents({ name: 'NcAppNavigationItem' }).find((item) => item.props('name') === 'Handbook')!
		expect(item.props('editable')).toBe(true)
		item.vm.$emit('update:name', ' Guide ')
		await flushPromises()
		expect(renameResource).toHaveBeenCalledWith('team', 'text', '7', 'Guide')
		expect(renameTeamPage).not.toHaveBeenCalled()
		vi.mocked(showConfirmation).mockResolvedValueOnce(false).mockResolvedValueOnce(true)
		await wrapper.get('section[aria-label="Handbook"] button').trigger('click')
		await flushPromises()
		expect(deleteResource).not.toHaveBeenCalled()
		expect(showConfirmation).toHaveBeenCalledWith({
			name: 'Delete resource',
			text: 'Are you sure you want to delete "Handbook"? This may be permanent.',
			labelConfirm: 'Delete resource',
			labelReject: 'Cancel',
			severity: 'error',
		})
		await wrapper.get('section[aria-label="Handbook"] button').trigger('click')
		await flushPromises()
		expect(deleteResource).toHaveBeenCalledWith('team', 'text', '7')
		expect(deleteTeamPage).not.toHaveBeenCalled()
		expect(push).toHaveBeenCalledWith({ name: 'team-folder', params: { teamId: 'team' } })
		expect(refresh).toHaveBeenCalledWith('team', 'text')
	})

	it('hides unsupported actions and actions for non-admins', async () => {
		const wrapper = mountNavigation()
		const item = () => wrapper.findAllComponents({ name: 'NcAppNavigationItem' }).find((item) => item.props('name') === 'Handbook')!
		expect(item().props('editable')).toBe(false)
		expect(wrapper.find('section[aria-label="Handbook"] button').exists()).toBe(false)
		entryState.canRename = true
		entryState.canDelete = true
		permissionState.role = 'member'
		await flushPromises()
		expect(item().props('editable')).toBe(false)
		expect(wrapper.find('section[aria-label="Handbook"] button').exists()).toBe(false)
	})

	it('disables resource deletion while busy without disabling page deletion', () => {
		entryState.canDelete = true
		appState.busy = true
		resourceState.pages = [{ fileId: 42, title: 'Notes', filePath: '/Team/Notes.md' }]
		resourceState.tabOrder.unshift({ id: 'page-42' })
		const wrapper = mountNavigation()
		expect(wrapper.get('section[aria-label="Handbook"] button').attributes('disabled')).toBeDefined()
		expect(wrapper.get('section[aria-label="Notes"] button').attributes('disabled')).toBeUndefined()
	})

	it('does not navigate or refresh when confirmed resource deletion fails', async () => {
		entryState.canDelete = true
		vi.mocked(showConfirmation).mockResolvedValueOnce(true)
		deleteResource.mockRejectedValueOnce(new Error('Delete failed'))
		run.mockImplementation(async (action) => {
			try {
				await action.run()
			} catch {
				showError('Could not complete the action')
			}
		})
		const wrapper = mountNavigation()
		await wrapper.get('section[aria-label="Handbook"] button').trigger('click')
		await flushPromises()
		expect(showError).toHaveBeenCalledWith('Could not complete the action')
		expect(push).not.toHaveBeenCalled()
		expect(refresh).not.toHaveBeenCalled()
	})

	it('deletes from the original team if the team changes during confirmation', async () => {
		entryState.canDelete = true
		const confirmation = Promise.withResolvers<boolean>()
		vi.mocked(showConfirmation).mockReturnValueOnce(confirmation.promise)
		const wrapper = mountNavigation()
		await wrapper.get('section[aria-label="Handbook"] button').trigger('click')
		useRoute().params.teamId = 'other'
		confirmation.resolve(true)
		await flushPromises()
		expect(deleteResource).toHaveBeenCalledWith('team', 'text', '7')
		expect(push).not.toHaveBeenCalled()
	})

	it('does not redirect after leaving the team while deletion is pending', async () => {
		entryState.canDelete = true
		useRoute().name = 'team-app'
		useRoute().params.providerId = 'text'
		useRoute().params.entryId = '7'
		vi.mocked(showConfirmation).mockResolvedValueOnce(true)
		const deletion = Promise.withResolvers<void>()
		deleteResource.mockReturnValueOnce(deletion.promise)
		const wrapper = mountNavigation()
		await wrapper.get('section[aria-label="Handbook"] button').trigger('click')
		await flushPromises()
		useRoute().params.teamId = 'other'
		deletion.resolve()
		await flushPromises()
		expect(push).not.toHaveBeenCalled()
		expect(refresh).toHaveBeenCalledWith('team', 'text')
	})

	it('shows the provider SVG beside the create action', () => {
		actions.mockReturnValue([{ id: 'create', label: 'Add Example', iconSvg: '<svg />' }])
		const wrapper = mountNavigation()
		const action = wrapper.findAll('button').find((button) => button.text().includes('Add Example'))!
		expect(action.find('.team-navigation__action-icon').exists()).toBe(true)
		expect(action.getComponent(TeamAppIcon).props('svg')).toBe('<svg />')
		expect(action.getComponent(TeamAppIcon).props('icon')).toBeUndefined()
	})

	it('shows a plus icon when a create action has no icon', () => {
		actions.mockReturnValue([{ id: 'create', label: 'Add Example' }])
		const wrapper = mountNavigation()
		const action = wrapper.findAll('button').find((button) => button.text().includes('Add Example'))!
		expect(action.getComponent(TeamAppIcon).props('icon')).toBe(mdiPlus)
	})

	it('renders resource emojis in the team navigation', () => {
		const wrapper = mountNavigation()
		expect(wrapper.get('section[aria-label="Handbook"] .team-app-icon__emoji').text()).toBe('\u{1F4DA}')
	})

	it.each([
		{ iconSvg: '', iconURL: '', expectedSvg: '<svg>provider</svg>' },
		{ iconSvg: '', iconURL: '/icon.png', expectedSvg: undefined },
		{ iconSvg: '<svg>resource</svg>', iconURL: '/icon.png', expectedSvg: '<svg>resource</svg>' },
	])('uses the resource icon or provider fallback', ({ iconSvg, iconURL, expectedSvg }) => {
		entryState.iconEmoji = ''
		entryState.iconSvg = iconSvg
		entryState.iconURL = iconURL
		entryState.providerIcon = '<svg>provider</svg>'
		const wrapper = mountNavigation()
		const icon = wrapper.get('section[aria-label="Handbook"]').getComponent(TeamAppIcon)
		expect(icon.props('svg')).toBe(expectedSvg)
		expect(icon.props('url')).toBe(iconURL)
	})

	it('does not retain or duplicate the folder command when eligibility changes', async () => {
		resourceState.folderChecked = true
		const wrapper = mountNavigation()
		const folderCommands = () => wrapper.findAll('button').filter((button) => button.text() === 'Create team folder')
		expect(folderCommands()).toHaveLength(1)
		resourceState.folder = { id: 1 }
		await flushPromises()
		expect(folderCommands()).toHaveLength(0)
		resourceState.folder = null
		await flushPromises()
		expect(folderCommands()).toHaveLength(1)
		expect(actions.mock.results[0]!.value).toHaveLength(1)
		await folderCommands()[0]!.trigger('click')
		await flushPromises()
		expect(createFolder).toHaveBeenCalledExactlyOnceWith('team')
		expect(refresh).toHaveBeenCalledExactlyOnceWith('team')
		expect(push).toHaveBeenCalledWith({ name: 'team-folder', params: { teamId: 'team' } })
	})

	it.each(['creation', 'refresh', 'unmount'])('does not redirect after leaving the team during folder %s', async (stage) => {
		resourceState.folderChecked = true
		let finish!: () => void
		const pending = new Promise<void>((resolve) => {
			finish = resolve
		})
		if (stage === 'refresh') {
			refresh.mockReturnValueOnce(pending)
		} else {
			createFolder.mockReturnValueOnce(pending)
		}
		const wrapper = mountNavigation()
		await wrapper.findAll('button').find((button) => button.text() === 'Create team folder')!.trigger('click')
		if (stage === 'unmount') {
			wrapper.unmount()
		} else {
			useRoute().params.teamId = 'other'
		}
		finish()
		await flushPromises()
		expect(createFolder).toHaveBeenCalledExactlyOnceWith('team')
		expect(push).not.toHaveBeenCalled()
		if (stage === 'refresh') {
			expect(refresh).toHaveBeenCalledExactlyOnceWith('team')
		} else {
			expect(refresh).not.toHaveBeenCalled()
		}
	})

	it('discards an in-progress drag when changing teams', async () => {
		const wrapper = mountNavigation()
		const entry = wrapper.get('section[aria-label="Handbook"]')
		await entry.trigger('dragstart')
		await wrapper.get('section[aria-label="Calendar"]').trigger('dragover', { clientY: 1 })
		expect(entry.classes()).toContain('team-navigation__entry--dragging')
		useRoute().params.teamId = 'other'
		await flushPromises()
		expect(entry.classes()).not.toContain('team-navigation__entry--dragging')
		await entry.trigger('dragend')
		expect(saveOrder).not.toHaveBeenCalled()
	})

	it.each([
		{ from: 'Handbook', over: 'Calendar', clientY: 40 },
		{ from: 'Calendar', over: 'Handbook', clientY: 0 },
	])('persists dragging $from past $over', async ({ from, over, clientY }) => {
		const wrapper = mountNavigation()
		const dragged = wrapper.get(`section[aria-label="${from}"]`)
		const target = wrapper.get(`section[aria-label="${over}"]`)
		const geometry = vi.spyOn(target.element, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 200, 40))
		const dataTransfer = { effectAllowed: 'none', dropEffect: 'none', setData: vi.fn() }
		await dragged.trigger('dragstart', { dataTransfer })
		expect(dataTransfer.effectAllowed).toBe('move')
		expect(dataTransfer.setData).toHaveBeenCalledWith('text/plain', from === 'Handbook' ? 'text-7' : 'calendar-1')
		await target.trigger('dragover', { clientY, dataTransfer })
		expect(dataTransfer.dropEffect).toBe('move')
		await dragged.trigger('dragend')
		await flushPromises()
		expect(saveOrder).toHaveBeenCalledExactlyOnceWith('team', [
			{ id: 'team-folder' },
			{ id: 'calendar-1', providerId: 'calendar', entryId: '1' },
			{ id: 'text-7', providerId: 'text', entryId: '7' },
			{ id: 'home' },
		])
		expect(wrapper.findAll('.team-navigation__entry').map((entry) => entry.attributes('aria-label')))
			.toEqual(['Team folder', 'Calendar', 'Handbook', 'Shared with the team'])
		expect(wrapper.find('.team-navigation__entry--dragging').exists()).toBe(false)
		geometry.mockRestore()
	})

	it('renders the server navigation order, including interleaved built-in entries', () => {
		resourceState.tabOrder = [
			{ id: 'calendar-1', providerId: 'calendar', entryId: '1' },
			{ id: 'home' },
			{ id: 'text-7', providerId: 'text', entryId: '7' },
			{ id: 'team-folder' },
		]
		const wrapper = mountNavigation()
		expect(wrapper.findAll('.team-navigation__entry').map((entry) => entry.attributes('aria-label')))
			.toEqual(['Calendar', 'Shared with the team', 'Handbook', 'Team folder'])
	})

	it('does not save an unchanged drag or allow a member to reorder', async () => {
		const wrapper = mountNavigation()
		const entry = wrapper.get('section[aria-label="Handbook"]')
		await entry.trigger('dragover')
		await wrapper.get('nav').trigger('dragover')
		await entry.trigger('dragstart')
		await entry.trigger('dragover')
		await entry.trigger('dragend')
		expect(saveOrder).not.toHaveBeenCalled()
		permissionState.role = 'member'
		await flushPromises()
		await entry.trigger('dragstart')
		await entry.trigger('dragend')
		expect(wrapper.find('.team-navigation__entry--dragging').exists()).toBe(false)
		expect(saveOrder).not.toHaveBeenCalled()
	})

	it('ignores a drag target that appeared after the drag started', async () => {
		entryState.calendar = false
		const wrapper = mountNavigation()
		const dragged = wrapper.get('section[aria-label="Handbook"]')
		await dragged.trigger('dragstart')
		entryState.calendar = true
		await flushPromises()
		await wrapper.get('section[aria-label="Calendar"]').trigger('dragover')
		expect(wrapper.findAll('.team-navigation__entry').map((entry) => entry.attributes('aria-label')))
			.toEqual(['Team folder', 'Handbook', 'Shared with the team', 'Calendar'])
	})

	it('keeps the existing order when hovering the same insertion position', async () => {
		const wrapper = mountNavigation()
		const dragged = wrapper.get('section[aria-label="Handbook"]')
		const target = wrapper.get('section[aria-label="Calendar"]')
		const geometry = vi.spyOn(target.element, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 200, 40))
		await dragged.trigger('dragstart')
		await target.trigger('dragover', { clientY: 0 })
		await dragged.trigger('dragend')
		expect(saveOrder).not.toHaveBeenCalled()
		geometry.mockRestore()
	})

	it('prevents native drops on the navigation and its entries', () => {
		const wrapper = mountNavigation()
		for (const target of [wrapper.get('nav'), wrapper.get('section[aria-label="Handbook"]')]) {
			const event = new Event('drop', { bubbles: true, cancelable: true })
			target.element.dispatchEvent(event)
			expect(event.defaultPrevented).toBe(true)
		}
	})

	it('reports a failed navigation order save', async () => {
		saveOrder.mockRejectedValueOnce(new Error('offline'))
		const wrapper = mountNavigation()
		const entry = wrapper.get('section[aria-label="Handbook"]')
		await entry.trigger('dragstart')
		await wrapper.get('section[aria-label="Calendar"]').trigger('dragover', { clientY: 1 })
		await entry.trigger('dragend')
		await flushPromises()
		expect(showError).toHaveBeenCalledWith('Could not save the navigation order')
		expect(wrapper.find('.team-navigation__entry--dragging').exists()).toBe(false)
	})

	it('does not show a provider failure in the navigation', () => {
		errors.mockReturnValue(['text'])
		const wrapper = mountNavigation()
		expect(wrapper.find('.team-navigation__provider-error').exists()).toBe(false)
		expect(wrapper.findAll('.team-navigation__entry').length).toBeGreaterThan(0)
	})

	it('keeps navigation available while team metadata has not loaded', () => {
		getCircle.mockReturnValue(null)
		const wrapper = mountNavigation()
		expect(wrapper.find('nav').exists()).toBe(true)
		expect(wrapper.find('.team-navigation__team-header').exists()).toBe(false)
		expect(wrapper.find('.team-navigation__footer').exists()).toBe(false)
	})

	it('hides navigation and settings when the route has no team', async () => {
		const wrapper = mountNavigation()
		await wrapper.get('section[aria-label="Team settings"]').trigger('click')
		expect(wrapper.find('[data-settings-dialog]').exists()).toBe(true)
		wrapper.getComponent({ name: 'TeamSettingsDialog' }).vm.$emit('update:open', false)
		await flushPromises()
		expect(wrapper.find('[data-settings-dialog]').exists()).toBe(false)
		await wrapper.get('section[aria-label="Team settings"]').trigger('click')
		delete useRoute().params.teamId
		await flushPromises()
		expect(wrapper.find('nav').exists()).toBe(false)
		expect(wrapper.find('[data-settings-dialog]').exists()).toBe(false)
	})

	it.each(['team-folder', 'team-members'])('renders navigation for the active %s section', (name) => {
		useRoute().name = name
		const wrapper = mountNavigation()
		expect(wrapper.find('section[aria-label="Team folder"]').exists()).toBe(true)
		expect(wrapper.find('section[aria-label="Members"]').exists()).toBe(true)
	})

	it('shows every app entry without add or remove controls', () => {
		const wrapper = mountNavigation()
		expect(wrapper.find('section[aria-label="Handbook"]').exists()).toBe(true)
		expect(wrapper.find('section[aria-label="Calendar"]').exists()).toBe(true)
		expect(wrapper.text()).not.toContain('Add existing resource')
		expect(wrapper.text()).not.toContain('Remove resource from navigation')
		expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
	})

	it.each(['member', 'moderator'])('hides the entire resource action group from a %s', (role) => {
		permissionState.role = role
		const wrapper = mountNavigation()
		expect(wrapper.findAll('nav button')).toHaveLength(0)
		expect(wrapper.find('.actions-trigger').exists()).toBe(false)
		expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
	})

	it.each(['admin', 'owner'])('shows the action trigger to an %s even without resource entries', (role) => {
		permissionState.role = role
		appState.empty = true
		actions.mockReturnValue([])
		const wrapper = mountNavigation()
		expect(wrapper.find('.actions-trigger').exists()).toBe(true)
		expect(wrapper.findAll('nav button')).toHaveLength(0)
	})

	it('runs a create action immediately without opening a naming dialog', async () => {
		const create = vi.fn()
		actions.mockReturnValue([{ id: 'create', label: 'New', run: create }])
		const wrapper = mountNavigation()
		await wrapper.findAll('button').find((button) => button.text() === 'New')!.trigger('click')
		await flushPromises()
		expect(run).toHaveBeenCalledOnce()
		expect(create).toHaveBeenCalledOnce()
		expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
	})
})
