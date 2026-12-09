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
 * The quick read of the Summary tab: one sentence on one line, cut with an ellipsis when it does not
 * fit, with a "more" button that shows the whole sentence. Without JavaScript the sentence simply wraps.
 *
 * @module     local_datacurso_heatmap/summary
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const REGION = '[data-region="summary-quickread"]';

/**
 * Initialise the quick read.
 */
export const init = () => {
    const region = document.querySelector(REGION);
    const text = region ? region.querySelector('[data-region="quickread-text"]') : null;
    const button = region ? region.querySelector('[data-action="quickread-toggle"]') : null;
    if (!text || !button || region.dataset.initialised) {
        return;
    }
    region.dataset.initialised = '1';
    let expanded = false;

    /**
     * Cut the sentence to one line when it does not fit, and offer "more" only then. It is measured
     * on one line, so it is cut first and released again when it fits.
     */
    const fit = () => {
        if (expanded) {
            return;
        }
        text.dataset.collapsed = 'true';
        const overflows = text.scrollWidth > text.clientWidth;
        text.dataset.collapsed = overflows ? 'true' : 'false';
        button.hidden = !overflows;
    };

    button.setAttribute('aria-expanded', 'false');
    button.addEventListener('click', () => {
        expanded = !expanded;
        text.dataset.collapsed = expanded ? 'false' : 'true';
        button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        button.textContent = expanded ? button.dataset.labelLess : button.dataset.labelMore;
    });
    window.addEventListener('resize', fit);
    fit();
};
