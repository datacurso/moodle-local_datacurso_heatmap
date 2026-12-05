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

  @javascript
  Scenario: The privacy settings are standard lists that keep their values
    Given I log in as "admin"
    And I navigate to "Plugins > Local plugins > DataCurso Heatmap" in site administration
    And I click on "Privacy" "link"
    And I should see "Default: Not decided yet"
    When I set the field "Legal basis mode" to "Notice + objection"
    And I set the field "Delete data when consent is withdrawn" to "Keep"
    And I press "Save changes"
    Then I should see "Changes saved"
    And I click on "Privacy" "link"
    And the field "Legal basis mode" matches value "Notice + objection"
    And the field "Delete data when consent is withdrawn" matches value "Keep"
    And the field "Existing data" matches value "Not decided yet"

  @javascript
  Scenario: Deleting existing data before consent is ready shows the error in its row
    Given I log in as "admin"
    And I navigate to "Plugins > Local plugins > DataCurso Heatmap" in site administration
    And I click on "Privacy" "link"
    When I set the field "Existing data" to "Delete existing data"
    And I press "Save changes"
    And I click on "Privacy" "link"
    Then I should see "Cannot delete yet: turn consent tracking on and choose a valid policy first." in the "#admin-consentlegacy" "css_element"
    And the field "Existing data" matches value "Delete existing data"
