<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCA\Tables\Validation\TechnicalNameValidator;
use OCP\AppFramework\Db\Entity;

/**
 * @method getContextId(): int
 * @method setContextId(int $value): void
 * @method getNodeId(): int
 * @method setNodeId(int $value): void
 * @method getNodeType(): int
 * @method setNodeType(int $value): void
 * @method getPermissions(): int
 * @method setPermissions(int $value): void
 * @method getSlug(): string
 * @method setSlug(string $value): void
 */

class ContextNodeRelation extends Entity implements \JsonSerializable {
	public const DEFAULT_TABLE_SLUG_PREFIX = 'table_';
	public const DEFAULT_VIEW_SLUG_PREFIX = 'view_';

	protected ?int $contextId = null;
	protected ?int $nodeId = null;
	protected ?int $nodeType = null;
	protected ?int $permissions = null;
	protected ?string $slug = null;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('context_id', 'integer');
		$this->addType('node_id', 'integer');
		$this->addType('node_type', 'integer');
		$this->addType('permissions', 'integer');
	}

	/**
	 * Whether a slug has the reserved form of the automatic `table_<id>` or `view_<id>`.
	 */
	public static function isDefaultSlug(string $slug): bool {
		return TechnicalNameValidator::isDefaultName($slug, self::DEFAULT_TABLE_SLUG_PREFIX)
			|| TechnicalNameValidator::isDefaultName($slug, self::DEFAULT_VIEW_SLUG_PREFIX);
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'contextId' => $this->getContextId(),
			'nodeId' => $this->getNodeId(),
			'nodeType' => $this->getNodeType(),
			'permissions' => $this->getPermissions(),
			'slug' => $this->getSlug(),
		];
	}
}
