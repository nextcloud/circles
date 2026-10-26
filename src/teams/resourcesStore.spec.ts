/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { resolveTeamReferences } from './api.ts'
import type { TeamAppNavigationDescriptor, TeamAppNavigationsResponse, TeamAppScope, TeamNavigationEntryRef, TeamOwnedResourceProvider } from './types.ts'

import { mdiPlus } from '@mdi/js'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fetchTabOrder, fetchTeamPages, fetchTeamResources, getTeamFolder, saveTabOrder } from './api.ts'
import { useTeamResourcesStore } from './resourcesStore.ts'

const { providers, post, put, deleteRequest, getNavigations, resolveReferences, showError, loggerError } = vi.hoisted(() => ({
	providers: [] as TeamOwnedResourceProvider[],
	post: vi.fn(),
	put: vi.fn(),
	deleteRequest: vi.fn(),
	getNavigations: vi.fn<(teamId: string, signal: AbortSignal) => Promise<Omit<TeamAppNavigationsResponse, 'providerInfo' | 'order'> & { providerInfo?: TeamOwnedResourceProvider[] }>>(),
	resolveReferences: vi.fn<typeof resolveTeamReferences>(),
	showError: vi.fn(),
	loggerError: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({
	default: { post, put, delete: deleteRequest },
	isAxiosError: (error: unknown) => typeof error === 'object' && error !== null && 'isAxiosError' in error && error.isAxiosError === true,
}))
vi.mock('@nextcloud/dialogs', () => ({ showError }))
vi.mock('../logger.ts', () => ({ logger: { error: loggerError, warn: vi.fn() } }))
vi.mock('./api.ts', () => ({
	getTeamFolder: vi.fn(async () => null),
	upgradeTeamFolder: vi.fn(),
	fetchTeamResources: vi.fn(async () => []),
	fetchTeamPages: vi.fn(async () => []),
	fetchTabOrder: vi.fn(async (teamId: string, signal: AbortSignal) => {
		const providerInfo = [...providers]
		const response = await getNavigations(teamId, signal)
		return { ...response, order: response.entries.map(({ id }) => id), providerInfo: response.providerInfo ?? providerInfo }
	}),
	resolveTeamReferences: resolveReferences,
	saveTabOrder: vi.fn(),
}))

let store: ReturnType<typeof useTeamResourcesStore>

beforeEach(() => {
	vi.clearAllMocks()
	setActivePinia(createPinia())
	store = useTeamResourcesStore()
})

describe('generic team resources', () => {
	it('loads generic resources and folder without probing apps', async () => {
		await store.loadTeam('team')
		expect(fetchTeamResources).toHaveBeenCalledWith('team')
		expect(getTeamFolder).toHaveBeenCalledWith('team')
		expect(store.forTeam('team')).toMatchObject({ folderChecked: true, resourcesChecked: true, orderChecked: false })
	})

	it.each(['pages', 'navigation'])('reconciles pages and app navigation when %s loads first', async (first) => {
		const slot = store.slot('team')
		slot.folder = { id: 1, mountPoint: 'Team', quota: null }
		slot.folderChecked = true
		const pagesResponse = Promise.withResolvers<Awaited<ReturnType<typeof fetchTeamPages>>>()
		const navigationResponse = Promise.withResolvers<TeamAppNavigationsResponse>()
		vi.mocked(fetchTeamPages).mockReturnValueOnce(pagesResponse.promise)
		vi.mocked(fetchTabOrder).mockReturnValueOnce(navigationResponse.promise)
		const pages = store.ensurePages('team')
		const navigation = store.loadAppNavigation(scope())
		const completePages = () => pagesResponse.resolve([{ fileId: 42, title: 'Guide', filePath: '/Team/Guide.md' }])
		const completeNavigation = () => navigationResponse.resolve({
			order: ['team-folder', 'page-42', 'deck-7', 'home'],
			entries: [{ id: 'team-folder' }, { id: 'deck-7', providerId: 'deck', entryId: '7' }, { id: 'home' }],
			providers: { deck: { entries: [{ id: '7', label: 'Board', url: '/board', provider: { id: 'deck', name: 'Deck' } }], createActions: [] } },
			providerInfo: [{ id: 'deck', name: 'Deck' }],
			errors: [],
		})
		if (first === 'pages') {
			completePages()
			await pages
			completeNavigation()
		} else {
			completeNavigation()
			await navigation
			completePages()
		}
		await Promise.all([pages, navigation])
		expect(store.forTeam('team').tabOrder.map(({ id }) => id)).toEqual(['team-folder', 'page-42', 'deck-7', 'home'])
		expect(store.entries('team').map(({ id }) => id)).toEqual(['deck-7'])
	})

	it('restores the source navigation after a failed order write', async () => {
		vi.mocked(saveTabOrder).mockRejectedValueOnce(new Error('forbidden'))
		store.applyNavigation('team', [{ id: 'home' }], ['home'])
		await expect(store.saveOrder('team', [{ id: 'team-folder' }])).rejects.toThrow()
		await store.ensurePages('team', true)
		expect(store.forTeam('team').tabOrder).toEqual([{ id: 'home' }])
	})

	it('optimistically saves the displayed navigation as ordered IDs', async () => {
		const { promise, resolve: complete } = Promise.withResolvers<void>()
		vi.mocked(saveTabOrder).mockReturnValueOnce(promise)
		const entries = [{ id: 'home' as const }, { id: 'deck-7', providerId: 'deck', entryId: '7' }, { id: 'team-folder' as const }]
		const saving = store.saveOrder('team', entries)
		expect(store.forTeam('team').tabOrder).toEqual(entries)
		expect(saveTabOrder).toHaveBeenCalledExactlyOnceWith('team', ['home', 'deck-7', 'team-folder'])
		complete()
		await saving
	})

	it('keeps the saved positions of a native page and a Files entry with the same file ID', () => {
		store.slot('team').pages = [
			{ fileId: 42, title: 'Handbook', filePath: '/Team/.system/teams/pages/Handbook.md' },
			{ fileId: 43, title: 'Guide', filePath: '/Team/.system/teams/pages/Guide.md' },
		]
		store.applyNavigation('team', [
			{ id: 'files-42', providerId: 'files', entryId: '42' },
			{ id: 'team-folder' },
			{ id: 'page-42' },
			{ id: 'deck-7', providerId: 'deck', entryId: '7' },
			{ id: 'home' },
		], ['files-42', 'team-folder', 'page-42', 'deck-7', 'home'])
		expect(store.forTeam('team').tabOrder.map(({ id }) => id)).toEqual(['files-42', 'team-folder', 'page-42', 'deck-7', 'home', 'page-43'])
	})

	it('places unlisted pages before shared resources in the default order', () => {
		store.slot('team').pages = [
			{ fileId: 42, title: 'Handbook', filePath: '/Team/.system/teams/pages/Handbook.md' },
			{ fileId: 43, title: 'Guide', filePath: '/Team/.system/teams/pages/Guide.md' },
		]
		store.applyNavigation('team', [
			{ id: 'home' },
			{ id: 'team-folder' },
			{ id: 'collectives-9', providerId: 'collectives', entryId: '9' },
			{ id: 'deck-7', providerId: 'deck', entryId: '7' },
			{ id: 'files-8', providerId: 'files', entryId: '8' },
			{ id: 'other-1', providerId: 'other', entryId: '1' },
		], [])

		expect(store.forTeam('team').tabOrder.map(({ id }) => id))
			.toEqual(['team-folder', 'collectives-9', 'deck-7', 'files-8', 'other-1', 'page-42', 'page-43', 'home'])
	})

	it('removes a cached unlisted page when navigation arrives before the updated Pages listing', async () => {
		store.slot('team').pages = [{ fileId: 42, title: 'Guide', filePath: '/Team/.system/teams/pages/Guide.md' }]
		const entries = [{ id: 'files-42', providerId: 'files', entryId: '42' }, { id: 'home' as const }]
		store.applyNavigation('team', entries, ['files-42', 'home'])
		expect(store.forTeam('team').tabOrder.map(({ id }) => id)).toEqual(['files-42', 'home', 'page-42'])

		vi.mocked(getTeamFolder).mockResolvedValueOnce({ id: 1, mountPoint: 'Team', quota: null })
		vi.mocked(fetchTeamPages).mockResolvedValueOnce([])
		await store.ensurePages('team', true)
		expect(store.forTeam('team').tabOrder).toEqual(entries)
	})

	it('adds loaded pages to navigation and clears them after a refresh fails', async () => {
		vi.mocked(getTeamFolder).mockResolvedValueOnce({ id: 1, mountPoint: 'Team', quota: null })
		vi.mocked(fetchTeamPages).mockResolvedValueOnce([{ fileId: 42, title: 'Guide', filePath: '/Team/.system/teams/pages/Guide.md' }])
		await store.loadTeam('team')
		expect(store.forTeam('team').tabOrder.map(({ id }) => id)).toEqual(['team-folder', 'page-42', 'home'])
		vi.mocked(fetchTeamPages).mockRejectedValueOnce(new Error('offline'))
		await store.ensurePages('team', true)
		expect(store.forTeam('team').pagesError).toBe(true)
		expect(store.forTeam('team').pages).toEqual([])
		expect(store.forTeam('team').tabOrder.map(({ id }) => id)).toEqual(['team-folder', 'home'])
	})
})

function scope(teamId = 'team'): TeamAppScope {
	return { teamId, isAdmin: true, refresh: vi.fn(), open: vi.fn() }
}

const navigationId = (providerId: string, entryId: string) => `${providerId}-${entryId}`

type NavigationFixture = Partial<Omit<TeamAppNavigationDescriptor, 'entries'>> & {
	entries: Array<Omit<TeamAppNavigationDescriptor['entries'][number], 'provider'>>
}

function navigationResponse(value: NavigationFixture, providerId = 'example'): TeamAppNavigationDescriptor {
	return { createActions: [], ...value, entries: value.entries.map((entry) => ({ ...entry, provider: { id: providerId, name: providerId } })) }
}
function batchResponse(value: Omit<TeamAppNavigationsResponse, 'entries' | 'providerInfo' | 'order'> & { entries?: TeamNavigationEntryRef[] }): Omit<TeamAppNavigationsResponse, 'providerInfo' | 'order'> {
	return {
		entries: [
			{ id: 'team-folder' },
			...Object.entries(value.providers).flatMap(([providerId, navigation]) => navigation.entries
				.map(({ id }) => ({ id: navigationId(providerId, id), providerId, entryId: id }))),
			{ id: 'home' },
		],
		...value,
	}
}

function navigation(value: NavigationFixture): void {
	providers.push({ id: 'example', name: 'Example' })
	getNavigations.mockResolvedValue(batchResponse({ providers: { example: navigationResponse(value) }, errors: [] }))
}

describe('generic Teams app host', () => {
	let input: TeamAppScope

	beforeEach(() => {
		input = scope()
		providers.splice(0)
		resolveReferences.mockReset().mockResolvedValue({})
		post.mockReset().mockResolvedValue({ data: { ocs: { data: {} } } })
		put.mockReset().mockResolvedValue({})
		deleteRequest.mockReset().mockResolvedValue({})
		getNavigations.mockReset().mockResolvedValue(batchResponse({ providers: { example: navigationResponse({ entries: [] }) }, errors: [] }))
	})

	async function loadCreateAction(createActions = [{ id: 'default', label: 'Add resource' }]) {
		navigation({ entries: [], createActions })
		input.refresh = vi.fn(() => store.loadAppNavigation(input))
		await store.loadAppNavigation(input)
	}

	function mockCreatedEntry(id: string, url: string) {
		post.mockResolvedValueOnce({ data: { ocs: { data: id } } })
		getNavigations.mockResolvedValueOnce(batchResponse({
			providers: { example: navigationResponse({ entries: [{ id, label: 'New entry', url }] }) },
			errors: [],
		}))
	}

	it('propagates capabilities and refreshes after resource mutations', async () => {
		navigation({ entries: [{ id: '42', label: 'Board', url: '/board', canRename: true, canDelete: true }] })
		await store.loadAppNavigation(input)
		expect(store.entries('team')[0]).toMatchObject({ canRename: true, canDelete: true })
		await store.renameResource('team', 'example', '42', 'New name')
		await store.deleteResource('team', 'example', '42')
		await store.refreshResource('team', 'example')
		expect(put).toHaveBeenCalledWith(expect.stringContaining('/teams/team/apps/example/resources/42'), { name: 'New name' })
		expect(deleteRequest).toHaveBeenCalledWith(expect.stringContaining('/teams/team/apps/example/resources/42'))
		expect(input.refresh).toHaveBeenCalledTimes(2)
	})

	it('shows all provider entries in global order', async () => {
		navigation({ entries: [
			{ id: '42', label: 'First', url: '/first' },
			{ id: '43', label: 'Second', url: '/second' },
		] })
		getNavigations.mockResolvedValueOnce({
			entries: [
				{ id: 'home' },
				{ id: 'example-43', providerId: 'example', entryId: '43' },
				{ id: 'example-42', providerId: 'example', entryId: '42' },
				{ id: 'team-folder' },
			],
			providers: { example: navigationResponse({
				entries: [
					{ id: '42', label: 'First', url: '/first' },
					{ id: '43', label: 'Second', url: '/second' },
				],
			}) },
			errors: [],
		})

		await store.loadAppNavigation(scope())

		expect(store.forTeam('team')).toMatchObject({
			tabOrder: [
				{ id: 'home' },
				{ id: 'example-43', providerId: 'example', entryId: '43' },
				{ id: 'example-42', providerId: 'example', entryId: '42' },
				{ id: 'team-folder' },
			],
			orderChecked: true,
			orderError: false,
		})
		expect(store.entries('team').map(({ entryId }) => entryId)).toEqual(['43', '42'])
	})

	it('creates with the provider action, refreshes and opens the returned entry', async () => {
		await loadCreateAction()
		const createAction = store.actions('team')[0]!
		expect(createAction.icon).toBe(mdiPlus)
		mockCreatedEntry('43', '/new-entry')
		await store.run(createAction)
		expect(getNavigations).toHaveBeenCalledTimes(2)
		expect(post).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('/teams/team/apps/example/resources'), { order: ['team-folder', 'home'], actionId: 'default' }, { signal: expect.any(AbortSignal) })
		expect(input.refresh).toHaveBeenCalledOnce()
		expect(input.open).toHaveBeenCalledWith('example', '43')
	})

	it('shows each provider action with its own label and sends the selected action ID', async () => {
		await loadCreateAction([
			{ id: 'board', label: 'New board' },
			{ id: 'template\nnew', label: 'New from template' },
		])
		const actions = store.actions('team')
		expect(actions.map(({ label }) => label)).toEqual(['New board', 'New from template'])
		expect(new Set(actions.map(({ id }) => id)).size).toBe(2)
		mockCreatedEntry('43', '/new-entry')

		await store.run(actions[1]!)

		expect(post).toHaveBeenCalledExactlyOnceWith(expect.stringContaining('/teams/team/apps/example/resources'), { order: ['team-folder', 'home'], actionId: 'template\nnew' }, { signal: expect.any(AbortSignal) })
		expect(input.open).toHaveBeenCalledWith('example', '43')
	})

	it('keeps action IDs distinct across providers and in provider order', async () => {
		providers.push({ id: 'alpha', name: 'Alpha' }, { id: 'beta', name: 'Beta' })
		getNavigations.mockResolvedValueOnce(batchResponse({
			providers: {
				alpha: navigationResponse({ entries: [], createActions: [{ id: 'new', label: 'First' }, { id: 'other', label: 'Second' }] }, 'alpha'),
				beta: navigationResponse({ entries: [], createActions: [{ id: 'new', label: 'Third' }] }, 'beta'),
			},
			errors: [],
		}))
		await store.loadAppNavigation(scope())

		const actions = store.actions('team')
		expect(actions.map(({ label }) => label)).toEqual(['First', 'Second', 'Third'])
		expect(new Set(actions.map(({ id }) => id)).size).toBe(3)
	})

	it('does not show actions for an empty action list', async () => {
		navigation({ entries: [], createActions: [] })
		await store.loadAppNavigation(scope())
		expect(store.actions('team')).toEqual([])
	})

	it('does not show actions to non-admin members', async () => {
		navigation({ entries: [], createActions: [{ id: 'new', label: 'New board' }] })
		await store.loadAppNavigation({ ...scope(), isAdmin: false })
		expect(store.actions('team')).toEqual([])
	})

	it.each([
		{ createActions: [{ id: 'new', label: 'One' }, { id: 'new', label: 'Two' }], labels: ['One', 'Valid'] },
		{ createActions: [{ id: '', label: 'New' }], labels: ['Valid'] },
		{ createActions: [{ id: 'new', label: ' ' }], labels: ['Valid'] },
	])('skips and logs malformed create actions', async ({ createActions, labels }) => {
		navigation({ entries: [{ id: '7', label: 'Board', url: '/board' }], createActions: [...createActions, { id: 'valid', label: 'Valid' }] })
		await store.loadAppNavigation(scope())

		expect(store.actions('team').map(({ label }) => label)).toEqual(labels)
		expect(store.entries('team').map(({ entryId }) => entryId)).toEqual(['7'])
		expect(store.errors('team')).toEqual([])
		expect(loggerError).toHaveBeenCalledWith('Invalid or duplicate Teams create action', expect.objectContaining({ provider: 'example', teamId: 'team' }))
	})

	it.each(['entries', 'createActions'] as const)('logs a malformed %s list and keeps the other list', async (field) => {
		const response = navigationResponse({
			entries: [{ id: '7', label: 'Board', url: '/board' }],
			createActions: [{ id: 'new', label: 'Create' }],
		})
		Reflect.set(response, field, null)
		providers.push({ id: 'example', name: 'Example' })
		getNavigations.mockResolvedValueOnce({
			entries: [{ id: 'example-7', providerId: 'example', entryId: '7' }],
			providers: { example: response },
			errors: [],
		})
		await store.loadAppNavigation(scope())

		expect(store.entries('team').map(({ entryId }) => entryId)).toEqual(field === 'entries' ? [] : ['7'])
		expect(store.actions('team').map(({ label }) => label)).toEqual(field === 'createActions' ? [] : ['Create'])
		expect(store.errors('team')).toEqual([])
		expect(loggerError).toHaveBeenCalledWith(field === 'entries' ? 'Invalid Teams navigation entries' : 'Invalid Teams create actions', { provider: 'example', teamId: 'team' })
	})

	it('does not open a created entry without a resource URL', async () => {
		await loadCreateAction()
		mockCreatedEntry('43', '')

		await store.run(store.actions('team')[0]!)

		expect(input.refresh).toHaveBeenCalledOnce()
		expect(input.open).not.toHaveBeenCalled()
	})

	it('reports a rejected create request without refreshing or opening an entry', async () => {
		await loadCreateAction()
		post.mockRejectedValueOnce(new Error('Forbidden'))
		await store.run(store.actions('team')[0]!)
		expect(getNavigations).toHaveBeenCalledOnce()
		expect(post).toHaveBeenCalledOnce()
		expect(input.refresh).not.toHaveBeenCalled()
		expect(input.open).not.toHaveBeenCalled()
		expect(showError).toHaveBeenCalledOnce()
	})

	it.each([
		[400, 'Invalid action'],
		[403, 'Permission changed'],
	])('shows the reason for a resource creation error (%i)', async (status, message) => {
		await loadCreateAction()
		post.mockRejectedValueOnce({ isAxiosError: true, response: { status, data: { ocs: { meta: { message } } } } })

		await store.run(store.actions('team')[0]!)

		expect(showError).toHaveBeenCalledExactlyOnceWith(message)
		expect(input.refresh).not.toHaveBeenCalled()
		expect(input.open).not.toHaveBeenCalled()
		expect(store.busy).toBe(false)
	})

	it.each([
		{ status: 400, message: '' },
		{ status: 403, message: { detail: 'unexpected' } },
		{ status: 500, message: 'Internal details' },
	])('uses a generic error for an unexpected creation response', async ({ status, message }) => {
		await loadCreateAction()
		post.mockRejectedValueOnce({ isAxiosError: true, response: { status, data: { ocs: { meta: { message } } } } })

		await store.run(store.actions('team')[0]!)

		expect(showError).toHaveBeenCalledExactlyOnceWith('Could not complete the action')
	})

	it('shows a generic error for a non-Axios creation exception', async () => {
		await loadCreateAction()
		post.mockRejectedValueOnce(new Error('Unexpected failure'))

		await store.run(store.actions('team')[0]!)

		expect(showError).toHaveBeenCalledExactlyOnceWith('Could not complete the action')
		expect(loggerError).toHaveBeenCalledWith('Could not create Teams resource', expect.objectContaining({ providerId: 'example', teamId: 'team' }))
	})

	it('does not create a late action after leaving the team', async () => {
		await loadCreateAction()
		const action = store.actions('team')[0]!
		store.unloadTeam('team')
		await store.run(action)
		expect(post).not.toHaveBeenCalled()
	})

	it('hides the action when a refresh reports creation is no longer available', async () => {
		await loadCreateAction()
		getNavigations.mockResolvedValueOnce(batchResponse({ providers: { example: navigationResponse({ entries: [] }) }, errors: [] }))
		await store.loadAppNavigation(scope())
		expect(store.actions('team')).toEqual([])
	})

	it('loads app-owned entries with provider-prefixed IDs', async () => {
		navigation({ entries: [{ id: '7', label: 'Board', url: '/apps/example/7' }] })
		await store.loadAppNavigation(scope())
		expect(store.entries('team')[0]).toMatchObject({ id: 'example-7', providerId: 'example', entryId: '7' })
	})

	it('preserves provider resource emojis in navigation entries', async () => {
		navigation({ entries: [{ id: '7', label: 'Collective', url: '/apps/collectives/7', iconEmoji: '\u{1F4DA}' }] })
		await store.loadAppNavigation(scope())
		expect(store.entries('team')[0]?.icon).toBe('\u{1F4DA}')
	})

	it('loads multiple providers with one batch request per load and no per-provider requests', async () => {
		providers.push({ id: 'example', name: 'Example' }, { id: 'other', name: 'Other' })
		getNavigations.mockResolvedValue(batchResponse({
			entries: [{ id: 'other-8', providerId: 'other', entryId: '8' }, { id: 'home' }, { id: 'example-7', providerId: 'example', entryId: '7' }, { id: 'team-folder' }],
			providers: {
				example: navigationResponse({ entries: [{ id: '7', label: 'Board', url: '/board' }] }),
				other: navigationResponse({ entries: [{ id: '8', label: 'Page', url: '/page' }] }, 'other'),
			},
			errors: [],
		}))
		await store.loadAppNavigation(scope())
		expect(getNavigations).toHaveBeenCalledExactlyOnceWith('team', expect.any(AbortSignal))
		expect(store.entries('team').map((entry) => entry.id)).toEqual(['other-8', 'example-7'])
		await store.loadAppNavigation(scope())
		expect(getNavigations).toHaveBeenCalledTimes(2)
	})

	it('loads the tab order even without app providers', async () => {
		await store.loadAppNavigation(scope())
		expect(getNavigations).toHaveBeenCalledOnce()
		expect(store.allProvidersSettled('team')).toBe(true)
		expect(store.forTeam('team').orderChecked).toBe(true)
	})

	it('settles a failed navigation load without app providers', async () => {
		getNavigations.mockRejectedValueOnce(new Error('offline'))
		await store.loadAppNavigation(scope())
		expect(store.forTeam('team').orderError).toBe(true)
		expect(store.forTeam('team').orderChecked).toBe(false)
	})

	it('keeps returned provider metadata scoped to each team', async () => {
		getNavigations.mockResolvedValueOnce({
			entries: [],
			providers: { example: navigationResponse({ entries: [], createActions: [{ id: 'default', label: 'Add resource' }] }) },
			providerInfo: [{ id: 'example', name: 'First', iconUrl: '/first.svg' }],
			errors: [],
		}).mockResolvedValueOnce({
			entries: [],
			providers: { example: navigationResponse({ entries: [], createActions: [{ id: 'default', label: 'Add resource' }] }) },
			providerInfo: [{ id: 'example', name: 'Second', iconUrl: '/second.svg' }],
			errors: [],
		})
		await store.loadAppNavigation(scope('first'))
		await store.loadAppNavigation(scope('second'))
		expect(store.actions('first')[0]).toMatchObject({ label: 'Add resource', iconUrl: '/first.svg' })
		expect(store.actions('second')[0]).toMatchObject({ label: 'Add resource', iconUrl: '/second.svg' })
	})

	it('prioritizes Collectives and Deck actions, then sorts by app name', async () => {
		providers.push(
			{ id: 'alpha', name: 'Zebra' },
			{ id: 'deck', name: 'Deck' },
			{ id: 'collectives', name: 'Collectives' },
			{ id: 'zebra', name: 'Alpha' },
			{ id: 'files', name: 'Files' },
		)
		getNavigations.mockResolvedValueOnce(batchResponse({
			providers: Object.fromEntries(providers.map(({ id }) => [id, navigationResponse({ entries: [], createActions: [{ id: 'default', label: 'Add resource' }] }, id)])),
			errors: [],
		}))
		await store.loadAppNavigation(scope())
		expect(store.actions('team').map(({ id }) => id)).toEqual(['collectives', 'deck', 'zebra', 'files', 'alpha'].map((id) => `add-action-${JSON.stringify([id, 'default'])}`))
		expect(store.teams.team!.providerInfo.map(({ id }) => id)).toEqual(['alpha', 'deck', 'collectives', 'zebra', 'files'])
	})

	it('retains failed provider metadata for subsequent request failures', async () => {
		await loadCreateAction()
		getNavigations.mockResolvedValueOnce({ entries: [], providers: {}, providerInfo: [], errors: ['example'] })
			.mockRejectedValueOnce(new Error('offline'))
		await store.loadAppNavigation(scope())
		await store.loadAppNavigation(scope())
		expect(store.errors('team')).toEqual(['example'])
		expect(store.actions('team')).toEqual([])
	})

	it.each(['reported', 'missing'])('isolates a %s provider failure in a batch', async (failure) => {
		providers.push({ id: 'broken', name: 'Broken' }, { id: 'example', name: 'Example' })
		getNavigations.mockResolvedValueOnce(batchResponse({
			providers: { example: navigationResponse({ entries: [{ id: '7', label: 'Board', url: '/board' }] }) },
			errors: failure === 'reported' ? ['broken'] : [],
		}))
		await store.loadAppNavigation(scope())
		expect(getNavigations).toHaveBeenCalledOnce()
		expect(store.errors('team')).toEqual(['broken'])
		expect(store.entries('team').map((entry) => entry.id)).toEqual(['example-7'])
		expect(store.allProvidersSettled('team')).toBe(true)
	})

	it('reports a failed batch request after providers were loaded', async () => {
		providers.push({ id: 'example', name: 'Example' }, { id: 'other', name: 'Other' })
		getNavigations.mockResolvedValueOnce(batchResponse({ providers: {
			example: navigationResponse({ entries: [] }),
			other: navigationResponse({ entries: [] }, 'other'),
		}, errors: [] })).mockRejectedValueOnce(new Error('offline'))
		await store.loadAppNavigation(scope())
		await store.loadAppNavigation(scope())
		expect(getNavigations).toHaveBeenCalledTimes(2)
		expect(store.errors('team')).toEqual(['example', 'other'])
		expect(store.allProvidersSettled('team')).toBe(true)
	})

	it('isolates a failed provider without leaving navigation pending', async () => {
		getNavigations.mockResolvedValueOnce({ entries: [], providers: {}, providerInfo: [], errors: ['broken'] })
		await store.loadAppNavigation(scope())
		expect(store.allProvidersSettled('team')).toBe(true)
		expect(store.errors('team')).toEqual(['broken'])
		expect(store.entries('team')).toEqual([])
	})

	it('skips and logs unsafe URLs without hiding valid entries and actions', async () => {
		navigation({
			entries: [
				{ id: '1', label: 'Bad', url: 'javascript:alert(1)' },
				{ id: '2', label: 'Malformed', url: 'http://[' },
				{ id: '3', label: 'Good', url: '/good' },
			],
			createActions: [{ id: 'new', label: 'Create' }],
		})
		await store.loadAppNavigation(scope())
		expect(store.errors('team')).toEqual([])
		expect(store.entries('team').map(({ entryId }) => entryId)).toEqual(['3'])
		expect(store.actions('team').map(({ label }) => label)).toEqual(['Create'])
		expect(loggerError).toHaveBeenCalledTimes(2)
		expect(loggerError).toHaveBeenCalledWith('Unsafe Teams navigation URL', { provider: 'example', teamId: 'team', index: 0 })
	})

	it('resolves only explicitly configured reference URLs before marking navigation ready', async () => {
		navigation({ entries: [
			{ id: '1', label: 'Preview', url: '/open/1', referenceUrl: '/reference/1' },
			{ id: '2', label: 'Link', url: '/apps/example' },
		] })
		const reference = { accessible: true, richObjectType: 'file', richObject: {}, openGraphObject: { id: '1', name: 'Preview', description: null, thumb: null, link: '/reference/1' } }
		const { promise, resolve } = Promise.withResolvers<Awaited<ReturnType<typeof resolveTeamReferences>>>()
		resolveReferences.mockReturnValueOnce(promise)
		const loading = store.loadAppNavigation(scope())
		await vi.waitFor(() => expect(resolveReferences).toHaveBeenCalledWith(['/reference/1'], expect.any(AbortSignal)))
		expect(store.allProvidersSettled('team')).toBe(false)
		resolve({ [new URL('/reference/1', window.location.href).href]: reference })
		await loading
		expect(store.errors('team')).toEqual([])
		expect(store.entries('team')[0]?.reference).toEqual(reference)
		expect(store.entries('team')[1]?.reference).toBeUndefined()
		expect(store.entries('team')[1]?.referenceUrl).toBeUndefined()
	})

	it('resolves a separate reference URL while retaining the navigation URL', async () => {
		navigation({ entries: [
			{ id: '1', label: 'Preview', url: '/open/1', referenceUrl: '/reference/1' },
			{ id: '2', label: 'Legacy', url: '/open/2' },
		] })
		const reference = { accessible: true, richObjectType: 'file', richObject: {}, openGraphObject: { id: '1', name: 'Preview', description: null, thumb: null, link: '/reference/1' } }
		resolveReferences.mockResolvedValueOnce({ [new URL('/reference/1', window.location.href).href]: reference })
		await store.loadAppNavigation(scope())
		expect(resolveReferences).toHaveBeenCalledWith(['/reference/1'], expect.any(AbortSignal))
		expect(store.entries('team')[0]).toMatchObject({ href: '/open/1', referenceUrl: '/reference/1', reference })
		expect(store.entries('team')[1]).toMatchObject({ href: '/open/2' })
		expect(store.entries('team')[1]?.reference).toBeUndefined()
	})

	it('rejects unsafe reference URLs', async () => {
		navigation({ entries: [{ id: '1', label: 'Bad', url: '/open', referenceUrl: 'javascript:alert(1)' }] })
		await store.loadAppNavigation(scope())
		expect(store.errors('team')).toEqual([])
		expect(store.entries('team')).toEqual([])
		expect(loggerError).toHaveBeenCalledWith('Unsafe Teams navigation URL', expect.objectContaining({ provider: 'example', teamId: 'team' }))
	})

	it('keeps links usable when reference resolution fails', async () => {
		navigation({ entries: [{ id: '1', label: 'Preview', url: '/f/1', referenceUrl: '/reference/1' }] })
		resolveReferences.mockRejectedValueOnce(new Error('offline'))
		await store.loadAppNavigation(scope())
		expect(store.errors('team')).toEqual([])
		expect(store.entries('team')[0]).toMatchObject({ href: '/f/1', referenceUrl: '/reference/1', reference: undefined })
	})

	it('ignores a reference response after leaving the team', async () => {
		navigation({ entries: [{ id: '1', label: 'Preview', url: '/f/1', referenceUrl: '/reference/1' }] })
		const { promise, resolve } = Promise.withResolvers<Awaited<ReturnType<typeof resolveTeamReferences>>>()
		resolveReferences.mockReturnValueOnce(promise)
		const loading = store.loadAppNavigation(scope())
		await vi.waitFor(() => expect(resolveReferences).toHaveBeenCalledOnce())
		const signal = resolveReferences.mock.calls[0]![1]
		store.unloadTeam('team')
		expect(signal.aborted).toBe(true)
		resolve({})
		await loading
		expect(store.entries('team')).toEqual([])
	})

	it('aborts a team scope and ignores its late results on unload', async () => {
		const { promise, resolve: complete } = Promise.withResolvers<Awaited<ReturnType<typeof getNavigations>>>()
		providers.push({ id: 'example', name: 'Example' }, { id: 'other', name: 'Other' })
		getNavigations.mockReturnValueOnce(promise)
		store.slot('old').pages = [{ fileId: 1, title: 'Cached', filePath: '/cached.md' }]
		const loading = store.loadAppNavigation(scope('old'))
		const signal = getNavigations.mock.calls[0]![1]
		store.unloadTeam('old')
		complete(batchResponse({ providers: { example: navigationResponse({ entries: [] }), other: navigationResponse({ entries: [] }) }, errors: [] }))
		await loading
		expect(signal.aborted).toBe(true)
		expect(store.entries('old')).toEqual([])
		expect(store.forTeam('old').orderChecked).toBe(false)
		expect(store.forTeam('old').pages.map(({ title }) => title)).toEqual(['Cached'])
	})

	it('keeps actions usable after their refresh, including open', async () => {
		await loadCreateAction()
		mockCreatedEntry('new', '/new')
		await store.actions('team')[0]!.run()
		expect(input.open).toHaveBeenCalledWith('example', 'new')
	})

	it('keeps the previous navigation and context active during refresh', async () => {
		const { promise, resolve: complete } = Promise.withResolvers<Awaited<ReturnType<typeof getNavigations>>>()
		providers.push({ id: 'example', name: 'Example' })
		getNavigations.mockResolvedValueOnce(batchResponse({ providers: { example: navigationResponse({ entries: [{ id: 'old', label: 'Old', url: '/old' }] }) }, errors: [] }))
			.mockReturnValueOnce(promise)
		await store.loadAppNavigation(input)
		const oldSignal = getNavigations.mock.calls[0]![1]
		const refreshing = store.loadAppNavigation(input)

		expect(store.entries('team').map((entry) => entry.entryId)).toEqual(['old'])
		expect(store.allProvidersSettled('team')).toBe(false)
		expect(store.providerReady('team', 'example')).toBe(true)
		expect(getNavigations.mock.calls[1]![1]).toBe(oldSignal)

		expect(getNavigations).toHaveBeenCalledTimes(2)
		complete(batchResponse({ providers: { example: navigationResponse({ entries: [{ id: 'new', label: 'New', url: '/new' }] }) }, errors: [] }))
		await refreshing
		expect(store.entries('team').map((entry) => entry.entryId)).toEqual(['new'])
	})

	it('keeps the last valid entries when a selected provider fails during refresh', async () => {
		navigation({ entries: [{ id: 'old', label: 'Old', url: '/old' }] })
		await store.loadAppNavigation(scope())
		getNavigations.mockResolvedValueOnce({
			entries: [{ id: 'home' }, { id: 'example-old', providerId: 'example', entryId: 'old' }, { id: 'team-folder' }],
			providers: {},
			errors: ['example'],
		})

		await store.loadAppNavigation(scope())

		expect(store.entries('team').map(({ id }) => id)).toEqual(['example-old'])
		expect(store.errors('team')).toEqual(['example'])
		expect(store.forTeam('team').tabOrder.map(({ id }) => id)).toEqual(['home', 'example-old', 'team-folder'])
	})

	it('ignores a batch response superseded by a newer refresh', async () => {
		const { promise, resolve: complete } = Promise.withResolvers<Awaited<ReturnType<typeof getNavigations>>>()
		providers.push({ id: 'example', name: 'Example' })
		getNavigations.mockReturnValueOnce(promise).mockResolvedValueOnce({
			entries: [{ id: 'home' }, { id: 'example-new', providerId: 'example', entryId: 'new' }],
			providers: { example: navigationResponse({ entries: [{ id: 'new', label: 'New', url: '/new' }] }) },
			errors: [],
		})
		const oldLoad = store.loadAppNavigation(scope())
		await store.loadAppNavigation(scope())
		complete({ entries: [{ id: 'example-old', providerId: 'example', entryId: 'old' }, { id: 'home' }], providers: { example: navigationResponse({ entries: [{ id: 'old', label: 'Old', url: '/old' }] }) }, errors: [] })
		await oldLoad
		expect(store.entries('team').map((entry) => entry.entryId)).toEqual(['new'])
		expect(store.forTeam('team').tabOrder).toEqual([{ id: 'home' }, { id: 'example-new', providerId: 'example', entryId: 'new' }])
		expect(store.errors('team')).toEqual([])
	})

	it('reports action failures explicitly', async () => {
		await store.run({
			id: 'bad',
			label: 'Bad',
			run: async () => {
				throw new Error('failed')
			},
		})
		expect(showError).toHaveBeenCalled()
		expect(store.busy).toBe(false)
	})

	it('refreshes a team without providers and ignores it after unload', async () => {
		await store.loadAppNavigation(input)
		await store.refresh('team')
		expect(input.refresh).toHaveBeenCalledOnce()
		store.unloadTeam('team')
		await store.refresh('team')
		expect(input.refresh).toHaveBeenCalledOnce()
	})

	it('does not execute another action while the current action is pending', async () => {
		const { promise: pending, resolve: finish } = Promise.withResolvers<void>()
		const second = vi.fn()
		const first = store.run({ id: 'first', label: 'First', run: () => pending })
		expect(store.busy).toBe(true)
		await store.run({ id: 'second', label: 'Second', run: second })
		expect(second).not.toHaveBeenCalled()
		finish()
		await first
		expect(store.busy).toBe(false)
	})

	it('does not offer stale create actions during a refresh or after it fails', async () => {
		navigation({ entries: [{ id: '42', label: 'Candidate', url: '/candidate' }], createActions: [{ id: 'default', label: 'Add resource' }] })
		await store.loadAppNavigation(scope())
		getNavigations.mockRejectedValueOnce(new Error('offline'))
		const refreshing = store.loadAppNavigation(scope())
		expect(store.actions('team')).toEqual([])
		await refreshing
		expect(store.actions('team')).toEqual([])
	})

	it('shows provider entries even when the provider has no create action', async () => {
		navigation({ entries: [{ id: '42', label: 'Pinned', url: '/pinned' }] })
		await store.loadAppNavigation(scope())
		expect(store.entries('team').map(({ entryId }) => entryId)).toEqual(['42'])
		expect(store.actions('team')).toEqual([])
	})

	it('reports registered providers as pending until their team has been loaded', async () => {
		navigation({ entries: [] })
		expect(store.allProvidersSettled('fresh-team')).toBe(false)
		expect(store.providerReady('fresh-team', 'example')).toBe(false)
		expect(store.entries('fresh-team')).toEqual([])
		expect(store.actions('fresh-team')).toEqual([])
		expect(store.errors('fresh-team')).toEqual([])
		await store.loadAppNavigation(scope('fresh-team'))
		expect(store.allProvidersSettled('fresh-team')).toBe(true)
	})

	it('uses the provider action label and app icon', async () => {
		navigation({ entries: [], createActions: [{ id: 'default', label: 'Add resource' }] })
		providers[0]!.iconUrl = '/apps/example/img/app.svg'
		await store.loadAppNavigation(scope())
		expect(store.actions('team')[0]).toMatchObject({ label: 'Add resource', iconUrl: '/apps/example/img/app.svg' })
	})

	it('accepts navigation entries when provider metadata has a different ID', async () => {
		providers.push({ id: 'example', name: 'Example' })
		getNavigations.mockResolvedValueOnce(batchResponse({
			providers: {
				example: navigationResponse({ entries: [{ id: '42', label: 'Entry', url: '/entry' }] }, 'different'),
			},
			errors: [],
		}))

		await store.loadAppNavigation(scope())

		expect(store.errors('team')).toEqual([])
		expect(store.entries('team').map(({ entryId }) => entryId)).toEqual(['42'])
	})

	it('shows navigation entries with long IDs and control characters', async () => {
		const id = `${'x'.repeat(65)}\n\0`
		navigation({ entries: [{ id, label: 'Entry', url: '/entry' }] })

		await store.loadAppNavigation(scope())

		expect(store.entries('team').map(({ entryId }) => entryId)).toEqual([id])
		expect(store.errors('team')).toEqual([])
		expect(loggerError).not.toHaveBeenCalled()
	})

	it.each([
		{ entries: [{ id: '', label: 'Missing ID', url: '/bad' }] },
		{ entries: [{ id: '42', label: '', url: '/bad' }] },
		{ entries: [{ id: '42', label: 'Missing URL', url: '' }] },
		{ entries: [{ id: '42', label: 'First', url: '/first' }, { id: '42', label: 'Duplicate', url: '/duplicate' }] },
	])('skips and logs malformed or duplicate provider navigation: %j', async ({ entries }) => {
		const response = navigationResponse({ entries: [...entries, { id: 'valid', label: 'Valid', url: '/valid' }] })
		providers.push({ id: 'example', name: 'Example' })
		getNavigations.mockResolvedValueOnce(batchResponse({
			entries: [...new Set([...entries.map(({ id }) => id), 'valid'])].map((id) => ({ id: navigationId('example', id), providerId: 'example', entryId: id })),
			providers: { example: response },
			errors: [],
		}))
		await store.loadAppNavigation(scope())
		expect(store.errors('team')).toEqual([])
		expect(store.entries('team').map(({ entryId }) => entryId)).toEqual(entries.length === 2 ? ['42', 'valid'] : ['valid'])
		expect(loggerError).toHaveBeenCalledWith('Invalid or duplicate Teams navigation entry', expect.objectContaining({ provider: 'example', teamId: 'team' }))
	})
})
