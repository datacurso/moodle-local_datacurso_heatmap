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

namespace local_datacurso_heatmap\local\ai;

use core_external\external_api;
use core_external\external_description;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_datacurso_heatmap\local\availability;

/**
 * The Heatmap tools an AI assistant can register: one per read-only report analysis function.
 * The functions of the report page (refresh, polls, follow-ups) are never tools.
 *
 * Nothing here depends on the assistant. Each tool is built from its function's own declaration
 * (`db/services.php` for the description and the capability, `execute_parameters()` for the JSON
 * Schema of its arguments), so a tool never says something different from its function. Running a
 * tool runs the function as the current user, and the function checks everything again on its
 * own: {@see self::is_available()} only decides to whom the assistant offers the tool.
 *
 * A tool can also be a local one ({@see self::LOCAL_TOOLS}): a class that follows the external
 * function contract but is not declared in `db/services.php`, so it is not a web service and is
 * run in process here, with the same parameter validation and answer cleaning.
 *
 * @package local_datacurso_heatmap
 * @copyright 2026 DataCurso
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class tool_catalog {
    /** @var string Prefix of every web service function of the plugin. */
    private const FUNCTION_PREFIX = 'local_datacurso_heatmap_';

    /** @var string[] Functions offered as tools, in the order of `db/services.php`. */
    private const TOOL_FUNCTIONS = [
        'local_datacurso_heatmap_get_report_overview',
        'local_datacurso_heatmap_get_course_map',
        'local_datacurso_heatmap_get_findings',
        'local_datacurso_heatmap_compare_periods',
        'local_datacurso_heatmap_get_activity_calendar',
        'local_datacurso_heatmap_get_activity_detail',
        'local_datacurso_heatmap_get_institutional_summary',
    ];

    /**
     * @var array Tools run in process and never declared as web service functions, in the format of
     * a `db/services.php` declaration. Function name => declaration.
     */
    public const LOCAL_TOOLS = [
        'local_datacurso_heatmap_get_course_story' => [
            'classname' => \local_datacurso_heatmap\external\get_course_story::class,
            'description' => 'Heatmap course story: builds the "story of the course" report (PDF or Excel) of a period '
                . 'from the fixed templates of the plugin, and returns a short summary and a download link for the current '
                . 'teacher. Use it when the teacher asks for the course report or the story of the course '
                . 'as a file. Always give the teacher the downloadurl exactly as it is, as a Markdown link '
                . 'written [downloadlabel](downloadurl), with the downloadlabel text exactly as it is (it is already in the '
                . 'language of the user: never translate or reword it); never change the link and never recalculate or '
                . 'reword the figures of the file. Each link is for one format, period and group only: whenever the teacher asks '
                . 'for another format, period or group, call this tool again with the new values and give the new downloadurl; '
                . 'never build, edit or reuse a link from an earlier answer. '
                . 'When meta.pending is true the data is still being prepared: call it again in a minute.',
            'type' => 'read',
            'capabilities' => 'local/datacurso_heatmap:viewreport',
        ],
    ];

    /** @var string Prefix of every tool name. */
    private const TOOL_PREFIX = 'heatmap_';

    /** @var string Capability of the course report. */
    private const COURSE_CAPABILITY = 'local/datacurso_heatmap:viewreport';

    /** @var string Capability of the institutional view. */
    private const INSTITUTIONAL_CAPABILITY = 'local/datacurso_heatmap:viewinstitutional';

    /**
     * Every tool: the functions of `db/services.php` in their order, then the local tools.
     *
     * @return array<string, array{name: string, function: string, classname: string, description: string,
     *      capability: string, scope: string, type: string, parameters: array}> Keyed by tool name.
     */
    public static function tools(): array {
        $tools = [];
        $functions = self::declared_functions() + self::LOCAL_TOOLS;
        foreach ($functions as $function => $declaration) {
            $name = self::TOOL_PREFIX . substr($function, strlen(self::FUNCTION_PREFIX));
            $capability = (string) $declaration['capabilities'];
            $tools[$name] = [
                'name' => $name,
                'function' => $function,
                'classname' => (string) $declaration['classname'],
                'description' => (string) $declaration['description'],
                'capability' => $capability,
                'scope' => $capability === self::INSTITUTIONAL_CAPABILITY ? 'institutional' : 'course',
                'type' => (string) ($declaration['type'] ?? ''),
                'parameters' => self::schema($declaration['classname']::execute_parameters()),
            ];
        }
        return $tools;
    }

    /**
     * One tool in the OpenAI function-calling format.
     *
     * @param string $name Tool name.
     * @return array{type: string, function: array{name: string, description: string, parameters: array}}
     * @throws \moodle_exception When the tool does not exist.
     */
    public static function definition(string $name): array {
        $tool = self::tool($name);
        return [
            'type' => 'function',
            'function' => [
                'name' => $tool['name'],
                'description' => $tool['description'],
                'parameters' => $tool['parameters'],
            ],
        ];
    }

    /**
     * Whether a tool only reads: its function (or local tool) is declared with the type read.
     * The assistant asks the user to confirm any other tool before it runs.
     *
     * @param string $name Tool name.
     * @return bool
     * @throws \moodle_exception When the tool does not exist.
     */
    public static function is_read_only(string $name): bool {
        return self::tool($name)['type'] === 'read';
    }

    /**
     * Whether the assistant should offer a tool to a user on a page.
     *
     * A course tool needs the report capability and the course AI setting; in a course (or one of
     * its activities) the heatmap must also be available there, and anywhere else (the site page,
     * a chat outside Moodle, a scheduled agent) the user must be able to see the report of at
     * least one course. The institutional tool needs the institutional AI setting and its
     * capability in that context, or, outside any category or course, in at least one category.
     * Unknown tools are never offered.
     *
     * @param string $name Tool name.
     * @param int $userid User id.
     * @param \context $context Context the assistant is used in.
     * @return bool
     */
    public static function is_available(string $name, int $userid, \context $context): bool {
        $tools = self::tools();
        if (!isset($tools[$name])) {
            return false;
        }
        if ($tools[$name]['scope'] === 'institutional') {
            return ai_access::allows_institutional($userid) && self::institutional_available($context, $userid);
        }
        if (!ai_access::allows_course($userid)) {
            return false;
        }
        $coursecontext = $context->get_course_context(false);
        if ($coursecontext) {
            return self::course_available($coursecontext, $userid);
        }
        return (bool) get_user_capability_course(self::COURSE_CAPABILITY, $userid, false, '', '', 1);
    }

    /**
     * Run a tool: its web service function as the current user, with the parameters validated,
     * missing ones filled with their defaults and the answer cleaned to the declared structure.
     *
     * @param string $name Tool name.
     * @param array $args Arguments by parameter name.
     * @return array The function's answer.
     * @throws \moodle_exception When the tool does not exist, an argument is invalid or the
     *      function refuses the user.
     */
    public static function run(string $name, array $args): array {
        $tool = self::tool($name);
        if (isset(self::LOCAL_TOOLS[$tool['function']])) {
            return self::run_local($tool['classname'], $args);
        }
        $info = external_api::external_function_info($tool['function']);
        $params = external_api::validate_parameters($info->parameters_desc, $args);
        $result = call_user_func_array([$info->classname, $info->methodname], array_values($params));
        return external_api::clean_returnvalue($info->returns_desc, $result);
    }

    /**
     * Run a local tool like a web service function: parameters validated, the answer cleaned.
     *
     * @param string $classname Class of the tool, an external_api with execute().
     * @param array $args Arguments by parameter name.
     * @return array
     */
    private static function run_local(string $classname, array $args): array {
        $description = $classname::execute_parameters();
        $params = external_api::validate_parameters($description, $args);
        $values = array_values($params);
        $result = $classname::execute(...$values);
        $returns = $classname::execute_returns();
        return external_api::clean_returnvalue($returns, $result);
    }

    /**
     * One tool, or an exception when it does not exist.
     *
     * @param string $name Tool name.
     * @return array
     * @throws \moodle_exception
     */
    private static function tool(string $name): array {
        $tools = self::tools();
        if (!isset($tools[$name])) {
            throw new \moodle_exception('invalidparameter', 'debug', '', null, 'Unknown Heatmap tool: ' . $name);
        }
        return $tools[$name];
    }

    /**
     * Whether a course tool can be used in one course.
     *
     * @param \context $coursecontext Course context.
     * @param int $userid User id.
     * @return bool
     */
    private static function course_available(\context $coursecontext, int $userid): bool {
        if (!has_capability(self::COURSE_CAPABILITY, $coursecontext, $userid)) {
            return false;
        }
        $course = get_course($coursecontext->instanceid);
        return availability::is_enabled((int) $course->id, (int) $course->category);
    }

    /**
     * Whether the institutional tool can be used in a context.
     *
     * @param \context $context Context the assistant is used in.
     * @param int $userid User id.
     * @return bool
     */
    private static function institutional_available(\context $context, int $userid): bool {
        if (has_capability(self::INSTITUTIONAL_CAPABILITY, $context, $userid)) {
            return true;
        }
        if ($context->get_course_context(false) || $context->contextlevel == CONTEXT_COURSECAT) {
            return false;
        }
        [$categories] = get_user_capability_contexts(self::INSTITUTIONAL_CAPABILITY, true, $userid, true, '', '', '', '', 1);
        return !empty($categories);
    }

    /**
     * The declarations of `db/services.php` of the functions offered as tools.
     *
     * @return array Function name => declaration.
     */
    private static function declared_functions(): array {
        $functions = [];
        include(__DIR__ . '/../../../db/services.php');
        $tools = array_flip(self::TOOL_FUNCTIONS);
        return array_intersect_key($functions, $tools);
    }

    /**
     * JSON Schema of a function's parameters.
     *
     * @param external_function_parameters $parameters Parameters of the function.
     * @return array{type: string, properties: array, required: string[]}
     */
    private static function schema(external_function_parameters $parameters): array {
        $properties = [];
        $required = [];
        foreach ($parameters->keys as $key => $description) {
            $properties[$key] = self::property($description);
            if ($description->required === VALUE_REQUIRED) {
                $required[] = $key;
            }
        }
        return ['type' => 'object', 'properties' => $properties, 'required' => $required];
    }

    /**
     * JSON Schema of one parameter.
     *
     * @param external_description $description Parameter description.
     * @return array
     */
    private static function property(external_description $description): array {
        if ($description instanceof external_multiple_structure) {
            return ['type' => 'array', 'description' => $description->desc, 'items' => self::property($description->content)];
        }
        if ($description instanceof external_single_structure) {
            return ['type' => 'object', 'description' => $description->desc, 'properties' => array_map(
                [self::class, 'property'],
                $description->keys
            )];
        }
        $property = ['type' => self::json_type($description), 'description' => $description->desc];
        if ($description->required === VALUE_DEFAULT) {
            $property['default'] = $description->default;
        }
        return $property;
    }

    /**
     * JSON type of a scalar parameter.
     *
     * @param external_description $description Parameter description.
     * @return string
     */
    private static function json_type(external_description $description): string {
        if (!$description instanceof external_value) {
            return 'string';
        }
        if ($description->type === PARAM_INT) {
            return 'integer';
        }
        if ($description->type === PARAM_FLOAT) {
            return 'number';
        }
        if ($description->type === PARAM_BOOL) {
            return 'boolean';
        }
        return 'string';
    }
}
