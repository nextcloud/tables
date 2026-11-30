<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Risks

Part of the [buildiq parity project](README.md). Each risk names the trigger that tells us it is happening, and what we do then.

| # | Risk | Likelihood | Impact | Trigger | Response |
|---|---|---|---|---|---|
| 1 | The entity, attribute, value storage is too slow for server-side filtering, facets and aggregations on large tables | medium | high | the sprint 2 benchmark on a table of 100k rows and 30 columns misses 500 ms for a filtered page | add covering indexes first; then a per-table materialised view for aggregates; nested properties stay deferred |
| 2 | Nested object and array properties are needed earlier than planned by a real application | medium | high | an application in the acceptance set cannot be modelled flat | model as child tables with relations; the JSON cell type stays deferred |
| 3 | The frontend switch to server-side paging breaks existing Tables behaviour (client search, filters, counters) | high | medium | Playwright suite red on existing specs | keep client-side mode for tables below a threshold; server mode only for application pages at first |
| 4 | Upstream review cadence slows merges into nextcloud/tables | high | medium | a fork PR older than three weeks without review | the fork ships on 16 February regardless; upstream merges are a parallel track with smaller, feature-sliced PRs |
| 5 | Two full-time developers and a half-time owner cannot cover both the data layer and the designer by the freeze | medium | high | sprint 4 review shows milestone M2 incomplete | drop packaging (M5) behind the freeze first, then visibility rules and the settings page type |
| 6 | Row uuids and routes touch federation and user migration, which have few tests | medium | medium | psalm or the Behat suite flags the mapper changes | write Behat scenarios for uuid routes before the migration lands |
| 7 | File attachments collide with Files' access rules | medium | medium | a user sees a file through a row they could not open in Files | the attachment column stores file ids only and asks Files for access on every read; no copies |
| 8 | The generated app's dependency chain (Tables version, Nextcloud version) is unclear at release time | low | medium | the generated app fails `occ app:install` on a clean instance in sprint 7 | pin the Tables minimum version in the template and test the generated app in CI from sprint 6 |
| 9 | Scope creep from buildiq features that look small (notes, presence, saved view trees) | high | low | a PR adds an entity not in the component list | the component list is the scope; additions need a proposal in the sprint review |
| 10 | Holidays in sprint 6 (21 December to 3 January) | certain | low | none needed | sprint 6 is planned at 8 working days and carries only closing work |

## Status on 30 November 2026

| # | What changed |
|---|---|
| 1 | The trigger fired. On the 100k row table with 30 columns, a first page takes 0.35 s, a text filter 1.28 s, a search with a filter 13.1 s (fork #63). The cell value indexes are upstream (#3249), but on PostgreSQL the selection and usergroup cell tables could not be indexed, and the benchmark on #3092 shows mainly MariaDB gains. The search index of #3207 is the next response. |
| 4 | The trigger fired. The menu pull request #3135 and the grid pages UI stack #3211 to #3217 have been open for more than three weeks, and only #3211 is approved. See risk 11. |
| 5 | The trigger is likely to fire at the sprint 4 review: no M2 item has started in Tables. See the status in the [project plan](06-project-plan.md#status-on-30-november-2026). |

New risks:

| # | Risk | Likelihood | Impact | Trigger | Response |
|---|---|---|---|---|---|
| 11 | Upstream review throughput limits what lands by the freeze. Three reviewers (blizzz, enjeck, AndyScherzinger) carry fifteen open pull requests of this project, and stacked pull requests merge one after the other | high | high | fired: the foundation, planned as one pull request before sprint 1, is half merged; the rows work has not been opened upstream yet | agree a review slot per sprint with Nextcloud GmbH; open the rows pull requests upstream now instead of after the UI stack; keep stacks short |
| 12 | The application builder lands in Tables 3.0, and #3310 names the Nextcloud 36 release as the 3.0 target. That may be later than 16 February | high | high | fired: `main` is 3.0.0-dev | ask Nextcloud GmbH for the 3.0 timing; decide whether the 16 February release is a fork build on 3.0-dev |
| 13 | `main` dropped Nextcloud 33. Instances on 33 cannot run the builder, and a generated app needs Nextcloud 34 or later | certain | medium | #3310 merged | find out which Nextcloud versions the first users run; set the minimum in the packaging template to the one Tables 3.0 declares |
| 14 | Two slug conventions. Upstream page slugs are snake case (`page_<id>`), the fork slugs for applications, tables and views are kebab case (`table-{id}`), and the fork locks a slug while shared where #3094 decided immutable | medium | medium | fork #61 goes upstream as it is | align pattern and rule before #61 opens upstream |
| 15 | Parallel upstream work on the same capability. #3229 adds row uuids next to fork #60; #2855 is a proof of concept for filters and sorting in the backend next to fork #63 | medium | medium | two open pull requests for one capability | talk to the authors on the issue before opening ours; build on the one that merges |

### Decisions of 30 November

| # | What changed |
|---|---|
| 4 | The response "the fork ships on 16 February regardless" no longer holds. There is no release of our own: the work ships with upstream Tables 3.0, so what is not merged upstream does not ship. That makes risk 11 the one to manage. |
| 8 | The minimum in the packaging template is the Nextcloud version Tables 3.0 declares. |
| 12 | Decided: no release of our own on 16 February; the work ships with Tables 3.0. What remains is that the 3.0 date is set by Nextcloud GmbH and not known to us. Response: ask Nextcloud GmbH for the 3.0 date and its feature freeze, and plan the upstream merges against it. |
| 13 | Answered: Schleswig-Holstein and the first municipalities run Nextcloud 34 or later. Dropping Nextcloud 33 does not block them. |
| 14 | Decided: slugs are snake case and immutable everywhere (`table_<id>`, `view_<id>`, `page_<id>`), set on create and never changed. Fork #61 and #62 adapt to this before they go upstream. |
| 15 | Decided for row uuids: #3229 goes forward, fork #60 closes, and our uuid routes build on #3229. #2855 next to fork #63 is still open. |

Two of these already have evidence. Risk 1 is the concern the research note raised. The Tables UI today loads every row into the browser, which hides the cost. Risk 3 is why the frontend paging switch sits in sprint 2, before the API gains filters. The suite then proves the rendering path first.

When you see a trigger fire, say so at the next stand-up and name the risk number. Thijn adds the measurement to the benchmark table. The response column is the plan until the review decides otherwise.
