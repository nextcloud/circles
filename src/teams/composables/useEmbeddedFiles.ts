/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Ref, TemplateRef } from 'vue'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { onBeforeUnmount, ref, watch } from 'vue'
import { logger } from '../../logger.ts'

interface EmbeddedFilesOptions {
	teamId: Ref<string>
	folderId: Ref<number | null>
	mountPoint: Ref<string | null>
	filesContainer: TemplateRef<HTMLElement>
	filesLayout: TemplateRef<HTMLElement>
	embeddingAvailable: boolean
}

/**
 * Mount the Files list and sidebar once the deferred scripts and both elements are ready.
 *
 * @param options - Team folder and target elements
 */
export function useEmbeddedFiles(options: EmbeddedFilesOptions) {
	const { teamId, folderId, mountPoint, filesContainer, filesLayout, embeddingAvailable } = options
	const scriptsReady = ref(document.readyState === 'complete')
	const embeddingFailed = ref(false)

	if (embeddingAvailable && !scriptsReady.value) {
		const listeners = new AbortController()
		const onReady = () => {
			scriptsReady.value = true
			listeners.abort()
		}
		document.addEventListener('DOMContentLoaded', onReady, { signal: listeners.signal })
		window.addEventListener('load', onReady, { signal: listeners.signal })
		onBeforeUnmount(() => listeners.abort())
	}

	const folderSources = [teamId, folderId, mountPoint] as const
	watch(folderSources, () => {
		embeddingFailed.value = false
	}, { flush: 'sync' })

	watch([...folderSources, scriptsReady, filesContainer, filesLayout], ([teamId, id, folder, ready, container, layout], _, onCleanup) => {
		if (!embeddingAvailable || !id || !folder || !ready || !container || !layout) {
			return
		}

		const files = window.OCP?.Files
		if (!files?.renderFilesApp) {
			logger.warn('Embedded Files view is unavailable', { teamId })
			embeddingFailed.value = true
			return
		}

		try {
			const embedded = files.renderFilesApp(container, 'files', {
				rootDir: `/${folder}`,
				sidebarEl: layout,
			})
			onCleanup(() => embedded.destroy())
		} catch (error) {
			logger.error('Could not open the embedded team folder', { error, teamId })
			showError(t('circles', 'Could not load the team folder'))
			embeddingFailed.value = true
		}
	}, { flush: 'post' })

	return { scriptsReady, embeddingFailed }
}
