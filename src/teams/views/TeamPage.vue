<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import { mdiAccountClockOutline, mdiAccountGroupOutline, mdiAlertCircleOutline } from '@mdi/js'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useStore } from 'vuex'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { logger } from '../../logger.ts'
import { useTeamResourcesStore } from '../resourcesStore.ts'
import { joinCircle } from '../team-page/services/circles.ts'

const props = defineProps<{
	teamId: string
}>()

const store = useStore()
const router = useRouter()

const loading = ref(true)
const circle = computed(() => store.getters.getCircle(props.teamId))
const isMember = computed(() => Boolean(circle.value?.isMember))
const isTeamAdmin = computed(() => Boolean(circle.value?.isAdmin || circle.value?.isOwner))

// This route component owns the team scope, so it is the single loader of
// the per-team resources; the sidebar and the child views only read the
// store. Loads on every team switch, and again when the circle finishes
// loading (membership — and with it most permissions — arrives with it).
// A switch back to a cached team revalidates.
const resourcesStore = useTeamResourcesStore()
watch([() => props.teamId, isMember, isTeamAdmin], ([id, member, admin], previous) => {
	const isTeamChanged = previous === undefined || previous[0] !== id
	const isRoleChanged = previous !== undefined && previous[2] !== admin
	if (previous?.[0] && (isTeamChanged || !member || isRoleChanged)) {
		resourcesStore.unloadTeam(previous[0])
	}
	if (id && member) {
		loadResources(id, isTeamChanged)
	}
}, { immediate: true })
onBeforeUnmount(() => {
	resourcesStore.unloadTeam(props.teamId)
})

/** Load the circle and its members into the Vuex store. */
async function loadCircle(): Promise<void> {
	loading.value = true
	try {
		if (!isMember.value) {
			// The details endpoint is restricted to members, unlike the directory.
			await store.dispatch('getCircles')
		}
		if (isMember.value) {
			await store.dispatch('getCircle', props.teamId)
			await store.dispatch('getCircleMembers', { circleId: props.teamId })
		}
	} catch (error) {
		logger.error('Could not load the team', { error })
		showError(t('circles', 'Could not load the team'))
	} finally {
		loading.value = false
	}
}

watch(() => props.teamId, loadCircle, { immediate: true })

const joining = ref(false)

/** Request to join the team; open teams grant membership right away. */
async function onRequestJoin(): Promise<void> {
	if (joining.value) {
		return
	}
	joining.value = true
	try {
		await joinCircle(props.teamId)
		// Refresh the circle: either now a member or a pending requester.
		await loadCircle()
	} catch (error) {
		logger.error('Could not join the team', { error })
		showError(t('circles', 'Unable to join the team'))
	} finally {
		joining.value = false
	}
}

/**
 *
 * @param id Team to load
 * @param refresh Whether to revalidate native resources
 */
async function loadResources(id: string, refresh: boolean): Promise<void> {
	await Promise.all([
		resourcesStore.loadTeam(id, refresh),
		resourcesStore.loadAppNavigation({
			teamId: id,
			isAdmin: isTeamAdmin.value,
			refresh: () => loadResources(id, true),
			open: (providerId, entryId) => {
				if (props.teamId === id) {
					router.push({ name: 'team-app', params: { teamId: id, providerId, entryId } })
				}
			},
		}),
	])
}

/** Return to the overview without interrupting a join request. */
function onCancelJoin(): void {
	if (!joining.value) {
		router.push({ name: 'home' })
	}
}
</script>

<template>
	<div class="team-page">
		<div v-if="loading && !circle" class="team-page__loading">
			<NcLoadingIcon :size="44" />
		</div>

		<NcEmptyContent
			v-else-if="!circle"
			class="team-page__missing"
			:name="t('circles', 'Team not found')"
			:description="t('circles', 'This team may have been removed.')">
			<template #icon>
				<NcIconSvgWrapper :path="mdiAlertCircleOutline" />
			</template>
		</NcEmptyContent>

		<NcEmptyContent
			v-else-if="circle.isPendingMember"
			class="team-page__not-member"
			:name="t('circles', 'Your request to join this team is pending approval')">
			<template #icon>
				<NcIconSvgWrapper :path="mdiAccountClockOutline" />
			</template>
		</NcEmptyContent>

		<NcEmptyContent
			v-else-if="!circle.isMember"
			class="team-page__not-member"
			:name="t('circles', 'You are not a member of {circle}', { circle: circle.displayName })">
			<template #icon>
				<NcIconSvgWrapper :path="mdiAccountGroupOutline" />
			</template>
		</NcEmptyContent>

		<NcDialog
			v-if="circle && !circle.isMember && !circle.isPendingMember && circle.canJoin"
			:open="true"
			:name="t('circles', 'Join team')"
			:noClose="joining"
			size="small"
			@update:open="onCancelJoin">
			<p>{{ t('circles', 'You are not a member of {circle}. Would you like to join?', { circle: circle.displayName }) }}</p>
			<template #actions>
				<NcButton :disabled="joining" @click="onCancelJoin">
					{{ t('circles', 'Cancel') }}
				</NcButton>
				<NcButton variant="primary" :disabled="joining" @click="onRequestJoin">
					<template v-if="joining" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('circles', 'Join') }}
				</NcButton>
			</template>
		</NcDialog>

		<template v-if="circle?.isMember">
			<div class="team-page__content">
				<!-- Keyed so a param change (e.g. another page's fileId) mounts a
					fresh view instead of reusing the instance with new props. -->
				<router-view :key="$route.path" />
			</div>
		</template>
	</div>
</template>

<style lang="scss" scoped>
.team-page {
	display: flex;
	flex-direction: column;
	height: 100%;

	&__loading,
	&__missing,
	&__not-member {
		flex: 1 1 auto;
		display: flex;
		align-items: center;
		justify-content: center;
	}

	&__content {
		flex: 1 1 auto;
		min-height: 0;
		overflow: hidden;
	}
}
</style>
