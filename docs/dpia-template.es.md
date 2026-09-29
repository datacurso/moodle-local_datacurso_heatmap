Este documento es una plantilla orientativa y NO constituye asesoría legal. Debe ser revisado y adaptado por el área jurídica o el delegado de protección de datos de la institución.

# Evaluación de Impacto en la Protección de Datos (EIPD/DPIA)
## Plugin `local_datacurso_heatmap` — Seguimiento de interacción del estudiante en el curso

Estructura basada en el artículo 35(7) del RGPD/GDPR. Los apartados con **[COMPLETAR]** requieren una decisión propia de la institución; los demás están pre-llenados con hechos verificados en el código del plugin.

---

## 1. Descripción sistemática del tratamiento y sus fines

### 1.1 Naturaleza del tratamiento

El plugin registra, del lado del cliente (navegador), eventos de interacción del estudiante con elementos del curso: clics y profundidad de scroll, clasificados en una **lista cerrada de categorías de elemento** (`config::VALID_ELEMENT_KINDS`, `classes/local/config.php`) — nunca coordenadas de pantalla (X/Y) ni contenido de texto. Los eventos se agrupan en el navegador (`amd/src/tracker.js`) y se envían por lotes al servidor (`ajax/save_batch.php` → `classes/local/ingestor.php`), que los inserta en la tabla `local_datacurso_heatmap_logs`.

Un proceso programado (`classes/local/aggregator.php`) consolida esos registros brutos en agregados diarios/horarios por curso, elemento y (cuando aplica) categoría de interacción, que alimentan el reporte docente (mapa de calor) y los hallazgos automáticos de patrones (`classes/local/findings.php`).

### 1.2 Categorías de datos tratados

- Identificador de usuario y de curso (para vincular el evento, antes de agregación).
- Identificador del elemento de curso (`cmid`) y su categoría cerrada (`element_kind`).
- Tipo de interacción (clic, profundidad de scroll) y marca de tiempo.
- **No se tratan**: coordenadas de mouse/pantalla, pulsaciones de teclado, contenido de texto introducido, ni ningún dato sensible de las categorías especiales del art. 9 RGPD (salud, origen étnico, opiniones, etc.).

### 1.3 Finalidad(es)

1. Mejorar el diseño instruccional del curso (qué elementos generan uso, abandono o fricción).
2. Dar soporte a los profesores para identificar estudiantes que podrían beneficiarse de una intervención pedagógica, mediante hallazgos agregados y un mecanismo de mensajería iniciado por el profesor (`ajax/send_intervention.php`, protegido por `sesskey` y capacidades — no es un envío automático).

### 1.4 Base jurídica / interés legítimo

**[COMPLETAR]** — La institución debe elegir y documentar la base jurídica aplicable (consentimiento expreso, interés legítimo/tarea de interés público, o el marco de "autorización de matrícula" que ya cubra analítica de aprendizaje, según jurisdicción). El plugin soporta técnicamente dos modalidades operativas mutuamente excluyentes:

- **"Requiere autorización"**: el tratamiento solo se activa para los usuarios cuyo estado de aceptación de una política Moodle (`tool_policy`) específica sea "aceptado" (`status===1`). Alineado con marcos que exigen autorización previa, expresa e informada.
- **"Aviso + oposición"**: el tratamiento se activa por defecto (todo usuario cuyo estado no sea explícitamente "rechazado", `status!==0`), con aviso e información al estudiante y posibilidad de oposición en cualquier momento. Pensado para marcos de interés legítimo o tarea de interés público, o donde la autorización de matrícula ya cubre la analítica de aprendizaje.

Un interruptor maestro (`consentenabled`, por defecto `0`/apagado) determina si el tratamiento de consentimiento está activo; apagado, el plugin se comporta exactamente igual que sin esta funcionalidad (ruta rápida sin lecturas adicionales).

### 1.5 Responsable y contacto

**[COMPLETAR]**: nombre del responsable del tratamiento (la institución educativa), y del delegado de protección de datos (DPO) o punto de contacto, si aplica.

---

## 2. Evaluación de la necesidad y proporcionalidad

### 2.1 Minimización de datos

- La vocabulario de categorías de elemento es **cerrado y predefinido** por el plugin (`config::VALID_ELEMENT_KINDS`); el cliente no puede enviar categorías arbitrarias — `classes/local/ingestor.php` valida cada evento entrante contra esa lista y descarta cualquier valor fuera de ella.
- No se capturan coordenadas de mouse ni pulsaciones de teclado (ver 1.2).
- El sistema **no utiliza cookies ni almacenamiento local del navegador** (`localStorage`/`sessionStorage`) para el seguimiento — verificado directamente en `amd/src/tracker.js` (sin referencias a `localStorage`, `sessionStorage` ni `document.cookie`).

### 2.2 Proporcionalidad de la retención

- Los registros en bruto se conservan por defecto **14 días** (`config::DEFAULT_RETENTION_DAYS = 14`), configurables por el administrador entre 1 y 3650 días (`local_datacurso_heatmap/retentiondays`).
- Los agregados (ya sin identificación individual directa a nivel de reporte) se conservan por defecto **365 días**, configurables (`local_datacurso_heatmap/aggretentiondays`), con una validación que impide fijar la retención agregada por debajo de la retención en bruto.
- Una tarea programada (`classes/task/purge_logs.php`) elimina automáticamente los registros vencidos.

### 2.3 Necesidad frente a alternativas menos invasivas

**[COMPLETAR]** — La institución debe documentar por qué el seguimiento a nivel de elemento (y no, por ejemplo, únicamente estadísticas de finalización ya provistas por Moodle) es necesario para la finalidad declarada.

---

## 3. Riesgos para los derechos y libertades de los interesados

| Riesgo | Descripción | Nivel (a evaluar) |
|---|---|---|
| Perfilado del comportamiento de aprendizaje | Los agregados y hallazgos (`findings.php`) podrían usarse para clasificar o etiquetar estudiantes más allá del propósito pedagógico declarado. | **[COMPLETAR]** |
| Inferencias sobre menores de edad | Estudiantes menores podrían estar sujetos al mismo seguimiento; el plugin delega la aceptación/oposición en representación al mecanismo estándar de Moodle (`tool_policy`, "aceptar en nombre de"), pero no implementa lógica propia de verificación de edad. | **[COMPLETAR]** |
| Efecto disuasorio (chilling effect) | Saber que la actividad de curso es observada, aunque sea de forma agregada, podría inhibir la exploración libre del material por parte del estudiante. | **[COMPLETAR]** |
| Reidentificación de grupos pequeños | Un agregado sobre un grupo muy pequeño podría permitir inferir la actividad de un individuo concreto. | Mitigado técnicamente (ver 4.1), pero no eliminado en el 100% de los casos límite (p. ej. el docente conoce además la composición exacta del grupo). |
| Uso indebido para evaluación del personal docente | Los datos agregados podrían mal-emplearse para comparar o rankear profesores según la actividad de sus cursos. | Mitigado por diseño (ver 4.1) — el sistema no genera ranking de profesores. |
| Decisiones automatizadas sobre el estudiante (art. 22 RGPD) | Que un "hallazgo" automático derive en una consecuencia académica o disciplinaria sin intervención humana. | Mitigado por diseño (ver 4.1) — no hay tal automatismo en el código actual. |

---

## 4. Medidas previstas para afrontar los riesgos

### 4.1 Medidas ya implementadas en el plugin (verificadas en código)

- **K-anonimato**: ningún agregado o hallazgo se muestra si el grupo de estudiantes involucrado es menor al umbral configurable `mincohortsize` (por defecto **5**, `config::DEFAULT_MIN_COHORT_SIZE = 5`, `classes/local/config.php`). Se aplica de forma consistente en `classes/local/cohorts.php`, `classes/local/findings.php`, `classes/local/report.php` y `classes/local/calendar.php`. Bajo el umbral, la interfaz muestra "menos de N estudiantes" en lugar de un número exacto.
- **Sin coordenadas ni contenido de texto**: confirmado en `amd/src/tracker.js` y en la validación server-side de `ingestor.php` contra `VALID_ELEMENT_KINDS`.
- **Sin almacenamiento en el dispositivo**: el tracker no usa cookies ni `localStorage`/`sessionStorage` (confirmado por inspección de `amd/src/tracker.js`).
- **No hay decisiones automatizadas con efecto sobre el estudiante**: los "hallazgos" (`findings.php`) son sugerencias mostradas al profesor; cualquier mensaje al estudiante lo origina y envía manualmente el profesor a través de `ajax/send_intervention.php` (protegido por `sesskey` y capacidades de Moodle), con límites anti-spam configurables (máximo de destinatarios por envío, cooldown, máximo de envíos por día — `config::intervention_max_recipients()`, `intervention_cooldown_seconds()`, `intervention_max_per_day()`). No existe ningún mecanismo que envíe una intervención automáticamente sin acción del profesor.
- **Controles de disponibilidad por curso/categoría**: `classes/local/availability.php` permite habilitar o deshabilitar el seguimiento por curso y por categoría (con herencia de la jerarquía de categorías vía `category_path_ids()`), de modo que la institución puede excluir cursos o categorías completas (p. ej. cursos de menores, o de una facultad que decida no participar).
- **Derechos de acceso, exportación y eliminación (privacy API de Moodle)**: `classes/privacy/provider.php` implementa `export_user_data()`, `delete_data_for_user()` y `delete_data_for_users()`, integrados con el flujo estándar de "Mis solicitudes de datos" de Moodle.
- **Modos de consentimiento (esta funcionalidad)**: interruptor maestro por defecto apagado (`consentenabled=0`); cuando se activa, dos modos ("Requiere autorización" / "Aviso + oposición"); la retirada de autorización dispara, según configuración (`consentdeleteonwithdrawal`, por defecto activado), la eliminación de los datos del usuario mediante una tarea asíncrona dedicada.
- **Datos preexistentes**: al activar la funcionalidad, la disposición de los datos ya recogidos antes de habilitarla (mantener o eliminar) requiere una **decisión explícita del administrador** — nunca se purgan ni se conservan de forma silenciosa por defecto.

### 4.2 Medidas pendientes de decisión institucional

**[COMPLETAR]**:
- Responsable del tratamiento y DPO/contacto (sección 1.5).
- Base jurídica elegida y su justificación documentada (sección 1.4).
- Valores de retención efectivamente adoptados si difieren de los valores por defecto (14/365 días).
- Resultado de la consulta previa a la autoridad de control, si el riesgo residual resulta alto (art. 36 RGPD) — **[COMPLETAR: ¿se requiere consulta previa? SÍ/NO y por qué]**.
- Texto final del aviso a estudiantes (ver `docs/consent-notice.es.md`), adaptado y aprobado por el área jurídica.
- Procedimiento y responsable de atención de solicitudes de derechos (contacto real, no el placeholder del aviso).

---

## Anexo: mapeo normativo referencial

*Sección orientativa; no sustituye el análisis jurídico propio de la institución. Se describen los mecanismos sin asumir aplicabilidad automática.*

### Colombia — Ley 1581 de 2012 y Decreto 1377 de 2013

- La Ley 1581/2012 exige **autorización previa, expresa e informada** del titular para el tratamiento de datos personales, salvo las excepciones que la propia ley contempla. La modalidad **"Requiere autorización"** del plugin está diseñada para alinearse con este requisito: solo se trata a quien haya aceptado expresamente la política correspondiente.
- Tratándose de menores de edad, la Ley 1581/2012 exige que prevalezcan sus derechos y que el tratamiento respete su interés superior; el mecanismo de aceptación en representación (ver sección 1.4) delega esa verificación en el proceso institucional de Moodle, no en el plugin.
- Los titulares tienen derecho a conocer, actualizar, rectificar y suprimir sus datos, y a revocar la autorización otorgada — soportado técnicamente por la privacy API (sección 4.1) y por la posibilidad de retirar la aceptación de la política.
- La Superintendencia de Industria y Comercio (SIC) es la autoridad de control en Colombia; el Decreto 1377/2013 desarrolla aspectos de autorización, avisos de privacidad y transferencia de datos. **[COMPLETAR: verificar con el área jurídica si aplican requisitos adicionales de registro (RNBD) para la institución.]**

### Brasil — LGPD (Lei Geral de Proteção de Dados, Lei 13.709/2018)

- La LGPD reconoce múltiples bases legales además del consentimiento, incluido el interés legítimo — lo que podría alinearse con la modalidad **"Aviso + oposición"**, sujeto a la evaluación de balance de intereses que exige la propia LGPD para invocar esa base.
- Reconoce derechos del titular análogos (acceso, corrección, eliminación, oposición, portabilidad), soportados por los mismos mecanismos técnicos de la sección 4.1.
- Contiene disposiciones reforzadas para el tratamiento de datos de niños y adolescentes, exigiendo en general el consentimiento específico y destacado de al menos uno de los padres o del responsable legal. **[COMPLETAR: confirmar con el área jurídica el tratamiento aplicable a estudiantes menores de edad bajo LGPD.]**
- La autoridad de control es la ANPD (Autoridade Nacional de Proteção de Dados). **[COMPLETAR: evaluar si corresponde algún reporte o registro ante la ANPD.]**

---

*Plantilla generada para local_datacurso_heatmap, basada en el código del plugin en el worktree `feat/student-consent`. Toda sección marcada [COMPLETAR] requiere una decisión propia de la institución antes de considerar esta EIPD como finalizada.*
