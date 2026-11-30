/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { TeamCalendar } from './api.ts'
import type { SharedResource } from './types.ts'

import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useTeamResourcesStore } from './resourcesStore.ts'

const fetchTeamResources = vi.hoisted(() => vi.fn<(teamId: string) => Promise<SharedResource[]>>(async () => []))
const fetchTeamDeckBoards = vi.hoisted(() => vi.fn(async () => [] as { id: number, title: string, url: string }[]))
const getTeamCalendar = vi.hoisted(() => vi.fn<(teamId: string) => Promise<TeamCalendar | null>>(async () => null))
const createTeamCalendar = vi.hoisted(() => vi.fn<(teamId: string) => Promise<TeamCalendar>>())

vi.mock('./api.ts', () => ({
	getTeamFolder: vi.fn(async () => null),
	upgradeTeamFolder: vi.fn(),
	fetchTeamPages: vi.fn(async () => []),
	fetchTeamResources,
	fetchTeamDeckBoards,
	getTeamCalendar,
	createTeamCalendar,
	fetchTabOrder: vi.fn(async () => []),
	saveTabOrder: vi.fn(),
}))

const TEAM = 'team-1'

const deckResource: SharedResource = {
	id: '5',
	label: 'Roadmap',
	url: 'https://cloud.example/apps/deck/board/5',
	provider: { id: 'deck', name: 'Deck' },
}
const talkResource: SharedResource = {
	id: 'token',
	label: 'General',
	url: 'https://cloud.example/call/token',
	provider: { id: 'talk', name: 'Talk' },
}

describe('teamResources store: team boards', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		setActivePinia(createPinia())
	})

	it('passes only deck resources as candidates and stores the boards', async () => {
		fetchTeamResources.mockResolvedValue([talkResource, deckResource])
		const board = { id: 5, title: 'Roadmap', url: deckResource.url }
		fetchTeamDeckBoards.mockResolvedValue([board])

		const store = useTeamResourcesStore()
		await store.ensureBoards(TEAM)

		expect(fetchTeamDeckBoards).toHaveBeenCalledWith(TEAM, [deckResource])
		expect(store.forTeam(TEAM).boards).toEqual([board])
		expect(store.forTeam(TEAM).boardsChecked).toBe(true)
	})

	it('caches until asked to refresh', async () => {
		const store = useTeamResourcesStore()
		await store.ensureBoards(TEAM)
		await store.ensureBoards(TEAM)
		expect(fetchTeamDeckBoards).toHaveBeenCalledTimes(1)

		await store.ensureBoards(TEAM, true)
		expect(fetchTeamDeckBoards).toHaveBeenCalledTimes(2)
	})

	it('marks the slot checked with no boards when the lookup fails', async () => {
		fetchTeamResources.mockResolvedValue([deckResource])
		fetchTeamDeckBoards.mockRejectedValue(new Error('deck went away'))

		const store = useTeamResourcesStore()
		await store.ensureBoards(TEAM)

		expect(store.forTeam(TEAM).boards).toEqual([])
		expect(store.forTeam(TEAM).boardsChecked).toBe(true)
	})

	it('loads the boards from the resources fetched by loadTeam', async () => {
		fetchTeamResources.mockResolvedValue([deckResource])

		const store = useTeamResourcesStore()
		await store.loadTeam(TEAM)

		expect(fetchTeamResources).toHaveBeenCalledTimes(1)
		expect(fetchTeamDeckBoards).toHaveBeenCalledWith(TEAM, [deckResource])
	})
})

describe('teamResources store: team calendar', () => {
	const calendar: TeamCalendar = { circleId: TEAM, uri: `app-generated--circles--${TEAM}`, displayName: 'Design' }

	beforeEach(() => {
		vi.clearAllMocks()
		setActivePinia(createPinia())
	})

	it('records the calendar and caches until asked to refresh', async () => {
		getTeamCalendar.mockResolvedValue(calendar)

		const store = useTeamResourcesStore()
		await store.ensureCalendar(TEAM)
		await store.ensureCalendar(TEAM)

		expect(getTeamCalendar).toHaveBeenCalledTimes(1)
		expect(store.forTeam(TEAM).calendar).toEqual(calendar)
		expect(store.forTeam(TEAM).calendarChecked).toBe(true)

		await store.ensureCalendar(TEAM, true)
		expect(getTeamCalendar).toHaveBeenCalledTimes(2)
	})

	it('records a missing calendar as checked', async () => {
		getTeamCalendar.mockResolvedValue(null)

		const store = useTeamResourcesStore()
		await store.ensureCalendar(TEAM)

		expect(store.forTeam(TEAM).calendar).toBeNull()
		expect(store.forTeam(TEAM).calendarChecked).toBe(true)
		expect(store.forTeam(TEAM).calendarError).toBe(false)
	})

	it('flags a failed lookup as unknown, not absent', async () => {
		getTeamCalendar.mockRejectedValue(new Error('server down'))

		const store = useTeamResourcesStore()
		await store.ensureCalendar(TEAM)

		expect(store.forTeam(TEAM).calendarChecked).toBe(false)
		expect(store.forTeam(TEAM).calendarError).toBe(true)
	})

	it('is loaded with the team', async () => {
		const store = useTeamResourcesStore()
		await store.loadTeam(TEAM)

		expect(getTeamCalendar).toHaveBeenCalledWith(TEAM)
	})

	it('records a created calendar', async () => {
		createTeamCalendar.mockResolvedValue(calendar)

		const store = useTeamResourcesStore()
		await expect(store.createCalendar(TEAM)).resolves.toEqual(calendar)

		expect(createTeamCalendar).toHaveBeenCalledWith(TEAM)
		expect(store.forTeam(TEAM).calendar).toEqual(calendar)
		expect(store.forTeam(TEAM).calendarChecked).toBe(true)
	})

	it('leaves the state untouched when creation fails', async () => {
		createTeamCalendar.mockRejectedValue(new Error('forbidden'))

		const store = useTeamResourcesStore()
		await expect(store.createCalendar(TEAM)).rejects.toThrow('forbidden')

		expect(store.forTeam(TEAM).calendar).toBeNull()
		expect(store.forTeam(TEAM).calendarChecked).toBe(false)
	})
})
