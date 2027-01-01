<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service\ValueObject;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Service\ValueObject\ContextNodeInput;
use PHPUnit\Framework\TestCase;

class ContextNodeInputTest extends TestCase {
	public function testTheNodeKeyOfAnInputIsTheKeyOfItsTypeAndId(): void {
		$view = ContextNodeInput::fromArray(['id' => '5', 'type' => '1']);

		$this->assertSame(ContextNodeInput::nodeKey(Application::NODE_TYPE_VIEW, 5), $view->getNodeKey());
		$this->assertNotSame(ContextNodeInput::nodeKey(Application::NODE_TYPE_TABLE, 5), $view->getNodeKey());
	}
}
