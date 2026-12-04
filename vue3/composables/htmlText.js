// This file is part of Moodle - http://moodle.org/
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
 * The text of an HTML fragment, without its markup.
 *
 * Parsed in a separate, inert document (DOMParser): nothing in it runs or loads. Setting
 * innerHTML on an element of the page's document - also a detached one - starts loading
 * images, so an onerror handler in the fragment would run (local_adele #21).
 *
 * @param {string|null|undefined} html
 * @returns {string}
 */
export function htmlToText(html) {
  if (html === null || html === undefined || html === '') {
    return '';
  }
  const doc = new DOMParser().parseFromString(String(html), 'text/html');
  return doc.body ? (doc.body.textContent || '') : '';
}
