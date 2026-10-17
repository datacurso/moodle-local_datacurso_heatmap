<?php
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
 * Admin-only viewer/downloader for the model consent-notice and DPIA-template docs shipped in
 * `docs/*.md` (student-consent change, task 2). A hosted site's admin has no filesystem access, so
 * the Privacidad status panel used to show a plain, unopenable repo path; this page renders the
 * doc for the current language (falling back to English) and offers a raw ".md" download.
 *
 * @package    local_datacurso_heatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php'); // Needed by send_file() below.

use local_datacurso_heatmap\local\docs;

require_login();
docs::require_access();

$doc = required_param('doc', PARAM_ALPHAEXT);
$download = optional_param('download', 0, PARAM_BOOL);

// The page context must be set before anything formats text: docs::render() calls format_text(),
// which needs $PAGE->context.
$PAGE->set_url(new moodle_url('/local/datacurso_heatmap/docs.php', ['doc' => $doc]));
$PAGE->set_context(context_system::instance());

// Both the whitelist check and the language-fallback lookup happen here; an unknown/unreadable
// $doc throws moodle_exception('invalidrequest'), same as every other bad request in this plugin.
$rendered = docs::render($doc);
$title = get_string(docs::title_key($doc), 'local_datacurso_heatmap');

$PAGE->set_pagelayout('admin');
$PAGE->set_title($title);
$PAGE->set_heading($title);

if ($download) {
    send_file($rendered['path'], basename($rendered['path']), 0, 0, false, true, 'text/markdown');
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo html_writer::div($rendered['html'], 'local-datacurso-heatmap-docs-content');
echo html_writer::div(
    html_writer::link(
        new moodle_url('/local/datacurso_heatmap/docs.php', ['doc' => $doc, 'download' => 1]),
        get_string('docs:download', 'local_datacurso_heatmap'),
        ['class' => 'btn btn-secondary']
    ),
    'local-datacurso-heatmap-docs-download mt-3'
);
echo $OUTPUT->footer();
