@local @local_datacurso_heatmap @javascript
Feature: Before / after comparison and findings
  In order to see what changed between two periods
  As a teacher
  I need the biggest drop first, in points and percent, and the findings grouped by severity

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category | startdate     | format | numsections |
      | Course 1 | C1        | 0        | ##-100 days## | topics | 2           |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Theo      | Teacher  | teacher1@example.com |
      | student1 | Stu       | One      | student1@example.com |
      | student2 | Stu       | Two      | student2@example.com |
      | student3 | Stu       | Three    | student3@example.com |
      | student4 | Stu       | Four     | student4@example.com |
      | student5 | Stu       | Five     | student5@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
      | student3 | C1     | student        |
      | student4 | C1     | student        |
      | student5 | C1     | student        |
    And the following "activities" exist:
      | activity | name      | intro         | course | idnumber | section |
      | page     | Lectura 1 | First reading | C1     | page1    | 1       |
    And the following config values are set as admin:
      | snapshotsenabled | 0 | local_datacurso_heatmap |
    And the following heatmap daily activity exists:
      | user     | course | activity | views | seconds | daysago |
      | student1 | C1     | page1    | 1     | 60      | 40      |
      | student2 | C1     | page1    | 1     | 60      | 40      |
      | student3 | C1     | page1    | 1     | 60      | 40      |
      | student4 | C1     | page1    | 1     | 60      | 40      |
      | student5 | C1     | page1    | 1     | 60      | 40      |
      | student1 | C1     | page1    | 1     | 60      | 2       |

  @MDL-E2E-008 @MDL-UNIT-013 @MDL-UNIT-029 @MDL-INT-025
  Scenario: The comparison with the previous period shows the drop in points and percent
    Given I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    When I click on "Before / after" "button"
    Then I should see "Comparing"
    And I should see "(−80 points, −80%)"
    And I click on "Reach change" "text" in the "#dchm-panel-compare" "css_element"
    And I click on "Lectura 1" "button" in the "[data-region='compare-table-wrap'] tbody tr" "css_element"
    And I should see "Figures for the map period" in the "[data-region='detail-panel']" "css_element"

  @MDL-E2E-008 @MDL-UNIT-031 @MDL-INT-026
  Scenario: The findings are grouped by severity and the trends say which periods they compare
    Given I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    When I click on "Findings" "button"
    And I click on "Filters" "text" in the "[data-region='filters-panel-findings']" "css_element"
    And I set the field "fnd-period" to "Last 30 days"
    And I click on "Apply" "button" in the "[data-region='filters-panel-findings']" "css_element"
    Then I should see "View detail" in the "#dchm-panel-findings" "css_element"
    And "[data-region='findings-group']" "css_element" should exist
