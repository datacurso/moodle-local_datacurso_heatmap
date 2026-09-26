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
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

/**
 * Same-origin, module-ID based activity map for teachers.
 *
 * @module local_datcursoheatmap/report
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Initialise the activity map. Stored CSS selectors are never interpreted.
 *
 * @param {Object} config Authorized aggregate metrics and localized labels.
 */
export const init = config => {
    const root = document.querySelector('[data-region="datcursoheatmap-report"]');
    if (!root || root.dataset.initialised) {
        return;
    }
    root.dataset.initialised = '1';
    const frame = root.querySelector('[data-region="course-preview"]');
    const error = root.querySelector('[data-region="frame-error"]');
    const loading = root.querySelector('[data-region="frame-loading"]');
    const empty = root.querySelector('[data-region="frame-empty"]');
    const expected = new URL(config.courseurl, window.location.href);
    const metrics = new Map();
    let maximum = 0;
    config.modules.forEach(metric => {
        const cmid = Number(metric.cmid);
        const clicks = Number(metric.clicks);
        if (Number.isSafeInteger(cmid) && cmid > 0 && Number.isFinite(clicks) && clicks >= 0) {
            metrics.set(cmid, clicks);
            maximum = Math.max(maximum, clicks);
        }
    });
    let observer = null;
    let resizeobserver = null;
    let repaint = null;
    let resize = null;
    let previewdoc = null;
    const disconnect = () => {
        if (observer) {
            observer.disconnect();
        }
        if (resizeobserver) {
            resizeobserver.disconnect();
        }
        if (resize) {
            window.removeEventListener('resize', resize);
            if (previewdoc) {
                previewdoc.removeEventListener('load', resize, true);
            }
        }
        previewdoc = null;
        if (repaint !== null) {
            window.cancelAnimationFrame(repaint);
            repaint = null;
        }
    };
    const unavailable = () => {
        frame.hidden = true;
        loading.hidden = true;
        empty.hidden = true;
        error.textContent = config.frameerror;
        error.hidden = false;
        disconnect();
    };
    // Validate the URL before reading or repainting any embedded course content.
    const authorized = () => {
        const location = new URL(frame.contentWindow.location.href);
        return location.origin === window.location.origin && location.origin === expected.origin &&
            location.pathname === expected.pathname &&
            location.searchParams.get('id') === String(config.courseid) &&
            location.searchParams.get('datcursoheatmappreview') === '1';
    };
    const timeout = window.setTimeout(unavailable, 15000);
    const install = () => {
        window.clearTimeout(timeout);
        disconnect();
        frame.hidden = true;
        try {
            if (!authorized()) {
                unavailable();
                return;
            }
            const doc = frame.contentDocument;
            const content = doc && doc.querySelector('.course-content');
            if (!doc || !doc.body || !content) {
                unavailable();
                return;
            }

            // Keep the real course DOM and its section handlers in place. Only its ancestor
            // branch is retained visually; sibling navigation, drawers and footer are hidden.
            const isolate = () => {
                doc.body.classList.add('datcursoheatmap-canvas');
                let ancestor = content.parentElement;
                while (ancestor) {
                    ancestor.classList.add('datcursoheatmap-path');
                    if (ancestor === doc.body) {
                        break;
                    }
                    ancestor = ancestor.parentElement;
                }
                doc.documentElement.classList.add('datcursoheatmap-document');
            };
            isolate();
            let style = doc.getElementById('datcursoheatmap-style');
            if (!style) {
                style = doc.createElement('style');
                style.id = 'datcursoheatmap-style';
                style.textContent = '.datcursoheatmap-document{height:auto!important;min-height:0!important;}' +
                    '.datcursoheatmap-canvas.datcursoheatmap-path,' +
                    '.datcursoheatmap-canvas .datcursoheatmap-path{' +
                    'display:block!important;position:static!important;float:none!important;' +
                    'width:100%!important;max-width:none!important;height:auto!important;' +
                    'min-height:0!important;max-height:none!important;margin:0!important;padding:0!important;' +
                    'border:0!important;box-shadow:none!important;transform:none!important;overflow:visible!important;}' +
                    '.datcursoheatmap-canvas .datcursoheatmap-path > :not(.datcursoheatmap-path):not(.course-content),' +
                    '.datcursoheatmap-canvas.datcursoheatmap-path > :not(.datcursoheatmap-path):not(.course-content)' +
                    '{display:none!important;}' +
                    '.datcursoheatmap-canvas .course-content{' +
                    '--datcursoheatmap-ready:1;margin:0!important;padding:.5rem!important;}' +
                    '.datcursoheatmap-canvas .datcursoheatmap-module{position:relative;' +
                    'outline:3px solid var(--datcursoheatmap-colour);outline-offset:-3px;' +
                    'background:linear-gradient(110deg,var(--datcursoheatmap-wash),transparent)!important;}' +
                    '.datcursoheatmap-canvas .datcursoheatmap-module::after{content:attr(data-datcursoheatmap-label);' +
                    'display:block;padding:.25rem .5rem;margin:.25rem;font-size:.8rem;' +
                    'background:#fff;color:#111;border:1px solid #767676;border-radius:.25rem;' +
                    'width:max-content;max-width:100%;pointer-events:none;}';
                doc.head.appendChild(style);
            }

            // Sandbox restrictions remain. Ordinary links and forms cannot leave this map,
            // while section anchors and collapse controls keep their existing behaviour.
            const preventNavigation = event => {
                const link = event.target.closest ? event.target.closest('a[href]') : null;
                if (!link) {
                    return;
                }
                const href = link.getAttribute('href');
                if (!href || !href.startsWith('#')) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                }
            };
            doc.addEventListener('click', preventNavigation, true);
            doc.addEventListener('auxclick', preventNavigation, true);
            doc.addEventListener('submit', event => {
                event.preventDefault();
                event.stopImmediatePropagation();
            }, true);

            const fit = () => {
                // Content, not document/viewport height, avoids feedback growth. Only extreme
                // courses hit the safety cap; ordinary courses scroll in the parent report.
                const measured = Math.max(content.scrollHeight, content.getBoundingClientRect().height);
                const height = Math.max(160, Math.min(120000, Math.ceil(measured) + 24));
                if (Number.isFinite(height) && frame.style.height !== height + 'px') {
                    frame.style.height = height + 'px';
                }
                // Inline reset also works before a previously cached theme stylesheet expires.
                frame.style.minHeight = '0';
            };
            const paint = () => {
                repaint = null;
                try {
                    if (!authorized() || doc.querySelector('.course-content') !== content) {
                        unavailable();
                        return;
                    }
                    isolate();
                    // A CSP rejection of an inline style does not have to throw on appendChild.
                    // Confirm that our isolation stylesheet is active before revealing the map.
                    if (doc.defaultView.getComputedStyle(content).getPropertyValue('--datcursoheatmap-ready').trim() !== '1') {
                        unavailable();
                        return;
                    }
                    const activities = content.querySelectorAll('li.activity, [data-for="cmitem"]');
                    activities.forEach(element => {
                        const idmatch = /^module-(\d+)$/.exec(element.id);
                        const cmid = Number(idmatch ? idmatch[1] : element.dataset.cmid || element.dataset.id);
                        if (!Number.isSafeInteger(cmid) || cmid <= 0) {
                            return;
                        }
                        const clicks = metrics.get(cmid) || 0;
                        const intensity = maximum > 0 ? Math.min(1, clicks / maximum) : 0;
                        const hue = Math.round(210 * (1 - intensity));
                        element.classList.add('datcursoheatmap-module');
                        element.style.setProperty('--datcursoheatmap-colour', `hsl(${hue}, 75%, 43%)`);
                        element.style.setProperty('--datcursoheatmap-wash', `hsla(${hue}, 85%, 60%, 0.24)`);
                        element.dataset.datcursoheatmapLabel = `${config.clicklabel}: ${clicks}`;
                    });
                    empty.hidden = activities.length > 0;
                    // Measure only after display:none is removed, without flashing the course.
                    frame.style.visibility = 'hidden';
                    frame.hidden = activities.length === 0;
                    if (activities.length > 0) {
                        fit();
                    }
                    frame.style.visibility = '';
                    loading.hidden = true;
                    error.hidden = true;
                } catch (exception) {
                    unavailable();
                }
            };
            resize = () => {
                if (repaint === null) {
                    repaint = window.requestAnimationFrame(paint);
                }
            };
            paint();
            if (!error.hidden) {
                return;
            }
            // Paint writes attributes only, so it cannot retrigger this child-list observer.
            observer = new MutationObserver(resize);
            observer.observe(doc.body, {childList: true, subtree: true});
            if (typeof ResizeObserver !== 'undefined') {
                resizeobserver = new ResizeObserver(resize);
                resizeobserver.observe(content);
            }
            // Fallback for older browsers and late-loading images without ResizeObserver.
            window.addEventListener('resize', resize);
            doc.addEventListener('load', resize, true);
            previewdoc = doc;
        } catch (exception) {
            // CSP/X-Frame-Options and foreign-origin documents remain respected.
            unavailable();
        }
    };
    frame.addEventListener('load', install);
    frame.addEventListener('error', unavailable);
    // Moodle may load the AMD module after the frame's initial load event.
    try {
        if (frame.contentDocument && frame.contentDocument.readyState === 'complete' &&
                frame.contentWindow.location.href !== 'about:blank') {
            install();
        }
    } catch (exception) {
        unavailable();
    }
    window.addEventListener('pagehide', () => {
        window.clearTimeout(timeout);
        disconnect();
    }, {once: true});
};
