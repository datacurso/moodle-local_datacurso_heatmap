@local @local_datacurso_heatmap
Feature: The heatmap is available only in the selected courses
  In order to limit the plugin to some courses
  As an administrator
  I need the course rule to win over its category rule and the other courses to show the notice

  Background:
    Given the following "categories" exist:
      | name       | category | idnumber |
      | Category A | 0        | CATA     |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | CATA     |
      | Course 2 | C2        | CATA     |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Theo      | Teacher  | teacher1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | teacher1 | C2     | editingteacher |

  @MDL-E2E-003 @MDL-INT-048
  Scenario: "Show only in selected courses" with an empty list is not saved
    Given I log in as "admin"
    And I navigate to "Plugins > Local plugins > DataCurso Heatmap" in site administration
    When I set the field "Availability by course" to "Show only in selected courses"
    And I press "Save changes"
    Then I should see "Choose at least one course or category when using \"Show only in selected\"."

  @MDL-E2E-003 @MDL-INT-012 @MDL-UNIT-007 @MDL-UNIT-009
  Scenario: A selected course keeps the report although its category is hidden
    Given the heatmap is only available in the course "C1" while the category "CATA" is hidden
    And I log in as "admin"
    And I navigate to "Plugins > Local plugins > DataCurso Heatmap" in site administration
    And I should see "Available only in 1 selected course."
    And I should see "Hidden in the categories: Category A."
    And I should see "Individual course rules take priority over category rules."
    And I log out
    When I am on the "Course 1" course page logged in as "teacher1"
    Then I should see "DataCurso Heatmap"
    And I am on the "Course 2" course page
    And I should not see "DataCurso Heatmap"
    And I am on the "C2" "local_datacurso_heatmap > Report" page
    And I should see "The heatmap is not available in this course"

  @javascript @MDL-E2E-003 @MDL-UNIT-009
  Scenario: The current effect summary follows the settings before saving
    Given I log in as "admin"
    And I navigate to "Plugins > Local plugins > DataCurso Heatmap" in site administration
    And I click on "Availability" "link"
    And I should see "The heatmap is available in every course." in the "[data-region='dchm-availability-summary']" "css_element"
    When I set the field "Availability by course" to "Show only in selected courses"
    Then I should see "No course chosen yet: choose the courses where it is available." in the "[data-region='dchm-availability-summary']" "css_element"
    And I should see "Every other course stays hidden." in the "[data-region='dchm-availability-summary']" "css_element"
    And I should not see "The heatmap is available in every course." in the "[data-region='dchm-availability-summary']" "css_element"
