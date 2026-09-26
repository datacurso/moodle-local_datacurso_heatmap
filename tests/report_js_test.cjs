// This file is part of Moodle - http://moodle.org/
// GPL v3 or later. Copyright 2026 DataCurso.

/**
 * Standalone report regression tests using only Node.js standard-library modules.
 * Run: node --test public/local/datcursoheatmap/tests/report_js_test.cjs
 * No build, browser, Moodle installation or third-party packages are required.
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const pluginroot = path.resolve(__dirname, '..');
const source = fs.readFileSync(path.join(pluginroot, 'amd/src/report.js'), 'utf8');
const runtime = fs.readFileSync(path.join(pluginroot, 'amd/build/report.min.js'), 'utf8');
const previewurl = 'https://example.test/course/view.php?id=42&datcursoheatmappreview=1';

/** Minimal browser fixture that records painting, navigation handlers and DOM scans. */
const fixture = (href = previewurl, options = {}) => {
    const node = () => ({
        dataset: {}, children: [],
        classList: {values: new Set(), add(value) { this.values.add(value); }},
    });
    const styles = {};
    const element = {
        id: 'module-7',
        dataset: {},
        classList: {add() {}},
        style: {setProperty(name, value) { styles[name] = value; }},
    };
    const events = {};
    const error = {hidden: true};
    const loading = {hidden: false};
    const empty = {hidden: true};
    const body = node();
    const wrapper = node();
    const content = node();
    const chrome = node();
    body.children = [chrome, wrapper];
    wrapper.parentElement = body;
    wrapper.children = [content, node()];
    content.parentElement = wrapper;
    content.scrollHeight = 900;
    content.getBoundingClientRect = () => ({height: content.scrollHeight});
    const state = {scans: 0, styles, element, events, error, loading, empty, body, content, wrapper, chrome,
        raf: [], timeouts: [], observers: [], resizeObservers: [], windowEvents: {}, frameEvents: {}};
    content.querySelectorAll = selector => {
        assert.equal(selector, 'li.activity, [data-for="cmitem"]');
        state.scans++;
        return options.noactivities ? [] : [element];
    };
    const doc = {
        body,
        defaultView: {
            getComputedStyle(target) {
                assert.equal(target, content);
                state.styleCheckedWhileHidden = state.frame.hidden || state.frame.style.visibility === 'hidden';
                return {getPropertyValue(name) {
                    assert.equal(name, '--datcursoheatmap-ready');
                    return options.blockedstyle ? '' : '1';
                }};
            },
        },
        documentElement: node(),
        head: {appendChild(style) { state.css = style.textContent; }},
        readyState: 'complete',
        addEventListener(name, callback) { events[name] = callback; },
        removeEventListener(name) { delete events[name]; },
        getElementById() { return null; },
        createElement() { return {}; },
        querySelector(selector) { assert.equal(selector, '.course-content'); return options.missingcontent ? null : content; },
        querySelectorAll: content.querySelectorAll,
    };
    const frame = {
        hidden: true,
        style: {},
        contentWindow: {location: {href}, addEventListener() {}, removeEventListener() {}},
        contentDocument: doc,
        addEventListener(name, callback) { state.frameEvents[name] = callback; },
    };
    state.frame = frame;
    state.doc = doc;
    const root = {
        dataset: {},
        querySelector(selector) {
            return selector.includes('course-preview') ? frame : selector.includes('frame-loading') ? loading :
                selector.includes('frame-empty') ? empty : error;
        },
    };
    const environment = {
        document: {querySelector() { return root; }},
        window: {
            location: {
                href: 'https://example.test/local/datcursoheatmap/view.php?courseid=42',
                origin: 'https://example.test',
            },
            setTimeout(callback) { state.timeouts.push(callback); return 1; },
            clearTimeout() {},
            cancelAnimationFrame() {},
            requestAnimationFrame(callback) { state.raf.push(callback); return 2; },
            addEventListener(name, callback) { state.windowEvents[name] = callback; },
            removeEventListener(name) { delete state.windowEvents[name]; },
        },
        MutationObserver: class {
            constructor(callback) { this.callback = callback; state.observers.push(this); }
            observe(target, settings) { this.target = target; this.settings = settings; }
            disconnect() { this.disconnected = true; }
        },
    };
    if (!options.noresizeobserver) {
        environment.ResizeObserver = class {
            constructor(callback) { this.callback = callback; state.resizeObservers.push(this); }
            observe(target) { this.target = target; }
            disconnect() { this.disconnected = true; }
        };
    }
    const config = {
        courseid: 42,
        courseurl: 'https://example.test/course/view.php?id=42',
        modules: [{cmid: 7, clicks: 10, element_selector: '#must-never-be-interpreted'}],
        clicklabel: 'Clicks',
        frameerror: 'Blocked preview',
    };
    return {state, environment, config};
};

/** Evaluate the directly authored AMD distribution without RequireJS or compilation. */
const loadAmd = environment => {
    let exports;
    vm.runInNewContext(runtime, {
        ...environment,
        URL,
        Map,
        define(name, dependencies, factory) {
            assert.equal(name, 'local_datcursoheatmap/report');
            assert.equal(dependencies.length, 0);
            exports = factory();
        },
    }, {filename: 'report.min.js'});
    assert.equal(typeof exports.init, 'function');
    return exports;
};

/** Temporarily provide browser globals to the actual imported source ES module. */
const inBrowser = (environment, callback) => {
    const originals = new Map();
    Object.entries(environment).forEach(([key, value]) => {
        originals.set(key, Object.getOwnPropertyDescriptor(globalThis, key));
        Object.defineProperty(globalThis, key, {value, configurable: true, writable: true});
    });
    try {
        return callback();
    } finally {
        originals.forEach((descriptor, key) => {
            if (descriptor) {
                Object.defineProperty(globalThis, key, descriptor);
            } else {
                delete globalThis[key];
            }
        });
    }
};

/** Remove only indentation, blank lines and standalone comments, preserving code strings. */
const normalizeFunction = fn => fn.toString().split(/\r?\n/)
    .map(line => line.trim())
    .filter(line => line && !line.startsWith('//'))
    .join('\n');

const main = async() => {
    // Import the actual ES source unchanged; the data URL simply avoids package type assumptions.
    const sourceexports = await import(`data:text/javascript;base64,${Buffer.from(source).toString('base64')}`);
    const run = (implementation, href, callback, options = {}) => {
        const {state, environment, config} = fixture(href, options);
        inBrowser(environment, () => {
            const implementationexports = implementation === 'source ES' ? sourceexports : loadAmd(environment);
            implementationexports.init(config);
            callback(state);
        });
    };

    for (const implementation of ['source ES', 'runtime AMD']) {
        test(`${implementation}: paints activity by cmid rather than stored selector`, () => {
            run(implementation, previewurl, state => {
                assert.equal(state.scans, 1);
                assert.equal(state.styles['--datcursoheatmap-colour'], 'hsl(0, 75%, 43%)');
                assert.equal(state.error.hidden, true);
            });
        });

        test(`${implementation}: displays localized numeric click label`, () => {
            run(implementation, previewurl, state => {
                assert.equal(state.element.dataset.datcursoheatmapLabel, 'Clicks: 10');
            });
        });

        test(`${implementation}: isolates activity content without moving it or exposing Moodle chrome`, () => {
            run(implementation, previewurl, state => {
                assert.equal(state.body.classList.values.has('datcursoheatmap-canvas'), true);
                assert.equal(state.wrapper.classList.values.has('datcursoheatmap-path'), true);
                assert.equal(state.chrome.classList.values.has('datcursoheatmap-path'), false);
                assert.equal(state.content.parentElement, state.wrapper);
                assert.match(state.css, /\.datcursoheatmap-path\s*>\s*:not\(\.datcursoheatmap-path\):not\(\.course-content\)/);
                assert.match(state.css, /display:none!important/);
                assert.equal(state.loading.hidden, true);
                assert.equal(state.frame.hidden, false);
            });
        });

        test(`${implementation}: fits content height and responds to ResizeObserver without observing paint attributes`, () => {
            run(implementation, previewurl, state => {
                assert.equal(state.frame.style.height, '924px');
                assert.equal(state.frame.style.minHeight, '0');
                assert.equal(state.resizeObservers[0].target, state.content);
                assert.equal(state.observers[0].settings.attributes, undefined);
                state.content.scrollHeight = 1200;
                state.resizeObservers[0].callback();
                state.raf.shift()();
                assert.equal(state.frame.style.height, '1224px');
                state.windowEvents.pagehide();
                assert.equal(state.resizeObservers[0].disconnected, true);
                assert.equal(state.observers[0].disconnected, true);
                assert.equal(state.events.load, undefined);
            });
        });

        test(`${implementation}: resize work coalesces and extreme content is height bounded`, () => {
            run(implementation, previewurl, state => {
                state.content.scrollHeight = 1000000;
                state.resizeObservers[0].callback();
                state.resizeObservers[0].callback();
                state.observers[0].callback();
                assert.equal(state.raf.length, 1);
                state.raf.shift()();
                assert.equal(state.frame.style.height, '120000px');
                state.content.scrollHeight = 0;
                state.windowEvents.resize();
                state.raf.shift()();
                assert.equal(state.frame.style.height, '160px');
            });
        });

        test(`${implementation}: revalidates authorization and fails closed on a changed iframe URL`, () => {
            run(implementation, previewurl, state => {
                state.frame.contentWindow.location.href = 'https://example.test/course/view.php?id=99';
                state.observers[0].callback();
                state.raf.shift()();
                assert.equal(state.error.hidden, false);
                assert.equal(state.frame.hidden, true);
                assert.equal(state.scans, 1, 'no additional content scans after authorization changes');
            });
        });

        test(`${implementation}: timeout fails closed before the iframe finishes loading`, () => {
            run(implementation, 'about:blank', state => {
                state.timeouts[0]();
                assert.equal(state.error.hidden, false);
                assert.equal(state.frame.hidden, true);
                assert.equal(state.loading.hidden, true);
                assert.equal(state.scans, 0);
            });
        });

        test(`${implementation}: resizes after content mutation and window resize without ResizeObserver`, () => {
            run(implementation, previewurl, state => {
                state.content.scrollHeight = 1500;
                state.observers[0].callback();
                state.raf.shift()();
                assert.equal(state.frame.style.height, '1524px');
                state.content.scrollHeight = 700;
                state.windowEvents.resize();
                state.raf.shift()();
                assert.equal(state.frame.style.height, '724px');
            }, {noresizeobserver: true});
        });

        test(`${implementation}: missing course content fails closed instead of showing full Moodle`, () => {
            run(implementation, previewurl, state => {
                assert.equal(state.frame.hidden, true);
                assert.equal(state.error.hidden, false);
                assert.equal(state.loading.hidden, true);
                assert.equal(state.scans, 0);
            }, {missingcontent: true});
        });

        test(`${implementation}: blocked isolation CSS fails closed even when appendChild succeeds`, () => {
            run(implementation, previewurl, state => {
                assert.equal(state.frame.hidden, true);
                assert.equal(state.error.hidden, false);
                assert.equal(state.loading.hidden, true);
                assert.equal(state.scans, 0);
                assert.equal(state.styleCheckedWhileHidden, true);
            }, {blockedstyle: true});
        });

        test(`${implementation}: confirms isolation CSS before revealing the initial iframe`, () => {
            run(implementation, previewurl, state => {
                assert.equal(state.styleCheckedWhileHidden, true);
                assert.match(state.css, /--datcursoheatmap-ready:1/);
            });
        });

        test(`${implementation}: no activities displays empty state without exposing an empty nested window`, () => {
            run(implementation, previewurl, state => {
                assert.equal(state.frame.hidden, true);
                assert.equal(state.empty.hidden, false);
                assert.equal(state.loading.hidden, true);
                assert.equal(state.error.hidden, true);
            }, {noactivities: true});
        });

        test(`${implementation}: load failure hides the frame and loading state`, () => {
            run(implementation, previewurl, state => {
                state.frameEvents.error();
                assert.equal(state.frame.hidden, true);
                assert.equal(state.error.hidden, false);
                assert.equal(state.loading.hidden, true);
            });
        });

        test(`${implementation}: blocks links and submissions while allowing local anchors`, () => {
            run(implementation, previewurl, state => {
                const dispatch = (type, href) => {
                    let prevented = false;
                    let stopped = false;
                    state.events[type]({
                        target: {closest() { return {getAttribute() { return href; }}; }},
                        preventDefault() { prevented = true; },
                        stopImmediatePropagation() { stopped = true; },
                    });
                    return {prevented, stopped};
                };
                assert.deepEqual(dispatch('click', '/mod/page/view.php?id=7'), {prevented: true, stopped: true});
                assert.deepEqual(dispatch('auxclick', 'https://other.test/'), {prevented: true, stopped: true});
                assert.deepEqual(dispatch('submit', ''), {prevented: true, stopped: true});
                assert.deepEqual(dispatch('click', '#section-1'), {prevented: false, stopped: false});
            });
        });

        for (const [reason, href] of [
            ['foreign origin', 'https://other.test/course/view.php?id=42&datcursoheatmappreview=1'],
            ['foreign course', 'https://example.test/course/view.php?id=99&datcursoheatmappreview=1'],
            ['foreign path', 'https://example.test/login/index.php?id=42&datcursoheatmappreview=1'],
            ['absent preview marker', 'https://example.test/course/view.php?id=42'],
        ]) {
            test(`${implementation}: rejects ${reason} without scanning DOM`, () => {
                run(implementation, href, state => {
                    assert.equal(state.scans, 0);
                    assert.equal(state.error.hidden, false);
                    assert.equal(state.error.textContent, 'Blocked preview');
                    assert.equal(state.element.dataset.datcursoheatmapLabel, undefined);
                    assert.equal(state.frame.hidden, true);
                });
            });
        }
    }

    test('source/runtime init implementation parity excluding indentation and standalone comments', () => {
        const {environment} = fixture();
        assert.equal(normalizeFunction(sourceexports.init), normalizeFunction(loadAmd(environment).init));
    });

    test('template is a hidden-until-ready activity canvas without the Open course action', () => {
        const template = fs.readFileSync(path.join(pluginroot, 'templates/report.mustache'), 'utf8');
        assert.doesNotMatch(template, /opencourse|href="\{\{courseurl\}\}"/);
        assert.match(template, /<iframe[^>]*\shidden[\s>]/);
        assert.match(template, /data-region="frame-loading"/);
        assert.match(template, /data-region="frame-empty"/);
        const css = fs.readFileSync(path.join(pluginroot, 'styles.css'), 'utf8');
        assert.doesNotMatch(css, /75vh|30rem/);
    });
};

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
