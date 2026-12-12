<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { mdiOpenInNew } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { NcReferenceWidget } from '@nextcloud/vue/components/NcRichText'
import { useReferenceScripts } from '../composables/useReferenceScripts.ts'
import { isReferenceEntry } from '../firstTab.ts'
import { getTeamOwnedResourceProvider } from '../teamAppIntegrations/providerRegistry.ts'
import { useTeamAppsStore } from '../teamAppIntegrations/teamAppsStore.ts'

const props = defineProps<{ teamId: string, providerId: string, entryId: string }>()
const apps = useTeamAppsStore()
const entry = computed(() => apps.entries(props.teamId).find((entry) => entry.providerId === props.providerId && entry.entryId === props.entryId))
const providerError = computed(() => apps.errors(props.teamId).includes(props.providerId))
const loading = computed(() => !apps.providerReady(props.teamId, props.providerId) && !!getTeamOwnedResourceProvider(props.providerId) && !providerError.value)
const reference = computed(() => entry.value && isReferenceEntry(entry.value)
	? entry.value.reference
	: undefined)
const referenceKey = computed(() => JSON.stringify([props.teamId, props.providerId, props.entryId, entry.value?.href, entry.value?.referenceUrl, reference.value?.richObjectType]))
const scriptsReady = useReferenceScripts()
</script>

<template>
	<div class="team-app-view">
		<NcLoadingIcon v-if="loading" :size="44" />
		<template v-else>
			<NcEmptyContent v-if="providerError || !entry" :name="t('circles', 'Could not open the view')" />
			<template v-else-if="reference">
				<div class="team-app-view__toolbar">
					<NcButton
						v-if="entry.href"
						:href="entry.href"
						target="_blank"
						rel="noopener noreferrer"
						variant="tertiary"
						size="small">
						<template #icon>
							<NcIconSvgWrapper :path="mdiOpenInNew" :size="18" />
						</template>
						{{ t('circles', 'Open {name}', { name: entry.label }) }}
					</NcButton>
				</div>
				<NcReferenceWidget
					v-if="scriptsReady"
					:key="referenceKey"
					:reference="reference"
					interactive />
				<NcLoadingIcon v-else :size="44" />
			</template>
			<NcButton
				v-else-if="entry.href"
				:href="entry.href"
				target="_blank"
				rel="noopener noreferrer">
				{{ t('circles', 'Open {name}', { name: entry.label }) }}
			</NcButton>
		</template>
	</div>
</template>

<style scoped>
.team-app-view {
	height: 100%;
	display: flex;
	flex-direction: column;
	gap: 16px;
	padding: 8px 16px 16px 16px;
	overflow: auto;
}

.team-app-view__toolbar {
	display: flex;
	align-items: center;
	justify-content: end;
	gap: 12px;
}
</style>
