<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

require_once __DIR__ . '/../lib/Errors/TemplateCalculationError.php';
require_once __DIR__ . '/../lib/Service/TemplateCalculationService.php';

use OCA\Tables\Service\TemplateCalculationService;

$service = new TemplateCalculationService();
$template = '{Vorname} {Name} - ({Abteilung})';
$bindings = $service->bind($template, [12 => 'Vorname', 13 => 'Name', 14 => 'Abteilung']);
$checks = [
	'initial result' => $service->calculate($template, $bindings, [12 => 'Anna', 13 => 'Müller', 14 => 'IT']) === 'Anna Müller - (IT)',
	'updated result' => $service->calculate($template, $bindings, [12 => 'Anna', 13 => 'Schmidt', 14 => 'IT']) === 'Anna Schmidt - (IT)',
	'missing source' => $service->calculate('{Name}', ['Name' => 13], []) === '',
	'allowed projection' => $service->canExpose($template, $bindings, [12, 13, 14]),
	'denied projection' => !$service->canExpose($template, $bindings, [12, 13]),
	'non-recursive substitution' => $service->calculate('{Name}', ['Name' => 13], [13 => '{Other}']) === '{Other}',
];
foreach (['{Unknown}', '{Name', '{{Name}}'] as $invalid) {
	try {
		$service->bind($invalid, [13 => 'Name']);
		$checks['reject ' . $invalid] = false;
	} catch (InvalidArgumentException) {
		$checks['reject ' . $invalid] = true;
	}
}
foreach ($checks as $name => $passed) {
	if (!$passed) {
		fwrite(STDERR, 'FAIL: ' . $name . PHP_EOL);
		exit(1);
	}
	echo 'PASS: ' . $name . PHP_EOL;
}
