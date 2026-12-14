/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { NcReferenceWidget } from '@nextcloud/vue/components/NcRichText'
import type { SharedResource } from '../types.ts'

export type TeamReference = InstanceType<typeof NcReferenceWidget>['$props']['reference']

type NavigationResource = SharedResource & { id: string }

export interface TeamAppEntryPermissions {
	canRename: boolean
	canDelete: boolean
}

export interface TeamAppNavigationDescriptor {
	entries: NavigationResource[]
	canAddResource: boolean
	/** Per entry ID; only present for team admins. */
	entryPermissions?: Record<string, TeamAppEntryPermissions>
}

export interface TeamAppNavigationAction {
	id: string
	label: string
	icon?: string
	iconUrl?: string
	iconSvg?: string
	/** Ask the user for a name before running; the name is passed to run(). */
	promptName?: boolean
	run: (name?: string) => void | Promise<void>
}

export type TeamAppNavigationResponse = TeamAppNavigationDescriptor

export type TeamNavigationEntry = { id: 'team-folder' | 'home' | `page-${number}` } | { id: string, providerId: string, entryId: string }

export interface TeamAppNavigationsResponse {
	/** Ordered navigation entry references; app details come from providers. */
	entries: TeamNavigationEntry[]
	providers: Record<string, TeamAppNavigationResponse>
	providerInfo: TeamOwnedResourceProvider[]
	errors: string[]
}

export interface TeamOwnedResourceProvider {
	id: string
	name: string
	iconUrl?: string
	iconSvg?: string
}
