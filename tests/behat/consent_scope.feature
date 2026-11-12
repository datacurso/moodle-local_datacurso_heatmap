@local @local_datacurso_heatmap @tool_policy
Feature: Consent required only in selected courses
  In order to ask for consent only where the institution needs it
  As an administrator
  I need the consent policy to apply to the selected courses while the others track without asking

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
      | Course 2 | C2        | 0        |
    And the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Theo      | Teacher  | teacher1@example.com |
      | student1 | Bruno     | Declines | student1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | teacher1 | C2     | editingteacher |
      | student1 | C1     | student        |
      | student1 | C2     | student        |
    And the following "activities" exist:
      | activity | name      | intro          | course | idnumber |
      | page     | Lectura 1 | First reading  | C1     | page1    |
      | page     | Lectura 2 | Second reading | C2     | page2    |
    And the user "teacher1" has accepted the policy "Heatmap tracking notice"
    And the user "student1" has declined the policy "Heatmap tracking notice"
    And heatmap consent "required" is enabled with the policy "Heatmap tracking notice"
    And heatmap consent is required only in the course "C1"

  @javascript
  Scenario: A student without acceptance is tracked only outside the selected course
    When I am on the "Lectura 1" "page activity" page logged in as "student1"
    Then the heatmap tracker should not be active
    And I am on the "Lectura 2" "page activity" page
    And the heatmap tracker should be active

  Scenario: Only the selected course's report explains that a student is left out
    Given the following heatmap daily activity exists:
      | user     | course | activity | views | seconds |
      | student1 | C1     | page1    | 1     | 60      |
      | student1 | C2     | page2    | 1     | 60      |
    When I am on the "C1" "local_datacurso_heatmap > Report" page logged in as "teacher1"
    Then I should see "One student is not included because they have not accepted the tracking privacy policy yet"
    And I am on the "C2" "local_datacurso_heatmap > Report" page
    And I should not see "not included because they have not accepted the tracking privacy policy yet"
