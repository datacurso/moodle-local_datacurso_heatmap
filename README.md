# DataCurso Heatmap — `local_datacurso_heatmap`

Implementación beta de telemetría por elementos para Moodle 4.5 y posteriores.
API objetivo: Moodle 4.5–5.2.3. El código local de referencia es Moodle 5.1.3;
esto NO certifica una matriz de ejecución en todas esas versiones.

## 1. Versión e idiomas

`version.php` declara Moodle 4.5 como mínimo (`2024100700`), versión de plugin
`2026092500` (release `0.2.0`) y madurez beta. La configuración de administrador
de esta release no requiere subir el número de versión: `upgrade.php` aplica los
valores por defecto de los settings nuevos igual, y evitarlo evita marcar el
sitio compartido como pendiente de actualización mientras se coordina la ventana
de PHPUnit. `lang/en/local_datacurso_heatmap.php` contiene los textos base;
`lang/es/local_datacurso_heatmap.php`, las traducciones españolas.

## 2. Esquema XMLDB

`db/install.xml` crea `local_datacurso_heatmap_logs` automáticamente mediante el
instalador de Moodle. La tabla guarda curso, usuario, módulo opcional, tipo de
evento, selector canónico, valor y fecha de recepción del servidor.

Se añade `eventid` (UUID) con unicidad `(userid, eventid)` para deduplicar
reintentos y carreras entre fetch y beacon. Los índices cubren consultas por
curso/fecha, curso/módulo/fecha, límites de ingestión y retención.
Los nombres lógicos en `$DB` y `{tabla}` respetan `$CFG->prefix` sin hardcodearlo.

## 3. Integración con las páginas

`lib.php` contiene `local_datacurso_heatmap_inject_tracker()` y la navegación del
reporte. `db/hooks.php` y `classes/hook_callbacks.php` registran el hook soportado
`before_standard_head_html_generation`. No se usa el callback obsoleto
`before_standard_html_head`.

El tracker se carga solamente en vistas de curso y páginas de actividades de
estudiantes con matrícula activa y permiso `local/datacurso_heatmap:track`.
Invitados, usuarios con permiso de reporte, sesiones con rol cambiado e iframes
quedan excluidos. Simular el rol estudiante no debe generar telemetría docente.
Los roles personalizados necesitan que el administrador les conceda la capacidad.

## 4. Tracker y entrega por lotes

`amd/src/tracker.js` es el módulo ES y `amd/build/tracker.min.js` su distribución
AMD lista para RequireJS, escrita directamente; no se ejecutó un build.
El nombre `.min.js` responde al cargador de Moodle: este artefacto es legible,
no está minificado. Se incluyen ambos para no exigir Node/Grunt al instalar.
Se distribuyen también mapas Source Map v3 coherentes con los fuentes. Son
necesarios para que el cargador de Moodle entregue el AMD al desactivar la caché
JavaScript: sin `.min.js.map`, ese modo vuelve al archivo ES original y falla
con `Unexpected token 'export'`. No se cambia la configuración global de caché.

- Clics delegados sobre `.activity` o elementos con `data-cmid`, asociados a un
  `cmid` visible. No se capturan coordenadas, texto, teclas ni campos de formulario.
- Scroll: máximo porcentaje del documento alcanzado, consolidado al enviar;
  no se crea una fila por cada evento nativo de scroll.
- Tiempo: segundos estimados con la página visible y enfocada, hasta 30 segundos
  sin interacción. No es tiempo de atención, asistencia ni evidencia de aprendizaje.
- En una página de actividad el tiempo/scroll se asocia a su `cmid`; en el listado
  del curso usa `cmid = NULL`. No se atribuye falsamente a un módulo el tiempo
  total de la página del curso.
- Envío cada 20 segundos, máximo 100 eventos por solicitud y cola en memoria de
  300 eventos. Se descartan nuevos eventos cuando se llena para acotar memoria.
- `visibilitychange`/`pagehide` intentan `navigator.sendBeacon`; si se rechaza,
  se intenta fetch con `keepalive`. No se bloquea la navegación ni se usa
  `beforeunload`, para conservar la compatibilidad con la caché atrás/adelante.
- Reintentos normales conservan el UUID. Un beacon aceptado por el navegador NO
  confirma recepción del servidor. Cierre, suspensión, bloqueo y pérdida de red
  pueden perder datos. No hay almacenamiento persistente local ni entrega garantizada.

## 5. Endpoint y seguridad

`ajax/save_batch.php` acepta POST del mismo origen y valida `require_login`,
`sesskey`, contexto del curso, matrícula activa y capacidades. El servicio
`classes/local/ingestor.php` valida nuevamente el acceso, todas las filas y la
pertenencia/visibilidad de cada actividad antes de insertar el lote.

El servidor decide `userid`, `timecreated` y los selectores (`#module-N` o
`#region-main`), ignorando identidades, timestamps o selectores arbitrarios del
cliente. Limita el JSON a 32 KiB, la petición a 64 KiB y los eventos por minuto.
Usa `$DB`, transacción y bloqueo nativo de Moodle; no SQL interpolado.
Los datos del navegador siguen siendo manipulables por el propio estudiante:
los límites y permisos reducen abuso, no convierten telemetría en prueba fiable.

## 5b. Configuración del administrador

`settings.php` agrega `local_datacurso_heatmap` bajo **Plugins locales**, leído
únicamente a través de `classes/local/config.php` (getters estáticos con
valores por defecto y acotamiento, nunca acceso directo a `get_config()` desde
otro lugar):

- **Habilitar el seguimiento** (`enabled`, checkbox, por defecto activado):
  interruptor general. Si se desactiva, `lib.php` no inyecta el tracker y
  `ingestor::save_batch()` ignora cualquier evento entrante sin generar error.
- **Retención** (`retentiondays`, por defecto 90, acotado 1–3650 días): usado
  por la tarea programada `purge_logs`.
- **Intervalo de envío del cliente** (`flushinterval`, por defecto 20 s,
  acotado 5–300) e **inactividad** (`idletimeout`, por defecto 30 s, acotado
  5–600): se envían al tracker en milisegundos junto con la config de la página.
- **Límite de eventos** (`ratelimit`, por defecto 600 por usuario y minuto,
  acotado 60–10000): validado en `ingestor::save_batch()`.
- **Tipos de evento registrados** (`tracktypes`, checkboxes de clic/scroll/
  tiempo, todos activos por defecto): controla qué inyecta el tracker y qué
  acepta el servidor; un tipo deshabilitado se descarta también del lado del
  servidor, por si un cliente en caché todavía lo envía.

`MAX_BATCH_SIZE` (100) y la cola en memoria del cliente (300) siguen siendo
constantes fijas, no configurables: cliente y servidor deben coincidir en ese
límite sin depender de un ajuste de administrador.

## 6. Proveedor DataCurso IA

`classes/ai/datacurso_provider.php` expone:

```php
public function get_course_analysis(int $courseid, array $heatmap_data): ?string {
    return null;
}
```

No realiza solicitudes ni depende de OpenAI u otros proveedores. Inyectá ahí tu
integración con DataCurso IA usando el cliente HTTP nativo de Moodle, credenciales
del servidor, HTTPS y timeouts. Recibe únicamente agregados del curso y los grupos
autorizados; la respuesta se muestra como texto escapado, nunca HTML ejecutable.

## Reporte del profesor

Abrí el enlace **DataCurso Heatmap** en la navegación del curso o
`/local/datacurso_heatmap/view.php?courseid=ID`.

`view.php`, `classes/output/renderer.php` y `templates/report.mustache` muestran
dos columnas flexibles 30/70, apiladas en pantallas pequeñas. Los filtros de fecha
usan la zona horaria del usuario, intervalo inclusivo de días y ventana máxima
de 366 días; por defecto muestran los últimos 30 días. Los datos conservados son
solo los últimos 90 días. Se respetan grupos separados y `accessallgroups`.

El iframe es únicamente un detalle interno: el panel muestra las secciones y
actividades, sin otra barra de Moodle, menú de usuario, navegación del curso,
drawers ni pie de página. Su altura se adapta al contenido y no hay enlace
**Open course / Abrir el curso**. La navegación de la página principal se conserva.
La vista sigue usando el curso real con la sesión y permisos del profesor:
NO impersona a estudiantes ni reproduce sus restricciones de disponibilidad.
`amd/src/report.js` aplica colores fríos/cálidos según clics relativos por `cmid`,
sin evaluar selectores de base de datos. La vista bloquea navegación manual de
enlaces/formularios. Los temas/formatos personalizados deben conservar los
identificadores de actividad o adaptar el módulo de reporte.

No se cambian CSP ni cabeceras anti-iframe de Moodle. El panel permanece oculto
hasta aislar el contenido. Si una política impide cargarlo o no se encuentra la
estructura del curso, se muestra un aviso informativo; no se expone Moodle
completo ni se vuelve a ofrecer navegación redundante.

## Instalación

1. Probá primero en una copia de pruebas, no sobre la base de producción.
2. Subí el ZIP con una única carpeta raíz `datacurso_heatmap/` desde
   **Administración del sitio → Plugins → Instalar plugins**.
3. Confirmá la instalación para que Moodle cree la tabla, capacidades y tarea.
   No se requieren claves ni configuración de IA para usar el tracker/reporte.
4. En Moodle 5.1+ la ubicación física es `moodle/public/local/datacurso_heatmap/`;
   en Moodle 4.5/5.0 es `moodle/local/datacurso_heatmap/`. La URL es `/local/...`
   en ambos casos. El instalador ZIP resuelve la ubicación del plugin.
5. Mantené funcionando el cron normal de Moodle. La tarea diaria elimina eventos
   de más de 90 días en lotes de 1000 filas; no necesita cron adicional.

Esta tarea no ejecutó una instalación ni un upgrade de la base principal. En la
revisión UX posterior se observó el reporte operativo del curso 16; esa observación
no certifica la versión instalada ni autoriza usar ese curso como dato de prueba
descartable. El administrador debe revisar
su política de privacidad y comunicar la recopilación antes de habilitarla para
estudiantes. El plugin implementa metadatos, exportación y borrado por usuario y
contexto mediante Privacy API. Los registros crudos no se copian al backup de curso.
El observer de `course_deleted` elimina inmediatamente los registros del curso;
no deja datos personales huérfanos cuando Moodle elimina su contexto.

## Historial y actualización desde una instalación vieja

Historial: el componente se llamó `local_datcursoheatmap` hasta el 29-sep-2026 (formerly local_datcursoheatmap; carpetas `local/datcursoheatmap` en Moodle 4.5 y `public/local/datcursoheatmap` en 5.x), cuando pasó a llamarse `local_datacurso_heatmap`.

El rename NO pierde datos: la instalación nueva detecta el plugin viejo y migra tablas,
configuración, capacidades, preferencias de mensajería y tareas al correr el upgrade
(`classes/local/legacy_adoption.php`). Para actualizar un sitio existente, EN ORDEN:

1. **Backup de la base de datos** antes de tocar nada.
2. **Borrá la carpeta vieja** del plugin (la del punto Historial de arriba).
3. **Subí la carpeta nueva** `local_datacurso_heatmap` (`local/datacurso_heatmap` en 4.5,
   `public/local/datacurso_heatmap` en 5.x).
4. **Corré la actualización**: `admin/cli/upgrade.php --non-interactive` (o la página de
   notificaciones del administrador).
5. **NUNCA uses "Desinstalar"** sobre el plugin viejo que ya no aparece en disco: esa acción
   borra sus tablas de inmediato, antes de que el paso 4 pueda migrarlas, y la migración
   ya no tiene de dónde adoptar los datos.

## Verificación

- `node --test tests/tracker_test.cjs tests/report_js_test.cjs tests/amd_loading_test.cjs`:
  **65/65 PASS** (19 del tracker, 38 del reporte y 8 del cargador), con equivalencia
  entre fuente y distribución y validación de los mapas de código.
  El baseline histórico 0.1.0 tenía 32 pruebas; no probaba el fallback ES del
  cargador real ni la política CSP sobre los estilos inyectados.
- PHP: **23/23 archivos con sintaxis válida**; esquema XMLDB validado contra el XSD
  de Moodle. Estos chequeos no reemplazan pruebas funcionales con la base de datos.
- PHPUnit: `tests/ingestor_test.php`, `tests/report_test.php`,
  `tests/privacy_provider_test.php`, `tests/purge_logs_test.php` y `tests/observer_test.php`.
- El entorno activo está en WSL Ubuntu, `/home/user/projects/moodle-dev`.
  `C:\moodle-dev` es una copia distinta: invocar DDEV desde Windows no resuelve
  correctamente la ruta Linux. Se sincronizó solamente esta nueva carpeta de plugin.
- QA funcional usa una copia de core/vendor, base de datos, dataroot y red propios;
  un prefijo distinto dentro de la base del sitio no es aislamiento suficiente.
  No uses el lanzador genérico que inicializa PHPUnit automáticamente ni un seed
  del ERP para probar este plugin. La sincronización al sitio compartido sí requiere
  una ventana exclusiva coordinada mediante `qa-lock.sh`, sin forzar locks ajenos.
- El candidato UX1 ejecutó las cinco suites en Moodle 5.1.3, PHP 8.3.30 y
  MariaDB 11.8.6: **35/36 PASS**, corrida `20260926T023941Z-phpunit-ux1`.
  El fallo de grupos fue un fixture sin matrícula; UX2 conserva el esperado y
  corrige su preparación. La prueba independiente de cambio de rol reprodujo
  **1 fallo real de telemetría** en `20260926T024113Z-phpunit-probe-role-switch-ux1`.
  Son evidencias históricas de UX1, no aprobación de UX2 ni del navegador.
- Nunca ejecutes la suite contra la base real ni apliques un upgrade live para
  resolver un error de inicialización de PHPUnit.
- Aceptación pendiente en Moodle: instalar ZIP; navegar como estudiante;
  verificar POST cada 20 segundos; probar ocultar/volver a pestaña; comprobar
  agregados y filtros con profesor limitado a un grupo; probar borrado/exportación
  y cron; verificar iframe en Boost y en el tema real de la institución.

### Candidatos UX1 y UX2 (cambios de código, no actualización de esquema)

El ZIP original `datcursoheatmap-0.1.0.zip` se conserva como baseline histórico;
no se sobrescribe. UX1 corrige la navegación duplicada y la carga AMD en modo
sin caché. Mantiene `version.php` y la base de datos intactos: no es un paquete
de upgrade versionado para instalaciones que ya tienen la misma versión, sino
un candidato de código para revisión y validación. Una release de actualización
deberá versionarse en su ventana de instalación autorizada.

Al preparar UX1, el navegador real había reproducido el error AMD del baseline
con revisión `-1` y la interfaz Moodle duplicada en el curso 16. La corrección
pasó las pruebas locales, pero la sincronización y el retest visual esperaban una
ventana coordinada con el QA ERP activo. UX2 añade la exclusión de sesiones con
rol cambiado en la inyección y la ingestión, su regresión PHP y la reparación del
fixture de grupos. UX1 se conserva sin sobrescribir. Al congelar UX2, su retest
independiente y la aceptación visual siguen pendientes; las corridas posteriores
deben identificar el ZIP y su hash. Los resultados de mocks no equivalen a
aceptación del navegador, y este documento no afirma esa aceptación.

Los cursos excepcionales que superen 120000 px pueden conservar desplazamiento
interno por el límite de seguridad de altura. Si el formato no ofrece
`.course-content`, el panel muestra un aviso seguro en vez de Moodle completo.

### Referencias oficiales

- [Hooks API 4.5](https://moodledev.io/docs/4.5/apis/core/hooks)
- [JavaScript y módulos](https://moodledev.io/docs/4.5/guides/javascript)
- [Privacy API](https://moodledev.io/docs/4.5/apis/subsystems/privacy)
- [Versiones oficiales](https://moodledev.io/general/releases)
