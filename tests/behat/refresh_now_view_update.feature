@local @local_datacurso_heatmap @javascript
Feature: The view refreshes itself after "Refresh now"
  In order to see new data without reloading
  As a teacher
  I need the tab to show the new data once the requested aggregation finished

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Theo      | Teacher  | teacher1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |

  @MDL-E2E-012 @MDL-INT-019
  Scenario: After "Refresh now" the tab shows the new data without a manual reload
    Given the heatmap case "MDL-E2E-012" is still pending: the teacher has to reload the page to see the data of the requested aggregation, also with the background update notice
    When I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I click on "Refresh now" "button"
    Then I should see "Refresh queued. New data will appear within a few minutes."
