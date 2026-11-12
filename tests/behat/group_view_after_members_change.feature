@local @local_datacurso_heatmap @javascript
Feature: A group's view follows its members
  In order to read the figures of the students who are in my group now
  As a teacher who only sees my own group
  I need the group view to update itself after its members change

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category | groupmode |
      | Course 1 | C1        | 0        | 1         |
    And the following "activities" exist:
      | activity | name      | intro | course | idnumber |
      | page     | Lectura 1 | Intro | C1     | page1    |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Theo      | Teacher  | teacher1@example.com |
      | student1 | Ana       | Student  | student1@example.com |
      | student2 | Bruno     | Student  | student2@example.com |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | teacher1 | C1     | teacher |
      | student1 | C1     | student |
      | student2 | C1     | student |
    And the following "groups" exist:
      | name    | course | idnumber |
      | Group A | C1     | GA       |
    And the following "group members" exist:
      | user     | group |
      | teacher1 | GA    |
      | student1 | GA    |
    And the following config values are set as admin:
      | snapshotsenabled | 1 | local_datacurso_heatmap |
      | mincohortsize    | 1 | local_datacurso_heatmap |
    And the following heatmap daily activity exists:
      | user     | course | activity | views | seconds |
      | student1 | C1     | page1    | 1     | 60      |
      | student2 | C1     | page1    | 1     | 60      |
    And the heatmap aggregation task last ran "1" minutes ago

  @MDL-E2E-013 @MDL-INT-059
  Scenario: After a student joins the group the view shows the update notice and then counts them
    Given I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I should see "100% (1/1)" in the "#dchm-panel-map" "css_element"
    And I should not see "Updating in the background: this view will show newer data shortly."
    And the following "group members" exist:
      | user     | group |
      | student2 | GA    |
    When I reload the page
    Then I should see "Updating in the background: this view will show newer data shortly."
    And I run all adhoc tasks
    And I wait "20" seconds
    And I should not see "Updating in the background: this view will show newer data shortly."
    And I should see "100% (2/2)" in the "#dchm-panel-map" "css_element"
