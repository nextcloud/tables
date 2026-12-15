# SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
Feature: APIv2
  Background:
    Given user "participant1-v2" exists
    Given user "participant2-v2" exists
    Given user "participant3-v2" exists
    Given user "participant4-v2" exists

  @api2
  Scenario: Test initial setup
    Then user "participant1-v2" has the following tables via v2
    | Welcome to Nextcloud Tables! |
    Then user "participant1-v2" has the following resources via v2
    | Welcome to Nextcloud Tables! |

  @api2
  Scenario: Basic table actions
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    Then user "participant1-v2" has the following tables via v2
      | Table 1 via api v2 |
    And user "participant1-v2" sees the following table attributes on table "t1"
      | archived | 0 |
    Then user "participant1-v2" updates table "t1" set title "updated title" and emoji "⛵︎" via v2
    Then user "participant1-v2" has the following tables via v2
      | updated title |
    Then user "participant1-v2" updates table "t1" set archived 1 via v2
    And user "participant1-v2" sees the following table attributes on table "t1"
      | archived | 1 |
    Then user "participant1-v2" updates table "t1" set archived 0 via v2
    And user "participant1-v2" sees the following table attributes on table "t1"
      | archived | 0 |
    Then user "participant1-v2" deletes table "t1" via v2

  @api2
  Scenario: Favorite tables
    Given table "Own table" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And user "participant1-v2" shares table with user "participant2-v2"
    And user "participant1-v2" adds the table "t1" to favorites
    And user "participant1-v2" sees the following table attributes on table "t1"
      | favorite | 1 |
    And user "participant2-v2" fetches table info for table "t1"
    And user "participant2-v2" sees the following table attributes on table "t1"
      | favorite | 0 |
    When user "participant1-v2" removes the table "t1" from favorites
    And user "participant1-v2" sees the following table attributes on table "t1"
      | favorite | 0 |
    When user "participant3-v2" adds the table "t1" to favorites
    Then the last response should have a "404" status code

  @api2
  Scenario: Basic column actions
    Given table "Table 2" with emoji "👋" exists for user "participant1-v2" as "t2" via v2
    Then column from main type "text" for node type "table" and node name "t2" exists with name "c1" and following properties via v2
      | subtype       | line                    |
      | title         | Beautiful text column   |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    Then column from main type "text" for node type "table" and node name "t2" exists with name "c2" and following properties via v2
      | subtype       | rich                    |
      | title         | Rich is cool            |
      | mandatory     | 1                       |
      | description   | Another description     |
    Then column from main type "number" for node type "table" and node name "t2" exists with name "c3" and following properties via v2
      | title         | Counter                 |
      | mandatory     | 0                       |
    Then column from main type "number" for node type "table" and node name "t2" exists with name "c4" and following properties via v2
      | subtype       | progress                |
      | title         | Progress                |
    Then column from main type "number" for node type "table" and node name "t2" exists with name "c5" and following properties via v2
      | subtype       | check                   |
      | title         | Checking                |
    Then column from main type "datetime" for node type "table" and node name "t2" exists with name "c6" and following properties via v2
      | subtype       | date                   |
      | title         | A single date          |
      | datetimeDefault | today                |
    Then column from main type "usergroup" for node type "table" and node name "t2" exists with name "c7" and following properties via v2
      | title                   | Cool usergroup column        |
      | usergroupDefault        | [{"id": "admin", "type": 0}] |
      | usergroupMultipleItems  | true                         |
      | usergroupSelectUsers    | true                         |
      | usergroupSelectGroups   | false                        |
      | usergroupSelectTeams    | false                        |
    Then node with node type "table" and node name "t2" has the following columns via v2
      | Beautiful text column | Rich is cool | Counter | Progress | Checking | A single date |
    Then print register

  @api2selection
  Scenario: Create selection columns
    Given table "Table 3" with emoji "👋" exists for user "participant1-v2" as "t3" via v2
    Then column from main type "selection" for node type "table" and node name "t3" exists with name "sel-c1" and following properties via v2
      | title             | sel single                                                  |
      | selectionOptions  | [{"id": 1, "label": "first"},{"id": 2, "label": "second"}]  |
      | selectionDefault  | 2                                                           |
    Then column from main type "selection" for node type "table" and node name "t3" exists with name "sel-c2" and following properties via v2
      | title             | sel multi                                                   |
      | subtype           | multi                                                       |
      | selectionOptions  | [{"id": 1, "label": "first"},{"id": 2, "label": "second"}]  |
      | selectionDefault  | ["1","2"]                                                   |
    Then node with node type "table" and node name "t3" has the following columns via v2
      | sel single  | sel multi |
    Then print register

  @api2usergroup
  Scenario: Create and modify usergroup columns
    Given table "Table 5" with emoji "👋" exists for user "participant1-v2" as "t5" via v2
    Then column from main type "usergroup" for node type "table" and node name "t5" exists with name "ug-c1" and following properties via v2
      | title                  | ug column                 |
      | usergroupMultipleItems | true                      |
      | usergroupSelectUsers   | true                      |
      | usergroupSelectGroups  | true                      |
      | usergroupSelectTeams   | false                     |
    Then node with node type "table" and node name "t5" has the following columns via v2
      | ug column  |
    Then print register
    Then set following properties for last created column
      | title             | ug column renamed               |
      | mandatory         | 0                               |
      | description       | New description                 |
      | usergroupDefault  | [{"id":"admin","type":0}]       |
    Then table has at least following columns
      | ug column renamed |

  @api2transfer
  Scenario: Transfer table
    Given table "Table 4" with emoji "👋" exists for user "participant1-v2" as "t4" via v2
    Then table "t4" is owned by "participant1-v2"
    Then change owner for table "t4" from user "participant1-v2" to user "participant2-v2"
    Then table "t4" is owned by "participant2-v2"

  @api2 @contexts
  Scenario: Create a simple context containing one table and one view
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "👋" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    When user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | v1    | view  | read                |
    Then user "participant1-v2" has access to Context "c1"
    And the fetched Context "c1" has following data:
      | field | value                        |
      | name  | Enchanting Guitar            |
      | icon  | tennis                       |
      | node  | table:t1:read,create,update  |
      | node  | view:v1:read                 |
      | page  | startpage:2                  |

  @api2 @contexts
  Scenario: Create a simple shared context containing one table and one view
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "👋" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    When user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | v1    | view  | read                |
    Then user "participant1-v2" has access to Context "c1"
    When user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    Then user "participant2-v2" has access to Context "c1"
    And user "participant2-v2" fetches Context "c1"
    And the fetched Context "c1" has following data:
      | field | value                        |
      | name  | Enchanting Guitar            |
      | icon  | tennis                       |
      | node  | table:t1:read,create,update  |
      | node  | view:v1:read                 |
      | page  | startpage:2                  |

  @api2 @contexts
  Scenario: Attempt to create a context containing an inaccessible table
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "👋" exists for user "participant2-v2" as "t2" via v2
    When user "participant1-v2" attempts to create the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t2    | table | read,create,update  |
    Then the reported status is "403"
    And user "participant1-v2" fetches all Contexts
    Then they will find Contexts "" and no other

  @api2 @contexts
  Scenario: Attempt to create a context containing a table twice
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    When user "participant1-v2" attempts to create the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read                |
      | t1    | table | read                |
    Then the reported status is "400"
    And user "participant1-v2" fetches all Contexts
    Then they will find Contexts "" and no other

  @api2 @contexts
  Scenario: Attempt to create a context containing an inaccessible view
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "👋" exists for user "participant2-v2" as "t2" via v2
    And user "participant2-v2" create view "v2" with emoji "⚡️" for "t2" as "v2"
    When user "participant1-v2" attempts to create the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | v2    | view | read,create,update  |
    Then the reported status is "403"
    And user "participant1-v2" fetches all Contexts
    Then they will find Contexts "" and no other

  @api2 @contexts
  Scenario: Fetch the overview over existing Contexts as owner
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And table "Table X via api v2" with emoji "📋" exists for user "participant2-v2" as "t3" via v2
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" create view "v2" with emoji "🦉" for "t2" as "v2"
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,created,update |
      | v1    | view  | read                |
    And user "participant1-v2" creates the Context "c2" with name "Placid Ring" with icon "headphones" and description "Lacus suspendisse faucibus etc pp" and nodes:
      | alias | type  | permissions         |
      | t2    | table | read,create,update  |
      | v2    | view  | read                |
    And user "participant2-v2" creates the Context "c3" with name "Chilly Lumber" with icon "monitor" and description "Sed blandit libero etc pp" and nodes:
      | alias | type  | permissions         |
      | t3    | table | all                 |
    When user "participant1-v2" fetches all Contexts
    Then they will find Contexts "c1, c2" and no other

  @api2 @contexts
  Scenario: Fetch the a specific Context as owner
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And table "Table X via api v2" with emoji "📋" exists for user "participant2-v2" as "t3" via v2
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" create view "v2" with emoji "🦉" for "t2" as "v2"
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,created,update |
      | v1    | view  | read                |
    And user "participant1-v2" creates the Context "c2" with name "Placid Ring" with icon "headphones" and description "Lacus suspendisse faucibus etc pp" and nodes:
      | alias | type  | permissions         |
      | t2    | table | read,create,update  |
      | v2    | view  | read                |
    And user "participant2-v2" creates the Context "c3" with name "Chilly Lumber" with icon "monitor" and description "Sed blandit libero etc pp" and nodes:
      | alias | type  | permissions         |
      | t3    | table | all                 |
    When user "participant1-v2" fetches Context "c2"
    Then known Context "c2" has "name" set to "Placid Ring"
    And known Context "c2" has "icon" set to "headphones"
    And known Context "c2" has "description" set to "Lacus suspendisse faucibus etc pp"
    And known Context "c2" contains "table" "t2" with permissions "read,create,update"
    And known Context "c2" contains "view" "v2" with permissions "read"

  @api2 @contexts
  Scenario: Fetch a specific, but inaccessible Context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,created,update |
    When user "participant2-v2" attempts to fetch Context "c1"
    Then the reported status is "404"

  @api2 @contexts
  Scenario: Fetch a specific, but non-existing Context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,created,update |
    When user "participant1-v2" attempts to fetch Context "NON-EXISTENT"
    Then the reported status is "404"

  @api2 @contexts
  Scenario: Delete an owned context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,created,update |
    When user "participant1-v2" deletes Context "c1"
    Then the reported status is "200"
    When user "participant1-v2" attempts to fetch Context "c1"
    Then the reported status is "404"

  @api2 @contexts
  Scenario: Delete a shared context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,created,update |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    When user "participant2-v2" attempts to delete Context "c1"
    Then the reported status is "403"
    When user "participant1-v2" fetches Context "c1"
    Then the reported status is "200"

  @api2 @contexts
  Scenario: Delete an inaccessible context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,created,update |
    When user "participant2-v2" attempts to delete Context "c1"
    Then the reported status is "404"
    When user "participant2-v2" attempts to fetch Context "c1"
    Then the reported status is "404"
    When user "participant1-v2" fetches Context "c1"
    Then the reported status is "200"

  @api2 @contexts
  Scenario: Delete an non-existing context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,created,update |
    When user "participant1-v2" attempts to delete Context "NON-EXISTENT"
    Then the reported status is "404"
    When user "participant1-v2" attempts to fetch Context "NON-EXISTENT"
    Then the reported status is "404"

  @api2 @contexts @contexts-update
  Scenario: Update an owned context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,created,update |
    When user "participant1-v2" updates Context "c1" by setting
      | property    | value                 |
      | name        | Psychedelic Drawer    |
      | iconName    | thermostat            |
      | description | Roll With the Punches |
    Then the reported status is "200"
    When user "participant1-v2" fetches Context "c1"
    Then known Context "c1" has "name" set to "Psychedelic Drawer"
    And known Context "c1" has "icon" set to "thermostat"
    And known Context "c1" has "description" set to "Roll With the Punches"

  @api2 @contexts @contexts-update
  Scenario: Update a shared context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,created,update |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    When user "participant2-v2" updates Context "c1" by setting
      | property    | value                 |
      | name        | Psychedelic Drawer    |
      | iconName    | thermostat            |
      | description | Roll With the Punches |
    Then the reported status is "403"
    When user "participant1-v2" fetches Context "c1"
    Then known Context "c1" has "name" set to "Enchanting Guitar"
    And known Context "c1" has "icon" set to "tennis"
    And known Context "c1" has "description" set to "Lorem ipsum dolor etc pp"

  @api2 @contexts @contexts-update
  Scenario: Update an inaccessible context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,created,update |
    When user "participant2-v2" updates Context "c1" by setting
      | property    | value                 |
      | name        | Psychedelic Drawer    |
      | iconName    | thermostat            |
      | description | Roll With the Punches |
    Then the reported status is "404"
    When user "participant1-v2" fetches Context "c1"
    Then known Context "c1" has "name" set to "Enchanting Guitar"
    And known Context "c1" has "icon" set to "tennis"
    And known Context "c1" has "description" set to "Lorem ipsum dolor etc pp"

  @api2 @contexts @contexts-update
  Scenario: Add a table to an owned context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
    When user "participant1-v2" updates the nodes of the Context "c1" to
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | t2    | table | read                |
    Then the reported status is "200"
    When user "participant1-v2" fetches Context "c1"
    Then the fetched Context "c1" has following data:
      | field | value                        |
      | node  | table:t1:read,create,update  |
      | node  | table:t2:read                |

  @api2 @contexts @contexts-update
  Scenario: Add a table to a shared context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant2-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    When user "participant2-v2" updates the nodes of the Context "c1" to
      | alias | type  | permissions         |
      | t1    | table | read,create         |
      | t2    | table | read                |
    Then the reported status is "403"
    When user "participant1-v2" fetches Context "c1"
    Then the fetched Context "c1" has following data:
      | field | value                        |
      | node  | table:t1:read,create,update  |

  @api2 @contexts @contexts-update
  Scenario: Add a table to an inaccessible context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant2-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
    When user "participant2-v2" updates the nodes of the Context "c1" to
      | alias | type  | permissions         |
      | t1    | table | read,create         |
      | t2    | table | read                |
    Then the reported status is "404"
    When user "participant1-v2" fetches Context "c1"
    Then the fetched Context "c1" has following data:
      | field | value                        |
      | node  | table:t1:read,create,update  |

  @api2 @contexts @contexts-update
  Scenario: Add an inaccessible table to an owned context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant2-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,created,update |
    When user "participant1-v2" updates the nodes of the Context "c1" to
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | t2    | table | read                |
    Then the reported status is "403"
    When user "participant1-v2" fetches Context "c1"
    Then the fetched Context "c1" has following data:
      | field | value                        |
      | node  | table:t1:read,create,update  |
    And the fetched Context "c1" does not contain following data:
      | field | value                        |
      | node  | table:t2:read                |

  @api2 @contexts @contexts-update
  Scenario: Add an inaccessible table to an inaccessible context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant2-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,created,update |
    When user "participant2-v2" updates the nodes of the Context "c1" to
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | t2    | table | read                |
    Then the reported status is "404"
    When user "participant1-v2" fetches Context "c1"
    Then the fetched Context "c1" has following data:
      | field | value                        |
      | node  | table:t1:read,create,update  |
    And the fetched Context "c1" does not contain following data:
      | field | value                        |
      | node  | table:t2:read                |

  @api2 @contexts @contexts-update
  Scenario: Remove a table from an owned context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | t2    | table | read                |
    When user "participant1-v2" updates the nodes of the Context "c1" to
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
    Then the reported status is "200"
    When user "participant1-v2" fetches Context "c1"
    Then the fetched Context "c1" has following data:
      | field | value                        |
      | node  | table:t1:read,create,update  |
    And the fetched Context "c1" does not contain following data:
      | field | value                        |
      | node  | table:t2:read                |

  @api2 @contexts @contexts-update
  Scenario: Remove a table from a shared context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | t2    | table | read                |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    When user "participant2-v2" updates the nodes of the Context "c1" to
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
    Then the reported status is "403"
    When user "participant1-v2" fetches Context "c1"
    Then the fetched Context "c1" has following data:
      | field | value                        |
      | node  | table:t1:read,create,update  |
      | node  | table:t2:read                |

  @api2 @contexts @contexts-update
  Scenario: Remove a non-existing table from an inaccessible context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | t2    | table | read                |
    When user "participant2-v2" updates the nodes of the Context "c1" to
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
    Then the reported status is "404"
    When user "participant1-v2" fetches Context "c1"
    Then the fetched Context "c1" has following data:
      | field | value                        |
      | node  | table:t1:read,create,update  |
      | node  | table:t2:read                |

  @api2 @contexts @contexts-update
  Scenario: Add a table to an owned context without stating its permissions
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
    When user "participant1-v2" updates the nodes of the Context "c1" with a JSON "list" of
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | t2    | table |                     |
    Then the reported status is "200"
    When user "participant1-v2" fetches Context "c1"
    Then known Context "c1" contains "table" "t1" with permissions "read,create,update"
    And known Context "c1" contains "table" "t2" with permissions "read"

  @api2 @contexts @contexts-update
  Scenario: Keep a table in an owned context without stating its permissions
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
    When user "participant1-v2" updates the nodes of the Context "c1" with a JSON "list" of
      | alias | type  | permissions         |
      | t1    | table |                     |
    Then the reported status is "200"
    When user "participant1-v2" fetches Context "c1"
    Then known Context "c1" contains "table" "t1" with permissions "read,create,update"

  @api2 @contexts @contexts-update
  Scenario: Attempt to update the nodes of an owned context with an object instead of a list
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
    When user "participant1-v2" updates the nodes of the Context "c1" with a JSON "object" of
      | alias | type  | permissions         |
      | t1    | table | read                |
    Then the reported status is "400"
    When user "participant1-v2" fetches Context "c1"
    Then known Context "c1" contains "table" "t1" with permissions "read,create,update"

  @api2 @contexts @contexts-update
  Scenario: Attempt to give a table in an owned context permissions without read
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
    When user "participant1-v2" updates the nodes of the Context "c1" with a JSON "list" of
      | alias | type  | permissions         |
      | t1    | table | create              |
    Then the reported status is "400"
    When user "participant1-v2" fetches Context "c1"
    Then known Context "c1" contains "table" "t1" with permissions "read,create,update"

  @api2 @contexts @contexts-update
  Scenario: Attempt to list a table of an owned context twice
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
    When user "participant1-v2" updates the nodes of the Context "c1" with a JSON "list" of
      | alias | type  | permissions         |
      | t1    | table | read                |
      | t1    | table | read                |
    Then the reported status is "400"
    When user "participant1-v2" fetches Context "c1"
    Then known Context "c1" contains "table" "t1" with permissions "read,create,update"

  @api2 @contexts @contexts-update
  Scenario: Remove all tables from an owned context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | t2    | table | read                |
    When user "participant1-v2" updates the nodes of the Context "c1" with a JSON "list" of
      | alias | type  | permissions         |
    Then the reported status is "200"
    When user "participant1-v2" fetches Context "c1"
    Then known Context "c1" contains no nodes

  @api2 @contexts @contexts-ownership
  Scenario: Transfer an owned context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | t2    | table | read                |
    When user "participant1-v2" transfers the Context "c1" to "participant2-v2"
    Then the reported status is "200"
    When user "participant1-v2" attempts to fetch Context "c1"
    Then the reported status is "404"
    When user "participant2-v2" fetches Context "c1"
    Then the fetched Context "c1" has following data:
      | field | value                        |
      | node  | table:t1:read,create,update  |
      | node  | table:t2:read                |

  @api2 @contexts @contexts-ownership
  Scenario: Transfer a shared context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | t2    | table | read                |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    When user "participant2-v2" transfers the Context "c1" to "participant3-v2"
    Then the reported status is "403"
    When user "participant1-v2" fetches Context "c1"
    Then the fetched Context "c1" has following data:
      | field | value                        |
      | node  | table:t1:read,create,update  |
      | node  | table:t2:read                |
    When user "participant2-v2" fetches Context "c1"
    Then the reported status is "200"
    When user "participant3-v2" attempts to fetch Context "c1"
    Then the reported status is "404"

  @api2 @contexts @contexts-ownership
  Scenario: Transfer a shared context as a sharee with manage permission
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | t2    | table | read                |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2" with permissions "read,create,update,delete,manage"
    When user "participant2-v2" transfers the Context "c1" to "participant3-v2"
    Then the reported status is "403" 
    
  @api2 @contexts @contexts-ownership
  Scenario: Transfer an inaccessible context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And table "Table 2 via api v2" with emoji "📸" exists for user "participant1-v2" as "t2" via v2
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions         |
      | t1    | table | read,create,update  |
      | t2    | table | read                |
    When user "participant2-v2" transfers the Context "c1" to "participant3-v2"
    Then the reported status is "404"
    When user "participant1-v2" fetches Context "c1"
    Then the fetched Context "c1" has following data:
      | field | value                        |
      | node  | table:t1:read,create,update  |
      | node  | table:t2:read                |
    When user "participant2-v2" attempts to fetch Context "c1"
    Then the reported status is "404"
    When user "participant3-v2" attempts to fetch Context "c1"
    Then the reported status is "404"


  @api1 @rows
  Scenario: Create and modify usergroup row via v1
    Given table "Usergroup row check" with emoji "👋" exists for user "participant1-v2" as "base1" via v2
    Then column "one" exists with following properties
      | type          | usergroup               |
      | mandatory     | 0                       |
      | description   | New description         |
      | usergroupMultipleItems  | true          |
      | usergroupSelectUsers    | true          |
      | usergroupSelectGroups   | true          |
      | usergroupSelectTeams    | false         |
    Then row exists with following values
      | one           | [{"id":"admin","type":0}] |
    Then set following values for last created row
      | one           | [{"id":"admin","type":1}] |
    Then user deletes last created row
    Then user "participant1-v2" deletes table with keyword "Usergroup row check"

  @api2 @rows
  Scenario: Create rows via v2 and check them
    Given table "Rows check" with emoji "👨🏻‍💻" exists for user "participant1-v2" as "base1" via v2
    And column "one" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "two" exists with following properties
      | type          | number                  |
      | mandatory     | 1                       |
      | numberDefault | 10                      |
      | description   | This is a description!  |
    And column "three" exists with following properties
      | type          | selection               |
      | subtype       | check                   |
      | mandatory     | 1                       |
      | description   | This is a description!  |
    And column "four" exists with following properties
      | type          | datetime                |
      | subtype       | date                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "five" exists with following properties
      | type          | usergroup               |
      | mandatory     | 0                       |
      | description   | This is a description!  |
      | usergroupMultipleItems  | true          |
      | usergroupSelectUsers    | true          |
      | usergroupSelectGroups   | false         |
      | usergroupSelectTeams    | false         |
    When row exists using v2 with following values
      | one           | AHA                     |
      | two           | 161                     |
      | three         | true                    |
      | four          | 2023-12-24              |
      | five          | [{"id": "admin", "type": 0}] |
    Then the reported status is 200

  @api2 @rows
  Scenario: Read rows via v2 in the object shape
    Given table "Object shape" with emoji "🧩" exists for user "participant1-v2" as "base1" via v2
    And column "one" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
    And column "two" exists with following properties
      | type          | number                  |
      | mandatory     | 0                       |
    And column "four" exists with following properties
      | type          | datetime                |
      | subtype       | date                    |
      | mandatory     | 0                       |
    When row exists using v2 with following values
      | one           | AHA                     |
      | four          | 2023-12-24              |
    And the rows of the table are listed using v2 in the object shape
    Then the object of the last created row has following values
      | one           | "AHA"                   |
      | two           | null                    |
      | four          | "2023-12-24"            |

  @api2 @rows
  Scenario: Read rows of a table and a view via v2 in the object shape
    Given table "Object targets" with emoji "🎯" exists for user "participant1-v2" as "object-targets" via v2
    And column "label" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
    And using table "object-targets"
    And user "participant1-v2" creates row "target" with following values:
      | label         | Target                  |
    And table "Object shape" with emoji "🧩" exists for user "participant1-v2" as "object-shape" via v2
    And column "name" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
    And column "meeting" exists with following properties
      | type          | datetime                |
      | mandatory     | 0                       |
    And column "starts" exists with following properties
      | type          | datetime                |
      | subtype       | time                    |
      | mandatory     | 0                       |
    And column "website" exists with following properties
      | type          | text                    |
      | subtype       | link                    |
      | textAllowedPattern | url                |
      | mandatory     | 0                       |
    And relation column "project" exists on table "object-shape" pointing to table "object-targets" using label column "label"
    And using table "object-shape"
    And user "participant1-v2" creates row "first" relating "project" to row "target" with following values:
      | name          | AHA                     |
      | meeting       | 2026-10-16 14:30        |
      | starts        | 09:30                   |
      | website       | {"title":"Nextcloud","subline":"URL","providerId":"url","value":"https://nextcloud.com"} |
    And user "participant1-v2" creates row "second" with following values:
      | name          | Empty                   |
    When user "participant1-v2" lists the rows of table "object-shape" using v2 in the object shape
    Then the listed objects have exactly the properties "name,meeting,starts,website,project"
    And the listed object of row "first" has following values
      | name          | "AHA"                   |
      | meeting       | "2026-10-16T14:30:00+00:00" |
      | starts        | "09:30"                 |
      | website       | {"title":"Nextcloud","url":"https://nextcloud.com","providerId":"url"} |
    And the listed object of row "first" has the row id of row "target" as "project"
    And the listed object of row "second" has following values
      | name          | "Empty"                 |
      | meeting       | null                    |
      | starts        | null                    |
      | website       | null                    |
      | project       | null                    |
    When user "participant1-v2" create view "Object view" with emoji "👁" for "object-shape" as "object-view"
    And user "participant1-v2" sets columnSettings "name,project" to view "object-view"
    And user "participant1-v2" lists the rows of view "object-view" using v2 in the object shape
    Then the listed objects have exactly the properties "name,project"
    And the listed object of row "first" has following values
      | name          | "AHA"                   |
    And the listed object of row "first" has the row id of row "target" as "project"
    When user "participant1-v2" gets row "first" of table "object-shape" using v2 in the object shape
    Then the reported status is 200
    And the listed objects have exactly the properties "name,meeting,starts,website,project"
    And the listed object of row "first" has following values
      | name          | "AHA"                   |
      | meeting       | "2026-10-16T14:30:00+00:00" |
    And the listed object of row "first" has the row id of row "target" as "project"
    When user "participant1-v2" gets row "first" of view "object-view" using v2 in the object shape
    Then the reported status is 200
    And the listed objects have exactly the properties "name,project"
    # the properties follow the column order of the table, then its other columns as created
    When user "participant1-v2" sets columnSettings "project,website" to table "object-shape"
    And user "participant1-v2" lists the rows of table "object-shape" using v2 in the object shape
    Then the listed objects have exactly the properties "project,website,name,meeting,starts"
    When user "participant1-v2" gets row "first" of table "object-shape" using v2 in the object shape
    Then the listed objects have exactly the properties "project,website,name,meeting,starts"
    # and in a view the column order of the view
    When user "participant1-v2" sets columnSettings "project,meeting,name" to view "object-view"
    And user "participant1-v2" lists the rows of view "object-view" using v2 in the object shape
    Then the listed objects have exactly the properties "project,meeting,name"
    When user "participant1-v2" gets row "first" of view "object-view" using v2 in the object shape
    Then the listed objects have exactly the properties "project,meeting,name"
    When user "participant1-v2" gets row "target" of table "object-shape" using v2 in the object shape
    Then the reported status is 404
    # only a row id is a row identifier: a uuid in the path matches no route
    When user "participant1-v2" gets row "first" of table "object-shape" by its uuid using v2
    Then the reported status is 404
    When user "participant1-v2" updates row "first" of table "object-shape" by its uuid using v2 with following values
      | name          | Changed                 |
    Then the reported status is 404
    When user "participant1-v2" deletes row "first" of table "object-shape" by its uuid using v2
    Then the reported status is 404
    When user "participant1-v2" deletes row "second" of view "object-view" by its uuid using v2
    Then the reported status is 404
    And the user "participant1-v2" fetches table "object-shape", it has exactly these rows "first,second"
    When user "participant1-v2" gets row "first" of table "object-shape" using v2 in the object shape
    Then the reported status is 200
    And the listed object of row "first" has following values
      | name          | "AHA"                   |

  @api2 @rows
  Scenario: Write a relation via v2 in the object shape by row id or label, never by uuid
    Given table "Object write targets" with emoji "🎯" exists for user "participant1-v2" as "write-targets" via v2
    And column "label" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
    And using table "write-targets"
    And user "participant1-v2" creates row "alpha" with following values:
      | label         | Alpha                   |
    And user "participant1-v2" creates row "beta" with following values:
      | label         | Beta                    |
    And table "Object write" with emoji "🧩" exists for user "participant1-v2" as "object-write" via v2
    And column "title" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
    And relation column "target" exists on table "object-write" pointing to table "write-targets" using label column "label"
    And using table "object-write"
    And user "participant1-v2" creates row "source" relating "target" to row "alpha" with following values:
      | title         | Source                  |
    When user "participant1-v2" sets "target" of row "source" of table "object-write" to the id of row "beta" using v2 in the object shape
    Then the reported status is 200
    And the listed object of row "source" has the row id of row "beta" as "target"
    When user "participant1-v2" updates row "source" of table "object-write" using v2 in the object shape with following values
      | target        | "Alpha"                 |
    Then the reported status is 200
    And the listed object of row "source" has the row id of row "alpha" as "target"
    When user "participant1-v2" sets "target" of row "source" of table "object-write" to the uuid of row "beta" using v2 in the object shape
    Then the write is refused with an error for exactly "target"
    When user "participant1-v2" updates row "source" of table "object-write" using v2 in the object shape with following values
      | target        | "Gamma"                 |
    Then the write is refused with an error for exactly "target"
    When user "participant1-v2" gets row "source" of table "object-write" using v2 in the object shape
    Then the listed object of row "source" has the row id of row "alpha" as "target"

  @api2 @rows
  Scenario: Read and write rows via v2 in the object shape as XML
    Given table "Object targets" with emoji "🎯" exists for user "participant1-v2" as "xml-targets" via v2
    And column "label" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
    And using table "xml-targets"
    And user "participant1-v2" creates row "xml-target" with following values:
      | label         | Target                  |
    And table "Object XML" with emoji "🧩" exists for user "participant1-v2" as "xml-shape" via v2
    And column "name" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
    And column "amount" exists with following properties
      | type          | number                  |
      | mandatory     | 0                       |
    And column "done" exists with following properties
      | type          | selection               |
      | subtype       | check                   |
      | mandatory     | 0                       |
    And column "website" exists with following properties
      | type          | text                    |
      | subtype       | link                    |
      | textAllowedPattern | url                |
      | mandatory     | 0                       |
    And relation column "project" exists on table "xml-shape" pointing to table "xml-targets" using label column "label"
    And using table "xml-shape"
    And user "participant1-v2" creates row "xml-first" relating "project" to row "xml-target" with following values:
      | name          | AHA                     |
      | done          | true                    |
      | website       | {"title":"Nextcloud","subline":"URL","providerId":"url","value":"https://nextcloud.com"} |
    When user "participant1-v2" gets row "xml-first" of table "xml-shape" using v2 in the object shape as XML
    Then the XML object is row "xml-first" with following values
      | name          | AHA                     |
      | amount        | nil                     |
      | done          | true                    |
      | website       | <title>Nextcloud</title><url>https://nextcloud.com</url><providerId>url</providerId> |
    And the XML object of row "xml-first" has the row id of row "xml-target" as "project"
    When user "participant1-v2" creates a row in table "xml-shape" using v2 in the object shape as XML with
      | missing       | "x"                     |
      | 1st           | "x"                     |
    Then the XML validation error has following errors
      | missing       | There is no column with this technical name. |
      | 1st           | There is no column with this technical name. |

  @api2 @rows
  Scenario: Try to create rows via v2 with permissions
    Given table "Rows check" with emoji "👨🏻‍💻" exists for user "participant1-v2" as "base1" via v2
    And column "one" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "two" exists with following properties
      | type          | number                  |
      | mandatory     | 1                       |
      | numberDefault | 10                      |
      | description   | This is a description!  |
    And column "three" exists with following properties
      | type          | selection               |
      | subtype       | check                   |
      | mandatory     | 1                       |
      | description   | This is a description!  |
    And column "four" exists with following properties
      | type          | datetime                |
      | subtype       | date                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "five" exists with following properties
      | type          | usergroup               |
      | mandatory     | 1                       |
      | description   | This is a description!  |
      | usergroupMultipleItems  | true          |
      | usergroupSelectUsers    | true          |
      | usergroupSelectGroups   | false         |
      | usergroupSelectTeams    | false         |
    And user "participant1-v2" shares table with user "participant2-v2"
    And user "participant2-v2" has the following permissions
      | read    | 1 |
      | create  | 1 |
      | update  | 1 |
      | delete  | 0 |
      | manage  | 0 |
    When user "participant2-v2" tries to create a row using v2 with following values
      | one           | AHA                     |
      | two           | 161                     |
      | three         | true                    |
      | four          | 2023-12-24              |
      | five          | [{"id": "admin", "type": 0}] |
    Then the reported status is 200

  @api2 @rows
  Scenario: Try to create rows via v2 without permissions
    Given table "Rows check" with emoji "👨🏻‍💻" exists for user "participant1-v2" as "base1" via v2
    And column "one" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "two" exists with following properties
      | type          | number                  |
      | mandatory     | 1                       |
      | numberDefault | 10                      |
      | description   | This is a description!  |
    And column "three" exists with following properties
      | type          | selection               |
      | subtype       | check                   |
      | mandatory     | 1                       |
      | description   | This is a description!  |
    And column "four" exists with following properties
      | type          | datetime                |
      | subtype       | date                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "five" exists with following properties
      | type          | usergroup               |
      | mandatory     | 1                       |
      | description   | This is a description!  |
      | usergroupMultipleItems  | true          |
      | usergroupSelectUsers    | true          |
      | usergroupSelectGroups   | false         |
      | usergroupSelectTeams    | false         |
    And user "participant1-v2" shares table with user "participant2-v2"
    And user "participant1-v2" sets permission "create" to 0
    And user "participant2-v2" has the following permissions
      | read    | 1 |
      | create  | 0 |
      | update  | 1 |
      | delete  | 0 |
      | manage  | 0 |
    When user "participant2-v2" tries to create a row using v2 with following values
      | one           | AHA                     |
      | two           | 161                     |
      | three         | true                    |
      | four          | 2023-12-24              |
      | five          | [{"id": "admin", "type": 0}] |
    Then the reported status is 403

  @api2 @rows
  Scenario: Try to create rows via v2 without access
    Given table "Rows check" with emoji "👨🏻‍💻" exists for user "participant1-v2" as "base3" via v2
    And column "one" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "two" exists with following properties
      | type          | number                  |
      | mandatory     | 1                       |
      | numberDefault | 10                      |
      | description   | This is a description!  |
    And column "three" exists with following properties
      | type          | selection               |
      | subtype       | check                   |
      | mandatory     | 1                       |
      | description   | This is a description!  |
    And column "four" exists with following properties
      | type          | datetime                |
      | subtype       | date                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "five" exists with following properties
      | type          | usergroup               |
      | mandatory     | 1                       |
      | description   | This is a description!  |
      | usergroupMultipleItems  | true          |
      | usergroupSelectUsers    | true          |
      | usergroupSelectGroups   | false         |
      | usergroupSelectTeams    | false         |
    When user "participant2-v2" tries to create a row using v2 with following values
      | one           | AHA                     |
      | two           | 161                     |
      | three         | true                    |
      | four          | 2023-12-24              |
      | five          | [{"id": "admin", "type": 0}] |
    Then the reported status is 404

  @api2 @rows @views
  Scenario: Create rows on a view via v2
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "one" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "two" exists with following properties
      | type          | number                  |
      | mandatory     | 1                       |
      | numberDefault | 10                      |
      | description   | This is a description!  |
    And column "three" exists with following properties
      | type          | selection               |
      | subtype       | check                   |
      | mandatory     | 1                       |
      | description   | This is a description!  |
    And column "four" exists with following properties
      | type          | datetime                |
      | subtype       | date                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "five" exists with following properties
      | type          | usergroup               |
      | mandatory     | 1                       |
      | description   | This is a description!  |
      | usergroupMultipleItems  | true          |
      | usergroupSelectUsers    | true          |
      | usergroupSelectGroups   | false         |
      | usergroupSelectTeams    | false         |
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "one,two,three,four,five" to view "v1"
    When user "participant1-v2" tries to create a row using v2 on "view" "v1" with following values
      | one           | AHA                     |
      | two           | 161                     |
      | three         | true                    |
      | four          | 2023-12-24              |
      | five          | [{"id": "admin", "type": 0}] |
    Then the reported status is 200
    And the inserted row has the following values
      | one           | AHA                     |
      | two           | 161                     |
      | three         | true                    |
      | four          | 2023-12-24              |
      | five          | [{"id": "admin", "type": 0}] |

  @api2 @rows @views
  Scenario: Create rows on a view via v2 with permissions
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "one" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "two" exists with following properties
      | type          | number                  |
      | mandatory     | 1                       |
      | numberDefault | 10                      |
      | description   | This is a description!  |
    And column "three" exists with following properties
      | type          | selection               |
      | subtype       | check                   |
      | mandatory     | 1                       |
      | description   | This is a description!  |
    And column "four" exists with following properties
      | type          | datetime                |
      | subtype       | date                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "five" exists with following properties
      | type          | usergroup               |
      | mandatory     | 1                       |
      | description   | This is a description!  |
      | usergroupMultipleItems  | true          |
      | usergroupSelectUsers    | true          |
      | usergroupSelectGroups   | false         |
      | usergroupSelectTeams    | false         |
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "one,two,three,four,five" to view "v1"
    And user "participant1-v2" shares view "v1" with "participant2-v2"
    When user "participant2-v2" tries to create a row using v2 on "view" "v1" with following values
      | one           | AHA                     |
      | two           | 161                     |
      | three         | true                    |
      | four          | 2023-12-24              |
      | five          | [{"id": "admin", "type": 0}] |
    Then the reported status is 200
    And the inserted row has the following values
      | one           | AHA                     |
      | two           | 161                     |
      | three         | true                    |
      | four          | 2023-12-24              |
      | five          | [{"id": "admin", "type": 0}] |

  @api2 @rows @views
  Scenario: Create rows on a view via v2 without permissions
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "one" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "two" exists with following properties
      | type          | number                  |
      | mandatory     | 1                       |
      | numberDefault | 10                      |
      | description   | This is a description!  |
    And column "three" exists with following properties
      | type          | selection               |
      | subtype       | check                   |
      | mandatory     | 1                       |
      | description   | This is a description!  |
    And column "four" exists with following properties
      | type          | datetime                |
      | subtype       | date                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "five" exists with following properties
      | type          | usergroup               |
      | mandatory     | 1                       |
      | description   | This is a description!  |
      | usergroupMultipleItems  | true          |
      | usergroupSelectUsers    | true          |
      | usergroupSelectGroups   | false         |
      | usergroupSelectTeams    | false         |
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "one,two,three,four,five" to view "v1"
    And user "participant1-v2" shares view "v1" with "participant2-v2"
    And user "participant1-v2" sets permission "create" to 0
    When user "participant2-v2" tries to create a row using v2 on "view" "v1" with following values
      | one           | AHA                     |
      | two           | 161                     |
      | three         | true                    |
      | four          | 2023-12-24              |
      | five          | [{"id": "admin", "type": 0}] |
    Then the reported status is 403

  @api2 @sharing @tables
  Scenario: Create a shared table and check its permissions
  Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
  And user "participant1-v2" shares table with user "participant2-v2"
  And user "participant1-v2" shares table with user "participant3-v2"
  Then user "participant3-v2" has the following permissions
	  | read    | 1 |
	  | create  | 1 |
	  | update  | 1 |
	  | delete  | 0 |
	  | manage  | 0 |
  # Current share-Id is set to the share towards participant3-v2!
  When user "participant3-v2" attempts to check the share permissions
  Then the reported status is 200
  When user "participant2-v2" attempts to check the share permissions
  Then the reported status is 404
  When user "participant4-v2" attempts to check the share permissions
  Then the reported status is 404
  # test against the share overview
  When user "participant1-v2" attempts to fetch all shares of table t1
  Then the reported status is 200
  When user "participant2-v2" attempts to fetch all shares of table t1
  Then the reported status is 403
  When user "participant4-v2" attempts to fetch all shares of table t1
  Then the reported status is 404

  @api2 @sharing @views
  Scenario: Create a shared view and check its permissions
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" shares view "v1" with "participant2-v2"
    And user "participant1-v2" shares view "v1" with "participant3-v2"
    # Current share-Id is set to the share towards participant3-v2!
    When user "participant2-v2" attempts to check the share permissions
    Then the reported status is 404
    When user "participant3-v2" attempts to check the share permissions
    Then the reported status is 200
    When user "participant4-v2" attempts to check the share permissions
    Then the reported status is 404
    # test against the share overview
    When user "participant1-v2" attempts to fetch all shares of view v1
    Then the reported status is 200
    When user "participant2-v2" attempts to fetch all shares of view v1
    Then the reported status is 403
    When user "participant4-v2" attempts to fetch all shares of view v1
    Then the reported status is 404

  @api2 @sharing @views @rows
  Scenario: A read-only recipient of a filtered view never receives the excluded rows
    Given table "Filtered table" with emoji "🔒" exists for user "participant1-v2" as "t1" via v2
    And column "team" exists with following properties
      | type          | text                   |
      | subtype       | line                   |
      | mandatory     | 0                      |
      | description   | Team owning the row    |
    And using table "t1"
    And user "participant1-v2" creates row "r-red" with following values:
      | team | red |
    And user "participant1-v2" creates row "r-blue" with following values:
      | team | blue |
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "team" to view "v1"
    And user "participant1-v2" sets filter to view "v1"
      | column | operator | value |
      | team   | is-equal | red   |
    And user "participant1-v2" shares view "v1" with "participant2-v2"
    And user "participant1-v2" sets permission "create" to "false"
    And user "participant1-v2" sets permission "update" to "false"
    # The owner keeps the whole table, the recipient only ever sees the filtered subset
    Then the user "participant1-v2" fetches table "t1", it has exactly these rows "r-red,r-blue"
    And the user "participant2-v2" fetches view "v1", it has exactly these rows "r-red"
    # Resolving the view link enhances the view and reads its rows in one request,
    # which is where the excluded rows used to leak
    And the user "participant2-v2" resolves a reference to view "v1", it has exactly these rows "r-red"

  @api2 @rows @views
  Scenario: Create rows on a view via v2 without access
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "one" exists with following properties
      | type          | text                    |
      | subtype       | line                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "two" exists with following properties
      | type          | number                  |
      | mandatory     | 1                       |
      | numberDefault | 10                      |
      | description   | This is a description!  |
    And column "three" exists with following properties
      | type          | selection               |
      | subtype       | check                   |
      | mandatory     | 1                       |
      | description   | This is a description!  |
    And column "four" exists with following properties
      | type          | datetime                |
      | subtype       | date                    |
      | mandatory     | 0                       |
      | description   | This is a description!  |
    And column "five" exists with following properties
      | type          | usergroup               |
      | mandatory     | 1                       |
      | description   | This is a description!  |
      | usergroupMultipleItems  | true          |
      | usergroupSelectUsers    | true          |
      | usergroupSelectGroups   | false         |
      | usergroupSelectTeams    | false         |
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "one,two,three,four,five" to view "v1"
    When user "participant2-v2" tries to create a row using v2 on "view" "v1" with following values
      | one           | AHA                     |
      | two           | 161                     |
      | three         | true                    |
      | four          | 2023-12-24              |
      | five          | [{"id": "admin", "type": 0}] |
    Then the reported status is 404

  @api2 @contexts @contexts-content
  Scenario: Execute CRUD permissions on a table available through a context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions               |
      | t1    | table | read,create,update,delete |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    And using table "t1"
    And user "participant1-v2" creates row "r-updatable" with following values:
      | statement     | testing update |
    And user "participant1-v2" creates row "r-deletable" with following values:
      | statement     | testing delete |
    When user "participant2-v2" creates row "r-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "200"
    When user "participant2-v2" updates row "r-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "200"
    When user "participant2-v2" deletes row "r-deletable"
    Then the reported status is "200"
    And the user "participant1-v2" fetches table "t1", it has exactly these rows "r-updatable,r-inserted"
    And the column "statement" of row "r-updatable" has the value "update accomplished"

  @api2 @contexts @contexts-content
  Scenario: Execute CRU permissions on a table available through a context, ensure D is not possible
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions               |
      | t1    | table | read,create,update        |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    And using table "t1"
    And user "participant1-v2" creates row "r-updatable" with following values:
      | statement     | testing update |
    And user "participant1-v2" creates row "r-not-deletable" with following values:
      | statement     | testing delete |
    When user "participant2-v2" creates row "r-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "200"
    When user "participant2-v2" updates row "r-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "200"
    When user "participant2-v2" deletes row "r-not-deletable"
    Then the reported status is "403"
    And the user "participant1-v2" fetches table "t1", it has exactly these rows "r-updatable,r-inserted,r-not-deletable"
    And the column "statement" of row "r-updatable" has the value "update accomplished"

  @api2 @contexts @contexts-content
  Scenario: Execute CRD permissions on a table available through a context, ensure U is not possible
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions               |
      | t1    | table | read,create,delete        |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    And using table "t1"
    And user "participant1-v2" creates row "r-not-updatable" with following values:
      | statement     | testing not updated |
    And user "participant1-v2" creates row "r-deletable" with following values:
      | statement     | testing delete |
    When user "participant2-v2" creates row "r-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "200"
    When user "participant2-v2" updates row "r-not-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "403"
    When user "participant2-v2" deletes row "r-deletable"
    Then the reported status is "200"
    And the user "participant1-v2" fetches table "t1", it has exactly these rows "r-not-updatable,r-inserted"
    And the column "statement" of row "r-not-updatable" has the value "testing not updated"

  @api2 @contexts @contexts-content
  Scenario: Execute RUD permissions on a table available through a context, ensure C is not possible
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions               |
      | t1    | table | read,update,delete        |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    And using table "t1"
    And user "participant1-v2" creates row "r-updatable" with following values:
      | statement     | testing update |
    And user "participant1-v2" creates row "r-deletable" with following values:
      | statement     | testing delete |
    When user "participant2-v2" creates row "r-not-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "403"
    When user "participant2-v2" updates row "r-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "200"
    When user "participant2-v2" deletes row "r-deletable"
    Then the reported status is "200"
    And the user "participant1-v2" fetches table "t1", it has exactly these rows "r-updatable"
    And the column "statement" of row "r-updatable" has the value "update accomplished"

  @api2 @contexts @contexts-content
  Scenario: Execute CR permissions on a table available through a context, ensure UD is not possible
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions        |
      | t1    | table | read,create        |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    And using table "t1"
    And user "participant1-v2" creates row "r-not-updatable" with following values:
      | statement     | testing not updated |
    And user "participant1-v2" creates row "r-not-deletable" with following values:
      | statement     | testing delete |
    When user "participant2-v2" creates row "r-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "200"
    When user "participant2-v2" updates row "r-not-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "403"
    When user "participant2-v2" deletes row "r-not-deletable"
    Then the reported status is "403"
    And the user "participant1-v2" fetches table "t1", it has exactly these rows "r-not-updatable,r-inserted,r-not-deletable"
    And the column "statement" of row "r-not-updatable" has the value "testing not updated"

  @api2 @contexts @contexts-content
  Scenario: Execute R permissions on a table available through a context, ensure CUD is not possible
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions |
      | t1    | table | read        |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    And using table "t1"
    And user "participant1-v2" creates row "r-not-updatable" with following values:
      | statement     | testing not updated |
    And user "participant1-v2" creates row "r-not-deletable" with following values:
      | statement     | testing delete |
    When user "participant2-v2" creates row "r-not-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "403"
    When user "participant2-v2" updates row "r-not-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "403"
    When user "participant2-v2" deletes row "r-not-deletable"
    Then the reported status is "403"
    And the user "participant1-v2" fetches table "t1", it has exactly these rows "r-not-updatable,r-not-deletable"
    And the column "statement" of row "r-not-updatable" has the value "testing not updated"

  @api2 @contexts @contexts-content
  Scenario: Execute CRUD permissions on a table available through a context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "statement" to view "v1"
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions              |
      | v1    | view | read,create,update,delete |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    And using view "v1"
    And user "participant1-v2" creates row "r-updatable" with following values:
      | statement     | testing update |
    And user "participant1-v2" creates row "r-deletable" with following values:
      | statement     | testing delete |
    When user "participant2-v2" creates row "r-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "200"
    When user "participant2-v2" updates row "r-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "200"
    When user "participant2-v2" deletes row "r-deletable"
    Then the reported status is "200"
    And the user "participant1-v2" fetches view "v1", it has exactly these rows "r-updatable,r-inserted"
    And the column "statement" of row "r-updatable" has the value "update accomplished"

  @api2 @contexts @contexts-content
  Scenario: Execute CRU permissions on a table available through a context, ensure D is not possible
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "statement" to view "v1"
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type | permissions               |
      | v1    | view | read,create,update        |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    And using view "v1"
    And user "participant1-v2" creates row "r-updatable" with following values:
      | statement     | testing update |
    And user "participant1-v2" creates row "r-not-deletable" with following values:
      | statement     | testing delete |
    When user "participant2-v2" creates row "r-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "200"
    When user "participant2-v2" updates row "r-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "200"
    When user "participant2-v2" deletes row "r-not-deletable"
    Then the reported status is "403"
    And the user "participant1-v2" fetches view "v1", it has exactly these rows "r-updatable,r-inserted,r-not-deletable"
    And the column "statement" of row "r-updatable" has the value "update accomplished"

  @api2 @contexts @contexts-content
  Scenario: Execute CRD permissions on a table available through a context, ensure U is not possible
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "statement" to view "v1"
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type | permissions               |
      | v1    | view | read,create,delete        |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    And using view "v1"
    And user "participant1-v2" creates row "r-not-updatable" with following values:
      | statement     | testing not updated |
    And user "participant1-v2" creates row "r-deletable" with following values:
      | statement     | testing delete |
    When user "participant2-v2" creates row "r-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "200"
    When user "participant2-v2" updates row "r-not-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "403"
    When user "participant2-v2" deletes row "r-deletable"
    Then the reported status is "200"
    And the user "participant1-v2" fetches view "v1", it has exactly these rows "r-not-updatable,r-inserted"
    And the column "statement" of row "r-not-updatable" has the value "testing not updated"

  @api2 @contexts @contexts-content
  Scenario: Execute RUD permissions on a table available through a context, ensure C is not possible
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "statement" to view "v1"
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type | permissions               |
      | v1    | view | read,update,delete        |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    And using view "v1"
    And user "participant1-v2" creates row "r-updatable" with following values:
      | statement     | testing update |
    And user "participant1-v2" creates row "r-deletable" with following values:
      | statement     | testing delete |
    When user "participant2-v2" creates row "r-not-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "403"
    When user "participant2-v2" updates row "r-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "200"
    When user "participant2-v2" deletes row "r-deletable"
    Then the reported status is "200"
    And the user "participant1-v2" fetches view "v1", it has exactly these rows "r-updatable"
    And the column "statement" of row "r-updatable" has the value "update accomplished"

  @api2 @contexts @contexts-content
  Scenario: Execute CR permissions on a table available through a context, ensure UD is not possible
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "statement" to view "v1"
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type | permissions        |
      | v1    | view | read,create        |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    And using view "v1"
    And user "participant1-v2" creates row "r-not-updatable" with following values:
      | statement     | testing not updated |
    And user "participant1-v2" creates row "r-not-deletable" with following values:
      | statement     | testing delete |
    When user "participant2-v2" creates row "r-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "200"
    When user "participant2-v2" updates row "r-not-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "403"
    When user "participant2-v2" deletes row "r-not-deletable"
    Then the reported status is "403"
    And the user "participant1-v2" fetches view "v1", it has exactly these rows "r-not-updatable,r-inserted,r-not-deletable"
    And the column "statement" of row "r-not-updatable" has the value "testing not updated"

  @api2 @contexts @contexts-content
  Scenario: Execute R permissions on a table available through a context, ensure CUD is not possible
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "statement" to view "v1"
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type | permissions |
      | v1    | view | read        |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    And using view "v1"
    And user "participant1-v2" creates row "r-not-updatable" with following values:
      | statement     | testing not updated |
    And user "participant1-v2" creates row "r-not-deletable" with following values:
      | statement     | testing delete |
    When user "participant2-v2" creates row "r-not-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "403"
    When user "participant2-v2" updates row "r-not-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "403"
    When user "participant2-v2" deletes row "r-not-deletable"
    Then the reported status is "403"
    And the user "participant1-v2" fetches view "v1", it has exactly these rows "r-not-updatable,r-not-deletable"
    And the column "statement" of row "r-not-updatable" has the value "testing not updated"

  @api2 @contexts @contexts-content
  Scenario: Ensure elements cannot be modified in an unavailable table or view, otherwise shared through a context
    Given table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And user "participant1-v2" create view "v1" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "statement" to view "v1"
    And user "participant1-v2" creates the Context "c1" with name "Enchanting Guitar" with icon "tennis" and description "Lorem ipsum dolor etc pp" and nodes:
      | alias | type  | permissions               |
      | t1    | table | read,create,update,delete |
      | v1    | view  | read,create,update,delete |
    And user "participant1-v2" shares the Context "c1" to "user" "participant2-v2"
    And using table "t1"
    And user "participant1-v2" creates row "r-not-updatable" with following values:
      | statement     | testing not updated |
    And user "participant1-v2" creates row "r-not-deletable" with following values:
      | statement     | testing delete |
    When user "participant3-v2" creates row "r-not-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "404"
    When user "participant3-v2" updates row "r-not-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "404"
    When user "participant3-v2" deletes row "r-not-deletable"
    Then the reported status is "404"
    And the user "participant1-v2" fetches table "t1", it has exactly these rows "r-not-updatable,r-not-deletable"
    And the column "statement" of row "r-not-updatable" has the value "testing not updated"
    And using view "v1"
    When user "participant3-v2" creates row "r-not-inserted" with following values:
      | statement     | testing insert |
    Then the reported status is "404"
    When user "participant3-v2" updates row "r-not-updatable" with following values:
      | statement     | update accomplished |
    Then the reported status is "404"
    When user "participant3-v2" deletes row "r-not-deletable"
    Then the reported status is "404"
    And the user "participant1-v2" fetches table "t1", it has exactly these rows "r-not-updatable,r-not-deletable"
    And the column "statement" of row "r-not-updatable" has the value "testing not updated"

  @views
  Scenario: have a view with a sort order
    Given as user "participant1-v2"
    And table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And column "weight" exists with following properties
      | type          | number                  |
      | mandatory     | 1                       |
      | description   | Importance of statement |
    And column "code" exists with following properties
      | type          | text                   |
      | subtype       | line                   |
      | mandatory     | 1                      |
      | description   | Shorthand of Statement |
    And user "participant1-v2" create view "Important Statements" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "statement,weight,code" to view "v1"
    And following sort order is applied to view "v1":
      | weight | DESC |
    And using "view" "v1"
    And user "participant1-v2" creates row "r1" with following values:
      | statement | Be yourself; everyone else is already taken. |
      | weight    | 75                                           |
      | code      | wil01                                        |
    And user "participant1-v2" creates row "r2" with following values:
      | statement | A room without books is like a body without a soul. |
      | weight    | 67                                                  |
      | code      | cic01                                               |
    And user "participant1-v2" creates row "r3" with following values:
      | statement | To live is the rarest thing in the world. Most people exist, that is all. |
      | weight    | 92                                                                        |
      | code      | wil02                                                                     |
    Then "view" "v1" has exactly these rows "r3,r1,r2" in exactly this order

  @views
  Scenario: have a view with a sort order from a meta column
    Given as user "participant1-v2"
    And table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And column "weight" exists with following properties
      | type          | number                  |
      | mandatory     | 1                       |
      | description   | Importance of statement |
    And column "code" exists with following properties
      | type          | text                   |
      | subtype       | line                   |
      | mandatory     | 1                      |
      | description   | Shorthand of Statement |
    And user "participant1-v2" create view "Important Statements" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "statement,weight,code" to view "v1"
    And following sort order is applied to view "v1":
      | meta-id | DESC |
    And using "view" "v1"
    And user "participant1-v2" creates row "r1" with following values:
      | statement | Be yourself; everyone else is already taken. |
      | weight    | 75                                           |
      | code      | wil01                                        |
    And user "participant1-v2" creates row "r2" with following values:
      | statement | A room without books is like a body without a soul. |
      | weight    | 67                                                  |
      | code      | cic01                                               |
    And user "participant1-v2" creates row "r3" with following values:
      | statement | To live is the rarest thing in the world. Most people exist, that is all. |
      | weight    | 92                                                                        |
      | code      | wil02                                                                     |
    Then "view" "v1" has exactly these rows "r3,r2,r1" in exactly this order

  @views
  Scenario: have a view with a multiple sort orders
    Given as user "participant1-v2"
    And table "Table 1 via api v2" with emoji "👋" exists for user "participant1-v2" as "t1" via v2
    And column "statement" exists with following properties
      | type          | text                |
      | subtype       | line                |
      | mandatory     | 1                   |
      | description   | State your business |
    And column "weight" exists with following properties
      | type          | number                  |
      | mandatory     | 1                       |
      | description   | Importance of statement |
    And column "code" exists with following properties
      | type          | text                   |
      | subtype       | line                   |
      | mandatory     | 1                      |
      | description   | Shorthand of Statement |
    And user "participant1-v2" create view "Important Statements" with emoji "⚡️" for "t1" as "v1"
    And user "participant1-v2" sets columnSettings "statement,weight,code" to view "v1"
    And following sort order is applied to view "v1":
      | weight | DESC |
      | code   | ASC  |
    And using "view" "v1"
    And user "participant1-v2" creates row "r1" with following values:
      | statement | Be yourself; everyone else is already taken. |
      | weight    | 92                                           |
      | code      | wil01                                        |
    And user "participant1-v2" creates row "r2" with following values:
      | statement | A room without books is like a body without a soul. |
      | weight    | 67                                                  |
      | code      | cic01                                               |
    And user "participant1-v2" creates row "r3" with following values:
      | statement | To live is the rarest thing in the world. Most people exist, that is all. |
      | weight    | 92                                                                        |
      | code      | wil02                                                                     |
    Then "view" "v1" has exactly these rows "r1,r3,r2" in exactly this order

    @api2 @rows
    Scenario: Try to create row with with non-unique values should fail
      Given table "Table with unique column" with emoji "👨🏻‍💻" exists for user "participant1-v2" as "base1" via v2
      And column "one" exists with following properties
        | type          | text                   |
        | subtype       | line                   |
        | mandatory     | 1                      |
        | description   | This is a description! |
        | textUnique    | true                   |
      When user "participant1-v2" tries to create a row using v2 with following values
        | one           | AHA                     |
      Then the reported status is 200
      When user "participant1-v2" tries to create a row using v2 with following values
        | one           | AHA                     |
      Then the reported status is 400

    @api2 @rows
    Scenario: Try to edit row with with non-unique values should fail
      Given table "Table with unique column" with emoji "👨🏻‍💻" exists for user "participant1-v2" as "base1" via v2
      And column "one" exists with following properties
        | type          | text                   |
        | subtype       | line                   |
        | mandatory     | 1                      |
        | description   | This is a description! |
        | textUnique    | true                   |
      And using table "base1"
      When user "participant1-v2" creates row "row-1" with following values:
        | one | AHA |
      Then the reported status is 200
      When user "participant1-v2" creates row "row-2" with following values:
        | one | YES |
      Then the reported status is 200
      When user "participant1-v2" updates row "row-1" with following values:
        | one | YES |
      Then the reported status is "400"

  @api2 @column-order
  Scenario: Set default column order on a table
    Given table "TableCO" with emoji "📋" exists for user "participant1-v2" as "tco" via v2
    Then column from main type "text" for node type "table" and node name "tco" exists with name "colA" and following properties via v2
      | subtype | line  |
      | title   | Alpha |
    Then column from main type "text" for node type "table" and node name "tco" exists with name "colB" and following properties via v2
      | subtype | line |
      | title   | Beta |
    Then column from main type "text" for node type "table" and node name "tco" exists with name "colC" and following properties via v2
      | subtype | line  |
      | title   | Gamma |
    When user "participant1-v2" sets columnSettings "colC,colA,colB" to table "tco"
    Then table "tco" has columns in order "Gamma,Alpha,Beta" for user "participant1-v2" via v2

  @api2 @default-sort
  Scenario: Set default sort order on a table and verify rows are returned sorted
    Given as user "participant1-v2"
    And table "TableSort" with emoji "🔢" exists for user "participant1-v2" as "tsort" via v2
    And column "weight" exists with following properties
      | type        | number                  |
      | mandatory   | 1                       |
      | description | Weight of the entry     |
    And using table "tsort"
    And user "participant1-v2" creates row "rs1" with following values:
      | weight | 75 |
    And user "participant1-v2" creates row "rs2" with following values:
      | weight | 92 |
    And user "participant1-v2" creates row "rs3" with following values:
      | weight | 67 |
    When following sort order is applied to table "tsort":
      | weight | DESC |
    Then "table" "tsort" has exactly these rows "rs2,rs1,rs3" in exactly this order
