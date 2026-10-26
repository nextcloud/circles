<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { NavigationEntry, TeamAppNavigationAction, TeamNavigationEntryRef, TeamPage } from '../types.ts'

import { mdiAccountMultiple, mdiAccountMultipleOutline, mdiArrowTopRight, mdiCogOutline, mdiFileDocument, mdiFileDocumentOutline, mdiFolder, mdiFolderOutline, mdiFolderPlusOutline, mdiPlus, mdiShareVariant, mdiShareVariantOutline, mdiTextBoxPlusOutline, mdiTrashCanOutline } from '@mdi/js'
import { showConfirmation, showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useStore } from 'vuex'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import TeamAppIcon from './TeamAppIcon.vue'
import TeamHeader from './TeamHeader.vue'
import TeamSettingsDialog from './TeamSettingsDialog.vue'
import { logger } from '../../logger.ts'
import { createTeamPage, deleteTeamPage, renameTeamPage } from '../api.ts'
import { canCreateTeamFolder, useTeamActions } from '../composables/useTeamActions.ts'
import { appEntryRoute, isReferenceEntry } from '../firstTab.ts'
import { useTeamResourcesStore } from '../resourcesStore.ts'
import { useTeamsStore } from '../store.ts'

const route = useRoute()
const router = useRouter()
const store = useStore()

// The navigation frames every team-scoped page; the teams home has no
// team context at all, so it renders without a sidebar. Only the
// /team/:teamId subtree defines the param, so its presence is the scope.
const teamId = computed(() => String(route.params.teamId ?? ''))

const circle = computed(() => (teamId.value ? store.getters.getCircle(teamId.value) : null))

const teamsStore = useTeamsStore()
const { canManage, isTeamAdmin } = useTeamActions(() => teamsStore.getTeam(teamId.value))

const settingsOpen = ref(false)
const enabledApps = (window as unknown as { OC?: { appswebroots?: Record<string, unknown> } }).OC?.appswebroots ?? {}

// Per-team resource state (folder, resources, pages, order) lives in the
// shared store, loaded by the team page (the owner of the team scope) and
// only read here; the store is still called for targeted refreshes after
// the mutations below.
const resourcesStore = useTeamResourcesStore()
const teamResources = computed(() => resourcesStore.forTeam(teamId.value))
const teamFolder = computed(() => teamResources.value.folder)

const addingPage = ref(false)
const newPageName = ref('')
const newPageInput = ref<{ focus?: () => void } | null>(null)
const creating = ref(false)

// While a drag is in progress the entries follow this order live.
const dragOrder = ref<TeamNavigationEntryRef[] | null>(null)
const draggedId = ref<string | null>(null)

let navigationActive = true
const appActions = computed(() => resourcesStore.actions(teamId.value))
const resourceToDelete = ref<NavigationEntry | null>(null)
watch(teamId, () => {
	dragOrder.value = null
	draggedId.value = null
	addingPage.value = false
	newPageName.value = ''
	resourceToDelete.value = null
})
onBeforeUnmount(() => {
	navigationActive = false
})

const orderedEntries = computed<NavigationEntry[]>(() => {
	const appEntries = new Map(resourcesStore.entries(teamId.value).map((entry) => [entry.id, entry]))
	const dragging = dragOrder.value
	const navigation = dragging
		? [...dragging, ...teamResources.value.tabOrder.filter(({ id }) => !dragging.some((entry) => entry.id === id))]
		: teamResources.value.tabOrder
	return navigation.flatMap((item): NavigationEntry[] => {
		if (item.id === 'team-folder') {
			return [{
				id: 'team-folder',
				label: t('circles', 'Team folder'),
				icon: route.name === 'team-folder' ? mdiFolder : mdiFolderOutline,
				to: { name: 'team-folder', params: { teamId: teamId.value } },
			}]
		}
		if (item.id === 'home') {
			return [{
				id: 'home',
				label: t('circles', 'Shared with the team'),
				icon: route.name === 'team-home' ? mdiShareVariant : mdiShareVariantOutline,
				to: { name: 'team-home', params: { teamId: teamId.value } },
			}]
		}
		const page = teamResources.value.pages.find((page) => item.id === `page-${page.fileId}`)
		if (page) {
			return [{
				id: item.id,
				label: page.title,
				icon: route.name === 'team-page' && route.params.fileId === String(page.fileId) ? mdiFileDocument : mdiFileDocumentOutline,
				page,
				to: { name: 'team-page', params: { teamId: teamId.value, fileId: String(page.fileId) } },
			}]
		}
		const entry = appEntries.get(item.id)
		if (!entry) {
			return []
		}
		const openInNewTab = !isReferenceEntry(entry)
		return [{
			...entry,
			openInNewTab,
			to: openInNewTab ? undefined : appEntryRoute(teamId.value, entry),
		}]
	})
})
const showPageOption = computed(() => enabledApps.text !== undefined && isTeamAdmin.value && teamFolder.value !== null)

const createMenuEntries = computed<TeamAppNavigationAction[]>(() => {
	const items = [...appActions.value]
	const creatingTeamId = teamId.value
	if (showPageOption.value) {
		items.push({ id: 'page', icon: mdiTextBoxPlusOutline, label: t('circles', 'New page'), run: onNewPageFromMenu })
	}
	if (teamResources.value.folderChecked && !teamFolder.value && canCreateTeamFolder(circle.value)) {
		items.unshift({
			id: 'folder',
			label: t('circles', 'Create team folder'),
			icon: mdiFolderPlusOutline,
			run: async () => {
				await resourcesStore.createFolder(creatingTeamId)
				if (!navigationActive || teamId.value !== creatingTeamId) {
					return
				}
				await resourcesStore.refresh(creatingTeamId)
				if (navigationActive && teamId.value === creatingTeamId) {
					await router.push({ name: 'team-folder', params: { teamId: creatingTeamId } })
				}
			},
		})
	}
	return items
})

/** Show and focus the inline name input for a new page. */
async function onNewPageFromMenu(): Promise<void> {
	addingPage.value = true
	await nextTick()
	newPageInput.value?.focus?.()
}

/** Create the page named in the inline input. */
async function submitNewPage(): Promise<void> {
	const name = newPageName.value.trim()
	if (!name) {
		return
	}
	const id = teamId.value
	await onCreatePage(name)
	if (navigationActive && teamId.value === id) {
		cancelNewPage()
	}
}

/** Dismiss the inline input without creating a page. */
function cancelNewPage(): void {
	addingPage.value = false
	newPageName.value = ''
}

/**
 * Create a team page in the team folder and show its navigation entry.
 *
 * @param name - The page name from the inline input
 */
async function onCreatePage(name: string): Promise<void> {
	name = name.trim()
	const id = teamId.value
	const folder = teamFolder.value
	if (!name || !folder) {
		return
	}
	if (name.includes('/')) {
		showError(t('circles', 'A page name cannot contain "/"'))
		return
	}
	creating.value = true
	try {
		await createTeamPage(folder.mountPoint, name)
		await resourcesStore.ensurePages(id, true)
		showSuccess(t('circles', 'Page "{name}" created in the team folder', { name }))
		const created = resourcesStore.forTeam(id).pages.find((page) => page.title === name)
		if (created && navigationActive && teamId.value === id) {
			await router.push({ name: 'team-page', params: { teamId: id, fileId: String(created.fileId) } })
		}
	} catch (error) {
		logger.error('Could not create the team page', { error, teamId: id })
		if ((error as { status?: number })?.status === 412) {
			showError(t('circles', 'A page named "{name}" already exists', { name }))
		} else {
			showError(t('circles', 'Could not create the page'))
		}
	} finally {
		creating.value = false
	}
}

/**
 * Rename a team page from its entry's inline edit form. The file id is
 * stable across the move, so the entry and route survive the rename.
 *
 * @param page - The team page to rename
 * @param name - The new name from the inline input
 */
async function onRenamePage(page: TeamPage, name: string): Promise<void> {
	name = name.trim()
	if (!name || name === page.title) {
		return
	}
	if (name.includes('/')) {
		showError(t('circles', 'A page name cannot contain "/"'))
		return
	}
	const id = teamId.value
	creating.value = true
	try {
		await renameTeamPage(page, name)
		showSuccess(t('circles', 'Page renamed to "{name}"', { name }))
		await resourcesStore.ensurePages(id, true)
	} catch (error) {
		logger.error('Could not rename the team page', { error, teamId: id })
		if ((error as { status?: number })?.status === 412) {
			showError(t('circles', 'A page named "{name}" already exists', { name }))
		} else {
			showError(t('circles', 'Could not rename the page'))
		}
	} finally {
		creating.value = false
	}
}

/**
 * Delete a team page file after confirmation.
 *
 * @param page - The team page to delete
 */
async function onDeletePage(page: TeamPage): Promise<void> {
	const id = teamId.value
	const confirmed = await showConfirmation({
		name: t('circles', 'Delete page'),
		text: t('circles', 'Are you sure you want to delete the page "{name}"? It can be restored from the trash bin.', { name: page.title }),
		labelConfirm: t('circles', 'Delete page'),
		labelReject: t('circles', 'Cancel'),
		severity: 'warning',
	})
	if (!confirmed || !navigationActive || teamId.value !== id) {
		return
	}
	try {
		await deleteTeamPage(page)
		showSuccess(t('circles', 'Page "{name}" deleted', { name: page.title }))
		const wasActive = route.name === 'team-page' && route.params.fileId === String(page.fileId)
		await resourcesStore.ensurePages(id, true)
		if (wasActive && navigationActive && teamId.value === id) {
			await router.push({ name: 'team-folder', params: { teamId: id } })
		}
	} catch (error) {
		logger.error('Could not delete the team page', { error, teamId: id })
		showError(t('circles', 'Could not delete the page'))
	}
}

/**
 * Rename an app-owned resource.
 *
 * @param entry Navigation entry to rename
 * @param name New label
 */
async function onRenameResource(entry: NavigationEntry, name: string): Promise<void> {
	if (!entry.providerId || !entry.entryId || !entry.canRename || !name.trim() || name.trim() === entry.label) {
		return
	}
	const id = teamId.value
	const { providerId, entryId } = entry
	await resourcesStore.run({
		id: 'rename-resource',
		label: t('circles', 'Rename resource'),
		run: () => resourcesStore.renameResource(id, providerId, entryId, name.trim()),
	})
}

/** Delete the confirmed app-owned resource and refresh the navigation. */
async function onDeleteResource(): Promise<void> {
	const entry = resourceToDelete.value
	const id = teamId.value
	if (!entry?.providerId || !entry.entryId || !entry.canDelete) {
		return
	}
	await resourcesStore.deleteResource(id, entry.providerId, entry.entryId)
	if (navigationActive && teamId.value === id) {
		resourceToDelete.value = null
		if (route.name === 'team-app' && route.params.providerId === entry.providerId && route.params.entryId === entry.entryId) {
			await router.push({ name: 'team-folder', params: { teamId: id } })
		}
	}
	await resourcesStore.refreshResource(id, entry.providerId)
}

/**
 * Start dragging an entry (admins and above only).
 *
 * @param entry - The dragged entry
 * @param event - The dragstart event
 */
function onEntryDragStart(entry: NavigationEntry, event: DragEvent): void {
	if (!isTeamAdmin.value) {
		return
	}
	draggedId.value = entry.id
	const visible = new Set(orderedEntries.value.map(({ id }) => id))
	dragOrder.value = teamResources.value.tabOrder.filter(({ id }) => visible.has(id))
	if (event.dataTransfer) {
		event.dataTransfer.effectAllowed = 'move'
		// Firefox refuses to start a drag without data
		event.dataTransfer.setData('text/plain', entry.id)
	}
}

/**
 * Accept drops anywhere in the navigation while a drag is in progress — a
 * rejected drop makes the browser animate the ghost snapping back to the
 * entry's original place on mouseup.
 *
 * @param event - The dragover event
 */
function onListDragOver(event: DragEvent): void {
	if (!draggedId.value) {
		return
	}
	event.preventDefault()
	if (event.dataTransfer) {
		event.dataTransfer.dropEffect = 'move'
	}
}

/**
 * Reorder live while the dragged entry hovers another entry.
 *
 * @param entry - The hovered entry
 * @param event - The dragover event
 */
function onEntryDragOver(entry: NavigationEntry, event: DragEvent): void {
	const order = dragOrder.value
	if (!order || !draggedId.value) {
		return
	}
	// Also accepts the drop on the dragged entry itself, where the pointer
	// usually sits after the live reorder moved it under the pointer.
	onListDragOver(event)
	if (entry.id === draggedId.value) {
		return
	}

	const from = order.findIndex(({ id }) => id === draggedId.value)
	const over = order.findIndex(({ id }) => id === entry.id)
	if (from === -1 || over === -1) {
		return
	}
	// Insert before or after the hovered entry depending on which half the
	// pointer is in, so the reorder follows the pointer without jitter.
	const rect = (event.currentTarget as HTMLElement).getBoundingClientRect()
	const inLowerHalf = event.clientY > rect.top + rect.height / 2
	let to = inLowerHalf ? over + 1 : over
	if (from < to) {
		to--
	}
	if (to !== from) {
		const [dragged] = order.splice(from, 1)
		order.splice(to, 0, dragged!)
	}
}

/** Persist the new order when the drag ends. */
async function onEntryDragEnd(): Promise<void> {
	const order = dragOrder.value
	draggedId.value = null
	dragOrder.value = null
	if (!order || order.map(({ id }) => id).join('\n') === teamResources.value.tabOrder.map(({ id }) => id).join('\n')) {
		return
	}
	try {
		// The store applies the order optimistically and rolls back on failure.
		await resourcesStore.saveOrder(teamId.value, order)
	} catch (error) {
		logger.error('Could not save the navigation order', { error, teamId: teamId.value })
		showError(t('circles', 'Could not save the navigation order'))
	}
}

</script>

<template>
	<NcAppNavigation
		v-if="teamId"
		:aria-label="t('circles', 'Team sections')"
		@dragover="onListDragOver"
		@drop.prevent>
		<template #search>
			<TeamHeader
				v-if="circle"
				class="team-navigation__team-header"
				:circle="circle" />
		</template>

		<template #list>
			<NcAppNavigationCaption
				:name="t('circles', 'Team resources')"
				:aria-label="t('circles', 'Manage team resources')">
				<template v-if="isTeamAdmin" #actionsTriggerIcon>
					<NcIconSvgWrapper :path="mdiPlus" :size="20" />
				</template>
				<template v-if="isTeamAdmin" #actions>
					<NcActionButton
						v-for="entry in createMenuEntries"
						:key="entry.id"
						closeAfterClick
						:disabled="resourcesStore.busy || creating"
						@click="resourcesStore.run(entry)">
						<template #icon>
							<span class="team-navigation__action-icon" aria-hidden="true">
								<span
									v-if="entry.iconUrl"
									class="team-navigation__app-icon"
									:style="{ maskImage: `url(${JSON.stringify(entry.iconUrl)})` }" />
								<TeamAppIcon v-else :icon="entry.icon" />
							</span>
						</template>
						{{ entry.label }}
					</NcActionButton>
				</template>
			</NcAppNavigationCaption>
			<NcAppNavigationItem
				v-for="entry in orderedEntries"
				:key="entry.id"
				class="team-navigation__entry"
				:class="{ 'team-navigation__entry--dragging': entry.id === draggedId }"
				:name="entry.label"
				:to="entry.to"
				:href="entry.to ? undefined : entry.href"
				:editable="isTeamAdmin && (Boolean(entry.page) || entry.canRename === true)"
				:editLabel="entry.page ? t('circles', 'Rename page') : t('circles', 'Rename resource')"
				:editPlaceholder="entry.page ? t('circles', 'Page name') : t('circles', 'Resource name')"
				:target="entry.openInNewTab ? '_blank' : undefined"
				:rel="entry.openInNewTab ? 'noopener noreferrer' : undefined"
				:draggable="isTeamAdmin"
				@update:name="entry.page ? onRenamePage(entry.page, $event) : onRenameResource(entry, $event)"
				@dragstart="onEntryDragStart(entry, $event)"
				@dragover="onEntryDragOver(entry, $event)"
				@drop.prevent
				@dragend="onEntryDragEnd">
				<template #icon>
					<TeamAppIcon :icon="entry.icon" :svg="entry.iconSvg" :url="entry.iconURL" />
				</template>
				<template v-if="entry.href && entry.openInNewTab" #counter>
					<NcIconSvgWrapper inline :path="mdiArrowTopRight" :size="16" />
				</template>
				<template v-if="isTeamAdmin && (entry.page || entry.canDelete)" #actions>
					<NcActionButton
						v-if="entry.page"
						closeAfterClick
						@click="onDeletePage(entry.page)">
						<template #icon>
							<NcIconSvgWrapper :path="mdiTrashCanOutline" :size="20" />
						</template>
						{{ t('circles', 'Delete page') }}
					</NcActionButton>
					<NcActionButton
						v-if="!entry.page && entry.canDelete"
						closeAfterClick
						:disabled="resourcesStore.busy"
						@click="resourceToDelete = entry">
						<template #icon>
							<NcIconSvgWrapper :path="mdiTrashCanOutline" :size="20" />
						</template>
						{{ t('circles', 'Delete resource') }}
					</NcActionButton>
				</template>
			</NcAppNavigationItem>
			<li v-if="addingPage" class="team-navigation__new-page">
				<NcTextField
					ref="newPageInput"
					v-model="newPageName"
					:label="t('circles', 'Page name')"
					:disabled="creating"
					showTrailingButton
					trailingButtonIcon="arrowEnd"
					:trailingButtonLabel="t('circles', 'Create page')"
					@trailingButtonClick="submitNewPage"
					@keyup.enter="submitNewPage"
					@keyup.esc="cancelNewPage" />
			</li>
			<li v-if="teamResources.orderError" class="team-navigation__provider-error">
				{{ t('circles', 'Could not load team navigation. Reload the page to try again.') }}
			</li>
		</template>
		<!-- Members and settings pinned at the bottom, like Talk's settings entry -->
		<template #footer>
			<ul v-if="circle?.isMember" class="team-navigation__footer">
				<NcActionSeparator />

				<NcAppNavigationItem
					:name="t('circles', 'Members')"
					:to="{ name: 'team-members', params: { teamId } }">
					<template #icon>
						<NcIconSvgWrapper :path="route.name === 'team-members' ? mdiAccountMultiple : mdiAccountMultipleOutline" :size="20" />
					</template>
				</NcAppNavigationItem>

				<NcAppNavigationItem
					v-if="canManage"
					:name="t('circles', 'Team settings')"
					@click="settingsOpen = true">
					<template #icon>
						<NcIconSvgWrapper :path="mdiCogOutline" :size="20" />
					</template>
				</NcAppNavigationItem>
			</ul>
		</template>
	</NcAppNavigation>

	<TeamSettingsDialog
		v-if="settingsOpen && circle"
		v-model:open="settingsOpen"
		:circle="circle" />

	<NcDialog :open="resourceToDelete !== null" :name="t('circles', 'Delete resource')" @update:open="!$event && (resourceToDelete = null)">
		<p>{{ t('circles', 'Are you sure you want to delete "{name}"? This may be permanent.', { name: resourceToDelete?.label ?? '' }) }}</p>
		<template #actions>
			<NcButton variant="error" :disabled="resourcesStore.busy" @click="resourcesStore.run({ id: 'delete-resource', label: t('circles', 'Delete resource'), run: onDeleteResource })">
				{{ t('circles', 'Delete resource') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<style lang="scss" scoped>
.team-navigation__action-icon {
	display: flex;
	flex: 0 0 var(--default-clickable-area);
	align-items: center;
	justify-content: center;
	width: var(--default-clickable-area);
	height: var(--default-clickable-area);
}

.team-navigation__app-icon {
	display: block;
	flex: 0 0 20px;
	width: 20px;
	height: 20px;
	background-color: currentColor;
	mask-position: center;
	mask-repeat: no-repeat;
	mask-size: contain;
}

.team-navigation__team-header {
	padding: calc(2 * var(--default-grid-baseline));
	padding-block-end: var(--default-grid-baseline);
}

.team-navigation__entry--dragging {
	opacity: 0.4;
}

.team-navigation__new-page {
	list-style: none;
	padding: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline));
}

.team-navigation__provider-error {
	padding: calc(2 * var(--default-grid-baseline));
	overflow-wrap: anywhere;
}

.team-navigation__entry :deep(.app-navigation-entry:has(> .app-navigation-entry-link:focus-visible)) {
	box-shadow: 0 0 0 4px var(--color-main-background);
	outline: 2px solid var(--color-main-text);
}

.team-navigation__entry :deep(.app-navigation-entry > .app-navigation-entry-link:focus-visible) {
	box-shadow: none;
	outline: none;
}

.team-navigation__footer {
	padding: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline)) calc(2 * var(--default-grid-baseline));
}
</style>
