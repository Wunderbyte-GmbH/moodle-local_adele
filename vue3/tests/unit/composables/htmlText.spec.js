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

import { htmlToText } from '../../../composables/htmlText';

// local_adele #21: the course summary shown in the node dialog (ModalCourse) is reduced to its
// text without any of its markup running.
describe('htmlToText', () => {
  afterEach(() => {
    jest.restoreAllMocks();
    delete window.__adelexss;
  });

  it('returns the text of the fragment', () => {
    expect(htmlToText('<p>Kurs <b>A</b> &amp; B</p>')).toBe('Kurs A & B');
  });

  it('returns an empty text for nothing', () => {
    expect(htmlToText('')).toBe('');
    expect(htmlToText(null)).toBe('');
    expect(htmlToText(undefined)).toBe('');
  });

  it('parses outside the page: no element of the page document is created', () => {
    const create = jest.spyOn(document, 'createElement');
    expect(htmlToText('<img src="x" onerror="window.__adelexss=1">Text')).toBe('Text');
    expect(create).not.toHaveBeenCalled();
  });

  it('runs neither scripts nor handlers of the fragment', async () => {
    htmlToText('<script>window.__adelexss=1</script><img src="x" onerror="window.__adelexss=2">'
      + '<svg onload="window.__adelexss=3"></svg>');
    await new Promise((resolve) => setTimeout(resolve, 20));
    expect(window.__adelexss).toBeUndefined();
  });
});
