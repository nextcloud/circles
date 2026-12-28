/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { shallowMount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TeamMembers from './TeamMembers.vue'

describe('TeamMembers', () => {
	it('passes the team picture url for nested team members only', () => {
		const wrapper = shallowMount(TeamMembers, {
			props: {
				members: [
					{ userId: 'alice', singleId: 'alice-id', displayName: 'Alice', type: 1, isUser: true, isTeam: false, url: '#' },
					{ userId: 'admins', singleId: 'group-id', displayName: 'Admins', type: 16, isUser: false, isTeam: false, url: '#' },
					{ userId: 'Nested', singleId: 'team2', displayName: 'Nested', type: 16, isUser: false, isTeam: true, url: '#' },
				],
			},
		})
		const [alice, group, nested] = wrapper.findAllComponents({ name: 'NcAvatar' })

		expect(nested.props('url')).toContain('/apps/circles/circles/team2/avatar')
		expect(alice.props('url')).toBeUndefined()
		expect(group.props('url')).toBeUndefined()
	})
})
