// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gpl.org/licenses/>.

/**
 * Texts of the detail panel, loaded through core/str in the page language.
 *
 * They arrive raw, as get_string() returns them without a parameter: {@see fill} puts the
 * values of one activity or section into their placeholders.
 *
 * @module     local_datacurso_heatmap/local/detail_panel/strings
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getStrings} from 'core/str';

/** @var {Object<string, string>} String identifiers keyed by the name the panel uses. */
const KEYS = {
    nodata: 'nodata',
    percent: 'percent',
    reachlabel: 'detail:reachlabel',
    reachsub: 'detail:reachsub',
    avgtimelabel: 'detail:avgtimelabel',
    avgtimesub: 'detail:avgtimesub',
    scrolllabel: 'detail:scrolllabel',
    scrollnodata: 'detail:scrollnodata',
    frustrationlabel: 'detail:frustrationlabel',
    cohortreachlabel: 'detail:cohortreachlabel',
    cohorthigh: 'cohort:high',
    cohortrisk: 'cohort:risk',
    sectionnotyet: 'detail:sectionnotyet',
    intervenesent: 'intervention:sentbutton',
    intervenesend: 'intervention:sendbutton',
    intervenesendone: 'intervention:sendbuttonone',
    intervenelabel: 'intervention:sendbuttonlabel',
    intervenelabelone: 'intervention:sendbuttonlabelone',
    intervenenone: 'intervention:norecipientsbutton',
    intervenenonenote: 'intervention:norecipientsnote',
    insection: 'detail:insection',
};

/**
 * Load every text of the panel.
 *
 * @return {Promise<Object<string, string>>} The texts keyed by the names of {@see KEYS}.
 */
export const loadDetailStrings = async() => {
    const names = Object.keys(KEYS);
    const requests = names.map(name => ({key: KEYS[name], component: 'local_datacurso_heatmap'}));
    const values = await getStrings(requests);
    const strings = {};
    names.forEach((name, index) => {
        strings[name] = values[index];
    });
    return strings;
};

/**
 * Replace every occurrence of one placeholder token.
 *
 * @param {string} text Text holding the token.
 * @param {string} token Placeholder token, e.g. '{$a}'.
 * @param {string|number} value Value to put in its place.
 * @return {string} The text with the token replaced.
 */
const replaceToken = (text, token, value) => {
    const parts = text.split(token);
    const replacement = String(value);
    return parts.join(replacement);
};

/**
 * Put values into a raw string's placeholders: `{$a}` for a single value, `{$a->name}` for a
 * named one, and the plain `{name}` tokens some of these strings use.
 *
 * @param {string} template Raw string.
 * @param {string|number|Object<string, string|number>} values A single value, or values by name.
 * @return {string} The filled string.
 */
export const fill = (template, values) => {
    if (typeof values !== 'object' || values === null) {
        return replaceToken(template, '{$a}', values);
    }
    let text = template;
    Object.keys(values).forEach(name => {
        text = replaceToken(text, `{$a->${name}}`, values[name]);
        text = replaceToken(text, `{${name}}`, values[name]);
    });
    return text;
};
