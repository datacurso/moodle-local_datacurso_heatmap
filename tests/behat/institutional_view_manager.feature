@local @local_datacurso_heatmap
Feature: The category manager reads the institutional view
  In order to follow the use of the courses of my category
  As a category manager
  I need indicators, subcategories and course states without names, and teachers kept out

  Background:
    Given the following "categories" exist:
      | name          | category | idnumber |
      | Faculty       | 0        | FAC      |
      | Department    | FAC      | DEP      |
    And the following "courses" exist:
      | fullname     | shortname | category |
      | Busy course  | BUSY      | FAC      |
      | Quiet course | QUIET     | FAC      |
      | Dept course  | DEPT      | DEP      |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | manager1 | Mara      | Manager  | manager1@example.com |
      | teacher1 | Theo      | Teacher  | teacher1@example.com |
      | student1 | Stu       | One      | student1@example.com |
    And the following "role assigns" exist:
      | user     | role    | contextlevel | reference |
      | manager1 | manager | Category     | FAC       |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | BUSY   | editingteacher |
      | student1 | BUSY   | student        |
    And the following config values are set as admin:
      | mincohortsize | 1 | local_datacurso_heatmap |
    And the following heatmap daily activity exists:
      | user     | course | activity | views | seconds | daysago |
      | student1 | BUSY   |          | 1     | 60      | 2       |

  @MDL-E2E-010 @MDL-INT-033 @MDL-INT-034 @MDL-INT-057 @javascript
  Scenario: The first visit calculates the view, then it lists the states and filters them
    Given I am on the "FAC" "local_datacurso_heatmap > Institutional view" page logged in as "manager1"
    And I should see "Calculating…"
    When I run all adhoc tasks
    And I am on the "FAC" "local_datacurso_heatmap > Institutional view" page
    Then I should see "Department" in the "[data-region='institutional-subcategories']" "css_element"
    And I should see "Busy course" in the "[data-region='institutional-courses']" "css_element"
    And I should see "Quiet course" in the "[data-region='institutional-courses']" "css_element"
    And I should not see "Theo Teacher"
    And I should not see "Stu One"
    And I click on "How this view is calculated" "text"
    And I should see "This view does not rank teachers or compare people"
    # Quiet course has no enrolled students: the policy calls that "No students".
    And I click on "Filters" "button" in the "[data-region='institutional-courses']" "css_element"
    And I set the following fields in the "Status" "core_reportbuilder > Filter" to these values:
      | Status operator | Is equal to     |
      | Status value    | No students (1) |
    And I click on "Apply" "button" in the "[data-region='institutional-courses'] [data-region='report-filters']" "css_element"
    And I should see "Quiet course" in the "[data-region='institutional-courses']" "css_element"
    And I should not see "Busy course" in the "[data-region='institutional-courses']" "css_element"

  @MDL-E2E-010 @MDL-INT-033 @javascript
  Scenario: The legend comes first and the course table keeps the rows per page chosen
    Given the following "courses" exist:
      | fullname        | shortname | category |
      | Extra course 01 | EXTRA01   | FAC      |
      | Extra course 02 | EXTRA02   | FAC      |
      | Extra course 03 | EXTRA03   | FAC      |
      | Extra course 04 | EXTRA04   | FAC      |
      | Extra course 05 | EXTRA05   | FAC      |
      | Extra course 06 | EXTRA06   | FAC      |
      | Extra course 07 | EXTRA07   | FAC      |
      | Extra course 08 | EXTRA08   | FAC      |
      | Extra course 09 | EXTRA09   | FAC      |
      | Extra course 10 | EXTRA10   | FAC      |
    And I am on the "FAC" "local_datacurso_heatmap > Institutional view" page logged in as "manager1"
    And I run all adhoc tasks
    When I am on the "FAC" "local_datacurso_heatmap > Institutional view" page
    Then I should see "Colour shows:" in the "[data-region='institutional-legend']" "css_element"
    And the field "Rows per page" in the "[data-region='institutional-courses']" "css_element" matches value "50"
    And the field "Rows per page" in the "[data-region='institutional-subcategories']" "css_element" matches value "20"
    And I should see "Quiet course" in the "[data-region='institutional-courses']" "css_element"
    And I set the field "Rows per page" in the "[data-region='institutional-courses']" "css_element" to "10"
    And I should not see "Quiet course" in the "[data-region='institutional-courses']" "css_element"
    And I click on "2" "link" in the "[data-region='institutional-courses'] .pagination" "css_element"
    And I should see "Quiet course" in the "[data-region='institutional-courses']" "css_element"
    And I should not see "Busy course" in the "[data-region='institutional-courses']" "css_element"
    And the field "Rows per page" in the "[data-region='institutional-courses']" "css_element" matches value "10"
    And I click on "Filters" "button" in the "[data-region='institutional-courses']" "css_element"
    And I set the following fields in the "Status" "core_reportbuilder > Filter" to these values:
      | Status operator | Is equal to      |
      | Status value    | No students (11) |
    And I click on "Apply" "button" in the "[data-region='institutional-courses'] [data-region='report-filters']" "css_element"
    And I should not see "Busy course" in the "[data-region='institutional-courses']" "css_element"
    And I should not see "Quiet course" in the "[data-region='institutional-courses']" "css_element"
    And I should see "2" in the "[data-region='institutional-courses'] .pagination" "css_element"
    And the field "Rows per page" in the "[data-region='institutional-courses']" "css_element" matches value "10"

  @MDL-E2E-010 @MDL-INT-033 @javascript
  Scenario: The manager opens the report of a course from the course table
    Given I am on the "FAC" "local_datacurso_heatmap > Institutional view" page logged in as "manager1"
    And I run all adhoc tasks
    And I am on the "FAC" "local_datacurso_heatmap > Institutional view" page
    When I click on "View report" "link" in the "Busy course" "table_row"
    Then I should see "Busy course"
    And I should not see "Department"

  @MDL-E2E-010 @MDL-INT-033
  Scenario: A teacher cannot open the institutional view of the category
    When I log in as "teacher1"
    Then opening the "FAC" "local_datacurso_heatmap > Institutional view" page should be refused with "Sorry, but you do not currently have permissions to do that"
