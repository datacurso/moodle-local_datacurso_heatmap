@local @local_datacurso_heatmap @javascript
Feature: Each report tab keeps its own filters and cuts long periods
  In order to compare views without losing my choices
  As a teacher
  I need every tab to keep its own filters and to say when it cut the period

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category | startdate          | groupmode |
      | Course 1 | C1        | 0        | ##-200 days##      | 1         |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Theo      | Teacher  | teacher1@example.com |
      | student1 | Sam       | Student  | student1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And the following "groups" exist:
      | name    | course | idnumber |
      | Group A | C1     | GA       |
    And the following "group members" exist:
      | user     | group |
      | student1 | GA    |
    And the following "activities" exist:
      | activity | name      | intro         | course | idnumber |
      | page     | Lectura 1 | First reading | C1     | page1    |
    And the following config values are set as admin:
      | mincohortsize    | 1 | local_datacurso_heatmap |
      | snapshotsenabled | 0 | local_datacurso_heatmap |
    And the following heatmap daily activity exists:
      | user     | course | activity | views | seconds | daysago |
      | student1 | C1     | page1    | 1     | 120     | 1       |
      | student1 | C1     | page1    | 1     | 120     | 70      |

  @MDL-E2E-005 @MDL-UNIT-012 @MDL-UNIT-014
  Scenario: A 60-day range on the hourly activity is cut to 31 days and the map keeps its filters
    Given I am on the "C1" "local_datacurso_heatmap > Report with a 60-day hourly range" page logged in as "teacher1"
    When I click on "Activity per hour" "button"
    Then I should see "Showing the last 31 days of the chosen range."
    And I click on "Course map" "button"
    And I click on "Filters" "text" in the "[data-region='filters-panel-map']" "css_element"
    And I set the field "map-group" to "Group A"
    And I set the field "map-metric" to "Scroll depth"
    And I click on "Activity per hour" "button"
    And I click on "Course map" "button"
    And the field "map-group" matches value "Group A"
    And the field "map-metric" matches value "Scroll depth"
