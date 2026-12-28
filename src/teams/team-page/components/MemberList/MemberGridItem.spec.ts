/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { shallowMount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import IconAccountGroupOutline from 'vue-material-design-icons/AccountGroupOutline.vue'
import Member from '../../models/member.ts'
import MemberGridItem from './MemberGridItem.vue'

vi.mock('@nextcloud/dialogs', () => ({ DialogBuilder: vi.fn(), showError: vi.fn(), showSuccess: vi.fn() }))

class FakeImage {
	static instances: FakeImage[] = []
	onload: (() => void) | null = null
	src = ''

	constructor() {
		FakeImage.instances.push(this)
	}
}

const NcAvatarStub = {
	name: 'NcAvatar',
	props: ['url', 'user', 'displayName', 'isNoUser', 'size'],
	template: '<div><slot name="icon" /></div>',
}

function mountItem(userType: number, source: number) {
	const member = new Member({ singleId: 'team2', userId: 'Design', displayName: 'Design', userType, basedOn: { source }, level: 1, status: 'Member' }, null as never)
	return shallowMount(MemberGridItem, {
		props: {
			member,
			isTeam: true,
		},
		global: {
			stubs: { NcAvatar: NcAvatarStub },
			mocks: {
				$store: { getters: { getCircle: () => ({ canManageMembers: false, initiator: null }) } },
				$route: { params: {} },
				t: (app: string, text: string) => text,
			},
		},
	})
}

describe('MemberGridItem', () => {
	beforeEach(() => {
		FakeImage.instances = []
		vi.stubGlobal('Image', FakeImage)
	})

	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('shows the themed icon until the team picture loads', async () => {
		const wrapper = mountItem(16, 16)
		await nextTick()

		expect(wrapper.findComponent(IconAccountGroupOutline).exists()).toBe(true)
		expect(wrapper.findComponent({ name: 'NcAvatar' }).props('url')).toBeUndefined()

		const [image] = FakeImage.instances
		image.onload?.()
		await nextTick()

		expect(image.src).toContain('/apps/circles/circles/team2/avatar')
		expect(wrapper.findComponent({ name: 'NcAvatar' }).props('url')).toContain('/apps/circles/circles/team2/avatar')
		expect(wrapper.findComponent(IconAccountGroupOutline).exists()).toBe(false)
	})

	it('never requests an avatar for group members', () => {
		mountItem(16, 2)

		expect(FakeImage.instances).toHaveLength(0)
	})
})
