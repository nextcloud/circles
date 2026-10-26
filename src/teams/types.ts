/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { NcReferenceWidget } from '@nextcloud/vue/components/NcRichText'
import type { RouteLocationRaw } from 'vue-router'

/** Permission level inside a team, derived from the circles member level. */
export type TeamRole = 'owner' | 'admin' | 'moderator' | 'member'

/**
 * A member of a team. Maps to a circles Member: `id` is the member's single id,
 * `userId` is set for real Nextcloud users (controls avatar rendering).
 */
export interface Member {
	id: string
	userId: string | null
	displayName: string
	isUser: boolean
	role: TeamRole
}

/**
 * A resource shared with a team. These come from the circles team-resource
 * provider (currently files and folders shared with the team).
 */
export interface Resource {
	id: string
	name: string
	type: 'folder' | 'file'
	/** Icon/preview image URL provided by the backend. */
	iconUrl: string
	/** Icon to fall back to if {@link iconUrl} fails to load. */
	fallbackIcon: string
	/** URL the resource opens at. */
	url: string
}

/**
 * A resource shared to a team, as returned by the core
 * `/teams/{teamId}/resources` OCS endpoint. Distinct from {@link Resource},
 * which is the dashboard-widget preview shape. Displayed on the team home page.
 */
export interface SharedResource {
	id: string | number
	label: string
	/** URL the resource opens at. */
	url: string
	/** Inline SVG markup for the icon. */
	iconSvg?: string
	/** Icon image URL, used when no inline SVG is provided. */
	iconURL?: string
	provider: {
		id: string
		name: string
		icon?: string
	}
	referenceUrl?: string | null
	iconEmoji?: string
}

export interface Team {
	id: string
	displayName: string
	description: string
	isFavorite: boolean
	favoritePosition: number | null
	/** Total number of members (may exceed the previewed {@link members}). */
	memberCount: number
	/** The current user's role in this team. */
	myRole: TeamRole
	/** A small preview of members for avatars (not the full list). */
	members: Member[]
	resources: Resource[]
}

/**
 * A team the current user can see but is not an active member of
 * ("Visible to everyone" teams, or teams with a pending join request).
 */
export interface DiscoverableTeam {
	id: string
	displayName: string
	description: string
	memberCount: number
	/** Whether the user can join or request to join right now. */
	canJoin: boolean
	/** Whether the user already requested to join and awaits approval. */
	pending: boolean
}

/**
 * A candidate member surfaced by the sharee autocompletion search (users,
 * groups, emails, contacts, other teams…), before they have been added to a
 * team. Used by the team creation wizard's member selection step.
 */
export interface MemberCandidate {
	/** Unique key across all suggestion types, safe to use as a list `:key`. */
	key: string
	/** The raw id expected by the "add members" endpoint. */
	shareWith: string
	/** The sharee share type, see `@nextcloud/sharing`'s `ShareType`. */
	shareType: number
	displayName: string
	/** Secondary line telling apart candidates with the same name (e.g. their email). */
	subname: string
	/** Whether this candidate is a real Nextcloud user (controls avatar rendering). */
	isUser: boolean
}

export interface TeamFolder {
	id: number
	mountPoint: string
	quota: number | null
}

/**
 * A team page: a markdown file stored in the team folder's hidden pages
 * subfolder, surfaced as a tab on the team.
 */
export interface TeamPage {
	fileId: number
	/** Page title: the file name without the .md extension. */
	title: string
	/** Path relative to the user's files root, as the Text editor expects. */
	filePath: string
}

/** A displayed sidebar entry, including built-in tabs, pages and app entries. */
export interface NavigationEntry {
	id: string
	label: string
	icon?: string
	iconSvg?: string
	iconURL?: string
	to?: RouteLocationRaw
	href?: string
	openInNewTab?: boolean
	page?: TeamPage
	providerId?: string
	entryId?: string
	canRename?: boolean
	canDelete?: boolean
}

export type TeamReference = InstanceType<typeof NcReferenceWidget>['$props']['reference']

type NavigationResource = SharedResource & { id: string, canRename?: boolean, canDelete?: boolean }

export interface TeamAppNavigationDescriptor {
	entries: NavigationResource[]
	createActions: Array<{
		id: string
		label: string
	}>
}

export interface TeamAppNavigationAction {
	id: string
	label: string
	icon?: string
	iconUrl?: string
	run: () => void | Promise<void>
}

export type TeamNavigationEntryRef = { id: 'team-folder' | 'home' | `page-${number}` } | { id: string, providerId: string, entryId: string }

export interface TeamAppNavigationsResponse {
	/** Saved navigation IDs, without automatically added entries. */
	order: string[]
	/** Ordered navigation entry references; app details come from providers. */
	entries: TeamNavigationEntryRef[]
	providers: Record<string, TeamAppNavigationDescriptor>
	providerInfo: TeamOwnedResourceProvider[]
	errors: string[]
}

export interface TeamOwnedResourceProvider {
	id: string
	name: string
	iconUrl?: string
}

/** A provider-owned sidebar entry resolved by the app store, before display routing is added. */
export interface AppNavigationEntry extends NavigationEntry {
	href: string
	referenceUrl?: string | null
	reference?: TeamReference
	providerId: string
	entryId: string
}

export interface TeamAppScope {
	teamId: string
	isAdmin: boolean
	refresh: () => Promise<void>
	open: (providerId: string, entryId: string) => void
}

export interface TeamNavigationState extends Pick<TeamAppNavigationsResponse, 'providers' | 'providerInfo' | 'errors'> {
	scope: TeamAppScope
	controller: AbortController
	references: Record<string, TeamReference | null>
	loading: boolean
}
