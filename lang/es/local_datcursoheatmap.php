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

/**
 * Spanish strings for DataCurso Heatmap.
 *
 * @package    local_datcursoheatmap
 * @copyright  2026 DataCurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
defined('MOODLE_INTERNAL') || die();

$string['ainotconfigured'] = 'DataCurso IA todavía no está conectado. Implementá el proveedor para habilitar el análisis.';
$string['analysisbutton'] = 'Solicitar análisis DataCurso IA';
$string['analysisheading'] = 'Análisis DataCurso IA';
$string['applyfilters'] = 'Aplicar filtros';
$string['clicks'] = 'Clics en actividades';
$string['datcursoheatmap:track'] = 'Registrar las propias interacciones con el curso';
$string['datcursoheatmap:viewreport'] = 'Ver mapas de calor agregados del curso';
$string['datefrom'] = 'Desde';
$string['dateto'] = 'Hasta';
$string['errorbusy'] = 'Se está procesando otro lote. Volvé a intentarlo en unos segundos.';
$string['errorratelimit'] = 'Se alcanzó el límite de interacciones. Volvé a intentarlo en unos segundos.';
$string['frameempty'] = 'Este curso no tiene actividades para mostrar.';
$string['frameloading'] = 'Cargando mapa de actividades…';
$string['frameunavailable'] = 'No se pudo mostrar el mapa de actividades. El formato del curso, el tema o las políticas de seguridad pueden no admitir esta vista.';
$string['groupfilter'] = 'Grupo';
$string['heathigh'] = 'Alta';
$string['heatlegend'] = 'Intensidad relativa de clics';
$string['heatlow'] = 'Baja / sin clics registrados';
$string['iframetitle'] = 'Mapa de actividades';
$string['invaliddates'] = 'Elegí fechas válidas en formato AAAA-MM-DD, en orden y con un intervalo máximo de 366 días.';
$string['invalidgroup'] = 'No tenés acceso al grupo seleccionado.';
$string['invalidrequest'] = 'La solicitud no es válida.';
$string['maxscroll'] = 'Profundidad máxima del documento (%)';
$string['metricnotice'] = 'El tiempo considera páginas visibles y enfocadas hasta 30 segundos de inactividad. El tiempo y el scroll de la página del curso no se asignan a actividades individuales. La entrega depende del navegador y no está garantizada.';
$string['nogroups'] = 'No hay grupos accesibles. No se muestran datos de interacción.';
$string['pluginname'] = 'DataCurso Heatmap';
$string['previewnotice'] = 'Secciones y actividades del curso visibles para vos como docente. Los colores representan clics registrados, no el rendimiento del estudiante. Las actividades no se abren desde este mapa.';
$string['reporttitle'] = 'Reporte DataCurso Heatmap';
$string['summaryheading'] = 'Resumen de interacciones';
$string['visibletime'] = 'Segundos activos estimados';
$string['privacy:metadata:logs'] = 'Eventos de interacción recopilados para los mapas de calor agregados del curso.';
$string['privacy:metadata:logs:courseid'] = 'El curso donde se produjo la interacción.';
$string['privacy:metadata:logs:userid'] = 'El estudiante autenticado que realizó la interacción.';
$string['privacy:metadata:logs:cmid'] = 'El identificador de la actividad; vacío para métricas de la página del curso.';
$string['privacy:metadata:logs:eventid'] = 'Un identificador aleatorio del evento para deduplicar reintentos de red.';
$string['privacy:metadata:logs:event_type'] = 'El tipo de interacción: clic, scroll o tiempo.';
$string['privacy:metadata:logs:element_selector'] = 'Un identificador canónico de la actividad o página; nunca contenido arbitrario.';
$string['privacy:metadata:logs:value'] = 'La cantidad de clics, el porcentaje máximo de scroll o los segundos activos estimados.';
$string['privacy:metadata:logs:timecreated'] = 'La fecha y hora en que el servidor recibió el evento.';
$string['privacy:export:logs'] = 'Interacciones con el curso';
$string['task:purge_logs'] = 'Eliminar registros de interacción de más de 90 días';
