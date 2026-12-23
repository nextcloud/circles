/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { NcReferenceWidget } from '@nextcloud/vue/components/NcRichText'
import type { SharedResource } from '../types.ts'

export type TeamReference = InstanceType<typeof NcReferenceWidget>['$props']['reference']

type NavigationResource = SharedResource & { id: string, canRename?: boolean, canDelete?: boolean }

export interface TeamAppNavigationDescriptor {
	entries: NavigationResource[]
	createActions: TeamResourceCreateAction[]
}

export interface TeamResourceCreateAction {
	id: string
	label: string
}

export interface TeamAppNavigationAction {
	id: string
	label: string
	icon?: string
	iconUrl?: string
	run: () => void | Promise<void>
}

export type TeamAppNavigationResponse = TeamAppNavigationDescriptor

export type TeamNavigationEntry = { id: 'team-folder' | 'home' | `page-${number}` } | { id: string, providerId: string, entryId: string }

export interface TeamAppNavigationsResponse {
	/** Ordered navigation entry references; app details come from providers. */
	entries: TeamNavigationEntry[]
	providers: Record<string, TeamAppNavigationResponse>
	providerInfo: TeamOwnedResourceProvider[]
	errors: string[]
	/** The current user's favorite entry ids, first to last. */
	favorites?: string[]
}

export interface TeamOwnedResourceProvider {
	id: string
	name: string
	iconUrl?: string
}
