@local @local_datacurso_heatmap @javascript
Feature: Follow-up message to students who did not open an activity and its return count
  In order to bring back students who did not open an activity
  As a teacher
  I need to message only the students I keep selected and see how many came back

  Background:
    Given the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Theo      | Teacher  | teacher1@example.com |
      | student1 | Ana       | Reader   | student1@example.com |
      | student2 | Beto      | Reader   | student2@example.com |
      | student3 | Carla     | Absent   | student3@example.com |
      | student4 | Dario     | Absent   | student4@example.com |
      | student5 | Elena     | Absent   | student5@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
      | student3 | C1     | student        |
      | student4 | C1     | student        |
      | student5 | C1     | student        |
    And the following "activities" exist:
      | activity | name      | intro         | course | idnumber |
      | page     | Lectura 1 | First reading | C1     | page1    |
    And the following config values are set as admin:
      | snapshotsenabled | 0 | local_datacurso_heatmap |
    And the following heatmap daily activity exists:
      | user     | course | activity | views | seconds |
      | student1 | C1     | page1    | 1     | 120     |
      | student2 | C1     | page1    | 1     | 120     |

  @MDL-E2E-007 @MDL-UNIT-033 @MDL-UNIT-034 @MDL-INT-027 @MDL-INT-030
  Scenario: The message goes to the two students kept selected and one of them comes back
    Given I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I click on "Lectura 1" "button" in the "#dchm-panel-map" "css_element"
    And I click on "Send a message to the 3 students who have not opened this activity yet" "button"
    And I should see "Carla Absent" in the "Send follow-up message" "dialogue"
    And the field "Subject" matches value "Following up on Lectura 1"
    And I set the field "Elena Absent" to "0"
    When I click on "Send" "button" in the "Send follow-up message" "dialogue"
    Then I should see "Sent to 2 student(s)." in the "Send follow-up message" "dialogue"
    And I wait until "Send follow-up message" "dialogue" does not exist
    And I should see "Sent to 2 student(s). You can send again from"
    And I log out
    And I am on the "Lectura 1" "page activity" page logged in as "student3"
    And I log out
    And the recorded heatmap activity in "C1" is older than five minutes
    And I run the scheduled task "\local_datacurso_heatmap\task\aggregate_task"
    And I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I click on "Lectura 1" "button" in the "#dchm-panel-map" "css_element"
    And I should see "2 contacted, 1 came back to the activity so far (follow-up open for 7 days)"
    And I should see "Message already sent: you can send again from"

  @MDL-UNIT-033
  Scenario: The teacher closes the follow-up dialog with the keyboard without sending
    Given I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I click on "Lectura 1" "button" in the "#dchm-panel-map" "css_element"
    And I click on "Send a message to the 3 students who have not opened this activity yet" "button"
    And I should see "Dario Absent" in the "Send follow-up message" "dialogue"
    When I press the escape key
    Then "Send follow-up message" "dialogue" should not exist
    And "Send a message to the 3 students who have not opened this activity yet" "button" should exist

  @MDL-UNIT-034
  Scenario: The dialog shows the limit message when the server refuses a send with too many recipients
    Given the following config values are set as admin:
      | interventionmaxrecipients | 2 | local_datacurso_heatmap |
    And I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    And I click on "Lectura 1" "button" in the "#dchm-panel-map" "css_element"
    And I click on "Send a message to the 3 students who have not opened this activity yet" "button"
    And I should see "Elena Absent" in the "Send follow-up message" "dialogue"
    When I click on "Send" "button" in the "Send follow-up message" "dialogue"
    Then I should see "A single send cannot target more than 2 students." in the "Send follow-up message" "dialogue"
    And "Send follow-up message" "dialogue" should exist
    And I should not see "Sent to"
