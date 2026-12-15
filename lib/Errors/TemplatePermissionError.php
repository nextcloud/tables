<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Tables\Errors;

use OCP\IL10N;

class TemplatePermissionError extends PermissionError {
	public function __construct(
		public readonly string $reason,
	) {
		parent::__construct($reason);
	}

	public function localize(IL10N $l): string {
		return match ($this->reason) {
			'invalid_dependencies' => $l->t('Invalid calculated column dependencies.'),
			default => $l->t('Calculated column requires all source columns to be visible.'),
		};
	}
}
