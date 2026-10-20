/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { TeamAppNavigationAction, TeamAppNavigationResponse, TeamAppNavigationsResponse, TeamOwnedResourceProvider, TeamReference } from './types.ts'

import { mdiPlus } from '@mdi/js'
import axios, { isAxiosError } from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { defineStore } from 'pinia'
import { markRaw, reactive } from 'vue'
import { logger } from '../../logger.ts'
import { getTeamAppNavigations, resolveTeamReferences } from '../api.ts'
import { useTeamResourcesStore } from '../resourcesStore.ts'

const prioritizedProviderIds = ['collectives', 'deck']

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

export interface AppNavigationEntry {
	id: string
	label: string
	href: string
	referenceUrl?: string | null
	icon?: string
	iconSvg?: string
	iconURL?: string
	reference?: TeamReference
	providerId: string
	entryId: string
	canRename?: boolean
	canDelete?: boolean
}

export interface TeamAppScope {
	teamId: string
	isAdmin: boolean
	refresh: () => Promise<void>
	open: (providerId: string, entryId: string) => void
}

interface TeamNavigationState {
	scope: TeamAppScope
	controller: AbortController
	providers: Record<string, TeamAppNavigationResponse>
	providerInfo: TeamOwnedResourceProvider[]
	references: Record<string, TeamReference | null>
	loading: boolean
	errors: string[]
}

/**
 *
 * @param providerId Owning app ID
 * @param entryId App-local resource ID
 */
export function navigationId(providerId: string, entryId: string): string {
	return `${providerId}-${entryId}`
}

export const useTeamAppsStore = defineStore('teamApps', {
	state: () => ({
		teams: {} as Record<string, TeamNavigationState>,
		busy: false,
	}),
	getters: {
		entries: (state) => (teamId: string): AppNavigationEntry[] => useTeamResourcesStore().forTeam(teamId).navigation.flatMap((item) => {
			if (!('providerId' in item)) {
				return []
			}
			const team = state.teams[teamId]
			const entry = team?.providers[item.providerId]?.entries.find((entry) => entry.id === item.entryId)
			return entry
				? [{
						...item,
						label: entry.label,
						href: entry.url,
						referenceUrl: entry.referenceUrl,
						icon: entry.iconEmoji || undefined,
						iconSvg: entry.iconSvg || (!entry.iconURL ? entry.provider.icon : undefined) || undefined,
						iconURL: entry.iconURL || undefined,
						canRename: entry.canRename === true,
						canDelete: entry.canDelete === true,
						reference: entry.referenceUrl
							? team.references[new URL(entry.referenceUrl, window.location.href).href] ?? undefined
							: undefined,
					}]
				: []
		}),
		actions: (state) => (teamId: string): TeamAppNavigationAction[] => sortTeamOwnedResourceProviders(state.teams[teamId]?.providerInfo ?? []).flatMap((provider) => {
			const team = state.teams[teamId]
			const navigation = team?.providers[provider.id]
			if (!team?.scope.isAdmin || team.loading || team.errors.includes(provider.id) || !navigation) {
				return []
			}
			return navigation.createActions.map((action) => ({
				id: `add-action-${JSON.stringify([provider.id, action.id])}`,
				label: action.label,
				iconUrl: provider.iconUrl,
				icon: mdiPlus,
				run: () => createResource(provider.id, team.scope, team.controller.signal, action.id),
			}))
		}),
		allProvidersSettled: (state) => (teamId: string): boolean => state.teams[teamId]?.loading === false,
		providerReady: (state) => (teamId: string, providerId: string): boolean => !!state.teams[teamId]?.providers[providerId],
		errors: (state) => (teamId: string): string[] => state.teams[teamId]?.errors ?? [],
	},
	actions: {
		async loadTeam(scope: TeamAppScope): Promise<void> {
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
			const resources = useTeamResourcesStore()
			const resourceState = resources.slot(teamId)
			let result: TeamAppNavigationsResponse
			try {
				result = await getTeamAppNavigations(teamId, signal)
			} catch (error) {
				if (this.teams[teamId] === team) {
					resourceState.navigationError = true
					team.errors = team.providerInfo.map(({ id }) => id)
					team.loading = false
					logger.error('Could not load Teams navigation', { teamId, error })
				}
				return
			}
			if (this.teams[teamId] !== team) {
				return
			}
			resources.applyNavigation(teamId, result.entries)
			resourceState.navigationChecked = true
			resourceState.navigationError = false
			resourceState.favorites = result.favorites ?? []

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
		async renameResource(teamId: string, providerId: string, entryId: string, name: string): Promise<void> {
			await axios.put(generateOcsUrl('apps/circles/teams/{teamId}/apps/{providerId}/resources/{resourceId}', { teamId, providerId, resourceId: entryId }), { name })
			await this.refreshResource(teamId, providerId)
		},
		async deleteResource(teamId: string, providerId: string, entryId: string): Promise<void> {
			await axios.delete(generateOcsUrl('apps/circles/teams/{teamId}/apps/{providerId}/resources/{resourceId}', { teamId, providerId, resourceId: entryId }))
		},
		async refreshResource(teamId: string, providerId: string): Promise<void> {
			await this.refresh(teamId)
			if (useTeamResourcesStore().forTeam(teamId).navigationError || this.errors(teamId).includes(providerId)) {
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

/**
 *
 * @param providerId Owning app ID
 * @param teamId Team being loaded
 * @param navigation App-owned navigation and optional create action
 */
function filterNavigation(providerId: string, teamId: string, navigation: TeamAppNavigationResponse): TeamAppNavigationResponse {
	if (!Array.isArray(navigation.entries)) {
		logger.error('Invalid Teams navigation entries', { provider: providerId, teamId })
	}
	if (!Array.isArray(navigation.createActions)) {
		logger.error('Invalid Teams create actions', { provider: providerId, teamId })
	}
	const actionIds = new Set<string>()
	const createActions = (Array.isArray(navigation.createActions) ? navigation.createActions : []).filter((action, index) => {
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
	const entries = (Array.isArray(navigation.entries) ? navigation.entries : []).filter((entry, index) => {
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
	if (typeof url !== 'string') {
		return false
	}
	try {
		return ['https:', 'http:'].includes(new URL(url, window.location.href).protocol)
	} catch (error) {
		if (error instanceof TypeError) {
			return false
		}
		throw error
	}
}

/**
 *
 * @param providerId Owning app ID
 * @param scope Active team scope
 * @param signal Team lifetime
 * @param actionId Provider-local creation action
 */
async function createResource(providerId: string, scope: TeamAppScope, signal: AbortSignal, actionId: string): Promise<void> {
	signal.throwIfAborted()
	const order = useTeamResourcesStore().forTeam(scope.teamId).navigation.map(({ id }) => id)
	let data: { ocs: { data: string } }
	try {
		data = (await axios.post<{ ocs: { data: string } }>(generateOcsUrl('apps/circles/teams/{teamId}/apps/{providerId}/resources', { teamId: scope.teamId, providerId }), { order, actionId }, { signal })).data
	} catch (error) {
		let message: unknown
		if (isAxiosError<{ ocs?: { meta?: { message?: unknown } } }>(error)
			&& (error.response?.status === 400 || error.response?.status === 403)) {
			message = error.response.data?.ocs?.meta?.message
		}
		logger.error('Could not create Teams resource', { providerId, teamId: scope.teamId, error })
		showError(typeof message === 'string' && message.trim() !== ''
			? message
			: t('circles', 'Could not complete the action'))
		return
	}
	signal.throwIfAborted()
	await scope.refresh()
	signal.throwIfAborted()
	const entry = useTeamAppsStore().entries(scope.teamId)
		.find((entry) => entry.providerId === providerId && entry.entryId === data.ocs.data)
	if (entry?.href) {
		scope.open(providerId, data.ocs.data)
	}
}
