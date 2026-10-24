@local @local_datacurso_heatmap @tool_policy
Feature: Consent with "Requires authorization" and withdrawal with deletion
  In order to track only students who accepted the policy
  As an administrator
  I need non-consenting students left out, explained, and a withdrawal to delete the data

  Background:
    Given the following config values are set as admin:
      | sitepolicyhandler | tool_policy |                         |
      | mincohortsize     | 1           | local_datacurso_heatmap |
      | snapshotsenabled  | 0           | local_datacurso_heatmap |
    And the following policies exist:
      | Name                    | Revision | Content          | Summary          | Status | Audience | Type | optional |
      | Heatmap tracking notice | v1       | Tracking details | Tracking summary | active | loggedin | 99   | 1        |
    And the following "courses" exist:
      | fullname | shortname | category |
      | Course 1 | C1        | 0        |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Theo      | Teacher  | teacher1@example.com |
      | student1 | Ana       | Accepts  | student1@example.com |
      | student2 | Bruno     | Silent   | student2@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
    And the following "activities" exist:
      | activity | name      | intro         | course | idnumber |
      | page     | Lectura 1 | First reading | C1     | page1    |
    And the user "student1" has accepted the policy "Heatmap tracking notice"
    And the user "teacher1" has accepted the policy "Heatmap tracking notice"
    And heatmap consent "required" is enabled with the policy "Heatmap tracking notice"

  @MDL-E2E-004 @MDL-INT-013 @MDL-INT-050
  Scenario: Only the student who accepted counts and the note explains who is left out
    Given the following heatmap daily activity exists:
      | user     | course | activity | views | seconds |
      | student1 | C1     | page1    | 1     | 60      |
      | student2 | C1     | page1    | 1     | 60      |
    When I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    Then I should see "One student is not included because they have not accepted the tracking privacy policy yet"
    And I should see "100% (1/1)" in the "#dchm-panel-map" "css_element"

  @MDL-E2E-004 @MDL-INT-015
  Scenario: A withdrawal with "Delete" removes the student's data after cron
    Given the following heatmap daily activity exists:
      | user     | course | activity | views | seconds |
      | student1 | C1     | page1    | 1     | 60      |
    And the user "student1" withdraws the acceptance of the policy "Heatmap tracking notice"
    When I run all adhoc tasks
    And I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    Then I should see "2 students are not included because they have not accepted the tracking privacy policy yet"
    And I should not see "(1/1)"
