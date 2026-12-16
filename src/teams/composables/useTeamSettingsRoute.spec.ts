/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Ref } from 'vue'
import type Circle from '../team-page/models/circle.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { defineComponent, ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { canOpenTeamSettings, useTeamSettingsRoute } from './useTeamSettingsRoute.ts'

const circleWithLevel = (level: number) => ({ initiator: { level } }) as unknown as Circle

/**
 * Mount a component using the composable at the given URL.
 *
 * @param url - the initial route
 * @param circle - the circle the composable reads
 */
async function setup(url: string, circle: Ref<Circle | null>) {
	const router = createRouter({
		history: createMemoryHistory(),
		routes: [{ name: 'team-home', path: '/team/:teamId/home', component: { template: '<div />' } }],
	})
	await router.push(url)

	let settingsOpen!: ReturnType<typeof useTeamSettingsRoute>['settingsOpen']
	mount(defineComponent({
		setup() {
			settingsOpen = useTeamSettingsRoute(() => circle.value).settingsOpen
			return () => null
		},
	}), { global: { plugins: [router] } })
	await flushPromises()

	return { router, settingsOpen }
}

describe('canOpenTeamSettings', () => {
	it('allows moderators and up', () => {
		expect(canOpenTeamSettings(circleWithLevel(1))).toBe(false)
		expect(canOpenTeamSettings(circleWithLevel(4))).toBe(true)
		expect(canOpenTeamSettings(circleWithLevel(9))).toBe(true)
		expect(canOpenTeamSettings(null)).toBe(false)
	})
})

describe('useTeamSettingsRoute', () => {
	it('opens from the query for a manager', async () => {
		const { settingsOpen } = await setup('/team/t1/home?settings=1', ref(circleWithLevel(8)))

		expect(settingsOpen.value).toBe(true)
	})

	it('stays closed without the query', async () => {
		const { settingsOpen } = await setup('/team/t1/home', ref(circleWithLevel(8)))

		expect(settingsOpen.value).toBe(false)
	})

	it('adds the query when opened and removes it when closed', async () => {
		const { router, settingsOpen } = await setup('/team/t1/home?foo=bar', ref(circleWithLevel(9)))

		settingsOpen.value = true
		await flushPromises()
		expect(router.currentRoute.value.query).toEqual({ foo: 'bar', settings: '1' })
		expect(settingsOpen.value).toBe(true)

		settingsOpen.value = false
		await flushPromises()
		expect(router.currentRoute.value.query).toEqual({ foo: 'bar' })
		expect(settingsOpen.value).toBe(false)
	})

	it('waits for the circle before deciding', async () => {
		const circle = ref<Circle | null>(null)
		const { router, settingsOpen } = await setup('/team/t1/home?settings=1', circle)

		expect(settingsOpen.value).toBe(false)
		expect(router.currentRoute.value.query).toEqual({ settings: '1' })

		circle.value = circleWithLevel(4)
		await flushPromises()
		expect(settingsOpen.value).toBe(true)
	})

	it('drops the query for users who may not manage the team', async () => {
		const circle = ref<Circle | null>(null)
		const { router, settingsOpen } = await setup('/team/t1/home?settings=1', circle)

		circle.value = circleWithLevel(1)
		await flushPromises()
		expect(settingsOpen.value).toBe(false)
		expect(router.currentRoute.value.query).toEqual({})
	})
})
