<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use JsonSerializable;
use OCA\Tables\Constants\ViewLayout;
use OCA\Tables\Model\FilterSet;
use OCA\Tables\Model\Permissions;
use OCA\Tables\Model\SortRuleSet;
use OCA\Tables\Model\ViewSettings;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\ValueObject\ViewColumnInformation;
use OCA\Tables\Vendor\Symfony\Component\Uid\Uuid;

/**
 * @psalm-suppress PropertyNotSetInConstructor
 *
 * @psalm-import-type TablesView from ResponseDefinitions
 *
 * @method getId(): int
 * @method setId(int $id)
 * @method string getUuid()
 * @method setUuid(?string $uuid)
 * @method getTitle(): string
 * @method setTitle(string $title)
 * @method getTechnicalName(): string
 * @method setTechnicalName(?string $technicalName)
 * @method getTableId(): int
 * @method setTableId(int $tableId)
 * @method getColumns(): string
 * @method setColumns(string $columns)
 * @method getColumnSettings(): string
 * @method setColumnSettings(string $columnSettings)
 * @method getCreatedBy(): string
 * @method setCreatedBy(string $createdBy)
 * @method getCreatedAt(): string
 * @method setCreatedAt(string $createdAt)
 * @method getFilter(): string
 * @method setFilter(string $filter)
 * @method getLastEditBy(): string
 * @method setLastEditBy(string $lastEditBy)
 * @method getLastEditAt(): string
 * @method setLastEditAt(string $lastEditAt)
 * @method getEmoji(): string
 * @method setEmoji(string $emoji)
 * @method getDescription(): string
 * @method setDescription(string $description)
 * @method getLayout(): ?string
 * @method setLayout(?string $layout)
 * @method getViewSettings(): ?string
 * @method setViewSettings(?string $viewSettings)
 * @method getIsShared(): bool
 * @method setIsShared(bool $isShared)
 * @method getOnSharePermissions(): ?Permissions
 * @method setOnSharePermissions(Permissions $onSharePermissions)
 * @method getHasShares(): bool
 * @method setHasShares(bool $hasShares)
 * @method getFavorite(): bool
 * @method setFavorite(bool $favorite)
 * @method getRowsCount(): int
 * @method setRowsCount(int $rowCount)
 * @method getSort(): string
 * @method setSort(string $sort)
 * @method getOwnerDisplayName(): string
 * @method setOwnerDisplayName(string $ownerDisplayName)
 * @method getOwnership(): ?string
 * @method setOwnership(string $ownership)
 * @method getExternalId(): ?int
 * @method setExternalId(?int $externalId)
 * @method getShareToken(): ?string
 * @method setShareToken(?string $shareToken)
 * @method getSidebarOrder(): ?int
 * @method setSidebarOrder(?int $sidebarOrder)
 */
class View extends EntitySuper implements JsonSerializable {
	protected ?string $uuid = null;
	protected ?string $title = null;
	protected ?string $technicalName = null;
	protected ?int $tableId = null;
	protected ?int $sidebarOrder = null;
	protected ?string $createdBy = null;
	protected ?string $createdAt = null;
	protected ?string $lastEditBy = null;
	protected ?string $lastEditAt = null;
	protected ?string $emoji = null;
	protected ?string $description = null;
	protected ?string $columns = null; // json
	protected ?string $sort = null; // json
	protected ?string $filter = null; // json
	protected ?string $layout = null;
	protected ?string $viewSettings = null; // json

	protected ?int $externalId = null;
	protected ?string $shareToken = null;

	// virtual properties
	protected ?bool $isShared = null;
	protected ?Permissions $onSharePermissions = null;
	protected ?bool $hasShares = false;
	protected bool $favorite = false;
	protected ?int $rowsCount = 0;
	protected ?string $ownership = null;
	protected ?string $ownerDisplayName = null;

	/** @var array<int, ViewColumnInformation>|null */
	private ?array $columnSettingsById = null;

	protected const VIRTUAL_PROPERTIES = ['isShared', 'onSharePermissions', 'hasShares', 'favorite', 'rowsCount', 'ownership', 'ownerDisplayName', 'columnSettingsById'];

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('uuid', 'string');
		$this->addType('tableId', 'integer');
		$this->addType('sidebarOrder', 'integer');
	}

	public function setter(string $name, array $args): void {
		if ($name === 'uuid') {
			$this->setOrAssignUuid($args[0]);
			return;
		}
		if ($name === 'columns') {
			$this->columnSettingsById = null;
		}
		parent::setter($name, $args);
	}

	private function setOrAssignUuid(?string $uuid): void {
		if ($this->uuid !== null) {
			throw new \RuntimeException('This view already has a UUID, they are immutable');
		}
		if ($uuid === null) {
			$this->applyUuid(Uuid::v7()->toRfc4122());
			return;
		}
		$this->applyUuid($uuid);
	}

	private function applyUuid(string $uuid): void {
		$this->uuid = $uuid;
		$this->markFieldUpdated('uuid');
	}

	/**
	 * @return list<int>
	 */
	public function getColumnsArray(): array {
		$columnSettings = $this->getColumnsSettingsArray();
		usort($columnSettings, static fn (ViewColumnInformation $a, ViewColumnInformation $b) => $a->getOrder() - $b->getOrder());
		return array_map(static fn (ViewColumnInformation $column): int => $column->getId(), $columnSettings);
	}

	/**
	 * @return array<int, ViewColumnInformation>
	 */
	private function getColumnSettingsById(): array {
		if ($this->columnSettingsById !== null) {
			return $this->columnSettingsById;
		}

		$columns = $this->getArray($this->getColumns());
		$hasSettings = is_array(reset($columns));
		$byId = [];
		foreach ($columns as $index => $column) {
			$setting = $hasSettings
				? ViewColumnInformation::fromArray($column)
				: new ViewColumnInformation($column, order: (int)$index + 1);
			$byId[$setting->getId()] = $setting;
		}

		return $this->columnSettingsById = $byId;
	}

	/**
	 * @return list<ViewColumnInformation>
	 */
	public function getColumnsSettingsArray(): array {
		return array_values($this->getColumnSettingsById());
	}

	public function findColumnSettingsForColumn(int $columnId): ?ViewColumnInformation {
		return $this->getColumnSettingsById()[$columnId] ?? null;
	}

	/**
	 * @psalm-suppress MismatchingDocblockReturnType
	 * @return list<array{columnId: int, mode: 'ASC'|'DESC'}>
	 */
	public function getSortArray(): array {
		$rawSortRules = $this->getArray($this->getSort());
		return SortRuleSet::createFromInputArray($rawSortRules)->jsonSerialize();
	}

	/**
	 * @psalm-suppress MismatchingDocblockReturnType
	 * @return list<list<array{columnId: int, operator: 'begins-with'|'ends-with'|'contains'|'does-not-contain'|'contains-item'|'is-equal'|'is-not-equal'|'is-greater-than'|'is-greater-than-or-equal'|'is-lower-than'|'is-lower-than-or-equal'|'is-empty', value: string|int|float|list<array{id: int, label: string, uuid?: string}>}>>
	 */
	public function getFilterArray():array {
		$rawFilters = $this->getArray($this->getFilter());
		return FilterSet::createFromInputArray($rawFilters)->jsonSerialize();
	}

	private function getArray(?string $json): array {
		if ($json === '' || $json === null || $json === 'null') {
			return [];
		}

		// Valid JSON that is not an object still has to satisfy the return type, so a
		// scalar is treated as no value rather than raising a TypeError on read.
		$decoded = \json_decode($json, true);

		return is_array($decoded) ? $decoded : [];
	}

	public function setColumnsArray(array $array):void {
		$this->setColumns(\json_encode($array));
	}

	public function setSortArray(array $array):void {
		$this->setSort(\json_encode($array));
	}

	public function setFilterArray(array $array):void {
		$this->setFilter(\json_encode($array));
	}

	/**
	 * @return value-of<ViewLayout>
	 */
	public function getLayoutNormalized(): string {
		return ViewLayout::normalize($this->layout)->value;
	}

	public function getViewSettingsObject(): ViewSettings {
		return ViewSettings::createFromStoredArray($this->getArray($this->getViewSettings()));
	}

	private function getSharePermissions(): ?Permissions {
		return $this->getOnSharePermissions();
	}

	/**
	 * Filter and sort rules are the sharer's configuration and are withheld from
	 * share recipients that cannot manage the parent table.
	 *
	 * The redaction has to happen while serialising, never by writing to the
	 * entity: ViewMapper caches views per request and hands the very same
	 * instance to every other consumer, including the row queries built from
	 * getFilterArray(). Blanking the property there would drop the filter from
	 * those queries and expose rows the view excludes.
	 */
	private function hidesRuleDetails(): bool {
		return (bool)$this->isShared && !($this->getOnSharePermissions()?->manageTable ?? false);
	}

	/**
	 * Sort rules are cut off at the first rule on a column the recipient cannot see.
	 *
	 * The rows arrive sorted by every rule and the web UI sorts them again by the
	 * rules it receives. Only a prefix of the rules keeps that re-sort from changing
	 * the server's order; skipping a hidden rule in the middle would not.
	 *
	 * @return list<array{columnId: int, mode: 'ASC'|'DESC'}>
	 */
	private function getSortArrayForOutput(): array {
		$sortArray = $this->getSortArray();
		if (!$this->hidesRuleDetails()) {
			return $sortArray;
		}

		$visibleColumnIds = $this->getColumnIds();
		$visibleSortPrefix = [];
		foreach ($sortArray as $sortRule) {
			if (!Column::isValidMetaTypeId($sortRule['columnId'])
				&& !in_array($sortRule['columnId'], $visibleColumnIds, true)
			) {
				break;
			}
			$visibleSortPrefix[] = $sortRule;
		}

		return $visibleSortPrefix;
	}

	/**
	 * @psalm-return TablesView
	 */
	public function jsonSerialize(): array {
		$serialisedJson = [
			'id' => $this->id,
			'uuid' => $this->uuid,
			'tableId' => ($this->tableId || $this->tableId === 0) ? $this->tableId : -1,
			'title' => $this->title ?: '',
			'technicalName' => $this->technicalName,
			'description' => $this->description,
			'emoji' => $this->emoji,
			'ownership' => $this->ownership ?: '',
			'createdBy' => $this->createdBy ?: '',
			'createdAt' => $this->createdAt ?: '',
			'lastEditBy' => $this->lastEditBy ?: '',
			'lastEditAt' => $this->lastEditAt ?: '',
			'columns' => $this->getColumnsArray(),
			'columnSettings' => array_map(static fn (ViewColumnInformation $column): array => $column->jsonSerialize(), $this->getColumnsSettingsArray()),
			'sort' => $this->getSortArrayForOutput(),
			'isShared' => (bool)$this->isShared,
			'favorite' => $this->favorite,
			'onSharePermissions' => $this->getSharePermissions()?->jsonSerialize(),
			'hasShares' => (bool)$this->hasShares,
			'rowsCount' => $this->rowsCount ?: 0,
			'ownerDisplayName' => $this->ownerDisplayName,
			'isFederated' => $this->isFederated(),
			'sidebarOrder' => $this->sidebarOrder,
			'layout' => $this->getLayoutNormalized(),
			'viewSettings' => $this->getViewSettingsObject()->jsonSerialize(),
		];
		$serialisedJson['filter'] = $this->hidesRuleDetails() ? [] : $this->getFilterArray();

		return $serialisedJson;
	}

	/**
	 * @return list<int>
	 */
	public function getColumnIds(): array {
		return array_keys($this->getColumnSettingsById());
	}

	public function isFederated(): bool {
		return $this->externalId !== null && $this->shareToken !== null;
	}
}
