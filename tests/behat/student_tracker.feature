@local @local_datacurso_heatmap @javascript
Feature: The activity tracker loads for students only
  In order to measure how activities are used without tracking staff
  As a student
  I need the tracker to start on activity pages, and never for teachers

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

  @MDL-INT-006 @MDL-INT-007
  Scenario: A student opening an activity loads the tracker
    When I am on the "Lectura 1" "page activity" page logged in as "student1"
    Then the heatmap tracker should be active

  @MDL-INT-007 @MDL-E2E-001
  Scenario: A teacher opening an activity is not tracked
    When I am on the "Lectura 1" "page activity" page logged in as "teacher1"
    Then the heatmap tracker should not be active

  @MDL-INT-006
  Scenario: The course page itself is not tracked
    When I am on the "Course 1" course page logged in as "student1"
    Then the heatmap tracker should not be active

  @MDL-INT-003 @MDL-E2E-002
  Scenario: Nothing is tracked while an administrator has turned tracking off
    Given the following config values are set as admin:
      | enabled | 0 | local_datacurso_heatmap |
    When I am on the "Lectura 1" "page activity" page logged in as "student1"
    Then the heatmap tracker should not be active
