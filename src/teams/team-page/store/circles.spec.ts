/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, it, vi } from 'vitest'
import store from './circles.js'

vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn() }))
vi.mock('../models/constants.ts', () => ({ MemberLevels: {}, MemberTypes: {}, CircleConfigs: {} }))

it('updates loaded teams when the population response also includes an unloaded team', () => {
	const team = { _data: { populationInherited: 1 } }
	const state = { circles: { loaded: team } }

	store.mutations.updateCirclePopulationCount(state, { circleId: 'unloaded', populationInherited: 4 })
	store.mutations.updateCirclePopulationCount(state, { circleId: 'loaded', populationInherited: 2 })

	expect(state.circles).not.toHaveProperty('unloaded')
	expect(team._data.populationInherited).toBe(2)
})
