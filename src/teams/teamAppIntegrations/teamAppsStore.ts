/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { TeamAppNavigationAction, TeamAppNavigationResponse, TeamAppNavigationsResponse, TeamOwnedResourceProvider, TeamReference } from './types.ts'

import { mdiPlus } from '@mdi/js'
import axios from '@nextcloud/axios'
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
			const permissions = team?.providers[item.providerId]?.entryPermissions?.[item.entryId]
			return entry
				? [{
						...item,
						label: entry.label,
						href: entry.url,
						referenceUrl: entry.referenceUrl,
						icon: entry.iconEmoji || undefined,
						iconSvg: entry.iconSvg || (!entry.iconURL ? entry.provider.icon : undefined) || undefined,
						iconURL: entry.iconURL || undefined,
						reference: entry.referenceUrl
							? team.references[new URL(entry.referenceUrl, window.location.href).href] ?? undefined
							: undefined,
						canRename: permissions?.canRename === true,
						canDelete: permissions?.canDelete === true,
					}]
				: []
		}),
		actions: (state) => (teamId: string): TeamAppNavigationAction[] => sortTeamOwnedResourceProviders(state.teams[teamId]?.providerInfo ?? []).flatMap((provider) => {
			const team = state.teams[teamId]
			return team?.scope.isAdmin && !team.loading && !team.errors.includes(provider.id) && team.providers[provider.id]?.canAddResource
				? [{
						id: `add-${provider.id}`,
						label: t('circles', 'Add {appName}', { appName: provider.name }),
						iconUrl: provider.iconUrl,
						iconSvg: provider.iconSvg,
						icon: mdiPlus,
						promptName: true,
						run: (name?: string) => createResource(provider.id, team.scope, team.controller.signal, name),
					}]
				: []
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
					validateNavigation(id, navigation)
					providers[id] = navigation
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
		unloadTeam(teamId: string): void {
			this.teams[teamId]?.controller.abort()
			delete this.teams[teamId]
		},
		/**
		 * Rename an app-owned resource and refresh the team navigation.
		 *
		 * @param teamId Team single ID
		 * @param providerId Owning app ID
		 * @param entryId App-local resource ID
		 * @param name New label
		 */
		async renameResource(teamId: string, providerId: string, entryId: string, name: string): Promise<void> {
			const team = this.teams[teamId]
			if (!team) {
				return
			}
			await axios.put(resourceUrl(teamId, providerId, entryId), { name }, { signal: team.controller.signal })
			await team.scope.refresh()
		},
		/**
		 * Delete an app-owned resource and refresh the team navigation.
		 *
		 * @param teamId Team single ID
		 * @param providerId Owning app ID
		 * @param entryId App-local resource ID
		 */
		async deleteResource(teamId: string, providerId: string, entryId: string): Promise<void> {
			const team = this.teams[teamId]
			if (!team) {
				return
			}
			await axios.delete(resourceUrl(teamId, providerId, entryId), { signal: team.controller.signal })
			await team.scope.refresh()
		},
		async run(action: TeamAppNavigationAction, name?: string): Promise<void> {
			if (this.busy) {
				return
			}
			this.busy = true
			try {
				await action.run(name)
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
 * @param navigation App-owned navigation and optional create action
 */
function validateNavigation(providerId: string, navigation: TeamAppNavigationResponse): void {
	if (!navigation || !Array.isArray(navigation.entries)) {
		throw new Error('Invalid Teams navigation')
	}
	const ids = new Set<string>()
	for (const entry of navigation.entries) {
		if (!entry.id || navigationId(providerId, entry.id).length > 64 || ids.has(entry.id)
			|| !entry.label || !entry.url || entry.provider?.id !== providerId) {
			throw new Error('Invalid or duplicate Teams navigation entry')
		}
		if ((entry.referenceUrl !== undefined && entry.referenceUrl !== null && (typeof entry.referenceUrl !== 'string' || !entry.referenceUrl))
			|| ![entry.url, entry.referenceUrl, entry.iconURL].every((url) => !url || ['https:', 'http:'].includes(new URL(url, window.location.href).protocol))) {
			throw new Error('Unsafe Teams navigation URL')
		}
		ids.add(entry.id)
	}
}

/**
 *
 * @param teamId Team single ID
 * @param providerId Owning app ID
 * @param entryId App-local resource ID
 */
function resourceUrl(teamId: string, providerId: string, entryId: string): string {
	return generateOcsUrl('apps/circles/teams/{teamId}/apps/{providerId}/resources/{entryId}', { teamId, providerId, entryId })
}

/**
 *
 * @param providerId Owning app ID
 * @param scope Active team scope
 * @param signal Team lifetime
 * @param name Label entered by the user; the server uses the team name when omitted
 */
async function createResource(providerId: string, scope: TeamAppScope, signal: AbortSignal, name?: string): Promise<void> {
	signal.throwIfAborted()
	const order = useTeamResourcesStore().forTeam(scope.teamId).navigation.map(({ id }) => id)
	const body = name ? { order, name } : { order }
	const { data } = await axios.post<{ ocs: { data: string } }>(generateOcsUrl('apps/circles/teams/{teamId}/apps/{providerId}/resources', { teamId: scope.teamId, providerId }), body, { signal })
	signal.throwIfAborted()
	await scope.refresh()
	signal.throwIfAborted()
	scope.open(providerId, data.ocs.data)
}
