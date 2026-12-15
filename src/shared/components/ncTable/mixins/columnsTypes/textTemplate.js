/**
 * SPDX-FileCopyrightText: 2026 Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import TextLineColumn from './textLine.js'
import { ColumnTypes } from '../columnHandler.js'
import { Filters } from '../filter.js'

export default class TextTemplateColumn extends TextLineColumn {

	constructor(data) {
		super(data)
		this.type = ColumnTypes.TextTemplate
		this.mandatory = false
	}

	getPossibleOperators() {
		return Object.values(Filters).filter(filter => filter.goodFor.includes(ColumnTypes.TextLine))
	}

	getValueString(valueObject) {
		return valueObject.value ?? ''
	}

}
