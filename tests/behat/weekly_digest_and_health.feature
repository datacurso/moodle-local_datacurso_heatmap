@local @local_datacurso_heatmap
Feature: Weekly digest for teachers with findings and the data health warning
  In order to hear about findings without opening every report
  As a teacher
  I need the weekly digest only when my courses have findings, and administrators warned when cron stops

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
      | Course 2 | C2        | 0        |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Theo      | Busy     | teacher1@example.com |
      | teacher2 | Tina      | Calm     | teacher2@example.com |
      | student1 | Stu       | One      | student1@example.com |
      | student2 | Stu       | Two      | student2@example.com |
      | student3 | Stu       | Three    | student3@example.com |
      | student4 | Stu       | Four     | student4@example.com |
      | student5 | Stu       | Five     | student5@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | teacher2 | C2     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
      | student3 | C1     | student        |
      | student4 | C1     | student        |
      | student5 | C1     | student        |
    And the following "activities" exist:
      | activity | name      | intro          | course | idnumber |
      | page     | Lectura 1 | First reading  | C1     | page1    |
      | page     | Lectura 2 | Second reading | C1     | page2    |
      | page     | Lectura 3 | Third reading  | C1     | page3    |
    And the following config values are set as admin:
      | snapshotsenabled | 0 | local_datacurso_heatmap |
    And the following heatmap daily activity exists:
      | user     | course | activity | views | daysago |
      | student1 | C1     | page1    | 9     | 1       |
      | student2 | C1     | page1    | 9     | 1       |
      | student3 | C1     | page2    | 9     | 1       |
      | student4 | C1     | page2    | 9     | 1       |
      | student5 | C1     | page3    | 1     | 1       |

  @javascript @MDL-E2E-011 @MDL-INT-035 @MDL-UNIT-038
  Scenario: Only the teacher with findings gets the weekly digest with the report link
    Given I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I log out
    And I am on the "C2" "local_datacurso_heatmap > Report" page logged in as "teacher2"
    And I log out
    When I run the scheduled task "\local_datacurso_heatmap\task\weekly_digest_task"
    And I run all adhoc tasks
    And I log in as "teacher1"
    And I open the notification popover
    Then I should see "Weekly heatmap summary: findings in 1 course(s)"
    And I log out
    And I log in as "teacher2"
    And I open the notification popover
    And I should not see "Weekly heatmap summary"

  @MDL-E2E-011 @MDL-INT-036 @MDL-INT-053
  Scenario: Data health warns that the aggregation is not running after 30 minutes without cron
    Given the heatmap aggregation task last ran "45" minutes ago
    When I am on the "local_datacurso_heatmap > Settings" page logged in as "admin"
    And I click on "Data health" "link"
    Then I should see "The aggregation task is not running. Check that cron is running and that the task is not disabled."
