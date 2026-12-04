/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type Circle from '../team-page/models/circle.ts'

import { computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

/** Query key that opens the team settings dialog on any team route. */
export const TEAM_SETTINGS_QUERY = 'settings'

// Member level of a moderator (MemberLevels.MODERATOR). Not imported: the
// constants module pulls in UI components, and the router loads this file.
const MEMBER_LEVEL_MODERATOR = 4

/**
 * Whether the current user may open the team settings: moderators and up,
 * the same threshold as the sidebar's settings entry.
 *
 * @param circle - The team's circle model (may be undefined while loading)
 */
export function canOpenTeamSettings(circle: Circle | null | undefined): boolean {
	return (circle?.initiator?.level ?? 0) >= MEMBER_LEVEL_MODERATOR
}

/**
 * Open state of the team settings dialog, kept in the URL so the dialog can
 * be deep linked (/team/:teamId/settings redirects to `?settings`) and
 * closed with the back button. A request the user may not act on is dropped
 * from the URL once the circle is known.
 *
 * @param getCircle - a getter returning the team's circle (undefined while
 * it is still loading)
 */
export function useTeamSettingsRoute(getCircle: () => Circle | null | undefined) {
	const route = useRoute()
	const router = useRouter()

	const requested = computed(() => TEAM_SETTINGS_QUERY in route.query)
	const allowed = computed(() => canOpenTeamSettings(getCircle()))

	/** The query of the current route without the settings key. */
	function queryWithoutSettings() {
		const query = { ...route.query }
		delete query[TEAM_SETTINGS_QUERY]
		return query
	}

	const settingsOpen = computed<boolean>({
		get: () => requested.value && allowed.value,
		set: (open) => {
			if (open && !requested.value) {
				// Push, so the back button closes the dialog again.
				router.push({ query: { ...route.query, [TEAM_SETTINGS_QUERY]: '1' } })
			} else if (!open && requested.value) {
				router.replace({ query: queryWithoutSettings() })
			}
		},
	})

	watch([requested, getCircle, allowed], ([isRequested, circle, isAllowed]) => {
		if (isRequested && circle && !isAllowed) {
			router.replace({ query: queryWithoutSettings() })
		}
	}, { immediate: true })

	return { settingsOpen }
}
