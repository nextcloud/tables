def edit(p,pairs):
    s=open(p).read()
    for a,b in pairs:
        assert s.count(a)==1,(p,a[:50])
        s=s.replace(a,b)
    open(p,'w').write(s)
edit('C1-import-context-node-mapping.md',[
("**Size:** 348 lines: 131 code and 217 tests.","**Size:** 364 lines: 133 code and 231 tests."),
("Measured on the code of #3138 with that application:","Measured on the first version of this fix's base with that application:"),
("- **Menu items opening a table** are linked for every imported table, not only the one being imported. Menu items opening a view follow in the next pull request.",
 "- **Menu items** that open a table or a view keep it. The import finds them by the uuid in the export, the way the scheme import does, among the nodes of the application. The migrator imports tables and views with the uuid they had, so this lifts the skipping of view items as well. An item whose table or view didn't come along is skipped with the reason in the log."),
("- `ContextPagesRoundTripTest`: a database round trip of an application with two tables, a view, a widget on each and a menu item on the second table. Every node, start page content, widget source and the menu item land on their own table or view.",
 "- `ContextPagesRoundTripTest`: a database round trip of an application with two tables, a view and a widget on each. Every node, start page content and widget source lands on its own table or view.\n- `MenuServiceTest`: a menu with an item on a table and an item on a view is exported and imported with new node ids. Both items open the new relation of their node, and an item on a view that didn't come along is skipped. With views left unmapped, this test and the two around it fail."),
("- the full unit suite on PostgreSQL and SQLite: 687 tests\n- `composer cs:check`, psalm and rector, all clean",
 "- the full unit suite on PostgreSQL and SQLite: 618 tests\n- `composer cs:check`, psalm and rector, all clean\n- `playwright/e2e/context.spec.ts` on PostgreSQL with Nextcloud 34: 7 passed. Its first test, \"Update and add resources\", also passed on SQLite with Nextcloud 35"),
])
edit('C3-scheme-pages-and-widgets.md',[
("**Size:** 748 lines: 492 code, 237 tests and 19 generated OpenAPI.","**Size:** 778 lines: 465 code, 294 tests and 19 generated OpenAPI."),
("- **The menu** is resolved after the pages, so a menu item can open a page the same import adds, including one with an automatic name, which gets a new name here.",
 "- **The menu** is read after the pages, so a menu item can open a page the same import adds, including one with an automatic name, which gets a new name here. `MenuService` takes the page ids by the name the scheme gives them for this."),
("This and #3202 both rework the node loop in `importScheme()`, so whichever is merged second needs a small manual merge.",
 "This and #3202 both rework the node loop in `importScheme()`, so whichever is merged second needs a small manual merge. It's simplest to merge #3202 first: this one then only adds `$nodeIds` to the loop."),
("""- `ContextPagesRoundTripTest`: an application with a table, a view, a grid page with three widgets and a page with an automatic name, plus a menu item on that page, is exported and imported into an empty application. The pages and widgets arrive on the table and view the scheme's nodes resolve to, the automatically named page gets a new name and the menu item follows it, and two widgets are skipped with their reason in the preview and left out by the import: one on a table the user can't manage, and one on a table that is here and manageable but isn't a node of the scheme. The application ends up with only the scheme's two nodes. With the previous rule, where a widget added its own node, this test fails.""",
"""- `ContextPagesRoundTripTest`: an application with a table, a view, a grid page with three widgets and a page with an automatic name, plus a menu item on that page, is exported, previewed against an empty application and imported into it once it holds the scheme's two nodes. The pages and widgets arrive on the table and view the scheme's nodes resolve to, the automatically named page gets a new name and the menu item follows it (without the page ids, this test fails), and two widgets are skipped with their reason in the preview and left out by the import: one on a table the user can't manage, and one on a table that is here and manageable but isn't a node of the scheme. The application ends up with only the scheme's two nodes. A second test previews a scheme whose table and view the import would add: widgets on them are kept, and a widget on a view that isn't here is skipped."""),
("- the full unit suite on PostgreSQL and SQLite: 686 tests","- the full unit suite on PostgreSQL and SQLite: 617 tests"),
("- on a live instance: exported an application with a table, a view and a grid page of a header and two data widgets, added a widget on an unknown table and one on a table that is here but not in the application to the file, and imported it into another application. The preview listed both as skipped (\"its table is not one of the resources of the application\"), and the import created the Overview page with its three widgets on the two nodes of the scheme; the other table didn't become a node.",
 "- on a live instance, through the API: exported an application with a table, a grid page with an automatic name and a data widget, and a menu item on that page. I added a widget on a table that is here but not in the application to the file, and imported it into an empty application. The preview listed that widget as skipped (\"its table is not one of the resources of the application\"). The import created the page under a new name with its widget on the node of the scheme, the menu item followed the page, and the other table didn't become a node."),
])
edit('C4-scheme-import-unknown-uuid.md',[
("**Size:** 128 lines: 55 code and 73 tests.","**Size:** 215 lines: 64 code and 151 tests."),
("Importing an application scheme now handles a table or view that isn't on this instance the same way as one the user can't manage, like the menu import in #3138 already does.",
 "Importing an application scheme now handles a table or view that isn't on this instance the same way as one the user can't manage. The menu import in #3138 also skips what it can't use and goes on."),
("`ContextService::importScheme()` looked up every node of the scheme by uuid. An unknown uuid was skipped and the import answered 200. A uuid of someone else's table was resolved and handed to `update()`, which refused it with a 403. The tables to modify had the same split: 400 \"does not exist\" for an unknown uuid, 403 from `updateTableStructure()` for a table that can't be managed.",
 "`ContextService::importScheme()` looked up every node of the scheme by uuid. An unknown uuid answered 404. A uuid of someone else's table was resolved and handed to `update()`, which refused it with a 403. So the answer told a user whether a uuid exists here. The tables to modify had the same split: 404 for an unknown uuid, 403 from `updateTableStructure()` for a table that can't be managed."),
("The menu import in #3138 already settled this for menu items: an item whose table or view \"is not here or cannot be managed by the user\" is skipped with that one reason, and the import goes on. It also lets an import from another instance go through when some of its tables didn't come along. Nodes now follow the menu:",
 "The menu import in #3138 already skips an item whose table or view isn't part of the application, with the reason in the log, and goes on. That also lets an import from another instance go through when some of its tables didn't come along. Nodes now follow the menu:"),
("\"The table `<uuid>` to modify is not here or cannot be managed by the user.\" I chose 400 over 403 because a 403 for a uuid that doesn't exist would be odd.",
 "\"The table `<uuid>` to modify is not here or cannot be managed by the user.\" I chose 400 over 403 because a 403 for a uuid that doesn't exist would be odd. `ContextController::importScheme()` didn't catch `BadRequestError`, so it now answers such a refusal with 400 and rolls the import back."),
("This and #3201 both rework the node loop in `importScheme()`, so whichever is merged second needs a small manual merge.",
 "This and #3201 both rework the node loop in `importScheme()`, so whichever is merged second needs a small manual merge. It's simplest to merge this one first."),
("| node with an unknown uuid | 200 | 200 |","| node with an unknown uuid | 404 | 200, node skipped |"),
("| table to modify with an unknown uuid | 400 \"does not exist\" | 400, same message as below |","| table to modify with an unknown uuid | 404 | 400, same message as below |"),
("A table to modify that is unknown or can't be managed gives the same `BadRequestError`. All three fail without the change.",
 "A table to modify that is unknown or can't be managed gives the same `BadRequestError`.\n- `ContextControllerTest`: a refused import answers 400 and rolls back."),
("- the full unit suite on PostgreSQL and SQLite: 686 tests","- the full unit suite on PostgreSQL and SQLite: 618 tests"),
("a scheme with a manageable table, a table that is already a node, and an unknown and an unmanageable table and view; only the manageable one is added, the shared node is kept, and the four skips log the same line.",
 "a scheme with a manageable table, a table that is already a node, and an unknown and an unmanageable table and view; `update()` gets the manageable one and the shared node, and the four skips log the same line."),
])
edit('C5-entity-addtype-names.md',[("(691 tests)","(621 tests)")])
