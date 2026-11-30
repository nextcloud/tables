<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Project plan

Part of the [buildiq parity project](README.md).

## Dates

| Date | Event |
|---|---|
| before sprint 1 | the fork chain merged and opened as one pull request on nextcloud/tables; everything below builds on it |
| 12 October 2026 | sprint 1 starts |
| 15 January 2027 | code freeze: every feature that ships is merged on the fork and green |
| 18 January to 12 February 2027 | stabilisation: bugs, upgrade tests, documentation, upstream slices |
| with Tables 3.0, date open | release: the work ships in upstream Tables 3.0; #3310 names the Nextcloud 36 release as the target for 3.0 |

Seven two-week sprints run before the freeze, 70 working days in all. Sprint 6 has eight working days because of the holidays. Every sprint ends with a review together with Nextcloud GmbH.

Changed on 30 November: there is no release of our own on 16 February. What this project builds ships with upstream Tables 3.0, so the release date is the 3.0 date, which Nextcloud GmbH sets and we do not know yet. The freeze and the stabilisation weeks have not moved. Whether they follow the 3.0 schedule is open.

## Team

| Person | Role | Capacity |
|---|---|---|
| Robert | backend: data layer, APIs, packaging | full time |
| Remko | frontend: adapter, pages, widgets, designer | full time |
| Ruben | product owner, design, specifications, code | half time |
| Thijn | testing: acceptance specs, benchmarks, personas | half time |

Rule of thumb for the sizes below: one developer does about two medium items, or one large item with its tests, in one sprint.

## Milestones

| Milestone | Sprint | Outcome | Deferrable past the freeze | Issue | PR |
|---|---|---|---|---|---|
| M1 data foundation | 1 to 2 | cell indexes, row uuids, rows v2 listing with object format, column `format` and the formats registry, json, file and array column types, JSON Schema export and import, aggregation endpoint, benchmark baseline | no | [#3092](https://github.com/nextcloud/tables/issues/3092) closed, [#3093](https://github.com/nextcloud/tables/issues/3093) open, [#3094](https://github.com/nextcloud/tables/issues/3094) open, [#3095](https://github.com/nextcloud/tables/issues/3095) open, [#3096](https://github.com/nextcloud/tables/issues/3096) open, [#3128](https://github.com/nextcloud/tables/issues/3128) open, [#3129](https://github.com/nextcloud/tables/issues/3129) open, [#3130](https://github.com/nextcloud/tables/issues/3130) open, [#3351](https://github.com/nextcloud/tables/issues/3351) open, to post (draft S1.4 1), to post (draft S1.4 2), to post (draft S1.5 1), to post (draft S1.7 1), to post (draft S1.7 2), to post (draft S2.1 1), to post (draft S2.1 2), [#3347](https://github.com/nextcloud/tables/issues/3347) open, [#3205](https://github.com/nextcloud/tables/issues/3205) open, [#3206](https://github.com/nextcloud/tables/issues/3206) open, [#3207](https://github.com/nextcloud/tables/issues/3207) open | [#3249](https://github.com/nextcloud/tables/pull/3249) merged, [fork #59](https://github.com/ConductionNL/tables/pull/59) approved, [#3229](https://github.com/nextcloud/tables/pull/3229) open, [#3253](https://github.com/nextcloud/tables/pull/3253) closed, [fork #60](https://github.com/ConductionNL/tables/pull/60) approved, [fork #61](https://github.com/ConductionNL/tables/pull/61) open, [fork #62](https://github.com/ConductionNL/tables/pull/62) open, [fork #63](https://github.com/ConductionNL/tables/pull/63) open, [fork #64](https://github.com/ConductionNL/tables/pull/64) closed, [fork #65](https://github.com/ConductionNL/tables/pull/65) open, [fork #66](https://github.com/ConductionNL/tables/pull/66) open, [fork #67](https://github.com/ConductionNL/tables/pull/67) open |
| M2 pages and widgets | 3 to 4 | detail, form and settings page types, aggregation API and widgets, presentational widget set, relations with inverse, file attachments, row audit, advisory locks | parts: audit, locks | to post (draft S2.4 1), to post (draft S2.4 2), to post (draft S2.4 3), to post (draft S2.4 4), to post (draft S2.5 1), to post (draft S2.5 2), to post (draft S2.6 1), to post (draft S2.6 2), to post (draft S2.6 3), [#3347](https://github.com/nextcloud/tables/issues/3347) open, [#3348](https://github.com/nextcloud/tables/issues/3348) open, [#3349](https://github.com/nextcloud/tables/issues/3349) open, [#3350](https://github.com/nextcloud/tables/issues/3350) open, to post (draft S3.3 1), to post (draft S3.3 2), to post (draft S3.4 1), to post (draft S3.4 2), to post (draft S4.1 1), to post (draft S4.1 2), to post (draft S4.1 3), to post (draft S4.1 4), to post (draft S4.2 1), to post (draft S4.2 2), to post (draft S4.3 1), to post (draft S4.3 2), to post (draft S4.3 3), to post (draft S4.4 1), to post (draft S4.4 2) | none |
| M3 designer | 5 | visibility rules with server-side gating, actions and sidebar editors, index page configuration, menu sections and nesting, application settings and preferences, templates | parts: actions editor, templates | to post (draft S5.2 1), to post (draft S5.2 2), to post (draft S5.2 3), to post (draft S5.2 4), [#3100](https://github.com/nextcloud/tables/issues/3100) open, to post (draft S5.3 1) | [#3135](https://github.com/nextcloud/tables/pull/3135) open, [#3137](https://github.com/nextcloud/tables/pull/3137) closed |
| M4 manifest exchange | 6 | export and import of an application as a manifest with its schemes; a buildiq manifest imports | no | to post (draft S5.1 1), to post (draft S5.1 2), to post (draft S5.1 3), to post (draft S6.1 1), to post (draft S6.1 2) | [#3138](https://github.com/nextcloud/tables/pull/3138) open, [#3201](https://github.com/nextcloud/tables/pull/3201) open |
| M5 packaging | 7 | generate an installable Nextcloud app from an application; ready for Tables 3.0 | yes, as a whole | to post (draft S7.1 1), to post (draft S7.1 2), to post (draft S7.2 1), to post (draft S7.2 2) | none |

## Status on 30 November 2026

Week 49, the second week of sprint 4 by the calendar above. The sprint count was not reset. The plan below stays as it was written, except the dates and the user reviews, which changed on 30 November. This section says per item where it stands, and proposes a new target where an item slipped. A proposed target is a proposal for the sprint 4 review, not a decision. What Ruben decided on 30 November says "decided".

"On the fork" means a review draft on ConductionNL/tables that is not yet an upstream pull request. "Upstream" means nextcloud/tables.

### Two changes upstream that move the plan

- `main` is 3.0.0-dev and supports Nextcloud 34 to 36 (#3310). Nextcloud 33 is dropped there. The pull request names the Nextcloud 36 release as the target for 3.0. Everything this project sends upstream now lands in 3.0.
- `stable2` is the 2.x line for Nextcloud 33 to 35. 2.5.0 came from it. The grid page work (#3131 to #3133) is on `main` only. #3197 and #3299 are in 2.5.0.
- Decided: the fixes #3204, #3230 and #3341 are backported to `stable2`. #3204 is done (#3340, merged). #3230 is in review as #3353. The backport of #3341 was requested on 30 November.
- Decided: this project ships with Tables 3.0. Schleswig-Holstein and the first municipalities run Nextcloud 34 or later, so the dropped Nextcloud 33 is no problem for them.

### Before sprint 1, the foundation

| Item | Status | Evidence | Proposed target | Issue | PR |
|---|---|---|---|---|---|
| grid page data model with slugs | done | #3131 | | [#3100](https://github.com/nextcloud/tables/issues/3100) open | [#3131](https://github.com/nextcloud/tables/pull/3131) merged |
| widgets kept in step with pages and applications | done | #3132 | | [#3100](https://github.com/nextcloud/tables/issues/3100) open | [#3132](https://github.com/nextcloud/tables/pull/3132) merged |
| pages and widgets on `api/2` | done | #3133 | | [#3100](https://github.com/nextcloud/tables/issues/3100) open | [#3133](https://github.com/nextcloud/tables/pull/3133) merged |
| menu with its own API, groups one level deep | in review, no approval yet | #3135 | merged in sprint 5 | [#3100](https://github.com/nextcloud/tables/issues/3100) open | [#3135](https://github.com/nextcloud/tables/pull/3135) open, [#3136](https://github.com/nextcloud/tables/pull/3136) closed, [#3137](https://github.com/nextcloud/tables/pull/3137) closed |
| menu through export and import | in review, changes requested by samin-z, later reviews by AndyScherzinger | #3138 | merged in sprint 5 | [#3100](https://github.com/nextcloud/tables/issues/3100) open | [#3138](https://github.com/nextcloud/tables/pull/3138) open |
| import follow-ups: node mapping, pages and widgets in the scheme, uuid answers, integer column types | in review | #3200, #3201, #3202, #3203 | merged in sprint 5 | [#3099](https://github.com/nextcloud/tables/issues/3099) open | [#3200](https://github.com/nextcloud/tables/pull/3200) open, [#3201](https://github.com/nextcloud/tables/pull/3201) open, [#3202](https://github.com/nextcloud/tables/pull/3202) open, [#3203](https://github.com/nextcloud/tables/pull/3203) open |
| grid pages UI: start page autofill, tabs widget model, canvas, widget editor, pages UI, start page UI, tabs UI | in review; #3211 approved by enjeck, #3213 has a merge conflict | #3211 to #3217 | merged by the freeze | [#3099](https://github.com/nextcloud/tables/issues/3099) open | [#3211](https://github.com/nextcloud/tables/pull/3211) approved, [#3212](https://github.com/nextcloud/tables/pull/3212) open, [#3213](https://github.com/nextcloud/tables/pull/3213) open, [#3214](https://github.com/nextcloud/tables/pull/3214) open, [#3215](https://github.com/nextcloud/tables/pull/3215) open, [#3216](https://github.com/nextcloud/tables/pull/3216) open, [#3217](https://github.com/nextcloud/tables/pull/3217) open |
| follow-ups from the reviews | open issues | #3342 to #3346, #3300 to #3302 | sprint 5 and 6, as capacity allows | [#3342](https://github.com/nextcloud/tables/issues/3342) open, [#3343](https://github.com/nextcloud/tables/issues/3343) open, [#3344](https://github.com/nextcloud/tables/issues/3344) open, [#3345](https://github.com/nextcloud/tables/issues/3345) open, [#3346](https://github.com/nextcloud/tables/issues/3346) open, [#3300](https://github.com/nextcloud/tables/issues/3300) open, [#3301](https://github.com/nextcloud/tables/issues/3301) open, [#3302](https://github.com/nextcloud/tables/issues/3302) open | none |

Two bug fixes outside the plan are in review: #3178 (404 for an unreachable row) and #3196 (delete the applications of a deleted user, changes requested by blizzz on one listener, since addressed).

### M1 data foundation, planned sprints 1 and 2

| Item | Status | Evidence | Proposed target | Issue | PR |
|---|---|---|---|---|---|
| indexes on the cell tables | done upstream | #3249, issue #3092 closed | | [#3092](https://github.com/nextcloud/tables/issues/3092) closed | [#3249](https://github.com/nextcloud/tables/pull/3249) merged, [fork #59](https://github.com/ConductionNL/tables/pull/59) approved |
| row uuids with backfill, routes by uuid | decided: foolfitz's upstream #3229 goes forward and fork #60 closes; our uuid routes build on #3229. #3229 has changes requested | #3229, fork #60, issue #3093 | our uuid routes once #3229 is merged | [#3093](https://github.com/nextcloud/tables/issues/3093) open | [#3229](https://github.com/nextcloud/tables/pull/3229) open, [#3253](https://github.com/nextcloud/tables/pull/3253) closed, [fork #60](https://github.com/ConductionNL/tables/pull/60) approved |
| slugs on applications, tables and views; row routes by application and table slug | on the fork. Decided: slugs are snake case and immutable everywhere, such as `table_<id>`, `view_<id>` and `page_<id>`, set on create and never changed. Fork #61 and #62 adapt to this before they go upstream | fork #61, #62, issue #3094 | upstream pull request in sprint 5 | [#3094](https://github.com/nextcloud/tables/issues/3094) open | [fork #61](https://github.com/ConductionNL/tables/pull/61) open, [fork #62](https://github.com/ConductionNL/tables/pull/62) open |
| rows listing on `api/2`: filter, sort, search, paging with total, fields | on the fork; `filter[{column}][{operator}]` and a limit clamp of 500 agreed on #3095. When the rows pull requests go upstream is a question for Robert | fork #63 | upstream pull request in sprint 5 | [#3095](https://github.com/nextcloud/tables/issues/3095) open | [fork #63](https://github.com/ConductionNL/tables/pull/63) open |
| object shape on read and write | on the fork as `?shape=object`; agreed on #3096 | fork #65, #66, #67 | upstream pull request in sprint 5 | [#3096](https://github.com/nextcloud/tables/issues/3096) open | [fork #64](https://github.com/ConductionNL/tables/pull/64) closed, [fork #65](https://github.com/ConductionNL/tables/pull/65) open, [fork #66](https://github.com/ConductionNL/tables/pull/66) open, [fork #67](https://github.com/ConductionNL/tables/pull/67) open |
| `format` on columns, formats registry, pattern enforcement | agreed on #3128: a nullable `format` column on text-line and plain-number columns; no code found | issues #3128, #3129 | sprint 5 | [#3128](https://github.com/nextcloud/tables/issues/3128) open, [#3129](https://github.com/nextcloud/tables/issues/3129) open | none |
| JSON Schema export and flat import | fork branches `feat/3130/*`, no pull request; nested import is a new issue | issue #3130, #3351 | sprint 5 | [#3130](https://github.com/nextcloud/tables/issues/3130) open, [#3351](https://github.com/nextcloud/tables/issues/3351) open | none |
| json and file column types | not started. Decided: a deliberate change of plan, the nc-vue components come first | none found | a later sprint, owner open | to post (draft S1.4 1), to post (draft S1.4 2) | none |
| store on the rows and schema endpoints | not started in Tables. Decided: moved with the json and file types | none found | a later sprint, owner open | to post (draft S1.5 1) | none |
| aggregation endpoint, distinct values, `extend` | not started | none found | sprint 6, or behind the freeze with the aggregation widgets | to post (draft S2.1 1), to post (draft S2.1 2), [#3347](https://github.com/nextcloud/tables/issues/3347) open | none |
| `api/2` routes for internal-only capabilities (P16) | issue only; no written answer from Nextcloud GmbH on P16 found, see answer 9 | #3205 | unknown | [#3205](https://github.com/nextcloud/tables/issues/3205) open | none |
| tag column type, per-table search index (P9) | issues only | #3206, #3207 | unknown | [#3206](https://github.com/nextcloud/tables/issues/3206) open, [#3207](https://github.com/nextcloud/tables/issues/3207) open | none |
| benchmark baseline | a first round on the 100k row table on the fork: paging 0.35 s, text filter 1.28 s, search with filter 13.1 s | fork #63 | round 1 in sprint 5 | to post (draft S1.7 2) | [fork #63](https://github.com/ConductionNL/tables/pull/63) open |
| specification of the JSON Schema mapping, formats and the rows request syntax | written as the issues above | #3094, #3095, #3096, #3128, #3130 | | [#3094](https://github.com/nextcloud/tables/issues/3094) open, [#3095](https://github.com/nextcloud/tables/issues/3095) open, [#3096](https://github.com/nextcloud/tables/issues/3096) open, [#3128](https://github.com/nextcloud/tables/issues/3128) open, [#3130](https://github.com/nextcloud/tables/issues/3130) open | none |
| acceptance specs for paths 1 and 4 | do not exist yet: open work | | | to post (draft S1.7 1) | none |

### M2 pages and widgets, planned sprints 3 and 4

| Item | Status | Evidence | Proposed target | Issue | PR |
|---|---|---|---|---|---|
| widgets on the grid | upstream: header, text, data and tables; tabs in review | `GridWidgetTypes` on `main`, #3212 | | [#3099](https://github.com/nextcloud/tables/issues/3099) open, [#3100](https://github.com/nextcloud/tables/issues/3100) open | [#3133](https://github.com/nextcloud/tables/pull/3133) merged, [#3212](https://github.com/nextcloud/tables/pull/3212) open, [#3217](https://github.com/nextcloud/tables/pull/3217) open |
| copy of the keep widgets (label, image, link, tile, video and the rest) | not started in Tables | none found | sprint 6 | to post (draft S2.4 1), to post (draft S2.4 2), to post (draft S2.4 3), to post (draft S2.4 4) | none |
| nc-vue components | merged: NcStepper (#9162), NcDateTimePicker presets (#9160), NcNoteCard neutral type and actions slot (#9155); approved: NcCard (#9144), NcBreadcrumbs as data (#9141); changes requested: NcTabs (#9143), NcStatsBlock (#9142), NcTable (#9128); waiting for review: NcIconPicker (#9163), NcCard sections (#9161), NcChip (#9129), NcPagination (#9127); closed: NcLockIndicator and NcLockedBanner (#9145) | nextcloud-libraries/nextcloud-vue | | [nc-vue #9126](https://github.com/nextcloud-libraries/nextcloud-vue/issues/9126) open, [nc-vue #9159](https://github.com/nextcloud-libraries/nextcloud-vue/issues/9159) open | [nc-vue #9162](https://github.com/nextcloud-libraries/nextcloud-vue/pull/9162) merged, [nc-vue #9160](https://github.com/nextcloud-libraries/nextcloud-vue/pull/9160) merged, [nc-vue #9155](https://github.com/nextcloud-libraries/nextcloud-vue/pull/9155) merged, [nc-vue #9144](https://github.com/nextcloud-libraries/nextcloud-vue/pull/9144) approved, [nc-vue #9141](https://github.com/nextcloud-libraries/nextcloud-vue/pull/9141) approved, [nc-vue #9143](https://github.com/nextcloud-libraries/nextcloud-vue/pull/9143) open, [nc-vue #9142](https://github.com/nextcloud-libraries/nextcloud-vue/pull/9142) open, [nc-vue #9128](https://github.com/nextcloud-libraries/nextcloud-vue/pull/9128) open, [nc-vue #9163](https://github.com/nextcloud-libraries/nextcloud-vue/pull/9163) open, [nc-vue #9161](https://github.com/nextcloud-libraries/nextcloud-vue/pull/9161) open, [nc-vue #9129](https://github.com/nextcloud-libraries/nextcloud-vue/pull/9129) open, [nc-vue #9127](https://github.com/nextcloud-libraries/nextcloud-vue/pull/9127) open, [nc-vue #9145](https://github.com/nextcloud-libraries/nextcloud-vue/pull/9145) closed |
| Tables frontend store with cache (P13) | not started. Decided: a deliberate change of plan, the nc-vue components come first | none found | a later sprint, owner open | to post (draft S2.5 1), to post (draft S2.5 2) | none |
| aggregation widgets | not started | none found | behind the freeze if the aggregation endpoint moves | to post (draft S2.6 1), to post (draft S2.6 2), to post (draft S2.6 3) | none |
| relations extended: filter, sort, inverse, inline resolve | issues only | #3347, #3348 | unknown | [#3347](https://github.com/nextcloud/tables/issues/3347) open, [#3348](https://github.com/nextcloud/tables/issues/3348) open | none |
| array column type, delete behaviour on relation and file columns (P10) | issues only | #3349, #3350 | unknown | [#3349](https://github.com/nextcloud/tables/issues/3349) open, [#3350](https://github.com/nextcloud/tables/issues/3350) open | none |
| detail page type | not started | none found | unknown | to post (draft S3.3 1), to post (draft S3.3 2) | none |
| form page type | not started | none found | unknown | to post (draft S3.4 1), to post (draft S3.4 2) | none |
| row audit, advisory locks | not started | none found | behind the freeze, as the deferral order allows | to post (draft S4.1 1), to post (draft S4.1 2) | none |
| calendar item and contact column types | not started | none found | unknown | to post (draft S4.1 3), to post (draft S4.1 4) | none |
| application settings, preferences, group permission fields | not started | none found | unknown | to post (draft S4.2 1), to post (draft S4.2 2) | none |
| settings page type | not started | none found | unknown | to post (draft S4.4 2) | none |
| design of the detail and form page | does not exist yet: open work | | before user review 2 | to post (draft S2.7 1) | none |
| manifest field mapping | unknown | | | to post (draft S6.1 2) | none |
| acceptance specs for paths 2, 3 and 5, persona round | do not exist yet: open work | | | to post (draft S1.7 1) | none |
| benchmark round 2 | unknown | | | to post (draft S1.7 2) | none |

### M3 to M5, planned sprints 5 to 7

| Milestone | Status | Evidence | Issue | PR |
|---|---|---|---|---|
| M3 designer | menu groups one level deep are in review; the rest has not started | #3135 | to post (draft S5.2 1), to post (draft S5.2 2), to post (draft S5.2 3), to post (draft S5.2 4), to post (draft S5.3 1), [#3100](https://github.com/nextcloud/tables/issues/3100) open | [#3135](https://github.com/nextcloud/tables/pull/3135) open |
| M4 manifest exchange | the scheme export and import now carry pages, widgets and the menu, in review; the manifest routes have not started | #3201, #3138 | to post (draft S5.1 1), to post (draft S5.1 2), to post (draft S5.1 3), to post (draft S6.1 1), to post (draft S6.1 2) | [#3138](https://github.com/nextcloud/tables/pull/3138) open, [#3201](https://github.com/nextcloud/tables/pull/3201) open |
| M5 packaging | not started; a generated app needs Nextcloud 34 or later as long as it builds on 3.0, which the first users run | #3310 | to post (draft S7.1 1), to post (draft S7.1 2), to post (draft S7.2 1), to post (draft S7.2 2) | none |
| context to application rename (P14), planned sprint 4 | not started; the fork slug routes keep the `/api/2/contexts/` prefix and leave the rename to a separate change | fork #62 | to post (draft P14 1), to post (draft P14 2) | none |

### Answers of 30 November 2026

Ruben answered the open questions of this update on 30 November.

1. **Sprint count.** It is sprint 4 by the calendar. The count was not reset.
2. **Release.** Our own release on 16 February is dropped. The work ships with upstream Tables 3.0. `main` is 3.0.0-dev and #3310 targets Nextcloud 36. The dates above and the [risks](07-risks.md#decisions-of-30-november) are updated.
3. **Nextcloud versions.** Schleswig-Holstein and the first municipalities run Nextcloud 34 or later, so `main` reaches them.
4. **Backports to `stable2`.** All three go back. #3204 is done (#3340, merged). #3230 is in review as #3353. #3341 was requested on 30 November.
5. **json and file column types, frontend store.** A deliberate change of plan: Remko does the nc-vue components first. The types and the store move to a later sprint. Owner open.
6. **Robert's rows pull requests (fork #60 to #67) going upstream.** Open, a question for Robert.
7. **Row uuid.** foolfitz's upstream #3229 goes forward. Fork #60 closes. Our uuid routes build on #3229.
8. **Slugs.** Snake case and immutable everywhere: `table_<id>`, `view_<id>`, `page_<id>`, set on create, never changed. Fork #61 and #62 adapt to this before they go upstream.
9. **Kick-off.** The kick-off with Nextcloud GmbH took place. The answers to Q2, Q6 and P16 were to be on [nextcloud/tables#3099](https://github.com/nextcloud/tables/issues/3099). What the issue holds on 30 November:
   - Q2, the integration direction: no answer from Nextcloud GmbH. The closest is Conduction's own reply of [22 October](https://github.com/nextcloud/tables/issues/3099#issuecomment-6335663582): the work aims to let apps register widgets for Tables, so a Deck card, a board or a text file can become a widget. Still open.
   - P16, one API on `api/2`: not mentioned on #3099. Still open.
   - Q6: there is no Q6 in [questions and proposals](09-questions-and-proposals.md). Sprint 1 names it next to Q2. What Q6 was has to be written down first.
   - What #3099 does settle from Nextcloud GmbH: blizzz, [22 October](https://github.com/nextcloud/tables/issues/3099#issuecomment-6338805201): store JSON in a text column, not in the database JSON column type, and give data that may be queried its own column. enjeck, [18 November](https://github.com/nextcloud/tables/issues/3099#issuecomment-6972056831): a data widget keeps its table or view in a column on the widget, no generated header on the start page, one tables overview widget on the start page, no preference on header colours. All four are in the pull requests ([19 November](https://github.com/nextcloud/tables/issues/3099#issuecomment-7004541853)).
10. **User review 1.** Goes ahead in the week of 7 December with what exists: grid pages, the start page, tabs, widgets and the menu. Detail and form pages move to user review 2.
11. **Acceptance specs, persona results, designs of the detail and form page.** None exist yet. They are open work.

Still open after 30 November:

- For Robert: do the rows pull requests (fork #60 to #67) go upstream now, one by one, or after the menu and the grid pages UI have merged? Fork #60 closes either way.
- For Nextcloud GmbH: a written answer on Q2 and P16, and the date of Tables 3.0.
- Who owns the json and file column types and the frontend store, and in which sprint.

## Sprint plan

The Issue and PR columns link every step to its issues and pull requests, with their state on 30 November. "to post (draft S1.4 1)" is an issue that is drafted but not posted yet: S1.4 is the fourth row of the sprint 1 table, S0 the table before sprint 1, P14 the rename below. The number replaces the text once the issue is posted.

### Before sprint 1

| Owner | Item | Size | Issue | PR |
|---|---|---|---|---|
| Ruben | merge fork pull requests #2, #3 and #4 into `feat/grid-page`, rename the migration to the current target version and date, open the upstream pull request on nextcloud/tables with the AI disclosure, in Ruben's own words | S | [#3099](https://github.com/nextcloud/tables/issues/3099) open, [#3100](https://github.com/nextcloud/tables/issues/3100) open | [fork #2](https://github.com/ConductionNL/tables/pull/2) open, [fork #3](https://github.com/ConductionNL/tables/pull/3) open, [fork #4](https://github.com/ConductionNL/tables/pull/4) open, [#3131](https://github.com/nextcloud/tables/pull/3131) merged, [#3132](https://github.com/nextcloud/tables/pull/3132) merged, [#3133](https://github.com/nextcloud/tables/pull/3133) merged, [#3135](https://github.com/nextcloud/tables/pull/3135) open, [#3136](https://github.com/nextcloud/tables/pull/3136) closed, [#3137](https://github.com/nextcloud/tables/pull/3137) closed, [#3138](https://github.com/nextcloud/tables/pull/3138) open |
| Remko | done on fork pull request #7: widget `configuration` and `content`, `technicalName` instead of `slug`, OCS routes for widget types and standalone views, the scheme import value object; left: review and merge #7, then address upstream review during sprint 1 as it comes | S | [#3099](https://github.com/nextcloud/tables/issues/3099) open, [#3100](https://github.com/nextcloud/tables/issues/3100) open | [fork #7](https://github.com/ConductionNL/tables/pull/7) open, [#3075](https://github.com/nextcloud/tables/pull/3075) closed, [#3076](https://github.com/nextcloud/tables/pull/3076) closed, [#3077](https://github.com/nextcloud/tables/pull/3077) closed, [#3079](https://github.com/nextcloud/tables/pull/3079) closed, [#3081](https://github.com/nextcloud/tables/pull/3081) closed, [#3082](https://github.com/nextcloud/tables/pull/3082) closed, [#3086](https://github.com/nextcloud/tables/pull/3086) closed, [#3087](https://github.com/nextcloud/tables/pull/3087) closed, [#3088](https://github.com/nextcloud/tables/pull/3088) closed, [#3089](https://github.com/nextcloud/tables/pull/3089) closed |

### Sprint 1, 12 to 25 October, the data layer cluster

Proposal P5: Robert and Remko work the types and the API extensions together, because they share the mapper, import and export, the column editor and the OpenAPI document. The keep widgets move to sprint 2.

| Owner | Item | Size | Issue | PR |
|---|---|---|---|---|
| Robert | indexes on the cell tables, `(column_id, row_id)` and `(column_id, value)`; row uuids with backfill and routes by uuid; `technicalName` on tables and applications and the default CRUD routes `/api/2/apps/{application}/{table}` (P15) | M | [#3092](https://github.com/nextcloud/tables/issues/3092) closed, [#3093](https://github.com/nextcloud/tables/issues/3093) open, [#3094](https://github.com/nextcloud/tables/issues/3094) open | [#3249](https://github.com/nextcloud/tables/pull/3249) merged, [fork #59](https://github.com/ConductionNL/tables/pull/59) approved, [#3229](https://github.com/nextcloud/tables/pull/3229) open, [#3253](https://github.com/nextcloud/tables/pull/3253) closed, [fork #60](https://github.com/ConductionNL/tables/pull/60) approved, [fork #61](https://github.com/ConductionNL/tables/pull/61) open, [fork #62](https://github.com/ConductionNL/tables/pull/62) open |
| Robert | rows v2 listing for tables and views: search, filter with the twelve operators, sort, page and limit with total, fields, `?shape=object`; object shape accepted on create and update | L | [#3095](https://github.com/nextcloud/tables/issues/3095) open, [#3096](https://github.com/nextcloud/tables/issues/3096) open | [fork #63](https://github.com/ConductionNL/tables/pull/63) open, [fork #64](https://github.com/ConductionNL/tables/pull/64) closed, [fork #65](https://github.com/ConductionNL/tables/pull/65) open, [fork #66](https://github.com/ConductionNL/tables/pull/66) open, [fork #67](https://github.com/ConductionNL/tables/pull/67) open |
| Robert | `format` on columns, the formats registry with the first twelve validators, pattern enforcement; JSON Schema export and flat import | M | [#3128](https://github.com/nextcloud/tables/issues/3128) open, [#3129](https://github.com/nextcloud/tables/issues/3129) open, [#3130](https://github.com/nextcloud/tables/issues/3130) open, [#3351](https://github.com/nextcloud/tables/issues/3351) open | none |
| Remko | the json and file column types end to end: migration, mapper, cell editor, renderer, filter UI, import and export, OpenAPI | L | to post (draft S1.4 1), to post (draft S1.4 2) | none |
| Remko | the store pointed at the Tables rows v2 and schema endpoints: URL and parameter changes, the data widget on it | S | to post (draft S1.5 1) | none |
| Ruben | specification of the JSON Schema mapping, the formats list and the request syntax of rows v2; the answer to Q2 and Q6 | S | [#3094](https://github.com/nextcloud/tables/issues/3094) open, [#3095](https://github.com/nextcloud/tables/issues/3095) open, [#3096](https://github.com/nextcloud/tables/issues/3096) open, [#3128](https://github.com/nextcloud/tables/issues/3128) open, [#3130](https://github.com/nextcloud/tables/issues/3130) open, [#3099](https://github.com/nextcloud/tables/issues/3099) open | none |
| Thijn | acceptance specs for paths 1 and 4 drafted; the 100k row benchmark table built; benchmark round 0 on the new endpoint | M | to post (draft S1.7 1), to post (draft S1.7 2) | [fork #63](https://github.com/ConductionNL/tables/pull/63) open |

### Sprint 2, 26 October to 8 November

| Owner | Item | Size | Issue | PR |
|---|---|---|---|---|
| Robert | aggregation endpoint: value, grouped, timeseries; distinct values of a column; `extend` for relation cells | M | to post (draft S2.1 1), to post (draft S2.1 2), [#3347](https://github.com/nextcloud/tables/issues/3347) open | none |
| Robert | `api/2` routes for what only internal routes offer today: views by table, shares, import preview, search, navigation (P16) | M | [#3205](https://github.com/nextcloud/tables/issues/3205) open | none |
| Robert | the tag column type; search improved past `LIKE`: a per-table search index over text cells, proposal P9 | L | [#3206](https://github.com/nextcloud/tables/issues/3206) open, [#3207](https://github.com/nextcloud/tables/issues/3207) open | none |
| Remko | copy of the keep widgets: label, image, link, links, quicklinks, tile, divider, video, menu, container, banner, with their forms as server schemas | M | to post (draft S2.4 1), to post (draft S2.4 2), to post (draft S2.4 3), to post (draft S2.4 4) | none |
| Remko | the Tables frontend store (P13) on `api/2` only (P16): per-source cache, request coalescing, invalidation on row changes; server-side paging, filtering and search in the data table behind a threshold | L | to post (draft S2.5 1), to post (draft S2.5 2) | none |
| Remko | aggregation widgets: stat, delta, gauge, stats block, chart, stacked bar, workspace filter | M | to post (draft S2.6 1), to post (draft S2.6 2), to post (draft S2.6 3) | none |
| Ruben | design of the detail page and the form page (layout, sidebar tabs, actions) | S | to post (draft S2.7 1) | none |
| Thijn | benchmark round 1 and the review of M1 | S | to post (draft S1.7 2) | none |

### Sprint 3, 9 to 22 November

| Owner | Item | Size | Issue | PR |
|---|---|---|---|---|
| Robert | relation extended: filter, sort, inverse lookups, inline resolve, import and export remapping | L | [#3347](https://github.com/nextcloud/tables/issues/3347) open, [#3348](https://github.com/nextcloud/tables/issues/3348) open | none |
| Robert | the array column type; delete behaviour as property configuration on relation and file columns, proposal P10 | M | [#3349](https://github.com/nextcloud/tables/issues/3349) open, [#3350](https://github.com/nextcloud/tables/issues/3350) open | none |
| Remko | detail page type: header, widget grid with data and metadata widgets, sidebar with files, relations and activity tabs | L | to post (draft S3.3 1), to post (draft S3.3 2) | none |
| Remko | form page type: standalone form from a table's columns, multi-step, per-field validation, public submit | M | to post (draft S3.4 1), to post (draft S3.4 2) | none |
| Ruben | manifest field mapping specification (buildiq v2 to Tables rows and back) | S | to post (draft S6.1 2) | none |
| Thijn | acceptance specs for paths 2, 3 and 5 | M | to post (draft S1.7 1) | none |

### Sprint 4, 23 November to 6 December

| Owner | Item | Size | Issue | PR |
|---|---|---|---|---|
| Robert | row audit trail stored from the existing row events, with a read endpoint; advisory locks; calendar item and contact column types through `OCP\\Calendar` and `OCP\\Contacts` | L | to post (draft S4.1 1), to post (draft S4.1 2), to post (draft S4.1 3), to post (draft S4.1 4) | none |
| Robert | application settings and preferences endpoints (per application, per user); group permission fields on menu items, pages and widgets with server-side filtering when the application is served | M | to post (draft S4.2 1), to post (draft S4.2 2) | none |
| Remko | data list widgets: object table, card grid, map; related widget and related collections on the relation endpoint | L | to post (draft S4.3 1), to post (draft S4.3 2), to post (draft S4.3 3) | none |
| Remko | audit and lock state on the detail page; settings page type | M | to post (draft S4.4 1), to post (draft S4.4 2) | none |
| Ruben | review of M2 with Nextcloud GmbH; proposal on what is deferred | S | none, a review meeting | none |
| Thijn | benchmark round 2; persona round on the application paths | M | to post (draft S1.7 1), to post (draft S1.7 2) | none |

### Sprint 5, 7 to 20 December

| Owner | Item | Size | Issue | PR |
|---|---|---|---|---|
| Robert | manifest routes on `api/2`, grown from the context scheme export and import: identity and version, pages with widgets, menu, settings, visibility, columns with format and relations by technical name; preview-changes as dry run; optional rows as data | L | to post (draft S5.1 1), to post (draft S5.1 2), to post (draft S5.1 3) | [#3138](https://github.com/nextcloud/tables/pull/3138) open, [#3201](https://github.com/nextcloud/tables/pull/3201) open |
| Remko | designer: visibility rules editor, actions editor, sidebar editor, index page configuration dialog, menu sections and one level of nesting | L | to post (draft S5.2 1), to post (draft S5.2 2), to post (draft S5.2 3), to post (draft S5.2 4), [#3100](https://github.com/nextcloud/tables/issues/3100) open | [#3135](https://github.com/nextcloud/tables/pull/3135) open, [#3137](https://github.com/nextcloud/tables/pull/3137) closed |
| Remko | application templates: save an application as a template, create from template | M | to post (draft S5.3 1) | none |
| Ruben | packaging specification: template, repair step, dependency on Tables, CI configuration | S | to post (draft S7.1 1) | none |
| Thijn | acceptance spec for path 6; regression run of the whole Playwright suite | M | to post (draft S1.7 1) | none |

### Sprint 6, 21 December to 3 January, eight working days

| Owner | Item | Size | Issue | PR |
|---|---|---|---|---|
| Robert | manifest ZIP export and import with data; import of a buildiq v2 manifest through `source=buildiq`; round trip tests between two instances | M | to post (draft S6.1 1), to post (draft S6.1 2) | none |
| Remko | closing work on M2 and M3 items; screenshot pass of every surface at desktop and phone width | M | to post (draft S6.2 1) | none |
| Thijn | round trip test between two instances | S | to post (draft S6.1 1) | none |

### Sprint 7, 4 to 15 January

| Owner | Item | Size | Issue | PR |
|---|---|---|---|---|
| Robert | packaging: generate the app ZIP from the template with manifest and schemes, repair step importing through the Tables API, dependency on Tables declared; install test in CI | L | to post (draft S7.1 1), to post (draft S7.1 2) | none |
| Remko | frontend of the generated app: mount the Tables shell for one application; upgrade path for existing applications | M | to post (draft S7.2 1), to post (draft S7.2 2) | none |
| Ruben | freeze review: every item merged and green or moved behind the freeze | S | none, a review meeting | none |
| Thijn | acceptance spec for path 7; benchmark round 3; release checklist started | M | to post (draft S1.7 1), to post (draft S1.7 2) | none |

### After the freeze, 18 January to 12 February

We fix bugs from the acceptance runs, run the upgrade test from the previous Tables release, refresh the documentation and its screenshots, write the changelog, and slice the upstream pull requests per feature for nextcloud/tables. No new features.

## User reviews

From December every sprint review is followed by a user review. That is an online session of about an hour, where we show the working software to people who build on Tables today and listen to what they say. Proposal P7.

| Date | Session | Shows |
|---|---|---|
| week of 7 December 2026 | user review 1 | what exists: grid pages, the start page, tabs, widgets, the menu |
| week of 4 January 2027 | user review 2 | detail and form pages, visibility rules, actions, sidebar, templates, manifest export and import |
| week of 25 January 2027 | user review 3 | the state of the work for Tables 3.0, a packaged application, the upgrade path |
| week of 8 February 2027 | user review 4 | fixes from review 3, what goes into Tables 3.0 |

Changed on 30 November: review 1 shows what exists, and the detail and form pages move to review 2.

How a session runs. Ruben demonstrates one acceptance path from [testing and acceptance](08-testing-and-acceptance.md) live. Two or three participants then try the same path on a shared test instance while the others watch. Open discussion closes it. Thijn records findings as issues, in the participant's words and with the screen they were on. We triage within a week, and every participant hears what happened to their finding.

Who is invited. Organisations that depend on Tables for their own applications, Schleswig-Holstein first because of the weight of its Tables use. The Conduction municipalities that will run the first packaged apps. Anyone Nextcloud GmbH names. Six to ten participants per session. Question Q7 asks Nextcloud GmbH whether a user panel exists we can draw from. Until that answer, we build our own list.

## The 2.0 rename and the internal routes

With P16 the internal routes go in the same release as the rename, once the frontend store calls `api/2` for everything. Sprint 4 removes what nothing calls any more. From then on the OpenAPI document describes the whole app.

Proposal P14, context to application, is its own item because it touches every layer. Robert takes it in sprint 4, after the data layer has settled and before the manifest and packaging work write the entity name into files. It covers a migration that renames the tables, renamed classes and services, new `api/2/applications` routes with `api/2/contexts` kept as aliases, a regenerated OpenAPI document, and the frontend store and strings aligned. Size L. If sprint 4 is full it moves to the stabilisation weeks, never past the release.

## Dependencies between items

- Rows v2 (sprint 1) before every adapt component, server-side paging (sprint 2) and the index page work.
- Row uuids (sprint 1) before relations by uuid, manifest export and packaging.
- The aggregation endpoint (sprint 2) before the aggregation widgets (sprint 2) and the dashboard parity.
- The file type (sprint 1) and relations (sprint 3) before the related widget and the detail sidebar (sprint 4).
- Settings and permission fields (sprint 4) before the designer editors (sprint 5).
- Manifest export (sprint 5) before packaging (sprint 7).

## Deferral order

If sprint 4 ends with M2 incomplete, items leave the freeze in this order: packaging as a whole, application templates, the actions editor, locks, audit, the settings page type. The data foundation and the manifest exchange stay. Without them the release is not useful.

## How work flows

One change, one pull request, one feature. The base is `feat/application-shell` until that chain merges, then `main`. Every pull request carries unit tests, a Playwright spec where a user path changes, the generated OpenAPI document and a reviewed screenshot. Nextcloud GmbH gets the sprint review and chooses which slices go upstream, and in which order.

If you own an item above, open its pull request against the base named here and write what you verified in the body. If an item is going to miss its sprint, say so at the review, not after it.