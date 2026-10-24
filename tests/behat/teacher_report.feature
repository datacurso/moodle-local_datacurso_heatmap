@local @local_datacurso_heatmap
Feature: Teachers open the course heatmap report
  In order to see how students use the course activities
  As a teacher
  I need to open the heatmap report from the course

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
      | activity | name      | intro          | course | idnumber |
      | page     | Lectura 1 | First reading  | C1     | page1    |

  @MDL-INT-018
  Scenario: A teacher opens the report and sees its tabs
    When I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    Then I should see "Course map"
    And I should see "Activity per hour"
    And I should see "Findings"
    But I should not see "You do not have permission"

  @MDL-INT-018
  Scenario: The report is linked from the course navigation
    When I am on the "Course 1" course page logged in as "teacher1"
    Then I should see "DataCurso Heatmap"

  @MDL-INT-018
  Scenario: A student cannot open the report
    When I log in as "student1"
    Then opening the "C1" "local_datacurso_heatmap > Report" page should be refused with "Sorry, but you do not currently have permissions to do that"
