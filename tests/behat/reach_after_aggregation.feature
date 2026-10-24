@local @local_datacurso_heatmap @javascript
Feature: Only tracked students reach the course map after the aggregation
  In order to trust the reach of each activity
  As a teacher
  I need the map to count only students, never teachers or "Log in as" sessions

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Theo      | Teacher  | teacher1@example.com |
      | student1 | Sam       | Student  | student1@example.com |
      | student2 | Sara      | Student  | student2@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
    And the following "activities" exist:
      | activity | name      | intro         | course | idnumber |
      | page     | Lectura 1 | First reading | C1     | page1    |
    And the following config values are set as admin:
      | mincohortsize    | 1 | local_datacurso_heatmap |
      | snapshotsenabled | 0 | local_datacurso_heatmap |

  @MDL-E2E-001
  Scenario: The reach counts the student who opened the page and nobody else
    Given I am on the "Lectura 1" "page activity" page logged in as "student1"
    And the heatmap tracker should be active
    And I log out
    And I am on the "Lectura 1" "page activity" page logged in as "teacher1"
    And the heatmap tracker should not be active
    And I log out
    And I am on the "student2" "user > profile" page logged in as "admin"
    And I follow "Log in as"
    And I press "Continue"
    And I am on the "Lectura 1" "page activity" page
    And the heatmap tracker should not be active
    And I log out
    When the recorded heatmap activity in "C1" is older than five minutes
    And I run the scheduled task "\local_datacurso_heatmap\task\aggregate_task"
    And I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    Then I should see "Lectura 1"
    And I should see "50% (1/2)" in the "#dchm-panel-map" "css_element"
    But I should not see "(2/2)" in the "#dchm-panel-map" "css_element"
