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

namespace local_datacurso_heatmap\local;

/**
 * Backing logic for `docs.php`: the admin-only viewer/downloader for the two model documents this
 * plugin ships (`docs/consent-notice.*.md`, `docs/dpia-template.*.md`), so an admin on a hosted site
 * (no filesystem access) can actually read and download them instead of following a plain repo path
 * (student-consent change, task 2).
 *
 * Kept as a plain static class, separate from `docs.php`, so the whitelist, the language fallback
 * and the rendering can be unit-tested without a real HTTP request -- same split as
 * {@see \local_datacurso_heatmap\local\export\request} for `export.php`.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class docs {
    /** @var string[] The only doc keys this page will ever serve. */
    public const ALLOWED = ['consent-notice', 'dpia-template'];

    /**
     * Guard every entry point: only a user with `moodle/site:config` may view or download either
     * doc. Throws {@see \required_capability_exception} otherwise (core's own exception, so a
     * non-admin gets the standard "access denied" page).
     *
     * @return void
     */
    public static function require_access(): void {
        require_capability('moodle/site:config', \context_system::instance());
    }

    /**
     * Resolve a doc key to an on-disk path, trying `$lang` (default `current_language()`) first,
     * then its parent and base languages, and falling back to `en`. Rejects anything not in
     * {@see self::ALLOWED} -- this is the actual security boundary, not `PARAM_ALPHAEXT` alone,
     * since that param type would just as happily clean an unrelated filename.
     *
     * @param string $doc One of {@see self::ALLOWED}.
     * @param string|null $lang Language to try first; null means `current_language()`. Exposed as a
     *      parameter (rather than always reading `current_language()`) so the fallback path can be
     *      exercised in tests without depending on which language packs are installed.
     * @return array{path:string, lang:string} The resolved file and the language it was found in.
     */
    public static function resolve(string $doc, ?string $lang = null): array {
        if (!in_array($doc, self::ALLOWED, true)) {
            throw new \moodle_exception('invalidrequest', 'local_datacurso_heatmap');
        }

        foreach (self::candidate_languages($lang ?? current_language()) as $candidate) {
            $path = self::path($doc, $candidate);
            if (is_readable($path)) {
                return ['path' => $path, 'lang' => $candidate];
            }
        }
        throw new \moodle_exception('invalidrequest', 'local_datacurso_heatmap');
    }

    /**
     * Languages to try, in order: the language itself, its installed parent languages, its base
     * language (`es` for `es_mx`, even when that variant pack is not installed) and English last.
     *
     * @param string $lang Requested language code.
     * @return string[] Unique, filesystem-safe language codes.
     */
    private static function candidate_languages(string $lang): array {
        $lang = clean_param($lang, PARAM_SAFEDIR);
        $candidates = [$lang];
        if ($lang !== '') {
            $dependencies = get_string_manager()->get_language_dependencies($lang);
            $candidates = array_merge($candidates, array_reverse($dependencies));
            $candidates[] = explode('_', $lang)[0];
        }
        $candidates[] = 'en';
        return array_values(array_unique(array_filter($candidates, fn($code) => $code !== '')));
    }

    /**
     * Resolve and render a doc as sanitised HTML.
     *
     * @param string $doc One of {@see self::ALLOWED}.
     * @param string|null $lang See {@see self::resolve()}.
     * @return array{html:string, path:string, lang:string}
     */
    public static function render(string $doc, ?string $lang = null): array {
        $resolved = self::resolve($doc, $lang);
        $content = file_get_contents($resolved['path']);
        $html = format_text($content, FORMAT_MARKDOWN, [
            'context' => \context_system::instance(),
            'noclean' => false,
        ]);

        return $resolved + ['html' => $html];
    }

    /**
     * The lang string key for a doc's page/link title (dashes are not valid in string
     * identifiers, so `consent-notice` -> `consentnotice`).
     *
     * @param string $doc One of {@see self::ALLOWED}.
     * @return string The `get_string()` key, without the component.
     */
    public static function title_key(string $doc): string {
        return 'docs:title:' . str_replace('-', '', $doc);
    }

    /**
     * Absolute path for a doc/language pair (no existence check).
     *
     * @param string $doc Doc key.
     * @param string $lang Language code.
     * @return string
     */
    private static function path(string $doc, string $lang): string {
        global $CFG;
        return $CFG->dirroot . '/local/datacurso_heatmap/docs/' . $doc . '.' . $lang . '.md';
    }
}
