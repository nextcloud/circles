<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { computed, useTemplateRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import { firstTabRoute, firstTabSettled, isDashboardVisible } from '../firstTab.ts'
import { useTeamResourcesStore } from '../resourcesStore.ts'

const props = defineProps<{ teamId: string }>()
const store = useTeamResourcesStore()
const router = useRouter()
const resources = computed(() => store.forTeam(props.teamId))
const host = useTemplateRef<HTMLDivElement>('host')
const mountTeamDashboard = window.OCA.Dashboard?.mountTeamDashboard

watch(() => props.teamId, (teamId) => {
	if (!mountTeamDashboard || store.forTeam(teamId).dashboard?.available === false) {
		void store.ensureDashboard(teamId, true)
	}
}, { immediate: true })

watch(host, (el, _, onCleanup) => {
	if (!el || !mountTeamDashboard) {
		return
	}

	const { teamId } = props
	const unmount = mountTeamDashboard(el, {
		teamId,
		loadLayout: async () => {
			await store.ensureDashboard(teamId, true)
			const { dashboard, dashboardError } = store.forTeam(teamId)
			if (dashboardError || !dashboard) {
				throw new Error('Could not load the team dashboard layout')
			}
			return dashboard
		},
		saveLayout: (widgetIds) => store.setDashboardLayout(teamId, widgetIds),
		onUnavailable: () => store.markDashboardUnavailable(teamId),
	})
	onCleanup(unmount)
}, { flush: 'post' })

watch(() => {
	const state = resources.value
	return !state.dashboardLoading && firstTabSettled(state) && !state.dashboardError && !isDashboardVisible(state)
		? props.teamId
		: null
}, (teamId) => {
	if (teamId) {
		void router.replace(firstTabRoute(teamId, resources.value))
	}
}, { immediate: true })
</script>

<template>
	<div class="team-overview">
		<div v-if="mountTeamDashboard && resources.dashboard?.available !== false" :key="teamId" ref="host" />
		<NcEmptyContent v-else-if="!mountTeamDashboard && (isDashboardVisible(resources) || resources.dashboardError)" :name="t('circles', 'Could not load widgets')" />
	</div>
</template>

<style scoped>
.team-overview { padding: 48px 24px 24px; }
</style>
