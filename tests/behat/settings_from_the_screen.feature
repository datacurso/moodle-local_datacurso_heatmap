@local @local_datacurso_heatmap
Feature: General and retention settings saved from the settings page
  In order to configure the plugin safely
  As an administrator
  I need out-of-range values kept but bounded, and a lower aggregate retention refused

  @MDL-E2E-002
  Scenario: An out-of-range number is saved as typed
    Given I log in as "admin"
    And I navigate to "Plugins > Local plugins > DataCurso Heatmap" in site administration
    When I set the field "Client flush interval (seconds)" to "999"
    And I press "Save changes"
    Then I should see "Changes saved"
    And the field "Client flush interval (seconds)" matches value "999"

  @MDL-E2E-002
  Scenario: An aggregate retention lower than the retention period is refused
    Given the following config values are set as admin:
      | retentiondays    | 14  | local_datacurso_heatmap |
      | aggretentiondays | 365 | local_datacurso_heatmap |
    And I log in as "admin"
    And I navigate to "Plugins > Local plugins > DataCurso Heatmap" in site administration
    When I set the field "Aggregate retention (days)" to "5"
    And I press "Save changes"
    Then I should see "Some settings were not changed due to an error."
    And I should not see "Changes saved"
