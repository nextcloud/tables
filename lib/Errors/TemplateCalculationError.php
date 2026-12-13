<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Tables\Errors;

use InvalidArgumentException;
use OCP\IL10N;

class TemplateCalculationError extends InvalidArgumentException {
	public function __construct(
		public readonly string $reason,
		public readonly string $reference = '',
	) {
		parent::__construct($reason);
	}

	public function localize(IL10N $l): string {
		return match ($this->reason) {
			'malformed_template' => $l->t('Malformed template'),
			'unknown_column' => $l->t('Unknown or ambiguous column: %s', [$this->reference]),
			'invalid_utf8' => $l->t('Invalid UTF-8 template'),
			'unbound_placeholder' => $l->t('Unbound placeholder: %s', [$this->reference]),
			'structured_value' => $l->t('Unsupported structured value'),
			'result_length' => $l->t('Calculated text exceeds maximum result length'),
			'invalid_settings' => $l->t('Invalid calculated column settings'),
			'template_length' => $l->t('Template must contain between 1 and 8192 bytes'),
			'invalid_bindings' => $l->t('Stored template bindings are invalid; change the template explicitly.'),
			default => $l->t('Calculated text could not be evaluated.'),
		};
	}
}
