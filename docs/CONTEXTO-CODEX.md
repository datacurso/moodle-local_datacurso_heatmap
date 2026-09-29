# Contexto extraído de sesiones Codex CLI — `local_datacurso_heatmap` (DataCurso Heatmap)

Fuente: sesiones Codex del 25-sep-2026 (única fecha de 2026/09 con actividad sobre este plugin; la sesión de las 12:49 solo lo menciona de pasada como "no tocar trabajo de Heatmap", pertenece a otra tarea). Archivos base: `rollout-2026-09-25T20-17-34-*`, `T20-18-49-*`, `T20-19-07-*`, `T20-19-17-*`, `T20-28-30-*`, `T20-31-09-*`, `T20-49-33-*`, `T20-50-20-*`, `T20-52-56-*`, `T21-28-20-*`. También se revisó `moodle/public/local/datacurso_heatmap/README.md` (estado documentado actual).

## Objetivo del plugin

Plugin local de Moodle `local_datacurso_heatmap` ("DataCurso Heatmap") que rastrea interacción de estudiantes dentro de un curso (clics en módulos, tiempo de permanencia, profundidad de scroll) identificando elementos del DOM (`cmid`, selectores de actividad) en vez de coordenadas X/Y estáticas. Ofrece al profesor un reporte con dos paneles: izquierda (30%) filtros y análisis IA, derecha (70%) un iframe con el curso pintado con gradientes de calor cálidos/fríos según interacción por módulo. Pensado como beta para Moodle 4.5–5.23+ (entorno de referencia real: Moodle 5.1.3, no 5.2.3 como se pidió originalmente — corregido en sesión).

Prompt de producto original (T20-19-07, T20-19-17, T20-49-33, etc.) especificaba: tabla `local_datacurso_heatmap_logs`, tracker AMD con batching (envío cada 20s o `sendBeacon` en visibilitychange/beforeunload), endpoint AJAX seguro, y una clase stub `\local_datacurso_heatmap\ai_provider`/`datacurso_provider` con método vacío `get_course_analysis($courseid, $heatmap_data)` para inyectar después el proveedor propietario "DataCurso IA" (sin dependencia de OpenAI).

## Decisiones de producto y técnicas tomadas

- **Versión real de Moodle**: se detectó que el entorno corre **Moodle 5.1.3**, no "5.2.3" como pidió el usuario; se avisó la discrepancia (T20-17-34, msg 36) y se usó 5.1.3 como referencia real, dejando aclarado en el README que esto no certifica toda la matriz 4.5–5.2.3.
- **Hooks API en vez de callback obsoleto**: se usa `before_standard_head_html_generation` (Hooks API), explícitamente evitando el callback deprecado `before_standard_html_head` (decisión tomada al detectar Moodle 4.x deprecations, T20-17-34 msg 36).
- **Tracker excluye sesiones con rol simulado**: bug encontrado y corregido — un profesor que hace "cambiar rol a estudiante" no debía generar telemetría de estudiante. Fix: excluir `is_role_switched($courseid)` tanto en `ingestor.php` (línea ~35) como en `lib.php` (inyección del tracker, línea ~49). Ver sección Gotchas.
- **Identidad de rate limiting no personal**: selectores canónicos (`#module-N`, `#region-main`) generados en servidor; nunca se guardan textos DOM arbitrarios ni identidad/timestamp enviados por el cliente.
- **Batching**: cola en memoria máx. 300 eventos, envío cada 20s, máx. 100 eventos/solicitud; se descartan eventos nuevos si la cola se llena (para acotar memoria). `visibilitychange`/`pagehide` intentan `sendBeacon`, si falla usan `fetch keepalive`; deliberadamente NO se usa `beforeunload` para no romper compatibilidad con caché atrás/adelante (bfcache).
- **Scroll/tiempo**: scroll = % máximo consolidado (no una fila por evento nativo); tiempo = estimación de "página visible y enfocada" con corte de 30s de inactividad — documentado explícitamente como NO evidencia de atención/asistencia real.
- **Deduplicación**: UUID (`eventid`) + índice único `(userid, eventid)` para evitar duplicados por reintentos/carreras entre fetch y beacon.
- **Privacidad**: implementado Privacy API completo (`classes/privacy/provider.php`) con exportación paginada (500 eventos), borrado por lotes (500), identidad de exportación/borrado tomada de `approved_contextlist` (nunca de `$USER` directamente).
- **Retención**: tarea programada diaria (`classes/task/purge_logs.php`) borra eventos >90 días en lotes de 1000 filas.
- **Borrado de curso**: se detectó (auditoría interna, T20-19-17 msg "244") que `delete_course()` elimina el contexto ANTES de disparar `course_deleted`, por lo que el observer debe usar `event->objectid` sin volver a consultar el contexto — implementado en `classes/observer.php` + `db/events.php`, registrado sin flag `internal`.
- **IA**: clase `classes/ai/datacurso_provider.php` con `get_course_analysis()` retornando `null` — sin llamadas HTTP, listo para que el usuario inyecte el cliente cURL hacia "DataCurso IA" propia. Respuesta se muestra como texto escapado, nunca HTML ejecutable.
- **UX del iframe (pedido explícito del usuario, corregido en 2 iteraciones UX1→UX2)**: el usuario reportó confusión porque el iframe mostraba "toda la ventana" de Moodle duplicada, con navbar/menú de usuario/footer repetidos y un botón "Open course" que competía con el reporte. Se corrigió para que el iframe muestre solo `.course-content` (secciones y actividades), oculte todo el "chrome" de Moodle vía CSS exclusivo del iframe, elimine "Open course", y ajuste altura automáticamente al contenido (con límites de seguridad 160–120000px vía `ResizeObserver` + fallback). El iframe se mantiene oculto hasta verificar el aislamiento CSS (evita "flash" de Moodle completo). Fail-closed: si CSP bloquea el estilo o no hay `.course-content`, se muestra aviso informativo, nunca Moodle completo.
- **Requiere `.min.js.map`**: se descubrió que el loader de Moodle (`requirejs.php`) exige que exista el `.min.js.map` correspondiente para servir el AMD real cuando `rev=-1` (cache desactivada); sin el map, sirve el archivo ES fuente literal y falla con `Unexpected token 'export'`. Los `.min.js` se distribuyen sin minificar (código legible) para no requerir build con Node/Grunt en instalación — el nombre `.min.js` es solo por convención del cargador de Moodle, no por minificación real.

## Estado actual: qué está hecho, qué se probó y cómo

Archivos existentes (confirmados por README y mensajes de status):
- `version.php`, `lang/en|es/local_datacurso_heatmap.php` (41 claves EN/ES)
- `db/install.xml` (tabla `local_datacurso_heatmap_logs`, validado contra XSD)
- `db/access.php`, `db/hooks.php`, `db/events.php`, `db/tasks.php`
- `lib.php`, `classes/hook_callbacks.php`
- `ajax/save_batch.php`, `classes/local/ingestor.php`
- `classes/ai/datacurso_provider.php`
- `classes/privacy/provider.php`, `classes/task/purge_logs.php`
- `classes/observer.php`
- `amd/src/tracker.js`, `amd/src/report.js` + `amd/build/*.min.js` y `.min.js.map`
- `templates/report.mustache`, `styles.css`, `view.php`, `classes/output/renderer.php`
- Tests: `tests/ingestor_test.php`, `tests/report_test.php`, `tests/privacy_provider_test.php`, `tests/purge_logs_test.php`, `tests/observer_test.php` (PHPUnit); `tests/tracker_test.cjs`, `tests/report_js_test.cjs`, `tests/amd_loading_test.cjs` (Node)
- `README.md`, `LICENSE.txt`

**Pruebas ejecutadas y pasadas:**
- Node: 65/65 PASS (19 tracker + 38 reporte + 8 loader), comando: `node --test tests/tracker_test.cjs tests/report_js_test.cjs tests/amd_loading_test.cjs` (desde `C:\moodle-dev`, con paths `moodle/public/local/datacurso_heatmap/tests/...`).
- PHP lint: 23/23 archivos con `php -l` en contenedor Docker aislado (`php:8.3-cli`, `--network none`, montaje readonly).
- XMLDB validado contra XSD local de Moodle: PASS.
- Idiomas: 41/41 claves EN/ES sin faltantes/duplicadas.
- **PHPUnit ejecutado una vez con éxito parcial** en entorno WSL aislado (Moodle 5.1.3, PHP 8.3.30, MariaDB 11.8.6): candidato UX1 dio **35/36 PASS** (corrida `20260926T023941Z-phpunit-ux1`). El único fallo era un fixture sin matrícula (`groups_add_member()` rechaza usuarios no matriculados) — no defecto real del plugin, corregido en `tests/report_test.php`.
- Prueba dirigida de regresión "role switch" (`20260926T024113Z-phpunit-probe-role-switch-ux1`): reprodujo **1 fallo real** — se registraba telemetría de docente al simular rol estudiante. Corregido con `is_role_switched()` en UX2.
- Candidatos empaquetados: `datcursoheatmap-0.1.0.zip` (baseline histórico, 34 archivos, no se sobreescribe), `datcursoheatmap-0.1.0-ux1.zip` (37 archivos, corrige navegación duplicada + carga AMD), `datcursoheatmap-0.1.0-ux2.zip` (excluye role-switch + fix fixture grupos). Cada candidato tiene manifest SHA256 y se verificó coincidencia ZIP↔fuente↔manifest.
- Ambiente Linux (WSL, DDEV) inicializado y operativo: 7/7 contenedores healthy, Moodle accesible en `https://moodle-dev.ddev.site`. El entorno real vive en WSL (`/home/user/projects/moodle-dev`); `C:\moodle-dev` es una copia Windows distinta — invocar DDEV desde Windows falla porque la ruta Linux no existe ahí.

**Sistema de QA paralelo montado** (`datcursoheatmap-qa`, ver sección aparte).

## Pendientes / próximos pasos explícitos (según README y última sesión)

- Instalación real del ZIP en Moodle vía admin (nunca se hizo upgrade/install real sobre el sitio principal).
- Pruebas funcionales end-to-end: navegar como estudiante, verificar POST cada 20s, probar ocultar/volver a pestaña, comprobar agregados y filtros con profesor limitado a un grupo, probar borrado/exportación Privacy API y cron, verificar el iframe en tema Boost y en el tema real de la institución.
- Retest visual/navegador real de la corrección UX (UX2) — al cierre de las sesiones capturadas, la pantalla del usuario seguía mostrando la versión anterior (no desplegada) porque la ventana de sincronización con QA del ERP no estaba disponible.
- Ejecutar las 5 suites PHPUnit completas sobre UX2 (candidato más reciente) en el entorno aislado de QA — pendiente al cierre de las sesiones.
- E2E y seguridad real del plugin (navegador real) — marcado BLOCKED por el sistema QA por falta de ventana de entorno compartido y datos sintéticos aislados.
- El usuario había pedido explícitamente (sesión T20-31-09, msg 950) que el sistema de QA "no se confunda" y trate las pruebas de Heatmap por separado de sus corridas, con ciclo: solucionar → volver a correr → hasta OK — esto se implementó pero el ciclo no llegó a cerrarse en las sesiones capturadas.

## Gotchas / problemas encontrados

1. **Ruta DDEV Windows vs WSL**: invocar DDEV desde `C:\moodle-dev` falla (`GetFileAttributesEx /home/user/projects/moodle-dev` inexistente) porque el proyecto real vive en WSL. Hay que trabajar desde `/home/user/projects/moodle-dev` en WSL.
2. **`ddev exec` puede disparar auto-build**: se descubrió que `ddev exec` intenta auto-arrancar/reconstruir si detecta el contenedor web incompleto; se recomendó usar `docker exec` en su lugar hasta resolver el control de arranque. `docker start` del contenedor web de DDEV solo levanta `/pre-start.sh`, no el supervisor completo.
3. **Role-switch produce telemetría falsa**: profesor con "cambiar rol a estudiante" seguía generando eventos de tracker como si fuera estudiante real (bug real, confirmado con PHPUnit). Fix: excluir `is_role_switched($courseid)`.
4. **`export_data()` sobrescribe documento**: cada página de exportación Privacy API necesita una ruta distinta.
5. **Borrado de curso**: Moodle elimina el contexto ANTES de emitir `course_deleted`; el observer no puede volver a resolver el contexto, debe depender de `event->objectid`.
6. **`.min.js.map` obligatorio**: sin el sourcemap, el loader de Moodle sirve el ES fuente crudo (con `export`) en vez del AMD, rompiendo con `Unexpected token 'export'`. Este bug real se detectó reproduciéndolo en vivo contra `requirejs.php` con revisión `-1`.
7. **CSP puede bloquear el `<style>` inyectado** dentro del iframe — el diseño falla cerrado (oculta el iframe) si el estilo no se pudo verificar como aplicado.
8. **Cursos extremos (>120000px)** pueden conservar scroll interno por el límite de seguridad de altura del iframe.
9. **`groups_add_member()` devuelve `false` silenciosamente** si el usuario no está matriculado — causó un falso fallo de test que parecía un bug del reporte pero era un fixture inválido.
10. **Bloqueo de infraestructura QA compartida**: el script `qa-lock.sh` exige que el repo ERP esté en `main`; en un momento el árbol estaba en `fix/563-dni-conflicts-visibility`, bloqueando sincronización — no se forzó el lock.
11. **Windows y WSL son checkouts distintos**: hay que sincronizar manualmente y verificar por SHA256 antes/después para detectar cambios ajenos.
12. **PHPUnit comparte DB con el sitio en el arnés genérico de QA**: el lanzador genérico puede inicializar PHPUnit automáticamente y el generador de datos de prueba escribe en el ERP aunque se seleccione el proyecto Heatmap — se decidió NO usar esos comandos genéricos y construir un entorno QA aislado (DB, dataroot, red y credenciales propias) solo para Heatmap.

## Referencias al repo de QA `datcursoheatmap-qa`

- El usuario pidió expresamente crear un proyecto de QA que hablara con la sesión de desarrollo, coordinando un ciclo: candidato identificado → pruebas con evidencia → hallazgos → corrección → nueva validación.
- Se encontró que ya existía una suite QA para el ERP (`erp-datacurso-qa`, otro proyecto — no confundir), así que se creó tarea QA independiente para Heatmap.
- El usuario después indicó que ya tenía un sistema QA propio corriendo en `http://localhost:4173/` (multi-proyecto) — se reutilizó ese sistema en lugar de crear un motor paralelo. Se registró el proyecto `datacursoheatmap` dentro de ese panel (target seleccionable vía `?target=datacursoheatmap#/`), conservando intacto el historial del proyecto ERP. (El panel usaba el nombre original del proyecto al momento del registro; hoy corresponde al mismo workspace `datacursoheatmap` referenciado en `CLAUDE.md`.)
- Repo GitHub privado creado: `https://github.com/datacurso/datcursoheatmap-qa` (issues de seguimiento, ej. issue #9).
- Documentados 22 casos de prueba, 5 workflows, 4 superficies E2E y matriz de seguridad dentro del panel QA.
- Resultados acumulados al cierre: 194 pruebas del arnés QA en sí (infraestructura del panel) PASS; 65 pruebas Node del plugin PASS; 2 defectos de carga AMD detectados y corregidos con retest; PHPUnit 35/36 PASS en un candidato (UX1) más 1 fallo real encontrado aparte (role-switch, corregido en UX2); **aceptación funcional global marcada BLOCKED** — E2E, PHPUnit sobre UX2 y seguridad real en navegador seguían pendientes por falta de ventana de entorno compartido.
- Documentos de salida generados por el agente QA (rutas locales fuera del repo Moodle): `C:/Users/User/Documents/Codex/2026-09-25/datacurso-heatmap-qa/outputs/heatmap-integration-report.md`, `functional-qa-final.md`, `plugin-executable-inventory.md`, `isolated-qa-execution-plan.md`, `baseline-node/evidence.json`.
- Infraestructura del panel QA vive en un repo separado `/home/user/projects/moodle-plugins-qa` (lock manager `src/lock.ts`, UI `ui/project.js`), con su propia suite de tests TDD (30+ regresiones de lock, 34/34 y 37/37 de paneles PHPUnit) — es meta-infraestructura del arnés QA, no del plugin Heatmap en sí.
- Nota de coordinación cross-sesión encontrada en otra tarea (sesión 12:49): "No voy a revertir ni modificar el trabajo de Heatmap. Esta tarea no realizó esos commits" — confirma que hay disciplina de no tocar árboles de trabajo ajenos entre agentes concurrentes.
