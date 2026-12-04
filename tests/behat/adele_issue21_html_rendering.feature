@local @local_adele @javascript
Feature: Author HTML in a learning path renders without running anything (local_adele #21)
  In order to read a learning path without trusting its authors' markup
  As a learner
  I need the feedback texts, the node information and the course descriptions of my path to show
  their allowed markup while script, event handlers and javascript: links stay inert
  And as an editor I need the course dialog to show a course summary as text without running it

  # The payload of the fixture, in every HTML field the views render with v-html:
  #   <b>Erst Kurs A</b> <img src="data:," onerror="window.adele21=1"><script>window.adele21=2</script>
  #   <a href="javascript:window.adele21=3">Link</a>
  # Node 1 is named "<b>Knoten Eins</b><img src="data:," onerror="window.adele21=4">". The image
  # source is a data: URI: nothing leaves the test site. window.adele21 is the harmless marker.

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                      |
      | student  | Student   | Test     | toolgenerator1@example.com |
    And the following "courses" exist:
      | fullname | shortname | summary                                                                                         | enablecompletion |
      | Course 1 | C1        | LP Course 1                                                                                     | 1                |
      | Course 2 | C2        | LP Course 2                                                                                     | 1                |
      | Course 3 | C3        | <b>Kurs Drei</b> <img src="data:," onerror="window.adele21=5"><script>window.adele21=6</script> | 1                |
    And the following "course enrolments" exist:
      | user    | course | role    |
      | student | C1     | student |
    And the following config values are set as admin:
      | config            | value                                                      | plugin      |
      | restrictionfilter | timed,timed_duration,specific_course,parent_courses,manual | local_adele |
      | selectconfig      | all_courses                                                | local_adele |
    And the following "local_adele > learningpaths" exist:
      | name             | description | filepath                                                | courses  | image |
      | Issue 21 HTML LP | HTML desc   | local/adele/tests/fixtures/issue21_html_rendering_lp.json | C1,C2,C3 |       |
    And a learning path activity "Adele HTML" for "Issue 21 HTML LP" exists in course "C1"
    And I change viewport size to "1366x3000"

  @javascript
  Scenario: The learner sees the authors' markup in feedback and node information, nothing runs
    Given I log in as "student"
    And I am on "Course 1" course homepage
    And I follow "Adele HTML"
    And I wait until the page is ready
    And I wait until "[data-id='dndnode_2']" "css_element" exists
    # Node 2 is locked by node 1; its feedback panel shows the author's own access text.
    And I pan vue flow to "[data-id='dndnode_2']"
    And I open the runtime feedback panel for node "dndnode_2"
    And I wait until ".dndnode_2_user_info_listener .selectable" "css_element" exists
    Then I should see "Erst Kurs A" as "b" markup in the ".dndnode_2_user_info_listener" "css_element"
    And I should see "Link" in the ".dndnode_2_user_info_listener" "css_element"
    And no executable markup should exist in the ".dndnode_2_user_info_listener" "css_element"
    # Node 1 (open): its completion feedback is the author's text as well.
    And I pan vue flow to "[data-id='dndnode_1']"
    And I open the runtime feedback panel for node "dndnode_1"
    And I wait until ".dndnode_1_user_info_listener .selectable" "css_element" exists
    And I should see "Erst Kurs A" as "b" markup in the ".dndnode_1_user_info_listener" "css_element"
    And no executable markup should exist in the ".dndnode_1_user_info_listener" "css_element"
    # Node 2's information card (v-html): the access condition names node 1, whose name carries
    # markup and an event handler; a node name is shown as text (#464), nothing of it runs.
    And I click on ".dndnode_2_node_info_listener button.information" "css_element" using javascript
    And I wait until ".dndnode_2_node_info_listener .additional-card" "css_element" exists
    And I should see "Knoten Eins" in the ".dndnode_2_node_info_listener .additional-card" "css_element"
    And no executable markup should exist in the ".dndnode_2_node_info_listener" "css_element"
    # Node 1 is a stack: its course card shows the author's course description.
    And I click on "[data-testid='stack-toggle-dndnode_1']" "css_element" using javascript
    And I wait until "[data-node-id='dndnode_1'] .icon-container" "css_element" exists
    And I click on "[data-node-id='dndnode_1'] .icon-container" "css_element" using javascript
    And I wait until "[data-node-id='dndnode_1'] .additional-card" "css_element" exists
    And I should see "Erst Kurs A" as "b" markup in the "[data-node-id='dndnode_1'] .additional-card" "css_element"
    And I should see "Link" in the "[data-node-id='dndnode_1'] .additional-card" "css_element"
    And no executable markup should exist in the "[data-node-id='dndnode_1']" "css_element"
    # Node 3 is a stack whose course has no own text: the card shows the course summary.
    And I click on "[data-testid='stack-toggle-dndnode_1']" "css_element" using javascript
    And I click on "[data-testid='stack-toggle-dndnode_3']" "css_element" using javascript
    And I wait until "[data-node-id='dndnode_3'] .icon-container" "css_element" exists
    And I click on "[data-node-id='dndnode_3'] .icon-container" "css_element" using javascript
    And I wait until "[data-node-id='dndnode_3'] .additional-card" "css_element" exists
    And I should see "Kurs Drei" as "b" markup in the "[data-node-id='dndnode_3'] .additional-card" "css_element"
    And no executable markup should exist in the "[data-node-id='dndnode_3']" "css_element"
    # Nothing anywhere on the path ran or remained executable.
    And no executable markup should exist in the ".vue-flow.learning-path-flow" "css_element"
    And the test marker "adele21" should not be set

  @javascript
  Scenario: The editor's course dialog shows a course summary as text and runs nothing of it
    # Node 3's course has no own text in the path, so the dialog fills its description field
    # from the course summary - converted to text in the browser (ModalCourse, htmlToText).
    Given I log in as "admin"
    And I click on "Learning Paths" "button" in the "#usernavigation" "css_element"
    And I wait until the page is ready
    And I should see "Issue 21 HTML LP" in the ".learningcardcont .learningcard" "css_element"
    And I click on ".learningcardcont .learningcard" "css_element"
    And I wait until ".vue-flow.learning-path-flow" "css_element" exists
    And I wait until "[data-id='dndnode_3']" "css_element" exists
    And I pan vue flow to "[data-id='dndnode_3']"
    And I click on "[data-id='dndnode_3'] .fullname-container .btn-secondary" "css_element" using javascript
    And I wait until ".modal.show textarea" "css_element" exists
    Then the value of the ".modal.show textarea" "css_element" should contain "Kurs Drei"
    And no executable markup should exist in the ".modal.show" "css_element"
    And the test marker "adele21" should not be set
