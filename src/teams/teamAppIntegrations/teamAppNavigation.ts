/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { TeamAppNavigationDescriptor, TeamOwnedResourceProvider } from '../types.ts'

import { logger } from '../../logger.ts'

const prioritizedProviderIds = ['collectives', 'deck']

/**
 * Sort provider descriptors for the creation menu.
 *
 * @param providers Providers returned with team navigation
 */
export function sortTeamOwnedResourceProviders(providers: TeamOwnedResourceProvider[]): TeamOwnedResourceProvider[] {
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
export function filterNavigation(providerId: string, teamId: string, navigation: TeamAppNavigationDescriptor): TeamAppNavigationDescriptor {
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
