@local @local_datacurso_heatmap @javascript
Feature: Report downloads use the filters on screen
  In order to share exactly what I am looking at
  As a teacher
  I need the download to ask me to apply pending filter changes and to refuse foreign links

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Theo      | Teacher  | teacher1@example.com |
      | student1 | Sam       | Student  | student1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And the following "activities" exist:
      | activity | name      | intro         | course | idnumber |
      | page     | Lectura 1 | First reading | C1     | page1    |
    And the following config values are set as admin:
      | mincohortsize    | 1 | local_datacurso_heatmap |
      | snapshotsenabled | 0 | local_datacurso_heatmap |

  @MDL-E2E-009 @MDL-UNIT-035
  Scenario: A filter change not applied yet asks to apply it before downloading
    Given I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I click on "Filters" "text" in the "[data-region='filters-panel-map']" "css_element"
    And I set the field "map-period" to "Custom"
    And I set the field with xpath "//input[@id='map-from']" to "##-3 days##%Y-%m-%d##"
    And I click on "Download" "button" in the "[data-region='view-header-map']" "css_element"
    When I click on "Download Course map as Excel" "button" in the "[data-region='view-header-map']" "css_element"
    Then I should see "Apply your filter changes before downloading."

  @MDL-UNIT-035
  Scenario: The download menu of a tab names the tab and offers the course story
    Given I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I click on "Activity per hour" "button" in the "[data-region='tabs']" "css_element"
    When I click on "Download" "button" in the "[data-region='view-header-calendar']" "css_element"
    Then I should see "What you see in this tab: Activity per hour" in the "[data-region='view-header-calendar']" "css_element"
    And I should see "Course story (whole course)" in the "[data-region='view-header-calendar']" "css_element"
    And "Download Activity per hour as PDF" "button" should exist in the "[data-region='view-header-calendar']" "css_element"
    And "Download the course story as PDF" "button" should exist in the "[data-region='view-header-calendar']" "css_element"

  @MDL-E2E-009 @MDL-INT-031
  Scenario: A download link opened from another site does not download
    When I log in as "teacher1"
    Then opening the "C1" "local_datacurso_heatmap > Forged download" page should be refused with "Your session has most likely timed out"

  @MDL-E2E-005
  Scenario: The custom period shows its dates and Apply applies them
    Given I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I click on "Filters" "text" in the "[data-region='filters-panel-map']" "css_element"
    And I set the field "map-period" to "Last 7 days"
    And "#map-from" "css_element" should not be visible
    When I set the field "map-period" to "Custom"
    Then "#map-from" "css_element" should be visible
    And I set the field with xpath "//input[@id='map-from']" to "##-3 days##%Y-%m-%d##"
    And I click on "Apply" "button" in the "[data-region='filters-panel-map']" "css_element"
    And I click on "Filters" "text" in the "[data-region='filters-panel-map']" "css_element"
    And the field "map-period" matches value "Custom"
    And "#map-from" "css_element" should be visible
