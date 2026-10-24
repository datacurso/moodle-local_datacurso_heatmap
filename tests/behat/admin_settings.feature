@local @local_datacurso_heatmap
Feature: Administrators configure the heatmap plugin
  In order to decide what is tracked and who sees it
  As an administrator
  I need to reach and save the plugin settings

  @MDL-INT-002
  Scenario: The settings page shows its tabs
    When I log in as "admin"
    And I navigate to "Plugins > Local plugins > DataCurso Heatmap" in site administration
    Then I should see "General"
    And I should see "Privacy"
    And I should see "Enable tracking"

  @MDL-INT-003 @MDL-E2E-002 @javascript
  Scenario: An administrator turns tracking off and the setting is kept
    Given I log in as "admin"
    And I navigate to "Plugins > Local plugins > DataCurso Heatmap" in site administration
    When I set the field "Enable tracking" to "0"
    And I press "Save changes"
    Then I should see "Changes saved"
    And the field "Enable tracking" matches value "0"

  @MDL-INT-033
  Scenario: An administrator opens the institutional view
    When I am on the "local_datacurso_heatmap > Institutional view" page logged in as "admin"
    Then I should see "Institutional view"
