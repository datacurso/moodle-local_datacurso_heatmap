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

namespace local_datacurso_heatmap\external;

/**
 * An assistant finds the right Heatmap function with the search of Jedomi.
 *
 * Jedomi (local_jedomi) is optional: the test is skipped when it is not installed. It runs the real
 * search (the one behind the ws_search tool) over the Heatmap functions with the keywords the model
 * sends for each question of a teacher or manager, and the expected function must be the first
 * result the model sees.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class jedomi_search_discovery_test extends \advanced_testcase {
    /** @var string Prefix of the function names. */
    private const PREFIX = 'local_datacurso_heatmap_';

    /**
     * Questions, the English keywords the model writes for them and the function they must find.
     *
     * @return array
     */
    public static function questions_provider(): array {
        $rows = [
            ['¿Qué actividades visitan menos mis estudiantes?', 'activities students visit least reach', 'get_course_map'],
            ['¿A qué hora estudian mis alumnos?', 'what hour of the day students study active', 'get_activity_calendar'],
            ['compare this month with last month', 'compare periods before after engagement', 'compare_periods'],
            ['dame el informe del curso en PDF', 'course report PDF download', 'get_course_story'],
            ['¿cómo va la categoría?', 'category institutional summary participation', 'get_institutional_summary'],
            [
                '¿Qué porcentaje de mis estudiantes participó este mes?',
                'percentage students participated active',
                'get_report_overview',
            ],
            ['¿Qué hallazgos tiene mi curso?', 'course findings problems cold activities', 'get_findings'],
            [
                '¿Cuántos estudiantes abrieron el foro de la semana 3?',
                'students opened one activity detail forum',
                'get_activity_detail',
            ],
            ['What days of the week are students most active?', 'weekday calendar days students active', 'get_activity_calendar'],
            [
                '¿Mejoró la participación después de cambiar la sección 2?',
                'participation improved after change compare',
                'compare_periods',
            ],
            ['¿Qué secciones pierden estudiantes y por qué?', 'sections students drop causes review', 'get_findings'],
            ['¿Qué actividades generan más frustración?', 'activities frustration students struggle', 'get_course_map'],
            ['¿Cuánto tiempo pasan leyendo el material?', 'active time scroll depth reading material', 'get_course_map'],
            ['How is the final quiz doing?', 'quiz activity detail students reached views', 'get_activity_detail'],
            ['¿Cuándo debería publicar el anuncio?', 'best time publish announcement schedule', 'get_activity_calendar'],
            [
                '¿Cuántos cursos de mi categoría tienen poca actividad?',
                'courses category low activity status',
                'get_institutional_summary',
            ],
            ['Give me the story of the course as Excel', 'course story Excel file', 'get_course_story'],
            ['Resumen del compromiso del grupo B', 'engagement overview group students active', 'get_report_overview'],
            ['¿Hay diferencia entre los de notas altas y los de riesgo?', 'gap high grades students at risk', 'get_findings'],
            ['Engagement last week versus the week before', 'engagement last week versus compare trend', 'compare_periods'],
            [
                'Show student participation across the whole site',
                'site-wide participation all courses institutional',
                'get_institutional_summary',
            ],
            ['¿En qué tareas entregan sin abrir el material?', 'assignments submitted without opening material', 'get_findings'],
            ['¿Cuál es el recurso menos visto de mi curso?', 'resource least viewed views reach worst', 'get_course_map'],
            ['Is anyone active on weekends?', 'weekend weekday hour activity calendar', 'get_activity_calendar'],
            ['Resumen del curso en PDF para el coordinador', 'course summary report PDF file', 'get_course_story'],
            ['¿Cuáles son las horas pico de conexión?', 'peak hours students online', 'get_activity_calendar'],
            ['¿Cuántos alumnos de mi grupo participaron?', 'how many students group took part', 'get_report_overview'],
            ['¿Qué debería revisar primero en mi curso?', 'what to review first low reach causes', 'get_findings'],
            ['Quiero ver visitas y alcance de cada recurso', 'views reach every resource', 'get_course_map'],
            ['¿Cómo cambió el uso del curso antes y después de la actualización?', 'change before after update', 'compare_periods'],
            ['Ranking de profesores de la categoría', 'ranking teachers category', 'get_institutional_summary'],
        ];
        $cases = [];
        foreach ($rows as [$question, $query, $function]) {
            $cases[$question] = [$query, self::PREFIX . $function];
        }
        return $cases;
    }

    /**
     * The names of every function the plugin declares.
     *
     * @return string[]
     */
    private function declared_names(): array {
        $functions = [];
        require(__DIR__ . '/../../db/services.php');
        return array_keys($functions);
    }

    /**
     * Register the current descriptions and run the search of Jedomi.
     *
     * @param string $query Keywords of the model.
     * @return string[] Names of the functions found, best first.
     */
    private function search(string $query): array {
        global $CFG;
        require_once($CFG->dirroot . '/lib/upgradelib.php');
        external_update_descriptions('local_datacurso_heatmap');
        $cache = \cache::make('local_jedomi', 'schema_cache');
        $cache->purge();
        // Mark the index of the whole site as built: only the Heatmap functions are described, on demand.
        $cache->set('_ws_index_built_v2', time());
        $found = \local_jedomi\schema\ws_indexer::search($query, $this->declared_names(), 8);
        return array_column($found, 'name');
    }

    /**
     * The search of Jedomi gives the function the question needs as the first result.
     *
     * @dataProvider questions_provider
     * @param string $query Keywords of the model.
     * @param string $expected Function the question needs.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('questions_provider')]
    public function test_the_expected_function_is_the_first_result(string $query, string $expected): void {
        $this->resetAfterTest();
        if (!class_exists(\local_jedomi\schema\ws_indexer::class)) {
            $this->markTestSkipped('local_jedomi is not installed.');
        }

        $names = $this->search($query);

        $this->assertNotEmpty($names, 'The search found nothing');
        $this->assertSame($expected, $names[0], 'Results: ' . implode(', ', $names));
    }
}
