# DataCurso Heatmap — `local_datcursoheatmap`

Plugin local de Moodle: telemetría de interacción por elemento (cmid/selectores canónicos,
no coordenadas X/Y) y reporte docente con iframe del curso pintado como mapa de calor.

## Alcance — LEER PRIMERO

- Este repo es SOLO el plugin Heatmap. **No tiene relación con la suite ERP Datacurso**
  (`local_erp_datacurso*`, repo `datacurso/moodle-erp-datacurso`). No leer, editar ni
  razonar sobre el ERP desde acá.
- Repo de QA propio: `/home/user/projects/datcursoheatmap-qa` → `datacurso/datcursoheatmap-qa`.
  No usar el arnés del ERP (`moodle-plugins-qa`).
- Contexto histórico (sesiones Codex del 25-sep-2026): `docs/CONTEXTO-CODEX.md`.

## Dónde vive el código

- Fuente de verdad: `/home/user/projects/datcursoheatmap` (WSL). Raíz del repo = raíz del plugin.
- DDEV (`/home/user/projects/moodle-dev`) lo monta en `public/local/datcursoheatmap` vía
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
- `amd/build/*.min.js` se escriben a mano (no minificados) y **requieren** su `.min.js.map`:
  sin él, `requirejs.php` con `rev=-1` sirve el ES crudo → `Unexpected token 'export'`.
- Cambios de esquema/capacidades/tareas → subir `version.php`.
- Commits convencionales, sin atribución de IA.

## Tests

- Node (WSL no tiene node: correr desde Windows en `\\wsl$\Ubuntu\home\user\projects\datcursoheatmap`): `node --test tests/tracker_test.cjs tests/report_js_test.cjs tests/amd_loading_test.cjs`
- PHPUnit (desde WSL, en el contenedor):
  `cd /home/user/projects/moodle-dev && docker exec ddev-moodle-dev-web bash -c "cd /var/www/html/moodle && vendor/bin/phpunit --no-progress public/local/datcursoheatmap/tests/<archivo>_test.php"`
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
