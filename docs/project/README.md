<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# buildiq parity on Nextcloud Tables

> This plan now lives in Conduction's Nextcloud, folder Talk/Nextcloud Tables; this copy is no longer updated, last state 30 November 2026.

We want to build applications in Nextcloud Tables the way buildiq builds them on OpenRegister today, without OpenRegister. This is the plan. It is written for Conduction and Nextcloud GmbH together.

The work ships with upstream Tables 3.0. There is no release of our own on 16 February (decided 30 November). Code freeze 15 January 2027.

## Status on 30 November 2026

This is week 49, the second week of sprint 4 in the [project plan](06-project-plan.md). The freeze is seven weeks away.

- The foundation did not go upstream as one pull request. It went in slices. The grid page data model, the widget lifecycle and the pages and widgets API are merged in nextcloud/tables (#3131, #3132, #3133). The menu, its export and import, four import follow-ups and the seven pull requests of the grid pages UI are in review.
- nextcloud/tables `main` is now 3.0.0-dev and needs Nextcloud 34 or later (#3310). The application builder work lands in 3.0. The 2.x line goes on in `stable2`, and 2.5.0 was released from it without the grid pages.
- The rows work of M1 is agreed on the upstream issues and built on the fork. Upstream so far are the cell value indexes only (#3249). Row uuids, slugs, the rows listing and the object shape are review drafts on the fork (#60 to #67), not yet upstream pull requests.
- The frontend items of sprints 1 to 3 have not started in Tables: no branch or pull request exists for the json and file types, the store, the copied widgets, the aggregation widgets, or the detail and form pages. Remko's nc-vue pull requests are moving: three merged, two approved.
- M2 to M5 have not started, except the menu with one level of nesting from M3, which is in review.

| Milestone | Done | In review | Open | At risk | Issue | PR |
|---|---|---|---|---|---|---|
| foundation (before sprint 1) | grid page data model (#3131), widget lifecycle (#3132), pages and widgets on `api/2` (#3133), four fixes (#3204, #3230, #3299, #3341) | menu (#3135), menu export and import (#3138), import follow-ups (#3200 to #3203), grid pages UI (#3211 to #3217, only #3211 approved) | follow-up issues #3342 to #3346 | yes: planned before sprint 1, half of it merged | [#3099](https://github.com/nextcloud/tables/issues/3099) open, [#3100](https://github.com/nextcloud/tables/issues/3100) open, [#3342](https://github.com/nextcloud/tables/issues/3342) open, [#3343](https://github.com/nextcloud/tables/issues/3343) open, [#3344](https://github.com/nextcloud/tables/issues/3344) open, [#3345](https://github.com/nextcloud/tables/issues/3345) open, [#3346](https://github.com/nextcloud/tables/issues/3346) open, [#3300](https://github.com/nextcloud/tables/issues/3300) open, [#3301](https://github.com/nextcloud/tables/issues/3301) open, [#3302](https://github.com/nextcloud/tables/issues/3302) open | [#3131](https://github.com/nextcloud/tables/pull/3131) merged, [#3132](https://github.com/nextcloud/tables/pull/3132) merged, [#3133](https://github.com/nextcloud/tables/pull/3133) merged, [#3204](https://github.com/nextcloud/tables/pull/3204) merged, [#3340](https://github.com/nextcloud/tables/pull/3340) merged, [#3230](https://github.com/nextcloud/tables/pull/3230) merged, [#3353](https://github.com/nextcloud/tables/pull/3353) open, [#3299](https://github.com/nextcloud/tables/pull/3299) merged, [#3341](https://github.com/nextcloud/tables/pull/3341) merged, [#3411](https://github.com/nextcloud/tables/pull/3411) open, [#3135](https://github.com/nextcloud/tables/pull/3135) open, [#3138](https://github.com/nextcloud/tables/pull/3138) open, [#3200](https://github.com/nextcloud/tables/pull/3200) open, [#3201](https://github.com/nextcloud/tables/pull/3201) open, [#3202](https://github.com/nextcloud/tables/pull/3202) open, [#3203](https://github.com/nextcloud/tables/pull/3203) open, [#3211](https://github.com/nextcloud/tables/pull/3211) approved, [#3212](https://github.com/nextcloud/tables/pull/3212) open, [#3213](https://github.com/nextcloud/tables/pull/3213) open, [#3214](https://github.com/nextcloud/tables/pull/3214) open, [#3215](https://github.com/nextcloud/tables/pull/3215) open, [#3216](https://github.com/nextcloud/tables/pull/3216) open, [#3217](https://github.com/nextcloud/tables/pull/3217) open |
| M1 data foundation | cell value indexes (#3249), 100k row benchmark table with a first round (fork #63) | on the fork: row uuids (#60), slugs for applications, tables and views (#61, #62), rows listing (#63), object shape (#65 to #67); upstream: a second row uuid pull request by another contributor (#3229, changes requested) | `format` and the formats registry (agreed on #3128, no code), json and file column types, JSON Schema export and import (#3130, fork branches, no pull request), aggregation endpoint | yes: planned for sprints 1 and 2, not deferrable, and a search with a filter takes 13 seconds on the 100k row table | [#3092](https://github.com/nextcloud/tables/issues/3092) closed, [#3093](https://github.com/nextcloud/tables/issues/3093) open, [#3094](https://github.com/nextcloud/tables/issues/3094) open, [#3095](https://github.com/nextcloud/tables/issues/3095) open, [#3096](https://github.com/nextcloud/tables/issues/3096) open, [#3128](https://github.com/nextcloud/tables/issues/3128) open, [#3129](https://github.com/nextcloud/tables/issues/3129) open, [#3130](https://github.com/nextcloud/tables/issues/3130) open, [#3351](https://github.com/nextcloud/tables/issues/3351) open, to post (draft S1.4 1), to post (draft S1.4 2), to post (draft S1.5 1), to post (draft S1.7 1), to post (draft S1.7 2), to post (draft S2.1 1), to post (draft S2.1 2), [#3347](https://github.com/nextcloud/tables/issues/3347) open, [#3205](https://github.com/nextcloud/tables/issues/3205) open, [#3206](https://github.com/nextcloud/tables/issues/3206) open, [#3207](https://github.com/nextcloud/tables/issues/3207) open | [#3249](https://github.com/nextcloud/tables/pull/3249) merged, [fork #59](https://github.com/ConductionNL/tables/pull/59) approved, [#3229](https://github.com/nextcloud/tables/pull/3229) open, [#3253](https://github.com/nextcloud/tables/pull/3253) closed, [fork #60](https://github.com/ConductionNL/tables/pull/60) approved, [fork #61](https://github.com/ConductionNL/tables/pull/61) open, [fork #62](https://github.com/ConductionNL/tables/pull/62) open, [fork #63](https://github.com/ConductionNL/tables/pull/63) open, [fork #64](https://github.com/ConductionNL/tables/pull/64) closed, [fork #65](https://github.com/ConductionNL/tables/pull/65) open, [fork #66](https://github.com/ConductionNL/tables/pull/66) open, [fork #67](https://github.com/ConductionNL/tables/pull/67) open |
| M2 pages and widgets | nc-vue: NcStepper (#9162), NcDateTimePicker presets (#9160), NcNoteCard neutral type (#9155) | nc-vue: nine open pull requests, NcCard (#9144) and NcBreadcrumbs (#9141) approved; tabs widget in Tables (#3212) | detail, form and settings page types, aggregation widgets, copied widgets beyond header, text, data and tables, relations with inverse (#3347), file attachments, audit, locks | yes: planned for sprints 3 and 4, nothing started in Tables | to post (draft S2.4 1), to post (draft S2.4 2), to post (draft S2.4 3), to post (draft S2.4 4), to post (draft S2.5 1), to post (draft S2.5 2), to post (draft S2.6 1), to post (draft S2.6 2), to post (draft S2.6 3), [#3347](https://github.com/nextcloud/tables/issues/3347) open, [#3348](https://github.com/nextcloud/tables/issues/3348) open, [#3349](https://github.com/nextcloud/tables/issues/3349) open, [#3350](https://github.com/nextcloud/tables/issues/3350) open, to post (draft S3.3 1), to post (draft S3.3 2), to post (draft S3.4 1), to post (draft S3.4 2), to post (draft S4.1 1), to post (draft S4.1 2), to post (draft S4.1 3), to post (draft S4.1 4), to post (draft S4.2 1), to post (draft S4.2 2), to post (draft S4.3 1), to post (draft S4.3 2), to post (draft S4.3 3), to post (draft S4.4 1), to post (draft S4.4 2) | none |
| M3 designer | none | menu groups one level deep (#3135) | visibility rules, actions and sidebar editors, index page configuration, application settings and preferences, templates | yes: depends on M2 | to post (draft S5.2 1), to post (draft S5.2 2), to post (draft S5.2 3), to post (draft S5.2 4), [#3100](https://github.com/nextcloud/tables/issues/3100) open, to post (draft S5.3 1) | [#3135](https://github.com/nextcloud/tables/pull/3135) open, [#3137](https://github.com/nextcloud/tables/pull/3137) closed |
| M4 manifest exchange | none | scheme export and import carry pages and widgets (#3201) and the menu (#3138) | manifest routes, ZIP with data, buildiq v2 import | not yet: planned for sprint 6 | to post (draft S5.1 1), to post (draft S5.1 2), to post (draft S5.1 3), to post (draft S6.1 1), to post (draft S6.1 2) | [#3138](https://github.com/nextcloud/tables/pull/3138) open, [#3201](https://github.com/nextcloud/tables/pull/3201) open |
| M5 packaging | none | none | everything | yes: first to defer, and the generated app now needs Nextcloud 34 | to post (draft S7.1 1), to post (draft S7.1 2), to post (draft S7.2 1), to post (draft S7.2 2) | none |

Ruben's answers of 30 November, and what is still open, are at the end of the [project plan status](06-project-plan.md#answers-of-30-november-2026).

| Document | What it answers |
|---|---|
| [Goals and scope](01-goals-and-scope.md) | what parity means, what is in and out, who works on it, when it is done |
| [Feature comparison](02-feature-comparison.md) | every buildiq capability against what the Tables fork has today |
| [Component list](03-component-list.md) | the 229 library components involved, their verdict, and the data adapter contract |
| [Data model and gaps](04-data-model-and-gaps.md) | how OpenRegister concepts map onto Tables and the 19 gaps ranked by effort |
| [Architecture](05-architecture.md) | the principles and the shape of the result |
| [Project plan](06-project-plan.md) | milestones, seven sprints, owners, dependencies, deferral order |
| [Risks](07-risks.md) | ten risks with triggers and responses |
| [Testing and acceptance](08-testing-and-acceptance.md) | what every change carries, the acceptance paths, the benchmarks, the release checklist |
| [Questions and proposals](09-questions-and-proposals.md) | what still needs an answer and from whom, and what Conduction proposes and why |
| [Types and formats](10-types-and-formats.md) | OpenRegister property types and formats against Tables column types, the missing types, the format proposal |
| [Rows API](12-rows-api.md) | who depends on the API today, the current index and single row responses, the proposed object format |
| [API index](13-api-index.md) | every route split into internal, `api/1` and `api/2`, and the decision to build on `api/2` only |
| [Component destinations](14-component-destinations.md) | every component with its destination, nc-vue or Tables, the week it moves, and whether it has a screenshot |
| [Kick-off agenda](11-meeting-agenda.md) | the first meeting with Nextcloud GmbH: integration direction, rows API and slugs, types, dependencies, user reviews |

Our colleague's [research note](../research/functionality-research-tables-openregister.md) asked the questions. These documents answer them.

## In one paragraph

Tables already has the bones of an application builder. Tables, columns, views, applications with menus, shares, schemes, import and export all exist. On the fork we added the rest of the foundation: a widget grid on views, widget schemas on the server, menu items on applications and a standalone app shell. None of that is in Nextcloud Tables yet. We send it upstream as one pull request before sprint 1, and everything below builds on it. Two developers, a half-time owner and a half-time tester then deliver the rest in seven sprints. Packaging comes last. If the data layer slips, packaging is the first thing to move behind the freeze.

## What is still missing

- Query power on the rows API: search, filter, sort, paging with a total, field selection, an object-shaped response.
- Row identity: a uuid per row and routes by uuid.
- Column formats: a `format` field, a server-side validator registry, pattern enforcement.
- Six column types: json, file, array, tag, calendar item and contact. Relation extended with filter, sort, inverse lookup and inline resolve.
- Slugs on applications, tables and views, snake case and immutable, and a default CRUD API per application and table.
- A frontend store with a cache.
- The rename of context to application in code and API.
- One API: the frontend on `api/2`, the 48 internal routes retired.
- Search beyond `LIKE`.
- JSON Schema export and import of a table and of an application.
- Aggregations: value, grouped and timeseries.
- Row extras: audit trail, advisory locks, facets.
- Page types: detail, form, settings, logs as a read-only index.
- The remaining widgets: data lists, aggregations, detail widgets, related objects.
- Designer editors: visibility rules, actions, sidebar, index configuration, menu sections, templates.
- Application settings and preferences, group permissions on menu items, pages and widgets.
- A manifest format with export and import, including a buildiq v2 import.
- A packager that generates an installable Nextcloud app from an application.

## Where to start

Read [goals and scope](01-goals-and-scope.md) first, then the [project plan](06-project-plan.md). Before the kick-off, read the [agenda](11-meeting-agenda.md) and the [questions and proposals](09-questions-and-proposals.md) it draws on. Everything else is reference for the people building it.
