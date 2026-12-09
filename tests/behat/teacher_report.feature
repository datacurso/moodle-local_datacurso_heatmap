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

  @MDL-INT-018 @javascript
  Scenario: The daily trend is open when the teacher enters the activity per hour
    Given the following config values are set as admin:
      | mincohortsize    | 1 | local_datacurso_heatmap |
      | snapshotsenabled | 0 | local_datacurso_heatmap |
    And the following heatmap daily activity exists:
      | user     | course | activity | views | seconds | daysago |
      | student1 | C1     | page1    | 1     | 120     | 1       |
    When I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I click on "Activity per hour" "button"
    And I click on "By date" "button"
    Then "[data-region='calendar-trend'][open]" "css_element" should exist
    And I click on "Daily trend" "text" in the "[data-region='calendar-trend']" "css_element"
    And "[data-region='calendar-trend'][open]" "css_element" should not exist
    And I click on "Daily trend" "text" in the "[data-region='calendar-trend']" "css_element"
    And "[data-region='calendar-trend'][open]" "css_element" should exist

  @MDL-INT-018
  Scenario: The report is linked from the course navigation
    When I am on the "Course 1" course page logged in as "teacher1"
    Then I should see "DataCurso Heatmap"

  @MDL-INT-018
  Scenario: A student cannot open the report
    When I log in as "student1"
    Then opening the "C1" "local_datacurso_heatmap > Report" page should be refused with "Sorry, but you do not currently have permissions to do that"
