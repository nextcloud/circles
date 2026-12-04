/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { onBeforeUnmount, ref } from 'vue'

/** Wait for deferred reference widget scripts before mounting widgets. */
export function useReferenceScripts() {
	const ready = ref(document.readyState === 'complete')
	const listeners = new AbortController()
	const onReady = () => {
		ready.value = true
		listeners.abort()
	}
	if (!ready.value) {
		const options = { signal: listeners.signal, once: true }
		document.addEventListener('DOMContentLoaded', onReady, options)
		window.addEventListener('load', onReady, options)
	}
	onBeforeUnmount(() => listeners.abort())
	return ready
}
