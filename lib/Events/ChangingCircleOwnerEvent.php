<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Circles\Events;

use OCA\Circles\Model\Federated\FederatedEvent;
use OCA\Circles\Model\Member;

/**
 * Class ChangingCircleOwnerEvent
 *
 * This event is called when the ownership of a Circle is transferred to another member,
 * either by promoting a member to owner or because the owner left the Circle.
 * This event is called on every instance of Nextcloud related to the Circle.
 *
 * The new owner is already updated in the members table.
 * The previous owner has either been demoted to admin or is leaving the Circle.
 *
 * @package OCA\Circles\Events
 */
class ChangingCircleOwnerEvent extends CircleGenericEvent {
	public function __construct(
		FederatedEvent $federatedEvent,
		private readonly Member $previousOwner,
		private readonly Member $newOwner,
	) {
		parent::__construct($federatedEvent);
	}

	public function getPreviousOwner(): Member {
		return $this->previousOwner;
	}

	public function getNewOwner(): Member {
		return $this->newOwner;
	}
}
