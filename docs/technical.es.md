# DataCurso Heatmap: referencia técnica

Este documento es para desarrolladores y administradores de sistemas. Describe la versión 1.0.2 (`2026102300`). Las mediciones de recursos se tomaron con la 1.0.0 y no se repitieron con la 1.0.2; consulte [Consumo de recursos](#consumo-de-recursos). El comportamiento para docentes y administradores está en [how-it-works.es.md](how-it-works.es.md).

[Read in English](technical.md)

## Contenido

- [Fuentes de datos](#fuentes-de-datos)
- [Flujo de datos](#flujo-de-datos)
- [Tablas de la base de datos](#tablas-de-la-base-de-datos)
- [Tareas programadas y ad hoc](#tareas-programadas-y-ad-hoc)
- [Cachés, eventos, mensajes, capacidades y hooks](#cachés-eventos-mensajes-capacidades-y-hooks)
- [Opciones que afectan la carga](#opciones-que-afectan-la-carga)
- [Consumo de recursos](#consumo-de-recursos)
- [Llamadas externas](#llamadas-externas)
- [API de privacidad](#api-de-privacidad)
- [Desinstalación](#desinstalación)
- [Compatibilidad probada](#compatibilidad-probada)

## Fuentes de datos

### (a) El tracker del navegador

**Dónde se inyecta.** `hook_callbacks::before_standard_head_html_generation()` atiende `\core\hook\output\before_standard_head_html_generation` (registrado en `db/hooks.php`) y llama a `local_datacurso_heatmap_inject_tracker()` en `lib.php`. El tracker se agrega solo si se cumple todo esto:

- el usuario inició sesión, no es invitado y el curso no es el curso del sitio,
- la sesión no es una sesión de "entrar como" (quien actúa como el estudiante nunca se registra como si fuera él),
- el seguimiento está habilitado y hay al menos un tipo de evento habilitado,
- el curso está disponible (`availability::is_enabled()`),
- el tipo de página empieza con `mod-` y la página tiene un módulo de curso,
- el usuario no cambió de rol, tiene una matriculación activa, tiene `track` y no tiene `viewreport`,
- el módulo es visible para el usuario y no se está borrando,
- el control de consentimiento permite al usuario (`consent::is_consented()`).

El servidor pasa `courseid`, `cmid`, `chapterid` (en la página de un libro, el capítulo en pantalla: el de la dirección de la página o el primer capítulo visible con el que abre el libro; 0 en las demás), `userid` (solo para identificar la copia en el navegador que se describe abajo), `sesskey`, `interval` (intervalo de envío en ms), `idle` (tiempo de inactividad en ms) y `types` (`lib.php`).

**Qué registra** (`amd/src/tracker.js`): un resumen por visita a la página, nunca una fila por gesto. Los clics no se registran.

| Campo | Significado |
|---|---|
| `visitid` | UUID aleatorio creado al cargar la página |
| `seq` | Número de segmento dentro de la visita, desde 1 |
| `cmid` | La actividad de la página, o nulo |
| `chapterid` | Solo en la página de un capítulo de libro: el capítulo en pantalla |
| `seconds` | Segundos activos enteros medidos en este segmento. El tiempo se acumula solo con la página visible y con foco, hasta `idle` ms después de la última interacción (scroll, pulsación del puntero, tecla o movimiento del mouse, contado como máximo una vez por segundo), y un segmento tiene como máximo 3600 |
| `scroll` | Punto más profundo alcanzado hasta el momento, como porcentaje de la página que estuvo en pantalla (0 a 100), o nulo si no creció desde el segmento anterior. Una página que entra entera en pantalla cuenta como 100 |
| `frustration` | Solo con el tipo `frustration` habilitado: como máximo 20 lecturas por segmento, cada una un `rageclick` (3 o más clics en menos de 1000 ms sobre el mismo elemento no interactivo dentro de `#region-main`, valor = tamaño de la ráfaga hasta 50) o un `deadclick` (valor 1), con un `element_kind` de una lista cerrada |

Sin el tipo `frustration`, el tracker no tiene ningún escuchador de clics. La frustración solo corre si existe la columna `element_kind` (`classes/local/config.php`, `frustration_schema_ready()`).

**Cuándo envía.** Mientras la página sigue abierta, cada intervalo de envío corre un envío de respaldo, solo si se midió algo nuevo; llama al servicio web con `core/ajax` (`amd/src/local/tracker/repository.js`). En `visibilitychange` a oculto y en `pagehide` envía la misma llamada a `lib/ajax/service.php` con `fetch` y `keepalive`, porque una solicitud de `core/ajax` no sobrevive a la página; si el navegador rechaza la solicitud con `keepalive`, `navigator.sendBeacon` lleva el mismo cuerpo. Lo medido desde el último envío se cierra en un segmento; un segmento ya transmitido no vuelve a cambiar y se reenvía igual hasta que el servidor lo confirma, así que los reintentos se guardan una sola vez. Como máximo 20 segmentos esperan confirmación; mientras la red sigue fallando, el tiempo nuevo se suma al segmento más reciente que todavía no se transmitió. Al salir de la página se envían todos los segmentos pendientes en una sola solicitud. Una respuesta `invalidparameter` descarta los segmentos. Una respuesta de inicio de sesión, clave de sesión, permiso, disponibilidad o consentimiento (`servicerequireslogin`, `requireloginerror`, `invalidsesskey`, `nopermissions`, `errornotavailable`, `errornoconsent`, `servicenotavailable`) los descarta y además detiene el tracker en esa página. Cualquier otra respuesta (error de red, `errorbusy`, `errorratelimit`, un error de base de datos) los conserva para el siguiente envío.

**Resúmenes sin enviar en el navegador.** Los segmentos pendientes también se guardan en `localStorage`, con la clave `local_datacurso_heatmap/pending/<userid>/<courseid>/<visitid>`, y se borran cuando el servidor los confirma. Si se sale de la página mientras el navegador indica que no hay conexión, no se intenta el beacon y los segmentos quedan guardados. La siguiente visita del mismo usuario al mismo curso los envía enseguida, con su id de visita y número de segmento originales, así que un beacon que sí llegó no se cuenta dos veces. Las entradas de más de 7 días, las mal formadas y las de otros usuarios o cursos nunca se envían; si el almacenamiento está bloqueado, lleno o en modo privado, solo se pierde esta protección. Lo guardado es el propio resumen: id de visita, segmento, actividad, segundos, scroll y, si está activada, las lecturas de frustración. El tiempo enviado después de un nuevo inicio de sesión se sigue recortando al tiempo real transcurrido desde el último informe de tiempo del usuario, así que el tiempo de una visita de una sesión anterior puede perderse en parte o del todo; su scroll se conserva.

**Carga.** Una llamada a la función de servicio web `local_datacurso_heatmap_save_visits`, tal como la envía `core/ajax`: un POST de JSON a `lib/ajax/service.php?sesskey=<sesskey>&info=local_datacurso_heatmap_save_visits&nosessionupdate=true`.

```
[{"index":0,"methodname":"local_datacurso_heatmap_save_visits",
  "args":{"courseid":<int>,"visits":"[{\"visitid\":\"<uuid v4>\",\"seq\":1,\"cmid\":123,\"seconds\":42,\"scroll\":87}, ...]"}}]
```

Los resúmenes viajan como un solo texto JSON (`visits`), así el ingestor valida los tipos exactos que envió el navegador. El envío al salir usa el mismo cuerpo; con `fetch` se envía como `application/json` y con `sendBeacon` como texto plano, que todos los navegadores aceptan para un beacon (`service.php` lee el cuerpo tal cual en los dos casos). `nosessionupdate` evita que un envío en segundo plano extienda la sesión, y que `core/ajax` lleve la página a la pantalla de inicio de sesión cuando la sesión terminó. No se envía ningún id de usuario.

**Controles del servidor** (`classes/external/save_visits.php`, `classes/local/visit_payload.php`, `classes/local/ingestor.php` y las clases que usa en `classes/local/ingest/`). La función está declarada en `db/services.php` como función AJAX de tipo `write`, con `loginrequired` y `readonlysession`:

1. `lib/ajax/service.php` verifica que haya sesión iniciada y la clave de sesión (`external_api::call_external_function()`), y valida los parámetros (`courseid` entero, `visits` texto).
2. `validate_context()` sobre el contexto del curso hace el inicio de sesión en el curso, y después `ingestor::require_tracking_access()`: no es el curso del sitio, sesión iniciada, no invitado, no "Acceder como", sin cambio de rol, no suspendido ni borrado, matriculación activa, tiene `track` y no tiene `viewreport`.
3. `visits` puede tener como máximo 32768 bytes y tiene que ser un arreglo JSON (`visit_payload::decode()`); si no, `invalidparameter`.
4. Se libera el bloqueo de sesión (`\core\session\manager::write_close()`). Con `$CFG->enable_read_only_sessions` activado, `readonlysession` hace que la solicitud nunca tome el bloqueo.
5. Como máximo 20 resúmenes (`ingestor::MAX_VISITS`). Se valida cada resumen (id de visita UUID, segmento entero positivo, segundos de 0 a 3600, scroll numérico o nulo, capítulo entero no negativo, como máximo 20 lecturas de frustración, cada una un `rageclick` o `deadclick` con un `element_kind` de texto) y se convierte en lecturas (tiempo, scroll y frustración) de esa visita y segmento (`ingest\visit_summary`). Si el seguimiento está deshabilitado, la solicitud se ignora y se devuelve 0. Después, disponibilidad del curso y luego consentimiento.
6. Se valida cada lectura (`ingest\reading_validator`): tipo conocido, valor numérico finito, un `cmid` nulo o que sea un módulo visible del curso que no se esté borrando (la frustración siempre necesita uno), `element_kind` de la lista cerrada en las lecturas de frustración (se valida, no se guarda). Rangos de valor: scroll 0 a 100, time 0,01 a 3600, rageclick 3 a 50, deadclick 1. Un resumen inválido rechaza toda la solicitud; los segmentos de una visita deben indicar la misma actividad. Un capítulo de libro que no es del propio libro de la visita se guarda como 0 (`ingest\chapter_resolver`).
7. Las lecturas de un tipo que el administrador deshabilitó se descartan después de validarlas, y el resto se suma por visita y segmento; una posición repetida dentro de la solicitud cuenta una vez (`ingest\segment_folder`).
8. Un bloqueo por usuario con 2 segundos de espera. La fila de la visita se busca por `(userid, visitid)`; los segmentos iguales o anteriores a su `lastseq` se omiten, así que un segmento reenviado no cambia nada (`ingest\visit_store`). El tiempo informado se recorta al tiempo real transcurrido desde el último informe de tiempo del usuario (`ingest\time_budget`), y el límite cuenta las filas de visita del usuario actualizadas en los últimos 60 segundos en todos sus cursos (`ingest\rate_limit`).
9. En una transacción, una visita nueva se inserta y una existente se actualiza en su lugar (suma el tiempo, conserva el scroll más profundo, suma la frustración y mueve `lastseq` y `timemodified`). El servidor pone `courseid`, `userid`, `timecreated` y `timemodified`.

Respuesta: `{"accepted":N}`, donde N cuenta las filas de visita creadas o actualizadas. Los errores llegan como excepciones de `service.php` con su código: `invalidparameter` para una lista mal formada, `servicerequireslogin`, `invalidsesskey`, `requireloginerror` o `nopermissions` para el acceso, `errornotavailable` y `errornoconsent`, `errorbusy` si el bloqueo está ocupado y `errorratelimit` si se superó el límite.

### (b) El log estándar de Moodle

`aggregator::stage_log()` (`classes/local/aggregator.php`) lee `{logstore_standard_log}` solo si `logstore_standard` es un lector habilitado (`logstore::is_enabled()`).

- **Marca de agua:** ids mayores que `wm_logid` con `timecreated <= ahora - 300`, ordenados por id, como máximo `aggregatebatch` filas por lote. La marca avanza hasta el id más alto del lote aunque ninguna fila cumpla los filtros de abajo.
- **Filas que cuentan como vista:** `contextlevel = CONTEXT_MODULE`, `crud = 'r'`, `target = 'course_module'`, `action = 'viewed'`, `anonymous = 0`, `userid > 0`, `realuserid IS NULL` (sin "entrar como"), `courseid > 1`, más los filtros de disponibilidad y consentimiento. Se agrupan por curso, cmid (`contextinstanceid`), usuario y día UTC, y se suman en `daily.views`.
- La etapa por hora lee el mismo filtro de vistas por cada hora cerrada (`aggregator::merge_hour()`), y la etapa de seguimiento lo usa para detectar regresos (`aggregator::mark_returns()`).

El reporte nunca lee el log estándar directamente. Lee los agregados del plugin (test `aggregator_test::test_report_never_queries_logstore`).

### (c) Libro de calificaciones

Se usa para los niveles de calificación de notas altas y en riesgo:

- `cohorts::compute()` lee el ítem de calificación del curso (`grade_items.itemtype = 'course'`) y `grade_grades.finalgrade`. El porcentaje es `(finalgrade - grademin) / (grademax - grademin) * 100`. Los estudiantes sin calificación final no están en ningún nivel.
- `course_revision::sync_grade_fingerprints()` guarda una huella de ese ítem (su `timemodified` y `needsupdate`, más `MAX(timemodified)` y `COUNT(id)` de sus calificaciones) para los cursos que se van a preparar. Si cambia, las instantáneas del curso pasan a estar desactualizadas.

### (d) Herramienta de políticas (`tool_policy`)

Se lee solo con el consentimiento activado (`classes/local/consent.php`). El plugin lee `tool_policy.currentversionid`, `tool_policy_acceptances.status` de esa versión (`consent::status()`, `consent::sql_filter()`) y `tool_policy_versions.optional` para el panel de estado (`consent::policy_state()`). Observa `\tool_policy\event\acceptance_created` y `acceptance_updated` (`db/events.php`); un estado 0 en la versión actual encola `consent_withdrawn_adhoc`, y un estado 1 que cambia a quién cuenta el reporte (una nueva aceptación tras un retiro, o una primera aceptación en modo requerido; una primera aceptación en modo objeción no cambia nada) encola `consent_accepted_adhoc`, que invalida las fotos de los cursos del usuario dentro del alcance del consentimiento (`observer::consent_acceptance_changed()`), porque una foto no se entera sola de un cambio de consentimiento. La reconstrucción nunca corre en la solicitud del usuario.

### (e) Duraciones de cuestionarios, lecciones y H5P

Un libro guarda el tiempo y el scroll por capítulo. El ingestor conserva el `chapterid` de una visita solo si es un capítulo del propio libro de esa visita (cualquier otro se guarda como 0, el libro entero), y la combinación escribe la visita de un capítulo en la fila diaria de ese capítulo en lugar de la fila `chapterid` 0 del libro. Por eso sumar las filas diarias de una actividad sigue dando sus totales, y todos los reportes que agrupan por actividad y usuario leen las mismas cifras que antes. La matriz del reporte agrega, para un libro, sus cifras por capítulo (`report.php`, `compute_chapters_multi()`), que el panel de detalle lista.

El tiempo activo de los cuestionarios, las lecciones y las actividades H5P sale de las duraciones propias de Moodle, no del tracker del navegador (`aggregator.php`, `DURATION_MODULES` y `stage_durations()`). Cada ejecución de la combinación suma, en el día UTC en que terminaron, los intentos de cuestionario terminados (`{quiz_attempts}`, estado `finished`, `preview = 0`, `timefinish - timestart`), los temporizadores de lección completados (`{lesson_timer}`, `completed = 1`, `lessontime - starttime`) y los intentos de H5P (`{h5pactivity_attempts}`, `duration > 0`). Una duración cuenta como máximo un día. La estimación del navegador para esas actividades se deja afuera, y la primera ejecución empieza en la marca de agua del log del navegador, así que ningún tiempo se cuenta dos veces. El consentimiento y la disponibilidad se aplican igual que en las otras etapas.

### (f) Entregas

El hallazgo "entregó sin ver el material" lee las primeras entregas de `{assign_submission}` (estado `submitted`, sin tareas en equipo) y de `{quiz_attempts}` (estado `finished`, `preview = 0`) (`findings::first_submissions()`).

## Flujo de datos

```mermaid
flowchart TD
    B["Tracker del navegador<br/>amd/src/tracker.js"] -->|"core/ajax en cada intervalo,<br/>keepalive o beacon al salir"| S["servicio web save_visits<br/>ingestor"]
    S --> L[("local_datacurso_heatmap_logs<br/>una fila por visita")]
    LS[("logstore_standard_log<br/>course_module viewed")] --> A
    L --> A["aggregate_task cada 15 min<br/>aggregator::run<br/>marcas de agua, margen 300 s"]
    A --> D[("daily<br/>por usuario, cm, día UTC")]
    A --> H[("hourly<br/>por curso, grupo, hora")]
    A --> R[("crev<br/>datarev, dirty")]
    A --> P["etapa de precálculo de instantáneas"]
    D --> P
    H --> P
    P --> SN[("snap<br/>vistas preparadas")]
    V["view.php, export.php, resumen"] --> SN
    V -->|"vista faltante"| G["compute_guard<br/>armado en línea o ad hoc"]
    G --> SN
    N["institutional_build_task 03:15"] --> SN
    N --> C[("catsnap<br/>por categoría")]
    I["institutional.php"] --> C
    PU["purge_logs 03:xx"] -->|"retención"| L
    PU --> D
    PU --> H
```

1. **Ingesta.** El tracker envía lotes de segmentos de visita. Cada visita es una fila en `local_datacurso_heatmap_logs`, que se inserta con su primer segmento y se actualiza en su lugar a medida que llegan los siguientes.
2. **Agregación.** `aggregate_task` corre cada 15 minutos (`db/tasks.php`) y llama a `aggregator::run()` con un plazo de `aggregatetimelimit` segundos (`aggregate_task::execute()`). Con un bloqueo que no espera:
   - combina las filas crudas por encima de `wm_rawid` y las del log estándar por encima de `wm_logid`, en ambos casos solo hasta `ahora - 300` segundos (`aggregator::SAFETY_MARGIN_SECONDS`), en lotes de `aggregatebatch` filas, hasta que no queda nada o se llega al plazo menos una reserva. La reserva es el mínimo entre 30 s y el 25% del presupuesto, y se guarda para la etapa de instantáneas,
   - combina las horas cerradas en `hourly`, como máximo 168 horas por ejecución (`aggregator::HOURLY_MAX_PER_RUN`, `aggregator::stage_hourly()`),
   - marca los regresos de los seguimientos y cierra los que tienen más de 7 días de datos ya ingeridos (`aggregator::close_interventions()`),
   - incrementa `crev.datarev` de cada curso cuyos datos cambiaron, dentro de la misma transacción de la combinación (`course_revision::bump()`),
   - corre la etapa de precálculo de instantáneas con el tiempo que queda (`snapshot_builder::run_stage()`).
   Cada combinación y el avance de su marca de agua se confirman en una sola transacción, así que una nueva ejecución nunca cuenta dos veces (test `aggregator_test::test_rerun_same_batch_no_double_count`).
3. **Instantáneas.** `snapshot_builder::run_stage()` toma los cursos cuyo reporte se vio dentro de `snapshotkeepdays` y que están marcados o no se armaron hoy, primero los más marcados y vistos más recientemente, sincroniza su huella de calificaciones y arma el paquete estándar de cada uno hasta el plazo o hasta que no haya un cupo de cálculo libre. El paquete son 10 filas para el grupo 0: `matrix` para `start180`, `last30`, `last7`, `prev30`; `findings` para `start180`, `last30`, `last7`; `calgrid`, `caltrend` y `cohortmeta` (`snapshot_builder::build_course()`).
4. **Entrega.** `snapshot::fetch()` entrega una fila cuando coinciden su `datarev`, `cacherev`, `settingshash` y ventana. Una fila que ya no coincide se entrega con su antigüedad y se encola una reconstrucción, salvo que se haya armado con otro tamaño mínimo de grupo u otra configuración de consentimiento (`snapshot::same_privacy_floor()`): esa fila nunca se entrega y se trata como faltante. Una fila faltante se calcula en línea a través de `compute_guard` si la ventana es de 31 días o menos y hay un cupo libre; si no, se encola una construcción ad hoc y la pestaña muestra "Calculando…". La construcción ad hoc rehace todo el paquete del grupo 0 solo cuando el paquete contiene la clave faltante; cualquier otra clave (otro grupo, un rango personalizado, `last90`, `prev90`) se arma sola (`snapshot_builder::bundle_builds()`). Una lectura de dos periodos (`report::compare()`, `findings::trend()`) sin ninguno de los dos preparado encola ambos y responde pendiente cuando un periodo tiene más de `pairinlinemaxrows` filas diarias, en lugar de calcular dos matrices en la petición (`report::defer_cold_pair()`). `compute_guard` toma uno de los `computeslots` bloqueos globales más un bloqueo por clave, los dos con espera 0 (`compute_guard::run()`). El servicio web de consulta `local_datacurso_heatmap_get_snapshot_status` arma como máximo una clave faltante por consulta (`snapshot::status()`). Las exportaciones y el resumen semanal nunca calculan: leen en modo solo lectura (`snapshot::set_serveonly()`, `classes/local/export/request.php`, `digest::fetch_snapshot()`). El texto "Datos de hace ..." del reporte usa `state::data_current_as_of()`: el más viejo entre el `builtat` de la instantánea más vieja entregada y el `lastrun` de la agregación, o ningún texto ("desconocida") si no hay ejecuciones registradas (`state::data_current_as_of()`, `report_page::snapshot_freshness()`). La página institucional aplica la misma regla al momento de armado de `catsnap` (`institutional_page::freshness_text()`). Grupos: agregar o quitar un miembro de un grupo marca las vistas preparadas de ese grupo para reconstruir (se entregan desactualizadas, con su antigüedad, hasta que se reconstruyen), y borrar un grupo borra sus vistas preparadas (`observer::group_membership_changed()`, `observer::group_deleted()`).
5. **Institucional.** `institutional_build_task` corre a las 03:15 (`db/tasks.php`). Arma filas `inst:last30` e `inst:prev30` por curso en `snap`, de a `institutionalbatch` cursos, dentro de `institutionaltimelimit` y de los cupos de cálculo compartidos, y sigue con una tarea ad hoc sin duplicados. Cuando un alcance está completo, pliega cada categoría en `catsnap` (`classes/local/institutional/builder.php`). La página solo lee `catsnap` (`classes/output/institutional_page.php`).
6. **Retención.** `purge_logs` borra las filas de visita cuya última actualización supera `retentiondays`, pero solo las ya combinadas (hasta la marca `wm_rawts`/`wm_rawid` y antes de `wm_hour`). Borra las filas de `daily` y `hourly` y los mensajes de seguimiento (con sus destinatarios) más viejos que `aggretentiondays`, las instantáneas, revisiones y resúmenes por categoría de cursos y categorías borrados, y la revisión de un curso sin vistas durante el doble de la vida de las instantáneas cuando ya no tiene instantáneas, en lotes de 1000 ids (`classes/task/purge_logs.php`).

## Tablas de la base de datos

Todas las tablas se crean desde `db/install.xml`. Solo `logs`, `daily`, `intrecip` y la columna `senderid` de `interventions` guardan ids de usuario.

| Tabla | Una fila es | Columnas clave | Retención | La escribe | La lee |
|---|---|---|---|---|---|
| `local_datacurso_heatmap_logs` | Una visita a una página, actualizada en su lugar | `courseid`, `userid`, `cmid`, `chapterid` (capítulo de libro, 0 = ninguno), `visitid` (único por usuario), `lastseq`, `seconds`, `maxscroll`, `rageclicks`, `deadclicks`, contadores ya combinados, `timecreated`, `timemodified` (horas del servidor) | `retentiondays` (por defecto 14) desde la última actualización, solo después de combinada | `ingestor` | `aggregator`, proveedor de privacidad, `purge_logs` |
| `local_datacurso_heatmap_daily` | Un usuario, un módulo (0 = página del curso), un día UTC | `courseid`, `cmid`, `chapterid` (capítulo de libro, 0 = la actividad entera), `userid`, `day`, `seconds`, `maxscroll`, `views`, `rageclicks`, `deadclicks`, `clicks` (ya no se llena, siempre 0); único (`courseid`, `day`, `cmid`, `chapterid`, `userid`) | `aggretentiondays` (por defecto 365) | `aggregator` | reporte, hallazgos, tendencia del calendario, construcción institucional, seguimientos, proveedor de privacidad |
| `local_datacurso_heatmap_hourly` | Un curso o grupo, una hora UTC cerrada, con actividad | `courseid`, `groupid` (0 = todo el curso), `hourstart`, `activeusers` | `aggretentiondays` | `aggregator` | Calendario 7×24 |
| `local_datacurso_heatmap_state` | Un valor con nombre | `name` (único), `value`. Entre los nombres: `wm_rawid`, `wm_logid`, `wm_hour`, `wm_rawts`, `wm_logts`, `wm_durts` (marca de agua de las duraciones de cuestionarios, lecciones y H5P), `aggrevision`, `lastrun`, `lastrunduration`, `lastpurge`, `lastpurgerows`, `backfilldone` | Se conserva | agregación, purga, resumen, institucional | Los mismos, panel de salud |
| `local_datacurso_heatmap_snap` | Una vista preparada | `courseid`, `groupid`, `viewkey`, `variant` (zona horaria, o zona horaria e idioma para hallazgos), ventana, `datarev`, `cacherev`, `settingshash`, `payload` (JSON, se rechaza por encima de 1 MB), `builtat` | Filas de rango personalizado: 1 día. Otras filas de docentes: se borran cuando el curso no se vio durante 2 × `snapshotkeepdays`. Filas `inst:*`: las maneja la construcción institucional | `snapshot`, `snapshot_builder`, constructor institucional | Reporte, exportaciones, resumen, construcción institucional |
| `local_datacurso_heatmap_crev` | Un curso | `courseid` (único), `datarev`, `dirty`, `gradefp`, `lastviewed` (se escribe como mucho una vez por hora), `lastbuilt` | Se borra con el curso, o cuando el curso no tuvo vistas durante 2 x `snapshotkeepdays` y no tiene instantáneas | agregación, capa de instantáneas, `refresh` | Capa de instantáneas, etapa de precálculo, resumen |
| `local_datacurso_heatmap_catsnap` | Una categoría, un id de ventana, una zona horaria | `categoryid`, `viewkey`, `variant`, ventana, `settingshash`, `payload`, `lastviewed` | La construcción nocturna purga las filas de categorías borradas o que hace mucho no se ven | `rollup` | Página institucional y su exportación |
| `local_datacurso_heatmap_interventions` | Un mensaje de seguimiento enviado | `courseid`, `cmid`, `criterion`, `criteriondata` (JSON con ventana y grupo, sin ids de estudiantes), `senderid`, `recipientcount`, `returnedcount`, `timecreated`, `closedat` | `aggretentiondays`. `senderid` pasa a 0 cuando se borran los datos del remitente por privacidad y cuando se borra por privacidad todo el curso; el retiro del consentimiento lo conserva | `intervention::send()`, agregación | Panel de detalle del reporte, proveedor de privacidad |
| `local_datacurso_heatmap_intrecip` | Un destinatario de un seguimiento | `interventionid`, `userid`, `returnedat` | Se borra cuando el seguimiento se cierra a los 7 días | `intervention::send()`, agregación | Agregación, proveedor de privacidad |

Fuente: `db/install.xml`. Retención: `classes/task/purge_logs.php`, `snapshot_builder::cleanup()`, `aggregator::close_expired_interventions()`. Borrar un curso borra sus filas de `interventions`, `intrecip`, `snap` y `crev` (`observer::course_deleted()`) y encola `course_data_purge_adhoc`, que borra sus filas de `logs`, `daily` y `hourly` en lotes de 5000 ids y se vuelve a encolar tras 60 segundos de trabajo.

## Tareas programadas y ad hoc

Programadas (`db/tasks.php`; los horarios usan la zona horaria del servidor):

| Tarea | Programación | Qué hace | Límites |
|---|---|---|---|
| `aggregate_task` | Cada 15 minutos | Combinación, horas, seguimientos, precálculo de instantáneas | `aggregatetimelimit` (por defecto 120 s, 10 a 300), revisado entre lotes; `aggregatebatch` filas por lote (por defecto 50000, 1000 a 200000); 168 horas por ejecución |
| `purge_logs` | Diaria, 03:xx (minuto al azar) | Retención | Lotes de 1000 ids |
| `institutional_build_task` | Diaria, 03:15 | Construcción institucional nocturna | `institutionaltimelimit` (por defecto 60 s), `institutionalbatch` cursos por página (por defecto 50), cupos de cálculo |
| `weekly_digest_task` | Lunes, 06:xx (minuto al azar) | Encola un envío por docente | `digesttimelimit` (por defecto 60 s), 200 cursos por página |

Ad hoc (encoladas sin duplicados con `queue_adhoc_task(..., true)`):

| Tarea | La encola | Qué hace | Límites |
|---|---|---|---|
| `aggregate_now_adhoc` | El botón Actualizar ahora, una vez cada 5 minutos por curso | Lo mismo que `aggregate_task` | Plazo de 60 s |
| `snapshot_build_adhoc` | Una vista desactualizada o faltante | Reconstruye el paquete o una clave | Un cupo de cálculo; si no hay cupo se vuelve a encolar hasta 5 veces, 30 s × intento más tarde |
| `institutional_build_adhoc` | La primera visita a una categoría, o una construcción que se quedó sin tiempo | Sigue la construcción institucional | `institutionaltimelimit`; espera 60 s si los cupos están ocupados |
| `digest_collect_adhoc` | Una recolección que se quedó sin tiempo | Sigue la recolección semanal | `digesttimelimit`; se descarta si cambió la semana |
| `digest_send_adhoc` | La recolección semanal | Envía el resumen de un docente | Como máximo uno por semana ISO por docente |
| `consent_accepted_adhoc` | Una aceptación de la política que cambia a quién cuenta el reporte (nueva aceptación, o primera en modo requerido) | Invalida las fotos de los cursos del usuario dentro del alcance del consentimiento | Un usuario, sin duplicados |
| `consent_withdrawn_adhoc` | Un rechazo o revocación de la política | Con "borrar": borra las filas de `logs`, `daily` e `intrecip` del usuario en cada curso donde se le registró (los seguimientos que envió conservan `senderid`); con "conservar": solo invalida las instantáneas de esos cursos | Un usuario |
| `consent_legacy_purge_adhoc` | La decisión "borrar" del administrador | Borra los datos de usuarios sin consentimiento, curso por curso | 60 s por ejecución, se continúa sola |
| `course_data_purge_adhoc` | El borrado de un curso (`observer::course_deleted()`) | Borra las filas de `logs`, `daily` y `hourly` del curso borrado, una tabla después de otra | Lotes de 5000 ids; tras 60 s de trabajo se vuelve a encolar y sigue en la siguiente ejecución del cron |

## Cachés, eventos, mensajes, capacidades y hooks

**Cachés** (`db/caches.php`):

| Nombre | Modo | TTL | Uso |
|---|---|---|---|
| `reportdata` | Aplicación | 900 s | Sin uso desde que se quitó la función de datos del reporte; se quita con la próxima versión |
| `refreshthrottle` | Aplicación | 300 s | Límite del botón Actualizar ahora por curso (`refresh::request()`) |

**Eventos que dispara:**

| Evento | CRUD | Nivel | Datos |
|---|---|---|---|
| `\local_datacurso_heatmap\event\report_exported` | r | Enseñanza | Curso, pestaña, formato |
| `\local_datacurso_heatmap\event\institutional_exported` | r | Otro | Categoría, formato |
| `\local_datacurso_heatmap\event\intervention_sent` | c | Enseñanza | Id de la intervención, cmid, criterio, cantidad de destinatarios (sin sus ids) |

**Eventos que observa** (`db/events.php`, `classes/observer.php`):

- `\core\event\course_deleted`: borra los seguimientos, las instantáneas y la revisión del curso, y encola `course_data_purge_adhoc`.
- `\core\event\group_member_added` y `\core\event\group_member_removed`: marcan las vistas preparadas de ese grupo para reconstruir.
- `\core\event\group_deleted`: borra las vistas preparadas de ese grupo.
- `\tool_policy\event\acceptance_created` y `\tool_policy\event\acceptance_updated`: un estado 0 en la versión actual de la política elegida encola `consent_withdrawn_adhoc`; un estado 1 que cambia a quién cuenta el reporte encola `consent_accepted_adhoc`.

**Proveedores de mensajes** (`db/messages.php`): `intervention` y `weeklydigest` (limitado a quienes tienen `viewreport`). Los dos vienen con ventana emergente y correo permitidos y activados.

**Capacidades** (`db/access.php`):

| Capacidad | Contexto | Riesgo | Arquetipos |
|---|---|---|---|
| `local/datacurso_heatmap:track` | Curso | Personal | student |
| `local/datacurso_heatmap:viewreport` | Curso | Personal | teacher, editingteacher, manager |
| `local/datacurso_heatmap:intervene` | Curso | Personal, spam | editingteacher, manager |
| `local/datacurso_heatmap:viewinstitutional` | Categoría | Ninguno | manager |

**Hooks** (`db/hooks.php`): un callback en `\core\hook\output\before_standard_head_html_generation`. No se usa el callback viejo `before_standard_html_head`. La navegación se agrega con `local_datacurso_heatmap_extend_navigation_course()` y `local_datacurso_heatmap_extend_navigation_category_settings()` en `lib.php`.

**Funciones de servicio web** (`db/services.php`, `classes/external/`): siete funciones de solo lectura para un asistente de IA (Jedomi), todas `type` read y `ajax` true. Cada una valida sus parámetros y su contexto y llama a `\local_datacurso_heatmap\local\ai\report_tools`, que comprueba `viewreport` (o `viewinstitutional` en la categoría), la disponibilidad del heatmap, los ajustes de IA (`ai_access`) y los grupos del usuario, y lee las mismas vistas que las pantallas (`snapshot::fetch()`), con el tamaño mínimo de grupo y el filtro de consentimiento. Las respuestas traen solo los campos declarados, ninguna identidad de estudiante y listas de 50 filas como máximo por defecto (200 como tope).

| Función | Parámetros |
|---|---|
| `local_datacurso_heatmap_get_report_overview` | `courseid`, `from`, `to`, `groupid` |
| `local_datacurso_heatmap_get_course_map` | `courseid`, `from`, `to`, `groupid`, `cohort`, `metric`, `limit` |
| `local_datacurso_heatmap_get_findings` | `courseid`, `from`, `to`, `groupid`, `cohort`, `limit` |
| `local_datacurso_heatmap_compare_periods` | `courseid`, `from`, `to`, `comparefrom`, `compareto`, `groupid`, `cohort`, `limit` |
| `local_datacurso_heatmap_get_activity_calendar` | `courseid`, `from`, `to` (31 días como máximo), `groupid` |
| `local_datacurso_heatmap_get_activity_detail` | `courseid`, `cmid`, `from`, `to`, `groupid` |
| `local_datacurso_heatmap_get_institutional_summary` | `categoryid` (0 = sitio), `status` |

Las fechas van en `YYYY-MM-DD`; una fecha o un grupo vacío significa el valor por defecto del reporte. Cada respuesta de curso empieza con un bloque `meta`: curso, periodo, grupo, nivel de calificación, población (0 cuando está bajo el mínimo), `suppressed`, `minsize`, `pending` (datos en preparación, nunca un error), `truncated`, antigüedad de los datos, nota de consentimiento, mensaje y códigos de aviso.

Los hallazgos de un nivel de calificación (`cohort` high o risk) cuentan a los estudiantes de ese nivel dentro del grupo (`report::matrix()`), así que un nivel con menos estudiantes que el tamaño mínimo de grupo no devuelve ningún hallazgo. Como en la pestaña Hallazgos, se mantienen los hallazgos calculados sobre todos los estudiantes del grupo: cada hallazgo indica sobre quién se calculó (`scope`: `allstudents` o `gradelevel`) y la respuesta agrega el aviso `allstudentsfindings` (`findings_tool::rows()`).

**Herramientas para Jedomi** (`classes/local/ai/tool_catalog.php`, `db/hooks.php`): las mismas siete funciones como herramientas de IA llamadas `heatmap_get_report_overview`, `heatmap_get_course_map`, `heatmap_get_findings`, `heatmap_compare_periods`, `heatmap_get_activity_calendar`, `heatmap_get_activity_detail` y `heatmap_get_institutional_summary`. Cada herramienta toma su descripción y su capacidad de `db/services.php` y su esquema JSON de los parámetros de la función, y al ejecutarla se ejecuta la función como el usuario actual. Una herramienta se ofrece a quien tiene `viewreport` y el ajuste de IA de cursos (en un curso donde el heatmap está disponible o, fuera de un curso, en al menos un curso), o `viewinstitutional` y el ajuste de IA institucional. Se registran con el hook `\local_jedomi\hook\tool_registry` de Jedomi; mientras Jedomi no tenga ese hook, Moodle guarda la función de respuesta sin llamarla y nada cambia.

**Herramienta de la historia del curso** (`classes/local/ai/tool_catalog.php` `LOCAL_TOOLS`, `classes/external/get_course_story.php`, `classes/local/ai/story_tool.php`): una octava herramienta, local, `heatmap_get_course_story` (solo lectura, de curso, `viewreport`). Su clase sigue el contrato de las funciones externas (parámetros `courseid`, `from`, `to`, `groupid`, `format` pdf o xlsx; se validan y se limpian igual), pero no se declara en `db/services.php`: el catálogo la ejecuta en el mismo proceso, así que no es un servicio web y la versión del plugin no cambia. Responde con `meta`, un `summary` (solo cifras agregadas y nombres de actividades), `downloadurl` y `filename`; con `meta.pending` en verdadero o por debajo del tamaño mínimo de grupo no hay enlace.

**Descarga de la historia del curso** (`story.php`, `classes/local/story/`): `builder` lee las vistas del mapa (`report::matrix()` del periodo y del periodo anterior del mismo largo, `findings::compute()`, `calendar::daily_trend()`) y `active_students` (estudiantes rastreables distintos con una fila diaria en el periodo); `narrative` y `activity_sentences` los convierten en cadenas de idioma fijas; `pdf_writer` (A4 vertical, acentos con `theme_palette`, íconos `monologo.svg` de cada módulo con `ImageSVG()` de TCPDF y la inicial como respaldo) o `document_factory` + `export\xlsx_writer` escriben el archivo. `story.php` recibe un POST con la clave de sesión (los botones de la tarjeta del mapa, con sus filtros) o un enlace GET simple, `story.php?courseid=&from=AAAA-MM-DD&to=AAAA-MM-DD&groupid=&format=pdf|xlsx` (`link::create()`), sin token ni clave. `request::from_link()` trata cada valor como no confiable: comprueba `viewreport` primero, luego la lista de formatos, fechas estrictas (inicio no posterior al fin, como máximo `report::MAX_STANDARD_RANGE_DAYS`; sin ambas se usa el periodo por defecto del mapa) y el grupo (`report::group_filter()`, con grupos separados); un valor que el reporte nunca produciría vuelve al reporte con un aviso. Cada descarga vuelve a comprobar `viewreport`, la disponibilidad y el grupo, lee solo datos preparados y registra `report_exported` con la pestaña `story`. No se guarda ningún archivo en el sitio.

## Opciones que afectan la carga

Los valores por defecto salen de `classes/local/config.php` y son los que `settings.php` guarda al instalar.

| Opción | Por defecto | Rango | Efecto |
|---|---|---|---|
| `flushinterval` | 60 s | 5 a 300 | Cada cuánto envía una solicitud cada página de actividad abierta |
| `idletimeout` | 30 s | 5 a 600 | Cuánto sigue sumando tiempo después de la última interacción |
| `ratelimit` | 600 | 60 a 10000 | Filas de visita que un usuario puede crear o actualizar por minuto |
| `tracktypes` | scroll, time (frustración desactivada) | | Menos tipos, resúmenes de visita más pequeños |
| `retentiondays` | 14 | 1 a 3650 | Tamaño de la tabla de eventos crudos |
| `aggretentiondays` | 365 | 1 a 3650, no menos que `retentiondays` | Tamaño de `daily`, `hourly` y los mensajes de seguimiento. Por debajo de 362 días, una purga que borra filas diarias marca como desactualizadas las instantáneas de todos los cursos (`purge_logs::execute()`) |
| `aggregatebatch` | 50000 | 1000 a 200000 | Filas leídas por lote de combinación |
| `aggregatetimelimit` | 120 s | 10 a 300 | Presupuesto de una ejecución de agregación |
| `snapshotsenabled` | Activado | | Apagado: cada vista del reporte calcula desde los agregados |
| `computeslots` | 2 | 1 a 8 | Cálculos pesados simultáneos en todo el sitio (web, precálculo, ad hoc, institucional) |
| `pairinlinemaxrows` | 100000 | 0 a 10000000, solo con `$CFG->forced_plugin_settings` | Filas diarias por periodo por encima de las cuales una primera comparación sin periodos preparados se arma en segundo plano |
| `snapshotkeepdays` | 14 | 1 a 365 | Qué cursos se preparan y se resumen, y cuándo se van las filas viejas de instantáneas |
| `institutionalbatch` | 50 | 1 a 1000 | Cursos por página de construcción institucional |
| `institutionaltimelimit` | 60 s | 10 a 300 | Presupuesto de una ejecución de construcción institucional |
| `digesttimelimit` | 60 s | 10 a 300 | Presupuesto de un tramo de recolección semanal |

## Consumo de recursos

### Entorno y método

Todos los números de esta sección se midieron con la 1.0.0. No se volvieron a medir con la 1.0.2, que cambió el tracker (un resumen por visita a la página), la tabla cruda (una fila por visita, actualizada en su lugar) y la combinación (duraciones propias de Moodle para cuestionarios, lecciones y H5P). Por eso los conteos y tamaños de filas crudas de abajo describen la 1.0.0; una medición de la 1.0.2 queda pendiente.

Las mediciones se tomaron el 4 de octubre de 2026 en un único entorno de prueba aislado, con el ZIP de la versión 1.0.0 (SHA-256 `e7022b34b655434b8f95867b1fb66a722c52a2eb473038b622dff924c1a13a95`, mismo código del plugin que `main@2e5043f`):

- Moodle 5.1.7+ (Build 20260928), PHP 8.3.35, PostgreSQL 16.15, nginx y php-fpm en Docker sobre WSL2, equipo con 12 vCPU y 32 GB de RAM.
- Base de datos nueva en cada fase, plugin instalado con sus valores por defecto.
- Cursos sembrados con 5 páginas y 30 o 300 estudiantes. Por estudiante: 80 filas crudas sintéticas insertadas directamente en la tabla de eventos de la 1.0.0 (60 filas de tiempo, 5 de scroll y 15 de clics) con fechas repartidas en una ventana de 2 horas que termina 1 hora antes de la ejecución, y un evento real `\mod_page\event\course_module_viewed` por página, escrito por el log estándar y después movido a la misma ventana.
- Agregación medida con `aggregator::run()` (la llamada que hace `aggregate_task`) y los contadores de lecturas y escrituras de `$DB` de Moodle. HTTP medido con `curl` contra el entorno, con sesión de un estudiante o docente sembrado. Consultas y tiempo de las páginas tomados del pie de rendimiento de Moodle (`perfdebug = 15`).
- Tamaños de tabla de `pg_relation_size` y `pg_indexes_size` de PostgreSQL, justo después de las inserciones y la combinación, sin `VACUUM`.

MariaDB y MySQL no se midieron.

Las filas de solicitudes de abajo nombran el punto de entrada de visitas de la 1.0.0 (`ajax/save_batch.php`) y su método en el servidor (`ingestor::save_batch()`); los dos se eliminaron, y los resúmenes de visita ahora llegan al servidor solo por el servicio web `local_datacurso_heatmap_save_visits`.

### Resultados

| Qué | Valor medido |
|---|---|
| Solicitud a `save_batch`, 3 eventos, tamaño del cuerpo | 585 bytes de subida, 29 de bajada |
| Solicitud a `save_batch`, 100 eventos (el máximo), tamaño del cuerpo | 18043 bytes de subida, 31 de bajada |
| Tiempo de `save_batch` por HTTP (curl, mismo equipo) | 0,020 a 0,031 s (3 eventos), 0,028 s (100 eventos) |
| Filas escritas por lote | 1 fila por evento nuevo: 3 para el lote de 3 eventos, 0 al reenviar dos veces el mismo lote, 100 para el lote de 100 |
| Costo en el servidor de `ingestor::save_batch()`, 5 eventos, 20 lotes | 6,05 lecturas y 1 escritura por lote, mediana 2,44 ms |
| Cuerpos de solicitud del tracker (Node, temporizadores reales, intervalo de 3 s) | 221 a 588 bytes para lotes de 1 a 3 eventos |
| Agregación, 30 estudiantes: 2400 filas crudas y 150 vistas | 223 ms, 738 consultas (411 lecturas, 327 escrituras), pico de 16 MB; generó 150 filas diarias y 3 por hora |
| Agregación, 300 estudiantes: 24000 filas crudas y 1500 vistas | 1984 ms, 6138 consultas (3111 lecturas, 3027 escrituras), pico de 28 MB; generó 1500 filas diarias y 3 por hora |
| Agregación sin nada nuevo | 17 a 18 ms, 30 consultas |
| `aggregate_task` con `admin/cli/scheduled_task.php`, sin nada nuevo | 22 consultas, 0,024 s, pico de 15,3 MB |
| Precálculo de instantáneas de un curso (10 filas) | 30 estudiantes: 94 ms, 68 lecturas, 11 escrituras, 4644 bytes de carga. 300 estudiantes: 192 ms, 68 lecturas, 11 escrituras, 4728 bytes |
| Página del reporte del docente, 30 estudiantes (1.ª, 2.ª y 3.ª carga) | 0,187 s 116/11, 0,118 s 58/2, 0,081 s 45/0 (lecturas/escrituras) |
| Página del reporte del docente, 300 estudiantes (1.ª, 2.ª y 3.ª carga) | 0,345 s 116/10, 0,245 s 58/2, 0,123 s 45/1 |
| Tamaño del HTML del reporte | entre 346 y 352 KB aproximadamente |
| Exportación del mapa | xlsx de unos 8,6 KB en 0,12 a 0,15 s; PDF de unos 228 KB en 0,18 a 0,21 s |
| Página de actividad del estudiante, seguimiento activado y desactivado (cargas en caliente) | 36 contra 35 lecturas, mismas escrituras. La diferencia de tiempo quedó dentro del ruido entre ejecuciones |
| Tamaño por fila de `logs` (24000 filas) | 417 bytes (141 de datos, 275 de índices). Con 2400 filas: 502 bytes |
| Tamaño por fila de `daily` (1500 filas) | 513 bytes (257 de datos, 240 de índices), incluidas las versiones de fila que deja la actualización de vistas |

La cantidad de filas por hora es 3 en las dos fases porque los datos sintéticos cubrían 3 horas de reloj de un solo curso sin grupos. La primera carga del reporte armó en línea las vistas faltantes. Ninguna pestaña mostró "Calculando…".

### Solicitudes por estudiante activo

Derivado del código:

- Con el intervalo por defecto de 60 s, cada página de actividad abierta envía **como máximo una solicitud de respaldo por minuto**, y solo si se midió algo nuevo, más una al salir de la página u ocultarla. Una visita más corta que el intervalo envía una sola solicitud, al salir.
- Sin interacción, el tiempo deja de sumar después del tiempo de inactividad, así que una página abandonada deja de enviar.
- Los tests verifican una solicitud por envío de respaldo, una solicitud con `keepalive` (o un beacon) al ocultar la página y una solicitud con todos los segmentos pendientes al salir (`tests/js/tracker_test.cjs`).

Esto no se observó en un navegador real.

### Filas crudas por hora de estudiante

Derivado del código de la 1.0.2: la tabla cruda guarda una fila por visita a la página, actualizada en su lugar a medida que llegan sus segmentos (vea [Tablas de la base de datos](#tablas-de-la-base-de-datos)), así que una hora de actividad continua en una página es una fila, y cada visita nueva suma una. Los clics no agregan filas. Las 80 filas por hora de estudiante de las mediciones son la mezcla sintética de la 1.0.0, no una medición de estudiantes reales, así que la estimación de almacenamiento de abajo sigue la estructura de filas de la 1.0.0 y puede no coincidir con la 1.0.2.

### Estimación de almacenamiento

Es una estimación hecha con los tamaños por fila medidos arriba. Reemplace los datos de entrada por los suyos.

```
eventos crudos = estudiantes x horas activas por día x filas por hora de estudiante x días de retención x 417 B
               = 30 x 1 x 80 x 14 x 417 B  = 14.011.200 B  (unos 14 MB, en régimen)

daily         <= estudiantes x actividades tocadas por día UTC x días guardados x 513 B
              <= 30 x 5 x 365 x 513 B      = 28.086.750 B  (unos 28 MB, si cada estudiante toca
                                                             cada actividad todos los días durante un año)
```

`hourly` guarda como máximo una fila por curso por hora con actividad, más una por grupo con miembros activos. Su tamaño por fila no se midió con suficientes filas como para dar una cifra. `snap` guarda 10 filas por curso visto para el paquete por defecto, más filas para otros grupos, niveles de calificación y rangos personalizados que abran los docentes. Las cargas medidas fueron de 4644 y 4728 bytes para un curso de 5 páginas; las cargas llevan una entrada por actividad, así que crecen con la cantidad de actividades.

### Medición anterior de la vista institucional (0.10.0)

El 29 de septiembre de 2026 se midió la versión 0.10.0 en otro entorno aislado (Moodle 4.5, MariaDB, Docker sobre WSL2) con 1000 cursos en 10 categorías y unas 350000 filas diarias. La construcción institucional nocturna de los 1000 cursos tardó 13,8 s con un pico de 18 MB, y armar el contexto de la página tardó menos de 5 ms en el percentil 95 con 5 consultas, para cualquier categoría, filtro o página. En esa misma prueba, los dos controladores de página fallaban con solicitudes HTTP reales; los dos se corrigieron en la 0.10.1. Son números de la 0.10.0 y no se repitieron con la 1.0.0.

## Llamadas externas

El código PHP del plugin no hace llamadas de red salientes. Una búsqueda en todos los archivos PHP fuera de `tests/` de `curl`, `download_file_content`, `file_get_contents`, `fopen`, `fsockopen`, `stream_context`, sockets y clientes HTTP solo encuentra `docs::render()`, que lee un archivo local de la carpeta `docs/` del plugin, limitado a los nombres `consent-notice` y `dpia-template` (`docs::ALLOWED`).

El asistente de IA Jedomi (`local_jedomi`) puede llamar a las funciones de servicio web de solo lectura cuando está instalado y los ajustes de IA lo permiten. Jedomi envía sus respuestas, con la conversación, al servicio de IA de Datacurso a través de `aiprovider_datacurso` y declara esa ubicación externa en su propia Privacy API. Heatmap no envía nada por su cuenta.

El JavaScript solo llama al código de servidor del propio plugin. El reporte usa sus funciones de servicio web a través de `core/ajax`: `local_datacurso_heatmap_request_refresh`, `_get_refresh_status` y `_get_snapshot_status`, y el diálogo de seguimiento `_get_intervention_recipients` y `_send_intervention`. El tracker envía sus resúmenes de visita al servicio web `local_datacurso_heatmap_save_visits` a través de `lib/ajax/service.php` de Moodle (el punto de entrada anterior `ajax/save_batch.php` se eliminó).

Los mensajes de seguimiento y el resumen semanal se entregan a `message_send()` de Moodle. Que salgan del servidor, por ejemplo por correo, depende de la configuración de mensajería del sitio, no del plugin.

## API de privacidad

`classes/privacy/provider.php` implementa el proveedor de metadatos, el proveedor de solicitudes del plugin, el proveedor de listas de usuarios y el proveedor de preferencias de usuario.

**Declarado** (`provider::get_metadata()`):

- `logs`: `courseid`, `userid`, `cmid`, `chapterid`, `visitid`, `seconds`, `maxscroll`, `rageclicks`, `deadclicks`, `timecreated`, `timemodified`. Los contadores internos `lastseq`, `mergedseconds`, `mergedrage` y `mergeddead` no se declaran: solo registran cuánto de la visita ya se combinó y repiten los valores medidos.
- `daily`: `courseid`, `cmid`, `chapterid`, `userid`, `day`, `seconds`, `maxscroll`, `views`, `rageclicks`, `deadclicks`. La tabla no tiene `timemodified`. La columna obsoleta `clicks` ya no se llena (siempre 0) y no se declara ni se exporta.
- `interventions`: `courseid`, `cmid`, `criterion`, `criteriondata` (la ventana de fechas y el grupo de la regla), `senderid`, `recipientcount`, `returnedcount`, `timecreated`, `closedat`.
- `intrecip`: `interventionid`, `userid`, `returnedat`.
- La preferencia de usuario `local_datacurso_heatmap_digestweek` y un vínculo con `core_message` para los mensajes de seguimiento y el resumen semanal.

**Exportación** (`provider::export_user_data()`), por contexto de curso: las filas de visita y las filas diarias del usuario (por páginas de 500 filas, sin los contadores internos), los seguimientos que envió (actividad, regla, `criteriondata` y conteos, sin destinatarios) y los seguimientos abiertos que recibió. También se encuentra un curso donde el usuario solo envió seguimientos (`provider::get_contexts_for_userid()`). La preferencia del resumen se exporta como preferencia de usuario (`provider::export_user_preferences()`).

**Borrado:**

- *Un usuario en algunos cursos* (`provider::delete_data_for_user()`) y *algunos usuarios en un curso* (`provider::delete_data_for_users()`): borra sus filas de `logs`, `daily` e `intrecip`, pone `senderid = 0` en los seguimientos que envió, y borra las filas de instantáneas del curso e incrementa su revisión (`userdata::delete_users_in_course()`).
- *Todos los usuarios de un curso* (`provider::delete_data_for_all_users_in_context()`): borra las filas de `logs`, `daily` e `intrecip` del curso y todas sus filas de instantáneas y de revisión. Las filas de `interventions` del curso se conservan, porque tienen conteos y ningún texto de mensaje, y su `senderid` pasa a 0 (`userdata::anonymise_senders_in_course()`).
- *Retiro del consentimiento* (`consent_withdrawn_adhoc`) vuelve a comprobar que el consentimiento sigue activado y que el usuario no volvió a aceptar. Recorre todos los cursos con datos de seguimiento del usuario como estudiante (`userdata::tracked_courses_for_user()`). Si se eligió "borrar", borra ahí sus filas de `logs`, `daily` e `intrecip` e invalida las instantáneas del curso (`userdata::delete_tracking_in_course()`); los seguimientos que el usuario envió como docente conservan su `senderid`. Si se eligió "conservar", solo invalida las instantáneas de esos cursos, así que los reportes dejan de contar al usuario.

`hourly` (cantidad de usuarios activos distintos por curso, grupo y hora), `snap`, `catsnap`, `crev` y `state` no guardan ids de usuario y no se declaran.

## Desinstalación

`db/uninstall.php` borra todas las preferencias de usuario `local_datacurso_heatmap_digestweek`, que la desinstalación de plugins de Moodle no borra (tests `uninstall_test`). Todo lo demás queda a cargo de la desinstalación normal de plugins de Moodle. La prueba de la versión en los cuatro entornos de abajo desinstaló el plugin y no encontró restos, preferencias de usuario incluidas.

## Compatibilidad probada

La 1.0.0 y la 1.0.1 pasaron la matriz de la versión en las cuatro combinaciones de abajo. Cada corrida usó el ZIP de la versión y cubrió instalación nueva con verificación limpia del esquema de la base de datos, el validador de plugins de Moodle, PHPUnit, pruebas HTTP de las pestañas del reporte, las exportaciones del reporte y de la vista institucional, la vista institucional y la página de documentos, y desinstalación sin restos. La 1.0.0 (commit `963e43a`) corrió 812 tests con 0 fallos y 0 errores en cada combinación y se actualizó desde la 0.10.1. La 1.0.1 (commit `c7a4c31`) corrió 827 tests con 0 fallos y 0 errores en cada una, se actualizó desde la 1.0.0 con datos existentes, y se verificó la etiqueta de antigüedad con la última agregación atrasada tres días. En todas las combinaciones se omiten dos tests porque necesitan los formatos de curso de terceros `format_onetopic` y `format_tiles`.

| Moodle | Base de datos | PHP |
|---|---|---|
| 5.1.7+ | PostgreSQL 16 | 8.3 |
| 5.0.10+ | MySQL 8.4 | 8.2 |
| 4.5.14+ | PostgreSQL 14 | 8.1 |
| 5.1.7+ | MariaDB 10.11 | 8.4 |

No se probó ninguna otra combinación. La 1.0.2 todavía no pasó por esta matriz.
