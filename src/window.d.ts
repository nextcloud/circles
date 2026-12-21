/*!
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { TeamDashboardLayout } from './teams/types.ts'

interface DashboardRegisterContext {
	id: string
	title: string
	iconClass: string
	iconUrl: string
	url?: string
}

type DashboardRegisterCallback = (el: HTMLElement, context: DashboardRegisterContext) => void

declare global {
	interface Window {
		OCA: {
			Dashboard: {
				register: (appid: string, callback: DashboardRegisterCallback) => void
			}
			/** Present when the Dashboard app provides the team dashboard. */
			TeamDashboard?: {
				mount: (el: HTMLElement, options: {
					teamId: string
					loadLayout: () => Promise<TeamDashboardLayout>
					saveLayout: (widgetIds: string[] | null) => Promise<void>
					onUnavailable: () => void
				}) => () => void
			}
			/** Present when the Text app is enabled. */
			Text?: {
				createCollaborativeEditor: (options: {
					el: HTMLElement
					context: { type: string, id: number }
					filePath: string
				}) => Promise<{ destroy(): void }>
			}
		}
	}
}

export {}
