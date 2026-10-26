/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { RouteLocationRaw } from 'vue-router'
import type { TeamResources } from './resourcesStore.ts'
import type { AppNavigationEntry } from './types.ts'

/**
 * Whether enough of a team's resource state is known to resolve the first
 * navigation entry: its order, pages, and app providers.
 *
 * @param resources - The team's resource state
 * @param appsSettled - Whether provider loads have settled
 */
export function firstTabSettled(resources: TeamResources, appsSettled = true): boolean {
	const orderSettled = resources.orderChecked || resources.orderError
	const pagesSettled = resources.pagesChecked || resources.pagesError || resources.folderError
	return orderSettled && pagesSettled && appsSettled
}

/**
 * The route of the first entry in the team navigation, following the saved
 * order like the sidebar does; entries with no in-app route are skipped.
 *
 * @param teamId - The team whose navigation is resolved
 * @param resources - The team's resource state
 * @param apps - Provider-owned entries
 */
export function firstTabRoute(teamId: string, resources: TeamResources, apps: AppNavigationEntry[] = []): RouteLocationRaw {
	const targets = new Map<string, RouteLocationRaw>()
	targets.set('team-folder', { name: 'team-folder', params: { teamId } })
	for (const page of resources.pages) {
		targets.set(`page-${page.fileId}`, { name: 'team-page', params: { teamId, fileId: String(page.fileId) } })
	}
	targets.set('home', { name: 'team-home', params: { teamId } })
	for (const app of apps) {
		if (isReferenceEntry(app)) {
			targets.set(app.id, appEntryRoute(teamId, app))
		}
	}

	const navigationIds = resources.tabOrder.map(({ id }) => id)
	const known = navigationIds.filter((id) => targets.has(id))
	const unknown = [...targets.keys()].filter((id) => !navigationIds.includes(id))
	return targets.get([...known, ...unknown][0]!)!
}

/**
 *
 * @param teamId Team owning the entry
 * @param entry Provider-owned navigation entry
 */
export function appEntryRoute(teamId: string, entry: AppNavigationEntry): RouteLocationRaw {
	return { name: 'team-app', params: { teamId, providerId: entry.providerId, entryId: entry.entryId } }
}

/**
 * Whether an app entry should open as an embedded reference preview.
 *
 * @param entry Provider-owned navigation entry
 */
export function isReferenceEntry(entry: Pick<AppNavigationEntry, 'reference'>): boolean {
	return entry.reference?.accessible === true && !!entry.reference.richObjectType && entry.reference.richObjectType !== 'open-graph'
}
