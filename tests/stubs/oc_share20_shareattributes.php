<?php

/**
 * SPDX-FileCopyrightText: 2023-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2019-2022 ownCloud GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Share20;

use OCP\Share\IAttributes;

class ShareAttributes implements IAttributes {
	public function __construct()
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function setAttribute(string $scope, string $key, mixed $value): IAttributes
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function getAttribute(string $scope, string $key): mixed
    {
    }

	/**
	 * @inheritdoc
	 */
	#[\Override]
    public function toArray(): array
    {
    }
}
