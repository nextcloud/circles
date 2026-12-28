/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/axios', () => ({
	default: {
		post: vi.fn(),
		get: vi.fn(),
		put: vi.fn(),
		delete: vi.fn(),
	},
}))

vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: (path: string) => `/ocs/${path}`,
}))

vi.mock('../logger.ts', () => ({
	logger: { error: vi.fn(), warn: vi.fn(), debug: vi.fn() },
}))

vi.mock('./team-page/models/constants.ts', () => ({
	MemberTypes: { CIRCLE: 16 },
	SHARES_TYPES_MEMBER_MAP: {},
}))

vi.mock('./team-page/services/collaborationAutocompletion.js', () => ({
	getRecommendations: vi.fn(),
	getSuggestions: vi.fn(),
}))

const { createTeam, fetchCreationStoragePools, fetchTeamMembers, fetchTeams, joinTeam, setTeamFavorite, reorderFavoriteTeams, getStoragePools, setStoragePoolLimit, assignTeamStoragePool } = await import('./api.ts')

describe('fetchTeams', () => {
	it('splits active members from discoverable teams', async () => {
		const circles = [
			{ id: 'owner-team', name: 'owner-team', displayName: 'Zebra owner', population: 3, initiator: { level: 9, status: 'Member' } },
			{ id: 'open-team', name: 'open-team', displayName: 'Bravo open', population: 10, initiator: null, config: 24 },
			{ id: 'closed-team', name: 'closed-team', displayName: 'Charlie closed', population: 7, initiator: null, config: 8 },
			{ id: 'pending-team', name: 'pending-team', displayName: 'Alpha pending', population: 5, initiator: { level: 0, status: 'Requesting' }, config: 88 },
			{ id: 'invited-team', name: 'invited-team', displayName: 'Echo invited', population: 2, initiator: { level: 0, status: 'Invited' } },
		]
		vi.mocked(axios.get)
			.mockResolvedValueOnce({ data: { ocs: { data: circles } } })
			.mockResolvedValueOnce({ data: { ocs: { data: [] } } })
			.mockResolvedValueOnce({ data: { ocs: { data: { circleIds: [] } } } })

		const overview = await fetchTeams()

		expect(overview.teams.map((team) => team.id)).toEqual(['owner-team', 'invited-team'])
		expect(overview.teams[0].myRole).toBe('owner')
		expect(overview.discoverableTeams.map((team) => team.id)).toEqual(['pending-team', 'open-team', 'closed-team'])
		expect(overview.discoverableTeams[0]).toMatchObject({ pending: true, canJoin: false, memberCount: 5 })
		expect(overview.discoverableTeams[1]).toMatchObject({ pending: false, canJoin: true, memberCount: 10 })
		expect(overview.discoverableTeams[2]).toMatchObject({ pending: false, canJoin: false, memberCount: 7 })
	})

	it('returns an empty list when the circles response carries no data', async () => {
		vi.mocked(axios.get)
			.mockResolvedValueOnce({ data: { ocs: {} } })
			.mockResolvedValueOnce({ data: { ocs: { data: [] } } })
			.mockResolvedValueOnce({ data: { ocs: { data: { circleIds: [] } } } })

		await expect(fetchTeams()).resolves.toEqual({ teams: [], discoverableTeams: [] })
	})

	it('uses fallback metadata for discoverable and member teams', async () => {
		const circles = [
			{ id: 'discoverable-defaults', name: 'Fallback discoverable', displayName: '', initiator: null },
			{ id: 'member-defaults', name: 'Fallback member', displayName: '', initiator: { level: 1, status: 'Member' } },
			{ id: 'member-preview-count', name: 'Preview member', displayName: 'Preview member', initiator: { level: 1, status: 'Member' } },
		]
		vi.mocked(axios.get)
			.mockResolvedValueOnce({ data: { ocs: { data: circles } } })
			.mockResolvedValueOnce({
				data: {
					ocs: {
						data: [{
							singleId: 'member-preview-count',
							members: [{ singleId: 'alice', userId: 'alice', displayName: 'Alice', type: 1 }],
							resources: [],
						}],
					},
				},
			})
			.mockResolvedValueOnce({ data: { ocs: { data: { circleIds: [] } } } })

		const overview = await fetchTeams()

		expect(overview.discoverableTeams).toMatchObject([{
			id: 'discoverable-defaults',
			displayName: 'Fallback discoverable',
			description: '',
			memberCount: 0,
			canJoin: false,
			pending: false,
		}])
		expect(overview.teams).toMatchObject([
			{ id: 'member-defaults', displayName: 'Fallback member', description: '', memberCount: 0 },
			{
				id: 'member-preview-count',
				displayName: 'Preview member',
				memberCount: 1,
				members: [{ id: 'alice', userId: 'alice', displayName: 'Alice', isUser: true, role: 'member' }],
			},
		])
	})

	it('marks nested teams in member previews', async () => {
		vi.mocked(axios.get)
			.mockResolvedValueOnce({ data: { ocs: { data: [{ id: 'outer', name: 'Outer', displayName: 'Outer', initiator: { level: 1, status: 'Member' } }] } } })
			.mockResolvedValueOnce({
				data: {
					ocs: {
						data: [{
							singleId: 'outer',
							members: [
								{ singleId: 'alice', userId: 'alice', displayName: 'Alice', type: 1, isTeam: false },
								{ singleId: 'group', userId: 'admins', displayName: 'Admins', type: 16, isTeam: false },
								{ singleId: 'nested', userId: 'Nested', displayName: 'Nested', type: 16, isTeam: true },
							],
							resources: [],
						}],
					},
				},
			})
			.mockResolvedValueOnce({ data: { ocs: { data: { circleIds: [] } } } })

		const [team] = (await fetchTeams()).teams

		expect(team.members.map((member) => member.isTeam)).toEqual([false, false, true])
	})
})

describe('fetchTeamMembers', () => {
	it('marks nested teams', async () => {
		vi.mocked(axios.get).mockResolvedValueOnce({
			data: {
				ocs: {
					data: [
						{ singleId: 'alice', userId: 'alice', displayName: 'Alice', userType: 1, basedOn: { source: 1 }, level: 1 },
						{ singleId: 'group', userId: 'admins', displayName: 'Admins', userType: 16, basedOn: { source: 2 }, level: 1 },
						{ singleId: 'nested', userId: 'Nested', displayName: 'Nested', userType: 16, basedOn: { source: 16 }, level: 1 },
					],
				},
			},
		})

		const members = await fetchTeamMembers('outer')

		expect(members.map((member) => member.isTeam)).toEqual([false, false, true])
	})
})

describe('joinTeam', () => {
	it('returns requested when the join requires approval', async () => {
		vi.mocked(axios.put).mockResolvedValueOnce({ data: { ocs: { data: { status: 'Requesting' } } } })

		await expect(joinTeam('team1')).resolves.toBe('requested')
		expect(axios.put).toHaveBeenCalledWith(expect.stringMatching(/\/join$/), {})
	})

	it('returns joined for an immediate membership', async () => {
		vi.mocked(axios.put).mockResolvedValueOnce({ data: { ocs: { data: { status: 'Member' } } } })

		await expect(joinTeam('team1')).resolves.toBe('joined')
		expect(axios.put).toHaveBeenCalledWith(expect.stringMatching(/\/join$/), {})
	})

	it('propagates a rejected join request', async () => {
		vi.mocked(axios.put).mockRejectedValueOnce(new Error('join failed'))

		await expect(joinTeam('team1')).rejects.toThrow('join failed')
	})
})

describe('createTeam', () => {
	beforeEach(() => {
		vi.mocked(axios.post).mockResolvedValue({
			data: { ocs: { data: { id: 'team1' } } },
		})
	})

	it('requests a team folder by default', async () => {
		await createTeam('Design')

		expect(axios.post).toHaveBeenCalledWith(
			'/ocs/apps/circles/circles',
			{ name: 'Design', createTeamFolder: true },
		)
	})

	it('can skip team folder creation', async () => {
		await createTeam('Design', false)

		expect(axios.post).toHaveBeenCalledWith(
			'/ocs/apps/circles/circles',
			{ name: 'Design', createTeamFolder: false },
		)
	})

	it('loads eligible creation pools and their automatic default', async () => {
		const options = { defaultPoolId: 'group:engineering', pools: [{ id: 'group:engineering', label: 'Engineering' }] }
		vi.mocked(axios.get).mockResolvedValueOnce({ data: { ocs: { data: options } } })

		await expect(fetchCreationStoragePools()).resolves.toEqual(options)
		expect(axios.get).toHaveBeenCalledWith('/ocs/apps/circles/teams/creation/storage-pools')
	})

	it('returns the created team and reports a rejected folder separately', async () => {
		vi.mocked(axios.post).mockResolvedValueOnce({ data: { ocs: { data: {
			id: 'team1',
			teamFolderProvisioning: { status: 'failed', code: 'storage_pool_exceeded' },
		} } } })
		const warning = vi.fn()
		await expect(createTeam('Design', true, warning)).resolves.toBe('team1')
		expect(warning).toHaveBeenCalledWith('storage_pool_exceeded')
	})
})

describe('storage pool API', () => {
	it('reads provider support and server-calculated allocations', async () => {
		const state = { supported: true, pools: [{ id: 'default', groupId: null, limit: 100, allocated: 60, hasUnlimitedFolders: false }] }
		vi.mocked(axios.get).mockResolvedValueOnce({ data: { ocs: { data: state } } })
		await expect(getStoragePools()).resolves.toEqual(state)
	})

	it('keeps zero budget distinct from unlimited', async () => {
		vi.mocked(axios.put).mockResolvedValue({ data: { ocs: { data: {} } } })
		await setStoragePoolLimit(null, 0)
		expect(axios.put).toHaveBeenLastCalledWith('/ocs//apps/circles/admin/storage-pools', { groupId: null, limit: 0 })
		await setStoragePoolLimit('engineering', null)
		expect(axios.put).toHaveBeenLastCalledWith('/ocs//apps/circles/admin/storage-pools', { groupId: 'engineering', limit: null })
	})

	it('uses the admin endpoint to change financing without membership changes', async () => {
		vi.mocked(axios.put).mockResolvedValueOnce({ data: { ocs: { data: { storagePoolId: 'default' } } } })
		await expect(assignTeamStoragePool('team1', null)).resolves.toEqual({ storagePoolId: 'default' })
		expect(axios.put).toHaveBeenLastCalledWith(expect.stringContaining('/storage-pool'), { groupId: null })
	})

	it('keeps financing teams distinct from groups when saving and moving', async () => {
		vi.mocked(axios.put).mockResolvedValue({ data: { ocs: { data: {} } } })
		await setStoragePoolLimit(null, 100, 'source')
		expect(axios.put).toHaveBeenLastCalledWith('/ocs//apps/circles/admin/storage-pools', { groupId: null, limit: 100, sourceTeamId: 'source' })
		await assignTeamStoragePool('target', null, 'source')
		expect(axios.put).toHaveBeenLastCalledWith(expect.stringContaining('/storage-pool'), { groupId: null, sourceTeamId: 'source' })
	})
})

describe('favorite teams API', () => {
	beforeEach(() => vi.resetAllMocks())

	it('returns the canonical favorite list after a toggle', async () => {
		vi.mocked(axios.put).mockResolvedValue({ data: { ocs: { data: { circleIds: ['A', 'B'] } } } })
		expect(await setTeamFavorite('B', true)).toEqual(['A', 'B'])
		expect(axios.put).toHaveBeenCalledWith(expect.stringContaining('/favorite'), { isFavorite: true })
	})

	it('includes the expected order and reads the canonical response', async () => {
		vi.mocked(axios.put).mockResolvedValue({ data: { ocs: { data: { circleIds: ['B', 'A'] } } } })
		expect(await reorderFavoriteTeams(['B', 'A'], ['A', 'B'])).toEqual(['B', 'A'])
		expect(axios.put).toHaveBeenCalledWith('/ocs/apps/circles/teams/favorites/order', {
			circleIds: ['B', 'A'],
			expectedCircleIds: ['A', 'B'],
		})
	})

	it('still loads teams when favorites cannot be read', async () => {
		vi.mocked(axios.get).mockResolvedValueOnce({ data: { ocs: { data: [{ id: 'A', name: 'A', displayName: 'A', initiator: { level: 1 } }] } } })
			.mockResolvedValueOnce({ data: { ocs: { data: [] } } })
			.mockRejectedValueOnce(new Error('favorites unavailable'))
		const overview = await fetchTeams()
		expect(overview.teams.map((team) => [team.id, team.isFavorite])).toEqual([['A', false]])
	})
})
