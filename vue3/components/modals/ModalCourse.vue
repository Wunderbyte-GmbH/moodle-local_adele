<!-- // This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Validate if the string does excist.
 *
 * @package     local_adele
 * @author      Jacob Viertel
 * @copyright  2023 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */ -->

<template>
  <div>
    <div
      :id="ids.dialog"
      tabindex="-1"
      role="dialog"
      class="modal fade"
      :aria-labelledby="ids.title"
      aria-hidden="true"
    >
      <div
        class="modal-dialog modal-lg"
        role="document"
      >
        <div class="modal-content">
          <div class="modal-header bg-primary text-white">
            <h5
              :id="ids.title"
              class="modal-title"
            >
              {{ store.state.strings.modals_edit }} {{ fullname }}
            </h5>
            <button
              type="button"
              class="close text-white"
              data-dismiss="modal"
              :aria-label="store.state.strings.modals_close"
            >
              <span aria-hidden="true">&times;</span>
            </button>
          </div>
          <div class="modal-body">
            <div class="form-group">
              <label :for="ids.fullname">
                <b>
                  {{ store.state.strings.modals_longname }}
                </b>
              </label>
              <input
                :id="ids.fullname"
                v-model="fullname"
                class="form-control"
                type="text"
              >
            </div>
            <div class="form-group">
              <label :for="ids.description">
                <b>
                  {{ store.state.strings.modals_description }}
                </b>
              </label>
              <textarea
                :id="ids.description"
                v-model="description"
                :name="store.state.strings.modals_no_description"
                class="form-control"
                :placeholder="store.state.strings.modals_no_description"
                rows="5"
              />
            </div>
          </div>
          <div class="modal-footer">
            <button
              type="button"
              class="btn btn-secondary"
              data-dismiss="modal"
            >
              {{ store.state.strings.modals_close }}
            </button>
            <button
              type="button"
              class="btn btn-primary"
              data-dismiss="modal"
              @click="saveChanges"
            >
              {{ store.state.strings.modals_save_changes }}
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
// import dependancies
import { useStore } from 'vuex'
import { computed, ref, watch, onBeforeUnmount } from 'vue';
import { DIALOGS, dialogInstanceId } from '../../composables/domIds';
import { htmlToText } from '../../composables/htmlText';

// define constants
const store = useStore();
// Page-unique ids (#18): the node dialog has fields of the same names.
// One id per instance of this dialog in the application (#18 AK2): the
// first is the one the openers name, a further one gets a number.
const dialogId = dialogInstanceId(store, DIALOGS.course);
onBeforeUnmount(dialogId.release);
const ids = computed(() => ({
  dialog: dialogId.base,
  title: `${dialogId.base}-title`,
  fullname: `${dialogId.base}-fullname`,
  description: `${dialogId.base}-description`,
}));
const fullname = ref('')
const description = ref('')

const props = defineProps({
  learningpath: {
    type: Object,
    required: true,
  }
});

const emit = defineEmits([
  'save-edit-course',
]);

// updating changes and closing modal
const saveChanges = () => {
  store.commit('updatedCourseNode', {
    fullname: fullname.value,
    description: description.value,
    courseid: store.state.nodecourse[0],
  })
  emit('save-edit-course', {
    fullname: fullname.value,
    description: description.value,
  });
}

// watch values from selected node
watch(() => store.state.nodecourse, (newValue) => {
  if (
    store.state.node.course_node_id_description &&
    store.state.node.course_node_id_description[newValue]
  ) {
    fullname.value = store.state.node.course_node_id_description[newValue].fullname
    description.value = store.state.node.course_node_id_description[newValue].description
  } else {
    const foundcourse = findCourseByNodeId(newValue)
    fullname.value = foundcourse.fullname
    description.value = stripHtmlTags(foundcourse.summary)
  }
});

// The summary as text, parsed outside the page (local_adele #21).
function stripHtmlTags(html) {
  return htmlToText(html);
}

function findCourseByNodeId(nodeId) {
  return store.state.availablecourses.find(course => course.course_node_id.includes(nodeId[0]));
}

</script>

<style scoped>


</style>
