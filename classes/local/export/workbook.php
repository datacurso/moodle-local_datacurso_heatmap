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
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <http://www.gnu.org/licenses/>.

namespace local_datacurso_heatmap\local\export;

defined('MOODLE_INTERNAL') || die();

use PhpOffice\PhpSpreadsheet\IOFactory;

// {@see \MoodleExcelWorkbook} is a legacy global core never autoloads (no PSR-4 namespace, no
// classmap entry) -- and unlike a plain `new \pdf(...)` call, `extends \MoodleExcelWorkbook`
// below needs the parent class to exist at CLASS-DECLARATION time, when this file is first
// included, not merely by the time a method runs. It must therefore be required here, at file
// scope, before the class declaration -- the exact same library every core report that writes
// xlsx already pulls in (e.g. `grade/export/xls`).
global $CFG;
require_once($CFG->libdir . '/excellib.class.php');

/**
 * A {@see \MoodleExcelWorkbook} that can {@see self::save()} straight to a file (design D6/D8):
 * {@see \MoodleExcelWorkbook::close()} always emits HTTP headers and streams to `php://output`
 * itself, which is untestable and wrong for a writer that must hand a plain file path to
 * `send_file()`. This subclass never calls close() at all -- it drives the SAME protected
 * `$objspreadsheet` (stable across 4.5-5.1) through its own IOFactory writer instead.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class workbook extends \MoodleExcelWorkbook {
    /**
     * Create one worksheet, as an {@see export\worksheet} (freeze-panes capable) rather than the
     * plain core wrapper.
     *
     * @param string $name Sheet name (silently truncated/sanitised to <=31 chars by the parent).
     * @return worksheet
     */
    public function add_worksheet($name = ''): worksheet {
        return new worksheet($name, $this->objspreadsheet);
    }

    /**
     * Round-3 item 4: set the workbook's own Title/Subject document properties, so a viewer shows
     * something meaningful instead of "Untitled Spreadsheet". {@see \MoodleExcelWorkbook} exposes
     * no such method itself; {@see self::$objspreadsheet} (protected, inherited) is the SAME
     * PhpOffice\PhpSpreadsheet\Spreadsheet {@see self::add_worksheet()} already reaches directly.
     *
     * @param string $title Document title.
     * @param string $subject Document subject.
     * @return void
     */
    public function set_properties(string $title, string $subject): void {
        $properties = $this->objspreadsheet->getProperties();
        $properties->setTitle($title);
        $properties->setSubject($subject);
    }

    /**
     * Write the workbook to a plain xlsx file on disk. Never emits any HTTP header.
     *
     * @param string $path Destination file path (design: inside {@see make_request_directory()}).
     * @return void
     */
    public function save(string $path): void {
        foreach ($this->objspreadsheet->getAllSheets() as $sheet) {
            $sheet->setSelectedCells('A1');
        }
        $this->objspreadsheet->setActiveSheetIndex(0);
        $writer = IOFactory::createWriter($this->objspreadsheet, 'Xlsx');
        $writer->save($path);
    }
}
