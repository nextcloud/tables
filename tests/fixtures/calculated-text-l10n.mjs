// SPDX-FileCopyrightText: 2026 Nextcloud contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// Test-only locale fixtures until the new strings arrive via Transifex.
// Do not use this script in production packaging.
import { readFileSync, writeFileSync } from 'node:fs'

const fixtures = {
	"de": {
		"Calculated text": "Berechneter Text",
		"Text template": "Textvorlage",
		"Use column names in curly brackets to insert values from the same row.": "Verwende Spaltennamen in geschweiften Klammern, um Werte derselben Zeile einzufügen.",
		"Available columns": "Verfügbare Spalten",
		"Calculated values are read-only and updated automatically.": "Berechnete Werte sind schreibgeschützt und werden automatisch aktualisiert.",
		"Column name": "Spaltenname",
		"Please enter a text template.": "Bitte gib eine Textvorlage ein.",
		"Conversion to or from calculated text columns is not supported.": "Die Umwandlung in oder aus berechneten Textspalten wird nicht unterstützt.",
		"Column is referenced by calculated column \"%s\".": "Die Spalte wird von der berechneten Spalte „%s“ verwendet.",
		"Calculated columns must be optional, non-unique text columns.": "Berechnete Spalten müssen optionale Textspalten ohne Eindeutigkeitsanforderung sein.",
		"Import of calculated text columns is not supported yet.": "Der Import berechneter Textspalten wird noch nicht unterstützt."
	},
	"de_DE": {
		"Calculated text": "Berechneter Text",
		"Text template": "Textvorlage",
		"Use column names in curly brackets to insert values from the same row.": "Verwenden Sie Spaltennamen in geschweiften Klammern, um Werte derselben Zeile einzufügen.",
		"Available columns": "Verfügbare Spalten",
		"Calculated values are read-only and updated automatically.": "Berechnete Werte sind schreibgeschützt und werden automatisch aktualisiert.",
		"Column name": "Spaltenname",
		"Please enter a text template.": "Bitte geben Sie eine Textvorlage ein.",
		"Conversion to or from calculated text columns is not supported.": "Die Umwandlung in oder aus berechneten Textspalten wird nicht unterstützt.",
		"Column is referenced by calculated column \"%s\".": "Die Spalte wird von der berechneten Spalte „%s“ verwendet.",
		"Calculated columns must be optional, non-unique text columns.": "Berechnete Spalten müssen optionale Textspalten ohne Eindeutigkeitsanforderung sein.",
		"Import of calculated text columns is not supported yet.": "Der Import berechneter Textspalten wird noch nicht unterstützt."
	}
}

for (const [locale, strings] of Object.entries(fixtures)) {
	const json = new URL(`../../l10n/${locale}.json`, import.meta.url)
	const js = new URL(`../../l10n/${locale}.js`, import.meta.url)
	const data = JSON.parse(readFileSync(json, 'utf8'))
	// Existing official translations take precedence.
	data.translations = { ...strings, ...data.translations }
	writeFileSync(json, JSON.stringify(data, null, '\t') + '\n')
	writeFileSync(js, 'OC.L10N.register(\n' + JSON.stringify('tables') + ',\n'
		+ JSON.stringify(data.translations, null, '\t') + ',\n'
		+ JSON.stringify(data.pluralForm) + ');\n')
}
