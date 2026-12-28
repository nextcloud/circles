<!--
  - SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div :class="$style.memberGridItem">
		<NcAvatar
			v-if="isTeam"
			:url="teamPictureUrl"
			:display-name="member.displayName"
			:is-no-user="true"
			:size="32">
			<template v-if="!teamPictureUrl" #icon>
				<IconAccountGroupOutline :size="20" />
			</template>
		</NcAvatar>
		<NcAvatar
			v-else
			:user="member.userId"
			:display-name="member.displayName"
			:size="32" />
		<div :class="$style.memberInfo">
			<span :class="$style.memberName">{{ member.displayName }}</span>
			<span v-if="memberRole" :class="$style.memberRole">{{ memberRole }}</span>
		</div>

		<!-- Accept invite -->
		<div v-if="!loading && isPendingApproval && circle.canManageMembers" :class="$style.memberGridItemActions">
			<NcButton :aria-label="t('circles', 'Accept membership request')" @click="acceptMember">
				<template #icon>
					<IconCheckOutline :size="20" />
				</template>
			</NcButton>
			<NcButton :aria-label="t('circles', 'Reject membership request')" @click="deleteMember">
				<template #icon>
					<IconCloseOutline :size="20" />
				</template>
			</NcButton>
		</div>

		<NcActions v-else>
			<NcActionText v-if="loading" icon="icon-loading-small">
				{{ t('circles', 'Loading …') }}
			</NcActionText>

			<template v-else>
				<template v-if="canChangeLevel">
					<NcActionText>
						{{ t('circles', 'Manage level') }}
						<template #icon>
							<IconShieldCheckOutline :size="16" />
						</template>
					</NcActionText>
					<NcActionButton
						v-for="level in availableLevelsChange"
						:key="level"
						icon=""
						@click="changeLevel(level)">
						{{ levelChangeLabel(level) }}
					</NcActionButton>

					<NcActionSeparator />
				</template>

				<NcActionButton v-if="isCurrentUser && !circle.isOwner" @click="deleteMember">
					{{ t('circles', 'Leave team') }}
					<template #icon>
						<IconExitToApp :size="16" />
					</template>
				</NcActionButton>
				<NcActionButton v-else-if="canDelete" @click="deleteMember">
					<template #icon>
						<IconDeleteOutline :size="20" />
					</template>
					{{ t('circles', 'Remove member') }}
				</NcActionButton>
			</template>
		</NcActions>
	</div>
</template>

<script>
// @ts-nocheck
import { DialogBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { NcActionButton, NcActions, NcActionSeparator, NcActionText, NcAvatar, NcButton } from '@nextcloud/vue'
import IconAccountGroupOutline from 'vue-material-design-icons/AccountGroupOutline.vue'
import IconCheckOutline from 'vue-material-design-icons/CheckOutline.vue'
import IconCloseOutline from 'vue-material-design-icons/CloseOutline.vue'
import IconExitToApp from 'vue-material-design-icons/ExitToApp.vue'
import IconShieldCheckOutline from 'vue-material-design-icons/ShieldCheckOutline.vue'
import IconDeleteOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import { getAvatarUrl } from '../../../components/TeamAvatar.vue'
import RouterMixin from '../../mixins/RouterMixin.js'
import Circle from '../../models/circle.ts'
import { CIRCLES_MEMBER_LEVELS, MemberLevels, MemberStatus, MemberTypes } from '../../models/constants.ts'
import { changeMemberLevel } from '../../services/circles.ts'

export default {
	name: 'MemberGridItem',
	components: {
		NcAvatar,
		IconAccountGroupOutline,
		NcActions,
		NcActionButton,
		NcActionSeparator,
		NcActionText,
		IconDeleteOutline,
		IconExitToApp,
		IconShieldCheckOutline,
		IconCheckOutline,
		IconCloseOutline,
		NcButton,
	},

	mixins: [RouterMixin],
	props: {
		member: {
			type: Object,
			required: true,
		},

		isTeam: {
			type: Boolean,
			default: false,
		},
	},

	data() {
		return {
			loading: false,
			teamPictureUrl: undefined,
		}
	},

	computed: {
		/**
		 * Return the current circle
		 *
		 * @return {Circle}
		 */
		circle() {
			return this.$store.getters.getCircle(this.selectedCircle)
		},

		/**
		 * Current user member level
		 *
		 * @return {number}
		 */
		currentUserLevel() {
			return this.circle?.initiator?.level || MemberLevels.MEMBER
		},

		/**
		 * Current user member level
		 *
		 * @return {string}
		 */
		currentUserId() {
			return this.circle?.initiator?.singleId
		},

		/**
		 * Available levels change to the current user
		 *
		 * @return {Array}
		 */
		availableLevelsChange() {
			const levels = []
			// Can't change level of owner
			if (this.member.level === MemberLevels.OWNER) {
				return levels
			}

			// Can't change level of yourself
			if (this.isCurrentUser) {
				return levels
			}

			// From ADMIN, you can set ADMIN
			if (this.currentUserLevel >= MemberLevels.ADMIN && this.member.level !== MemberLevels.ADMIN) {
				levels.push(MemberLevels.ADMIN)
			}

			// From ADMIN, you can set MODERATOR and MEMBER
			if (this.currentUserLevel >= MemberLevels.ADMIN) {
				if (this.member.level !== MemberLevels.MODERATOR) {
					levels.push(MemberLevels.MODERATOR)
				}
				if (this.member.level !== MemberLevels.MEMBER) {
					levels.push(MemberLevels.MEMBER)
				}
			}

			// Owners can transfer ownership to another member
			if (this.circle.isOwner) {
				levels.push(MemberLevels.OWNER)
			}

			return levels
		},

		/**
		 * Is the current member the current user?
		 *
		 * @return {boolean}
		 */
		isCurrentUser() {
			return this.member.singleId === this.currentUserId
		},

		/**
		 * Is the current member pending moderator approval?
		 *
		 * @return {boolean}
		 */
		isPendingApproval() {
			return this.member.level === MemberLevels.NONE
				&& this.member.status === MemberStatus.REQUESTING
		},

		/**
		 * Can the current user change the level of others?
		 *
		 * @return {boolean}
		 */
		canChangeLevel() {
			return this.circle.canManageMembers
				&& this.availableLevelsChange.length > 0
				&& !this.isCurrentUser
		},

		/**
		 * Can the current user delete members or?
		 *
		 * @return {boolean}
		 */
		canDelete() {
			return this.circle.canManageMembers
				&& this.member.level < this.currentUserLevel
				&& !this.isCurrentUser
				&& this.member.level !== MemberLevels.OWNER
		},

		/**
		 * Get the member role name
		 *
		 * @return {string|null}
		 */
		memberRole() {
			if (!this.member.level || this.member.level === MemberLevels.NONE) {
				return null
			}
			return CIRCLES_MEMBER_LEVELS[this.member.level] || null
		},
	},

	mounted() {
		if (this.member.userType !== MemberTypes.CIRCLE) {
			return
		}

		// NcAvatar falls back to initials, not the icon, so only pass it a picture that loads
		const url = getAvatarUrl(this.member.singleId)
		const image = new Image()
		image.onload = () => {
			this.teamPictureUrl = url
		}
		image.src = url
	},

	methods: {
		/**
		 * Return the promote/demote member action label
		 *
		 * @param {MemberLevel} level the member level
		 * @return {string}
		 */
		levelChangeLabel(level) {
			if (level === MemberLevels.OWNER) {
				return t('circles', 'Promote as sole owner')
			}

			if (this.member.level < level) {
				return t('circles', 'Promote to {level}', { level: CIRCLES_MEMBER_LEVELS[level] })
			}
			return t('circles', 'Demote to {level}', { level: CIRCLES_MEMBER_LEVELS[level] })
		},

		/**
		 * Delete the current member
		 */
		async deleteMember() {
			if (!this.isCurrentUser) {
				await this.doDeleteMember()
				return
			}

			try {
				const dialog = new DialogBuilder()
					.setName(t('circles', 'Leave team'))
					.setText(t('circles', 'Are you sure you want to leave this team? This action cannot be undone.'))
					.setButtons([
						{
							label: t('circles', 'Cancel'),
							type: 'secondary',
							callback: () => { /* do nothing, just close */ },
						},
						{
							label: t('circles', 'Leave team'),
							type: 'error',
							callback: async () => {
								try {
									await this.doDeleteMember()
								} catch (e) {
									this.logger.error('Error in delete member callback', { e })
									showError(t('circles', 'Leave team failed.'))
								}
							},
						},
					])
					.build()

				await dialog.show()
			} catch (error) {
				// User cancelled the dialog - no action needed
			}
		},

		async doDeleteMember() {
			this.loading = true
			const teamName = this.circle.displayName

			try {
				await this.$store.dispatch('deleteMemberFromCircle', {
					member: this.member,
					leave: this.isCurrentUser,
				})
				if (this.isCurrentUser) {
					showSuccess(t('circles', 'You left "{name}"', { name: teamName }))
					this.$router.push({ name: 'home' })
				}
			} catch (error) {
				if (error?.response?.status === 404) {
					this.logger.debug('Member is not in circle')
					return
				}
				this.logger.error('Could not delete the member', { member: this.member, error })
				showError(t('circles', 'Could not delete the member {displayName}', this.member))
			} finally {
				this.loading = false
			}
		},

		async changeLevel(level) {
			this.loading = true

			try {
				await changeMemberLevel(this.circle.id, this.member.id, level)
				this.showLevelMenu = false

				// If we changed an owner, let's refresh the whole dataset to update all ownership & memberships
				if (level === MemberLevels.OWNER) {
					await this.$store.dispatch('getCircle', this.circle.id)
					await this.$store.dispatch('getCircleMembers', { circleId: this.circle.id })
					return
				}

				// this.member is a class. We're modifying the class setter, not the prop itself
				// eslint-disable-next-line vue/no-mutating-props
				this.member.level = level
			} catch (error) {
				this.logger.error('Could not change the member level', { level: CIRCLES_MEMBER_LEVELS[level], error })
				showError(t('circles', 'Could not change the member level to {level}', {
					level: CIRCLES_MEMBER_LEVELS[level],
				}))
			} finally {
				this.loading = false
			}
		},

		async acceptMember() {
			this.loading = true

			try {
				await await this.$store.dispatch('acceptCircleMember', {
					circleId: this.circle.id,
					memberId: this.member.id,
				})
			} catch (error) {
				this.logger.error('Could not accept membership request', { member: this.member, error })
				showError(t('circles', 'Could not accept membership request'))
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style lang="scss" module>
.member-grid-item {
	&__actions {
		display: flex;
		gap: 8px;
	}
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 8px;
	border-radius: var(--border-radius);
	background-color: var(--color-background-soft);

	.member-info {
		flex-grow: 1;
		display: flex;
		flex-direction: column;
		overflow: hidden;
	}

	.member-name {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	.member-role {
		font-size: 0.75rem;
		color: var(--color-text-maxcontrast);
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

}
</style>
