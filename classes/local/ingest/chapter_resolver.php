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

namespace local_datacurso_heatmap\local\ingest;

/**
 * Keeps a visit's book chapter only when it is a chapter of that visit's own book.
 *
 * The chapter comes from the browser, so it is untrusted: a chapter of another book, a deleted
 * chapter or a chapter on an activity that is not a book is dropped (the visit is still kept, as
 * time on the activity as a whole).
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class chapter_resolver {
    /**
     * Replace every chapter that does not belong to its visit's book with 0 (none).
     *
     * @param int $courseid Validated course.
     * @param array $visits Output of {@see segment_folder::fold()}.
     * @return array The same visits, each with a trusted chapter id (0 = none).
     */
    public static function resolve(int $courseid, array $visits): array {
        global $DB, $USER;

        $chapterids = array_column($visits, 'chapterid');
        $chapterids = array_filter($chapterids);
        $chapterids = array_unique($chapterids);
        $chapterids = array_values($chapterids);
        if (!$chapterids) {
            return $visits;
        }
        $modinfo = get_fast_modinfo($courseid, $USER->id);
        $modules = $modinfo->get_cms();
        $bookofchapter = $DB->get_records_list('book_chapters', 'id', $chapterids, '', 'id, bookid');
        foreach ($visits as $visitid => $visit) {
            if (!$visit['chapterid']) {
                continue;
            }
            $trusted = self::is_chapter_of_its_book($visit, $modules, $bookofchapter);
            if (!$trusted) {
                $visits[$visitid]['chapterid'] = 0;
            }
        }
        return $visits;
    }

    /**
     * Whether a visit's chapter belongs to the book the visit is about.
     *
     * @param array $visit One folded visit with a chapter.
     * @param \cm_info[] $modules Course module information for this student.
     * @param \stdClass[] $bookofchapter Chapter id => record with its book id.
     * @return bool
     */
    private static function is_chapter_of_its_book(array $visit, array $modules, array $bookofchapter): bool {
        $cm = null;
        if ($visit['cmid'] !== null) {
            $cm = $modules[$visit['cmid']] ?? null;
        }
        $chapter = $bookofchapter[$visit['chapterid']] ?? null;
        if (!$cm || $cm->modname !== 'book' || !$chapter) {
            return false;
        }
        return (int) $chapter->bookid === (int) $cm->instance;
    }
}
