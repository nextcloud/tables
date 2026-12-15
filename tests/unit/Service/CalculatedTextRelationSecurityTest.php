<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RelationService;
use PHPUnit\Framework\TestCase;

final class CalculatedTextRelationSecurityTest extends TestCase {
	/** @dataProvider projectionProvider */
	public function testRelationProjection(array $visible, array $filter, array $sort, int $labelId, bool $allowed): void {
		$source = new Column();
		$source->setId(12);
		$source->setTableId(1);
		$source->setType('text');
		$source->setSubtype('line');
		$target = new Column();
		$target->setId(14);
		$target->setTableId(1);
		$target->setType('text');
		$target->setSubtype('template');
		$target->setCustomSettings('{"template":"{Source}","bindings":{"Source":12}}');
		$relation = new Column();
		$relation->setId(20);
		$relation->setType(Column::TYPE_RELATION);
		$relation->setCustomSettings(json_encode(['relationType' => Column::RELATION_TYPE_VIEW, 'targetId' => 7, 'labelColumn' => $labelId], JSON_THROW_ON_ERROR));

		$view = new View();
		$view->setId(7);
		$view->setTableId(1);
		$view->setColumnsArray($visible);
		$view->setFilterArray($filter);
		$view->setSortArray($sort);

		$columns = $this->createMock(ColumnMapper::class);
		$columns->method('find')->with($labelId)->willReturn($labelId === 14 ? $target : $source);
		$columns->method('findAllByTable')->with(1)->willReturn([$source, $target]);
		$views = $this->createMock(ViewMapper::class);
		$views->method('find')->with(7)->willReturn($view);
		$permissions = $this->createMock(PermissionsService::class);
		$permissions->method('canReadRelationTarget')->willReturn(true);
		$rows = $this->createMock(Row2Mapper::class);
		$row = new Row2();
		$row->setId(42);
		$row->addCell($labelId, 'example');
		$rows->expects($allowed ? $this->once() : $this->never())->method('findAll')->willReturn([$row]);
		$service = new RelationService($columns, $views, $rows, $this->createMock(ColumnService::class), $permissions, 'alice');
		$this->assertSame($allowed ? [42 => ['id' => 42, 'label' => 'example']] : [], $service->getRelationData($relation));
	}

	public static function projectionProvider(): array {
		return [
			'visible dependencies' => [[12, 14], [], [], 14, true],
			'hidden source' => [[14], [], [], 14, false],
			'hidden calculated filter' => [[12], [[['columnId' => 14, 'operator' => 'contains', 'value' => 'x']]], [], 12, false],
			'hidden calculated sort' => [[12], [], [['columnId' => 14, 'mode' => 'ASC']], 12, false],
			'ordinary label' => [[12], [], [], 12, true],
		];
	}
}
