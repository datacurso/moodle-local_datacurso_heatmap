# DataCurso Heatmap — `local_datacurso_heatmap`

Plugin local de Moodle: telemetría de interacción por elemento (cmid/selectores canónicos,
no coordenadas X/Y) y reporte docente con iframe del curso pintado como mapa de calor.

## Alcance — LEER PRIMERO

- Este repo es SOLO el plugin Heatmap. **No tiene relación con la suite ERP Datacurso**
  (`local_erp_datacurso*`, repo `datacurso/moodle-erp-datacurso`). No leer, editar ni
  razonar sobre el ERP desde acá.
- QA: workspace `/home/user/projects/moodle-plugins-qa/workspaces/datacursoheatmap`
  (`datacurso/datacursoheatmap-qa`) sobre el motor compartido `moodle-plugins-qa`. Lo maneja la
  sesión "Suite QA para ERP DataCurso".
- Contexto histórico (sesiones Codex del 25-sep-2026): `docs/CONTEXTO-CODEX.md`.

## Dónde vive el código

- Fuente de verdad: `/home/user/projects/datacursoheatmap` (WSL). Raíz del repo = raíz del plugin. GitHub: `datacurso/datacursoheatmap`.
- Historial: el componente se llamó `local_datcursoheatmap` (carpeta `local/datcursoheatmap` en Moodle 4.5, `public/local/datcursoheatmap` en 5.x) hasta el 29-sep-2026, cuando se renombró a `local_datacurso_heatmap` (formerly local_datcursoheatmap).
- **Actualizar un sitio con la instalación vieja** (el rename ya está hecho, NO pierde datos —
  `classes/local/legacy_adoption.php` migra tablas, config, capacidades y tareas al correr el
  upgrade): (1) borrar la carpeta vieja del plugin (la del punto Historial de arriba);
  (2) subir la carpeta nueva `local_datacurso_heatmap` (`public/local/datacurso_heatmap` en 5.x,
  `local/datacurso_heatmap` en 4.5); (3) correr `admin/cli/upgrade.php --non-interactive` (o la
  página de notificaciones). **NUNCA** uses "Desinstalar" sobre el plugin viejo que ya no está
  en disco: eso borra sus tablas antes de que la adopción pueda migrarlas.
- DDEV (`/home/user/projects/moodle-dev`) lo monta en `public/local/datacurso_heatmap` vía
  `.ddev/docker-compose.heatmap.yaml` (bind mount activo desde el 26-sep-2026 03:43Z): lo que
  editás acá es lo que sirve el sitio, sin sincronizar nada.
- DDEV es compartido con la suite ERP. Reinicios y cambios en `.ddev/` los coordina la sesión
  "Docker setup para ddev-moodle-dev": avisale antes. Purgas o PHPUnit: bajo
  `/home/user/projects/moodle-dev/qa-lock.sh acquire HEATMAP-<tarea>` → `release`.
- La copia vieja de Windows quedó en `C:\moodle-dev\_stale\`: NO editar.

## Reglas

- Moodle Coding Style. Tablas vía `{tabla}` / `$DB` (respeta `$CFG->prefix`, nunca hardcodear).
- Mínimo Moodle 4.5 (`2024100700`); referencia local Moodle 5.1.3. Nada deprecated de 4.x
  (hooks API `before_standard_head_html_generation`, no `before_standard_html_head`).
- Strict TDD: test rojo primero.
- `amd/build/*.min.js` no se minifican y **requieren** su `.min.js.map`: sin él,
  `requirejs.php` con `rev=-1` sirve el ES crudo → `Unexpected token 'export'`. Generarlos con
  `node tools/gen_amd_build.cjs <modulo> .` (build + map) desde la raíz del repo, en Windows;
  `tools/gen_map.cjs` solo regenera el map. Excluir `tools/` y `cli/seed_demo.php` del ZIP.
- Cambios de esquema/capacidades/tareas → subir `version.php`. **Solo dentro de la ventana de
  `qa-lock.sh` y con `upgrade.php` en la misma ventana**: el árbol está montado en el sitio
  compartido, y un bump suelto deja `moodle_needs_upgrading()=YES` para TODOS los proyectos
  (26-sep-2026: 70 páginas del ERP dieron 500). Agregar solo settings NO requiere bump.
- **Nada nuevo en `db/access.php`, `messages.php`, `services.php`, `events.php`, `caches.php` ni
  `tasks.php` fuera de una ventana de bump.** Moodle los lee del disco en vivo (p. ej.
  `reset_role_capabilities()`), y una capacidad declarada que no está en la BD revienta el RBAC de
  todo el sitio (26-sep-2026: rompió `role_sync` del ERP). Mientras tanto, dejar las piezas en
  archivos `*.pending` y restaurarlas dentro del mismo script que sube la versión y corre upgrade.
- **Pre-flight obligatorio dentro de la ventana, ANTES de `upgrade.php`**: cargar con config.php
  cada `db/*.php` (incluidas las piezas restauradas): `load_capability_def()`,
  `message_get_providers_from_file()`, tasks/caches/events; abortar si alguno lanza. `php -l` no
  detecta constantes inexistentes (26-sep-2026: `MESSAGE_DEFAULT_LOGGEDIN`, eliminada en 4.0, dejó
  el upgrade a medias y `needs_upgrading=YES` durante 6 min). En 4.5–5.x los providers usan
  `MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED`.
- Commits convencionales, sin atribución de IA.

## Tests

- Node (WSL no tiene node: correr desde Windows en `\\wsl$\Ubuntu\home\user\projects\datacursoheatmap`): `node --test tests/tracker_test.cjs tests/report_js_test.cjs tests/amd_loading_test.cjs`
- PHPUnit (desde WSL, en el contenedor):
  `cd /home/user/projects/moodle-dev && docker exec ddev-moodle-dev-web bash -c "cd /var/www/html/moodle && vendor/bin/phpunit --no-progress public/local/datacurso_heatmap/tests/<archivo>_test.php"`
  Listar archivos explícitamente (el directorio imprime "No tests executed").
  La BD de PHPUnit es compartida con otras sesiones: coordinar con `qa-lock.sh` si corresponde.
- Desde Windows: `MSYS_NO_PATHCONV=1 wsl -d Ubuntu -- bash -s < script.sh` (no inlinear `$VAR`).

## Gotchas conocidos

- Excluir `is_role_switched($courseid)` en inyección del tracker y en el ingestor.
- `delete_course()` borra el contexto antes de `course_deleted`: el observer usa `objectid`.
- Privacy `export_data()` sobrescribe: cada página necesita subruta distinta.
- `groups_add_member()` devuelve `false` si el usuario no está matriculado (fixtures).
- Iframe del reporte: solo `.course-content`, falla cerrado si CSP bloquea el estilo.
- Tras `upgrade.php`/`purge_caches.php` por CLI: `docker exec ddev-moodle-dev-web supervisorctl restart php-fpm` (MUC en APCu).
