@local @local_datacurso_heatmap @javascript
Feature: Course map, detail panel and privacy of small groups
  In order to read how each activity is used without exposing small groups
  As a teacher
  I need the map, its detail panel and the privacy notice of a small group

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Theo      | Teacher  | teacher1@example.com |
      | student1 | Stu       | One      | student1@example.com |
      | student2 | Stu       | Two      | student2@example.com |
      | student3 | Stu       | Three    | student3@example.com |
      | student4 | Stu       | Four     | student4@example.com |
      | student5 | Stu       | Five     | student5@example.com |
      | student6 | Stu       | Six      | student6@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
      | student3 | C1     | student        |
      | student4 | C1     | student        |
      | student5 | C1     | student        |
      | student6 | C1     | student        |
    And the following "groups" exist:
      | name        | course | idnumber |
      | Small group | C1     | SG       |
    And the following "group members" exist:
      | user     | group |
      | student1 | SG    |
      | student2 | SG    |
    And the following "activities" exist:
      | activity | name      | intro         | course | idnumber |
      | page     | Lectura 1 | First reading | C1     | page1    |
    And the following config values are set as admin:
      | snapshotsenabled | 0 | local_datacurso_heatmap |
    And the following heatmap daily activity exists:
      | user     | course | activity | views | seconds | maxscroll |
      | student1 | C1     | page1    | 1     | 600     | 80        |
      | student2 | C1     | page1    | 1     | 300     | 60        |
      | student3 | C1     | page1    | 1     | 120     | 40        |
      | student4 | C1     | page1    | 1     | 60      | 20        |
      | student5 | C1     | page1    | 1     | 60      | 20        |

  @MDL-E2E-006 @MDL-UNIT-023 @MDL-UNIT-028
  Scenario: The metric changes the map, the panel shows the map period and closes
    Given I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I click on "Filters" "text" in the "[data-region='filters-panel-map']" "css_element"
    And I set the field "map-metric" to "Time on task (avg. per student)"
    And I should see "average time on task per student" in the "[data-region='legend-unit']" "css_element"
    And I should see "5–15 min" in the "[data-region='sidebar-legend']" "css_element"
    When I click on "Lectura 1" "button" in the "#dchm-panel-map" "css_element"
    Then I should see "Figures for the map period" in the "[data-region='detail-panel']" "css_element"
    And I should see "5 of 6 students" in the "[data-region='detail-panel']" "css_element"
    And I should see "Average active time" in the "[data-region='detail-panel']" "css_element"
    And I should see "Scroll depth" in the "[data-region='detail-panel']" "css_element"
    And I should see "Section:" in the "[data-region='detail-context']" "css_element"
    And "Open activity" "link" should exist in the "[data-region='detail-panel']" "css_element"
    And "[data-region='detail-close']" "css_element" should not exist
    And ".modal-backdrop" "css_element" should not exist
    And "[data-region='detail-panel'][role='complementary']" "css_element" should exist
    And I press the escape key
    And "[data-region='detail-panel']" "css_element" should not be visible
    And I click on "Lectura 1" "button" in the "#dchm-panel-map" "css_element"
    And I click on "[data-region='detail-close-icon']" "css_element"
    And "[data-region='detail-panel']" "css_element" should not be visible

  @MDL-E2E-006 @MDL-UNIT-028
  Scenario: The detail panel does not block the map, switches in place and closes with a click outside
    Given the following "activities" exist:
      | activity | name      | intro          | course | idnumber |
      | page     | Lectura 2 | Second reading | C1     | page2    |
    And I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    When I click on "Lectura 1" "button" in the "#dchm-panel-map" "css_element"
    Then I should see "Lectura 1" in the "[data-region='detail-title']" "css_element"
    And ".modal-backdrop" "css_element" should not exist
    And I click on "Lectura 2" "button" in the "#dchm-panel-map" "css_element"
    And I should see "Lectura 2" in the "[data-region='detail-title']" "css_element"
    And "[data-region='detail-panel']" "css_element" should be visible
    And I click on "#page-header" "css_element"
    And "[data-region='detail-panel']" "css_element" should not be visible

  @MDL-E2E-006 @MDL-INT-021
  Scenario: A group under the minimum size hides the map with the privacy notice
    Given I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I click on "Filters" "text" in the "[data-region='filters-panel-map']" "css_element"
    And I set the field "map-group" to "Small group"
    When I click on "Apply" "button" in the "[data-region='filters-panel-map']" "css_element"
    Then I should see "Fewer than 5 contributing students: data hidden to protect their privacy."
