<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * This file is needed, because API extractor will only read this one and not all the php files
 * Otherwise API extractor won't know all the return types...
 */

namespace OCA\Tables;

/**
 * @psalm-type TablesView = array{
 * 	id: int,
 *  uuid: string|null,
 * 	title: string,
 * 	technicalName: string|null,
 * 	emoji: string|null,
 *  tableId: int,
 * 	ownership: string,
 * 	ownerDisplayName: string|null,
 * 	createdBy: string,
 * 	createdAt: string,
 * 	lastEditBy: string,
 * 	lastEditAt: string,
 *  description: string|null,
 *  columns: list<int>,
 *  columnSettings: list<array{columnId: int, order: int, readonly: bool, mandatory: bool}>,
 *  sort: list<array{columnId: int, mode: 'ASC'|'DESC'}>,
 *  filter: list<list<array{columnId: int, operator: 'begins-with'|'ends-with'|'contains'|'does-not-contain'|'contains-item'|'is-equal'|'is-not-equal'|'is-greater-than'|'is-greater-than-or-equal'|'is-lower-than'|'is-lower-than-or-equal'|'is-empty', value: string|int|float|list<array{id: int, label: string, uuid?: string}>}>>,
 *  layout: 'table'|'tiles'|'gallery',
 *  viewSettings: array{cardBackgroundSource: int|null, cardTitleSource: int|null},
 * 	isShared: bool,
 *	favorite: bool,
 * 	onSharePermissions: ?array{
 * 		read: bool,
 * 		create: bool,
 *     	update: bool,
 * 		delete: bool,
 * 		manage: bool,
 * 	},
 *  hasShares: bool,
 *  rowsCount: int,
 *  isFederated: bool,
 *  sidebarOrder: int|null,
 * }
 *
 * @psalm-type TablesTable = array{
 * 	id: int,
 *  uuid: string,
 * 	title: string,
 * 	emoji: string|null,
 * 	ownership: string,
 * 	ownerDisplayName: string,
 * 	createdBy: string,
 * 	createdAt: string,
 * 	lastEditBy: string,
 * 	lastEditAt: string,
 *	archived: bool,
 *	favorite: bool,
 * 	isShared: bool,
 * 	onSharePermissions: ?array{
 * 		read: bool,
 * 		create: bool,
 *     	update: bool,
 * 		delete: bool,
 * 		manage: bool,
 * 	},
 *  hasShares: bool,
 *  rowsCount: int,
 *  description: string,
 *  views: list<TablesView>,
 *  columnsCount: int,
 *  columnOrder: list<array{columnId: int, order: int}>,
 *  sort: list<array{columnId: int, mode: 'ASC'|'DESC'}>,
 *  isFederated: bool,
 * }
 *
 * @psalm-type TablesIndex = array{
 * 	tables: list<TablesTable>,
 *  views: list<TablesView>,
 * }
 *
 * @psalm-type TablesRow = array{
 * 	id: int,
 *    uuid: ?string,
 * 	tableId: int,
 * 	createdBy: string,
 * 	createdAt: string,
 * 	lastEditBy: string,
 * 	lastEditAt: string,
 *  data: ?array{columnId: int, value: mixed},
 *  dataByAlias: array<string, array{columnId: int, value: mixed}>,
 * }
 *
 * @psalm-type TablesRowPage = array{
 * 	results: list<TablesRow>,
 * 	total: int,
 * 	limit: int,
 * 	page: int,
 * 	pages: int,
 * }
 *
 * @psalm-type TablesRowSelf = array{
 * 	id: int,
 * 	uuid: ?string,
 * 	tableId: int,
 * 	createdBy: ?string,
 * 	createdAt: ?string,
 * 	updatedBy: ?string,
 * 	updatedAt: ?string,
 * }
 *
 * @psalm-type TablesRowLink = array{
 * 	title: string,
 * 	url: string,
 * 	providerId: string,
 * }
 *
 * @psalm-type TablesRowUsergroup = array{
 * 	id: string,
 * 	type: int,
 * 	displayName: string,
 * }
 *
 * @psalm-type TablesRowObjectValue = string|int|float|bool|list<int>|TablesRowLink|list<TablesRowUsergroup>
 *
 * @psalm-type TablesRowObject = array{'@self': TablesRowSelf}&array<string, TablesRowObjectValue|TablesRowSelf|null>
 *
 * @psalm-type TablesRowObjectPage = array{
 * 	results: list<TablesRowObject>,
 * 	total: int,
 * 	limit: int,
 * 	page: int,
 * 	pages: int,
 * }
 *
 * @psalm-type TablesRowSelfInput = array{
 * 	id?: int,
 * 	uuid?: ?string,
 * 	tableId?: int,
 * 	createdBy?: ?string,
 * 	createdAt?: ?string,
 * 	updatedBy?: ?string,
 * 	updatedAt?: ?string,
 * }
 *
 * @psalm-type TablesRowLinkInput = array{
 * 	title?: string,
 * 	url: string,
 * 	providerId?: string,
 * }
 *
 * @psalm-type TablesRowUsergroupInput = array{
 * 	id: string,
 * 	type: int,
 * 	displayName?: string,
 * }
 *
 * @psalm-type TablesRowInputValue = string|int|float|bool|list<int>|TablesRowLinkInput|list<TablesRowUsergroupInput>
 *
 * @psalm-type TablesRowCellInput = array{
 * 	columnId: int,
 * 	value: TablesRowInputValue|null,
 * }
 *
 * @psalm-type TablesRowValidationError = array{
 * 	message: string,
 * 	errors: array<string, string>,
 * }
 *
 * @psalm-type TablesPublicRow = array{
 *    id: int,
 *    uuid: ?string,
 *    createdAt: string,
 *    lastEditAt: string,
 *    data: ?array{columnId: int, value: mixed},
 *    dataByAlias: array<string, array{columnId: int, value: mixed}>,
 *  }
 *
 * @psalm-type TablesLinkShare = array{
 *    shareToken: string,
 *    url: string,
 *  }
 *
 * @psalm-type TablesShare = array{
 * 	id: int,
 * 	sender: string,
 * 	receiver: string,
 *  receiverDisplayName: string|null,
 * 	receiverType: string,
 * 	nodeId: int,
 * 	nodeType: string,
 * 	permissionRead: bool|null,
 *  permissionCreate: bool|null,
 *  permissionUpdate: bool|null,
 *  permissionDelete: bool|null,
 * 	permissionManage: bool|null,
 *  token: string|null,
 *  password: string|null,
 *  createdAt: string,
 *  lastEditAt: string,
 * }
 *
 * @psalm-type TablesColumn = array{
 *  id: int,
 *  uuid: string|null,
 *  title: string,
 *  technicalName: string|null,
 *  tableId: int,
 *  createdBy: string,
 *  createdByDisplayName: string|null,
 *  createdAt: string,
 *  lastEditBy: string,
 *  lastEditByDisplayName: string|null,
 *  lastEditAt: string,
 *  type: string,
 *  subtype: string,
 *  mandatory: bool|null,
 *  description: string|null,
 *  numberDefault: float|null,
 *  numberMin: float|null,
 *  numberMax: float|null,
 *  numberDecimals: int|null,
 *  numberPrefix: string,
 *  numberSuffix: string,
 *  textDefault: string|null,
 *  textAllowedPattern: string|null,
 *  textMaxLength: int|null,
 *  textUnique: bool|null,
 *  selectionOptions: list<array{id: int, label: string, uuid?: string}>|null,
 *  selectionDefault: string|null,
 *  datetimeDefault: string|null,
 *  usergroupDefault: list<array<string, mixed>>,
 *  usergroupMultipleItems: bool|null,
 *  usergroupSelectUsers: bool|null,
 *  usergroupSelectGroups: bool|null,
 *  usergroupSelectTeams: bool|null,
 *  showUserStatus: bool|null,
 *  viewColumnInformation: ?array{
 *     columnId: int,
 *     order: int,
 *     readonly: bool,
 *     mandatory: bool,
 *  },
 *  customSettings: array{
 *     width?: int,
 *     showPreview?: bool,
 *     imagePreviewSize?: int,
 *     relationType?: 'table'|'view',
 *     targetId?: int,
 *     labelColumn?: int,
 *  },
 * }
 *
 * @psalm-type TablesPublicColumn = array{
 *   id: int,
 *   title: string,
 *   technicalName: string,
 *   createdAt: string,
 *   lastEditAt: string,
 *   type: string,
 *   subtype: string,
 *   mandatory: bool,
 *   description: string,
 *   orderWeight: int,
 *   numberDefault: float,
 *   numberMin: float,
 *   numberMax: float,
 *   numberDecimals: int,
 *   numberPrefix: string,
 *   numberSuffix: string,
 *   textDefault: string,
 *   textAllowedPattern: string,
 *   textMaxLength: int,
 *   textUnique: bool,
 *   selectionOptions: string,
 *   selectionDefault: string,
 *   datetimeDefault: string,
 *   usergroupDefault: string,
 *   usergroupMultipleItems: bool,
 *   usergroupSelectUsers: bool,
 *   usergroupSelectGroups: bool,
 *   usergroupSelectTeams: bool,
 *   showUserStatus: bool,
 *   viewColumnInformation: ?array{
 *      columnId: int,
 *      order: int,
 *      readonly: bool,
 *      mandatory: bool,
 *   },
 *   customSettings: ?array{
 *      width?: int,
 *      showPreview?: bool,
 *      imagePreviewSize?: int,
 *      relationType?: 'table'|'view',
 *      targetId?: int,
 *      labelColumn?: int,
 *   },
 *  }
 *
 * @psalm-type TablesImportState = array{
 *  found_columns_count: int,
 *  matching_columns_count: int,
 *  created_columns_count: int,
 *  inserted_rows_count: int,
 *  updated_rows_count: int,
 *  errors_parsing_count: int,
 *  errors_count: int,
 * }
 *
 * @psalm-type TablesContext = array{
 *   id: int,
 *   name: string,
 *   iconName: string,
 *   description: string,
 *   owner: string,
 *   ownerType: int,
 * }
 *
 * @psalm-type TablesWidgetTab = array{key: string, title: string}
 *
 * @psalm-type TablesWidgetValue = string|list<TablesWidgetTab>
 *
 * @psalm-type TablesWidgetSettingSchema = array{
 *   type: 'string'|'text'|'enum'|'tabs',
 *   title: string,
 *   default: TablesWidgetValue,
 *   options?: list<array{value: string, label: string}>,
 *   required?: bool,
 *   maxItems?: int,
 *   hint?: string,
 * }
 *
 * @psalm-type TablesWidgetType = array{
 *   type: string,
 *   title: string,
 *   defaultWidth: int,
 *   defaultHeight: int,
 *   hasSource: bool,
 *   settings: array<string, TablesWidgetSettingSchema>|\stdClass,
 * }
 *
 * @psalm-type TablesWidgetInput = array{
 *   id?: int,
 *   type: string,
 *   title?: string,
 *   icon?: string,
 *   description?: string,
 *   gridX: int,
 *   gridY: int,
 *   gridWidth: int,
 *   gridHeight: int,
 *   settings?: array<string, TablesWidgetValue>,
 *   source?: array{nodeRelId: int},
 *   parentIndex?: int,
 *   parentId?: int,
 *   parentTab?: string,
 * }
 *
 * @psalm-type TablesWidget = array{
 *   id: int,
 *   type: string,
 *   title: ?string,
 *   icon: ?string,
 *   description: ?string,
 *   gridX: int,
 *   gridY: int,
 *   gridWidth: int,
 *   gridHeight: int,
 *   settings: array<string, TablesWidgetValue>|\stdClass,
 *   source: ?array{nodeRelId: int},
 *   parentId: ?int,
 *   parentTab: ?string,
 * }
 *
 * @psalm-type TablesPage = array{
 *   id: int,
 *   contextId: int,
 *   pageType: string,
 *   slug: string,
 *   title: ?string,
 *   icon: ?string,
 *   description: ?string,
 *   version: int,
 *   widgets: list<TablesWidget>,
 * }
 *
 * @psalm-type TablesMenuTarget = array{pageId: int}|array{nodeRelId: int}|array{url: string}
 *
 * @psalm-type TablesMenuItem = array{
 *   id: int,
 *   contextId: int,
 *   parentId: ?int,
 *   title: ?string,
 *   displayTitle: string,
 *   icon: ?string,
 *   description: ?string,
 *   target: TablesMenuTarget|null,
 * }
 *
 * @psalm-type TablesContextNavigation = array{
 *     id: int,
 *     shareId: int,
 *     displayMode: int,
 *     userId: string,
 * }
 *
 * @psalm-type TablesNotifyConfig = array{
 *     notify-assigned: bool,
 *     notify-column: bool,
 *     notify-row: bool,
 * }
 */
class ResponseDefinitions {
}
