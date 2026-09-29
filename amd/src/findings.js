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
 * Finding cards (spec P2, item 3 UI/UX round 4: every card opens a CONSISTENT detail drawer, not
 * just the ones naming a real activity):
 * - An activity finding (`data-cmid`, cmid > 0) jumps to that activity's own map cell and clicks
 *   it, reusing local_datacurso_heatmap/map's own click handling (which already dispatches
 *   `dchm:select` with `type: 'cm'` and updates aria-pressed/keyboard focus) rather than
 *   re-implementing selection here.
 * - A course-page finding (`data-cmid="0"`) has no map cell to click at all (the course page is
 *   not part of the course map's own tree) -- it dispatches `dchm:select` with `type:
 *   'coursepage'` directly.
 * - A section finding (`data-section-id`, no `data-cmid`) dispatches `dchm:select` with `type:
 *   'section'`, carrying that finding's own already-rendered text along so the drawer can show
 *   the SPECIFIC finding that was clicked (a section can have more than one finding card).
 * - A card with neither (should not normally happen) is left non-interactive: nothing here ever
 *   navigates to or acts on the course either way (spec P1/Report Never Navigates, reused for P2).
 *
 * A11y fix (tech debt): the card itself is a plain `<li>` (list semantics preserved for assistive
 * tech); the real interactive element is the `<button type="button">` templates/findings.mustache
 * nests inside it (`data-region="finding-button"`, present only when `hastarget`) -- a native
 * button gives keyboard activation (Enter/Space) and focus handling for free, so this module only
 * ever wires a single `click` listener, never a manual `tabIndex`/`role`/`keydown` shim.
 *
 * @module     local_datacurso_heatmap/findings
 * @copyright  2026 DataCurso
 * @license    http://www.gpl.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Initialise finding-card interactivity.
 */
export const init = () => {
    const root = document.querySelector('[data-region="datacurso-heatmap-report"]');
    if (!root || root.dataset.findingsInitialised) {
        return;
    }
    const cards = Array.from(root.querySelectorAll('[data-region="finding-card"]'));
    if (!cards.length) {
        return;
    }
    root.dataset.findingsInitialised = '1';

    cards.forEach(card => {
        const button = card.querySelector('[data-region="finding-button"]');
        const hascmid = card.dataset.cmid !== undefined;
        const hassection = card.dataset.sectionId !== undefined;
        if (!button || (!hascmid && !hassection)) {
            return;
        }

        button.addEventListener('click', () => {
            if (hassection) {
                const textnode = card.querySelector('.local-datacurso-heatmap-finding-text');
                root.dispatchEvent(new CustomEvent('dchm:select', {
                    detail: {
                        type: 'section',
                        id: card.dataset.sectionId,
                        text: textnode ? textnode.textContent : '',
                    },
                }));
                return;
            }
            if (card.dataset.cmid === '0') {
                root.dispatchEvent(new CustomEvent('dchm:select', {detail: {type: 'coursepage', id: 0}}));
                return;
            }
            const cell = root.querySelector(`[data-region="map-cm"][data-cmid="${card.dataset.cmid}"]`);
            if (!cell) {
                return;
            }
            if (typeof cell.scrollIntoView === 'function') {
                cell.scrollIntoView({block: 'center'});
            }
            cell.click();
        });
    });
};
