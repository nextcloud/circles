/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { OcsResponse, TeamFolder, TeamPage } from './api.ts'
import type { SharedResource, TeamAppNavigationAction, TeamAppNavigationDescriptor, TeamAppNavigationsResponse, TeamAppScope, TeamNavigationEntryRef, TeamNavigationState, TeamOwnedResourceProvider } from './types.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { defineStore } from 'pinia'
import { markRaw, reactive } from 'vue'
import { logger } from '../logger.ts'
import { fetchTabOrder, fetchTeamPages, fetchTeamResources, getTeamFolder, resolveTeamReferences, saveTabOrder, upgradeTeamFolder } from './api.ts'

const prioritizedProviderIds = ['collectives', 'deck']

/**
 * The shared resource state of one team: its team folder, the resources
 * shared to it, its pages and the navigation tab order.
 */
export interface TeamResources {
	folder: TeamFolder | null
	/** The folder probe finished; `folder` is authoritative (may be null). */
	folderChecked: boolean
	/** The folder probe failed; `folder` is unknown, not absent. */
	folderError: boolean
	resources: SharedResource[]
	resourcesChecked: boolean
	pages: TeamPage[]
	pagesChecked: boolean
	pagesError: boolean
	tabOrder: TeamNavigationEntryRef[]
	orderChecked: boolean
	/** The order fetch failed; `tabOrder` is unknown, not empty. */
	orderError: boolean
}

type TeamResourceSlot = Omit<TeamResources, 'tabOrder'> & {
	navigation: Pick<TeamAppNavigationsResponse, 'entries' | 'order'>
}

const EMPTY_SLOT = Object.freeze<TeamResourceSlot>({
	folder: null,
	folderChecked: false,
	folderError: false,
	resources: [],
	resourcesChecked: false,
	pages: [],
	pagesChecked: false,
	pagesError: false,
	navigation: { entries: [{ id: 'team-folder' }, { id: 'home' }], order: [] },
	orderChecked: false,
	orderError: false,
})

/**
 * Store holding per-team resources and app navigation, keyed by team id. Writes always
 * land in the slot of the team they were requested for, so late responses
 * from a previous team can never corrupt the currently shown team.
 *
 * The initial load is owned by the team page (the route component of the
 * team scope); the sidebar and the views only read the store. The ensure*
 * actions are also called for targeted refreshes after mutations.
 *
 * The ensure* actions report errors through the slot. The createFolder and
 * saveOrder actions throw so the calling component can toast.
 */
export const useTeamResourcesStore = defineStore('teamResources', {
	state: () => ({
		slots: {} as Record<string, TeamResourceSlot>,
		teams: {} as Record<string, TeamNavigationState>,
		busy: false,
	}),

	getters: {
		/**
		 * The (possibly not yet loaded) resource state of a team.
		 *
		 * @param state - The store state
		 */
		forTeam(state) {
			return (teamId: string): TeamResources => {
				const slot = state.slots[teamId] ?? EMPTY_SLOT
				return { ...slot, tabOrder: navigationOrder(slot) }
			}
		},
		entries: (state) => (teamId: string) => navigationOrder(state.slots[teamId] ?? EMPTY_SLOT).flatMap((item) => {
			if (!('providerId' in item)) {
				return []
			}
			const team = state.teams[teamId]
			const entry = team?.providers[item.providerId]?.entries.find((entry) => entry.id === item.entryId)
			return entry
				? [{
						...entry,
						navigationId: item.id,
						providerId: item.providerId,
						reference: entry.referenceUrl
							? team.references[new URL(entry.referenceUrl, window.location.href).href] ?? undefined
							: undefined,
					}]
				: []
		}),
		allProvidersSettled: (state) => (teamId: string): boolean => state.teams[teamId]?.loading === false,
		providerReady: (state) => (teamId: string, providerId: string): boolean => !!state.teams[teamId]?.providers[providerId],
		errors: (state) => (teamId: string): string[] => state.teams[teamId]?.errors ?? [],
	},

	actions: {
		actions(teamId: string): TeamAppNavigationAction[] {
			const team = this.teams[teamId]
			if (!team?.scope.isAdmin || team.loading) {
				return []
			}
			return sortTeamOwnedResourceProviders(team.providerInfo).flatMap((provider) => {
				const navigation = team.providers[provider.id]
				if (team.errors.includes(provider.id) || !navigation) {
					return []
				}
				return navigation.createActions.map((action) => ({
					id: `add-action-${JSON.stringify([provider.id, action.id])}`,
					label: action.label,
					iconSvg: provider.iconSvg,
					run: () => this.createResource(provider.id, team.scope, team.controller.signal, action.id),
				}))
			})
		},
		/**
		 * The mutable slot of a team, created on first access.
		 *
		 * @param teamId - The team the slot belongs to
		 */
		slot(teamId: string) {
			if (!this.slots[teamId]) {
				this.slots[teamId] = { ...EMPTY_SLOT }
			}
			return this.slots[teamId]
		},

		/**
		 * Load the team folder and shared resources. Navigation order is loaded
		 * together with app navigation by loadAppNavigation.
		 *
		 * @param teamId - The team to load
		 * @param refresh - Refetch data already in the cache
		 */
		async loadTeam(teamId: string, refresh = false): Promise<void> {
			await Promise.all([
				this.ensureFolder(teamId, refresh).then(() => this.ensurePages(teamId, refresh)),
				this.ensureResources(teamId, refresh),
			])
		},

		/**
		 * Probe for the team folder unless already known.
		 *
		 * @param teamId - The team to probe
		 * @param refresh - Refetch even when cached
		 */
		async ensureFolder(teamId: string, refresh = false): Promise<void> {
			const slot = this.slot(teamId)
			if (slot.folderChecked && !refresh) {
				return
			}
			try {
				slot.folder = await getTeamFolder(teamId)
				slot.folderChecked = true
				slot.folderError = false
			} catch (error) {
				logger.error('Could not load the team folder', { error, teamId })
				slot.folderError = true
			}
		},

		/**
		 * Load the resources shared to the team unless already known.
		 *
		 * @param teamId - The team to load resources for
		 * @param refresh - Refetch even when cached
		 */
		async ensureResources(teamId: string, refresh = false): Promise<void> {
			const slot = this.slot(teamId)
			if (slot.resourcesChecked && !refresh) {
				return
			}
			try {
				slot.resources = await fetchTeamResources(teamId)
				slot.resourcesChecked = true
			} catch (error) {
				logger.error('Could not load the team resources', { error, teamId })
			}
		},

		/**
		 * Load the team pages unless already known. Probes the folder first
		 * when needed — pages are the markdown files in the team folder.
		 *
		 * @param teamId - The team to load pages for
		 * @param refresh - Refetch the pages even when cached
		 */
		async ensurePages(teamId: string, refresh = false): Promise<void> {
			const slot = this.slot(teamId)
			if (slot.pagesChecked && !refresh) {
				return
			}
			await this.ensureFolder(teamId)
			if (!slot.folder) {
				slot.pages = []
				slot.pagesChecked = slot.folderChecked
				slot.pagesError = slot.folderError
				return
			}
			try {
				slot.pages = await fetchTeamPages(slot.folder.mountPoint)
				slot.pagesChecked = true
				slot.pagesError = false
			} catch (error) {
				logger.error('Could not load the team pages', { error, teamId })
				slot.pages = []
				slot.pagesError = true
			}
		},

		/**
		 * Create the team folder and record it. Throws on failure.
		 *
		 * @param teamId - The team to create the folder for
		 */
		async createFolder(teamId: string): Promise<TeamFolder> {
			const folder = await upgradeTeamFolder(teamId)
			const slot = this.slot(teamId)
			slot.folder = folder
			slot.folderChecked = true
			slot.folderError = false
			// A fresh folder has no pages yet.
			slot.pages = []
			slot.pagesChecked = true
			slot.pagesError = false
			return folder
		},

		/**
		 * Persist a new navigation order, applying it optimistically and
		 * rolling back on failure. Throws on failure.
		 *
		 * @param teamId - The team the order belongs to
		 * @param order - The entries in their new order
		 */
		async saveOrder(teamId: string, order: TeamNavigationEntryRef[]): Promise<void> {
			const slot = this.slot(teamId)
			const previous = slot.navigation
			slot.navigation = { entries: order, order: order.map(({ id }) => id) }
			try {
				await saveTabOrder(teamId, slot.navigation.order)
			} catch (error) {
				slot.navigation = previous
				throw error
			}
		},
		async loadAppNavigation(scope: TeamAppScope): Promise<void> {
			const { teamId } = scope
			const previous = this.teams[teamId]
			const team = reactive<TeamNavigationState>({
				scope,
				controller: previous?.controller ?? markRaw(new AbortController()),
				providers: previous?.providers ?? {},
				providerInfo: previous?.providerInfo ?? [],
				references: previous?.references ?? {},
				loading: true,
				errors: [],
			})
			this.teams[teamId] = team
			const signal = team.controller.signal
			const resourceState = this.slot(teamId)
			let result: TeamAppNavigationsResponse
			try {
				result = await fetchTabOrder(teamId, signal)
			} catch (error) {
				if (this.teams[teamId] === team) {
					resourceState.orderError = true
					team.errors = team.providerInfo.map(({ id }) => id)
					team.loading = false
					logger.error('Could not load Teams navigation', { teamId, error })
				}
				return
			}
			if (this.teams[teamId] !== team) {
				return
			}
			resourceState.navigation = { entries: result.entries, order: result.order }
			resourceState.orderChecked = true
			resourceState.orderError = false

			const providers = { ...team.providers }
			const errors: string[] = [...result.errors]
			const providerInfo = [
				...result.providerInfo,
				...team.providerInfo.filter(({ id }) => errors.includes(id) && !result.providerInfo.some((provider) => provider.id === id)),
			]
			for (const { id } of result.providerInfo) {
				try {
					const navigation = result.providers[id]
					if (result.errors.includes(id) || !navigation) {
						throw new Error('Teams app provider navigation is unavailable')
					}
					providers[id] = filterNavigation(id, teamId, navigation)
				} catch (error) {
					if (!errors.includes(id)) {
						errors.push(id)
					}
					logger.error('Could not load Teams app navigation', { provider: id, teamId, error })
				}
			}
			const references: TeamNavigationState['references'] = {}
			const urls = result.entries.flatMap((item) => {
				if (!('providerId' in item)) {
					return []
				}
				const url = providers[item.providerId]?.entries.find(({ id }) => id === item.entryId)?.referenceUrl
				if (!url) {
					return []
				}
				if (errors.includes(item.providerId)) {
					const href = new URL(url, window.location.href).href
					references[href] = team.references[href] ?? null
					return []
				}
				return [url]
			})
			if (urls.length) {
				try {
					Object.assign(references, await resolveTeamReferences(urls, signal))
				} catch (error) {
					if (this.teams[teamId] === team) {
						logger.warn('Could not resolve Teams navigation references; opening resources as links', { teamId, error })
					}
				}
			}
			if (this.teams[teamId] === team) {
				Object.assign(team, { providers, providerInfo, references, errors, loading: false })
			}
		},
		async refresh(teamId: string): Promise<void> {
			await this.teams[teamId]?.scope.refresh()
		},
		async createResource(providerId: string, scope: TeamAppScope, signal: AbortSignal, actionId: string): Promise<void> {
			signal.throwIfAborted()
			const { teamId } = scope
			const order = this.forTeam(teamId).tabOrder.map(({ id }) => id)
			const url = generateOcsUrl('apps/circles/teams/{teamId}/apps/{providerId}/resources', { teamId, providerId })
			let resourceId: string
			try {
				const { data } = await axios.post<OcsResponse<string>>(url, { order, actionId }, { signal })
				resourceId = data.ocs.data
			} catch (error) {
				let message: unknown
				if (isAxiosError<{ ocs?: { meta?: { message?: unknown } } }>(error)
					&& (error.response?.status === 400 || error.response?.status === 403)) {
					message = error.response.data?.ocs?.meta?.message
				}
				logger.error('Could not create Teams resource', { providerId, teamId, error })
				showError(typeof message === 'string' && message.trim() !== '' ? message : t('circles', 'Could not complete the action'))
				return
			}
			signal.throwIfAborted()
			await scope.refresh()
			signal.throwIfAborted()
			if (this.entries(teamId).some((entry) => entry.providerId === providerId && entry.id === resourceId && entry.url)) {
				scope.open(providerId, resourceId)
			}
		},
		async renameResource(teamId: string, providerId: string, entryId: string, name: string): Promise<void> {
			await axios.put(generateOcsUrl('apps/circles/teams/{teamId}/apps/{providerId}/resources/{resourceId}', { teamId, providerId, resourceId: entryId }), { name })
			await this.refreshResource(teamId, providerId)
		},
		async deleteResource(teamId: string, providerId: string, entryId: string): Promise<void> {
			await axios.delete(generateOcsUrl('apps/circles/teams/{teamId}/apps/{providerId}/resources/{resourceId}', { teamId, providerId, resourceId: entryId }))
		},
		async refreshResource(teamId: string, providerId: string): Promise<void> {
			await this.refresh(teamId)
			if (this.forTeam(teamId).orderError || this.errors(teamId).includes(providerId)) {
				throw new Error('Could not refresh resource navigation')
			}
		},
		unloadTeam(teamId: string): void {
			this.teams[teamId]?.controller.abort()
			delete this.teams[teamId]
		},
		async run(action: TeamAppNavigationAction): Promise<void> {
			if (this.busy) {
				return
			}
			this.busy = true
			try {
				await action.run()
			} catch (error) {
				logger.error('Teams app action failed', { action: action.id, error })
				showError(t('circles', 'Could not complete the action'))
			} finally {
				this.busy = false
			}
		},
	},
})

export type TeamNavigationResource = ReturnType<ReturnType<typeof useTeamResourcesStore>['entries']>[number]

/**
 * Merge native pages into the server navigation in saved order.
 *
 * @param slot Team resource state
 */
function navigationOrder(slot: TeamResourceSlot): TeamNavigationEntryRef[] {
	const { navigation, pages } = slot
	const byId = new Map(navigation.entries.map((entry) => [entry.id, entry]))
	for (const page of pages) {
		const id = `page-${page.fileId}` as const
		byId.set(id, { id })
	}
	const remaining = [...byId.keys()].filter((id) => id !== 'home')
	const ids = new Set([...navigation.order, 'team-folder', ...remaining, 'home'])
	return [...ids].flatMap((id) => byId.get(id) ?? [])
}

/**
 * Sort provider descriptors for the creation menu.
 *
 * @param providers Providers returned with team navigation
 */
function sortTeamOwnedResourceProviders(providers: TeamOwnedResourceProvider[]): TeamOwnedResourceProvider[] {
	return [...providers]
		.sort((a, b) => {
			const aPriority = prioritizedProviderIds.indexOf(a.id)
			const bPriority = prioritizedProviderIds.indexOf(b.id)
			const priorityDifference = (aPriority === -1 ? prioritizedProviderIds.length : aPriority)
				- (bPriority === -1 ? prioritizedProviderIds.length : bPriority)
			return priorityDifference || a.name.localeCompare(b.name) || a.id.localeCompare(b.id)
		})
}

/**
 * @param providerId Owning app ID
 * @param teamId Team being loaded
 * @param navigation App-owned navigation and optional create action
 */
function filterNavigation(providerId: string, teamId: string, navigation: TeamAppNavigationDescriptor): TeamAppNavigationDescriptor {
	let { entries, createActions } = navigation
	if (!Array.isArray(entries)) {
		logger.error('Invalid Teams navigation entries', { provider: providerId, teamId })
		entries = []
	}
	if (!Array.isArray(createActions)) {
		logger.error('Invalid Teams create actions', { provider: providerId, teamId })
		createActions = []
	}
	const actionIds = new Set<string>()
	createActions = createActions.filter((action, index) => {
		if (!action || typeof action.id !== 'string' || !action.id.trim()
			|| actionIds.has(action.id)
			|| typeof action.label !== 'string' || !action.label.trim()) {
			logger.error('Invalid or duplicate Teams create action', { provider: providerId, teamId, index })
			return false
		}
		actionIds.add(action.id)
		return true
	})
	const ids = new Set<string>()
	entries = entries.filter((entry, index) => {
		if (!entry || typeof entry.id !== 'string' || !entry.id || ids.has(entry.id)
			|| typeof entry.label !== 'string' || !entry.label || typeof entry.url !== 'string' || !entry.url) {
			logger.error('Invalid or duplicate Teams navigation entry', { provider: providerId, teamId, index })
			return false
		}
		if ((entry.referenceUrl !== undefined && entry.referenceUrl !== null && (typeof entry.referenceUrl !== 'string' || !entry.referenceUrl))
			|| ![entry.url, entry.referenceUrl, entry.iconURL].every(isSafeNavigationUrl)) {
			logger.error('Unsafe Teams navigation URL', { provider: providerId, teamId, index })
			return false
		}
		ids.add(entry.id)
		return true
	})
	return { entries, createActions }
}

/**
 * @param url Navigation, reference, or icon URL
 */
function isSafeNavigationUrl(url: unknown): boolean {
	if (url === undefined || url === null || url === '') {
		return true
	}
	return typeof url === 'string' && URL.canParse(url, window.location.href)
		&& ['https:', 'http:'].includes(new URL(url, window.location.href).protocol)
}
