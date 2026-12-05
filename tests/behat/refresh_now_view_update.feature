@local @local_datacurso_heatmap @javascript
Feature: The view refreshes itself after "Refresh now"
  In order to see new data without reloading
  As a teacher
  I need the tab to show the new data once the requested aggregation finished

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "activities" exist:
      | activity | name      | intro | course | idnumber |
      | page     | Lectura 1 | Intro | C1     | page1    |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Theo      | Teacher  | teacher1@example.com |
      | student1 | Ana       | Student  | student1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
    And the following config values are set as admin:
      | snapshotsenabled | 0 | local_datacurso_heatmap |
      | mincohortsize    | 1 | local_datacurso_heatmap |

  @MDL-E2E-012 @MDL-INT-019
  Scenario: After "Refresh now" the tab shows the new data without a manual reload
    Given I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I should not see "100% (1/1)" in the "#dchm-panel-map" "css_element"
    When I click on "Refresh now" "button"
    Then I should see "Refresh queued. New data will appear within a few minutes."
    And the following heatmap daily activity exists:
      | user     | course | activity | views | seconds |
      | student1 | C1     | page1    | 1     | 60      |
    And the heatmap aggregation runs
    And I wait "20" seconds
    And I should not see "Refresh queued. New data will appear within a few minutes."
    And I should see "100% (1/1)" in the "#dchm-panel-map" "css_element"
