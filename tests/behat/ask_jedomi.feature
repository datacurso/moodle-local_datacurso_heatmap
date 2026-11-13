@local @local_datacurso_heatmap
Feature: Teachers ask Jedomi about the course report
  In order to get an analysis of the report
  As a teacher
  I need a button that opens Jedomi with a suggested question I can change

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

  Scenario: Without the Jedomi chat the report has no Ask Jedomi button
    Given the Jedomi chat is not available
    And the following config values are set as admin:
      | aicourseenabled | 1 | local_datacurso_heatmap |
    When I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    Then I should see "Course map"
    And I should not see "Ask Jedomi"

  Scenario: With the AI analysis of the course report off there is no Ask Jedomi button
    Given the Jedomi chat is available
    And the following config values are set as admin:
      | aicourseenabled | 0 | local_datacurso_heatmap |
    When I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    Then I should see "Course map"
    And I should not see "Ask Jedomi"

  @javascript
  Scenario: The button opens Jedomi with the suggested question in its message field
    Given the Jedomi chat is available
    And the following config values are set as admin:
      | aicourseenabled | 1                                   | local_datacurso_heatmap |
      | aiprompt        | Explain what this report tells me. | local_datacurso_heatmap |
    When I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I should see "AI analysis"
    And I click on "Ask Jedomi" "button"
    Then the Jedomi message field should include "Explain what this report tells me."
    And the Jedomi message field should include "Tab: Course map."
