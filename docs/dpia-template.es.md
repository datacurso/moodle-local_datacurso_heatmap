Esta es una plantilla general, no asesoría legal. El área jurídica o el delegado de protección de datos de la institución tiene que revisarla y adaptarla antes de usarla.

# Evaluación de impacto en la protección de datos (EIPD/DPIA)

## Plugin `local_datacurso_heatmap`: seguimiento de la interacción de los estudiantes en los cursos

La estructura sigue el artículo 35(7) del RGPD. Las secciones marcadas con **[COMPLETAR]** necesitan una decisión de la institución. El resto describe cómo funciona el plugin, verificado contra su código fuente.

---

## 1. Descripción del tratamiento y sus fines

### 1.1 Naturaleza del tratamiento

Un script en el navegador del estudiante (`amd/src/tracker.js`) lleva un resumen por cada visita a la página propia de una actividad. No corre en la página del curso. El resumen contiene:

- **scroll**: la profundidad máxima de scroll alcanzada, como porcentaje de la página;
- **time**: los segundos activos estimados con la página visible y con foco. El tiempo deja de sumar después del tiempo de inactividad que fija la institución (`idletimeout`, de 5 a 600 segundos, 30 por defecto) y tiene un tope de una hora por envío;
- **rage click** y **dead click** (desactivados por defecto, los habilita el administrador): un clic sin respuesta (dead click) es un clic sobre un elemento que parece clicable pero no responde, como un enlace sin destino, un botón deshabilitado o un elemento que la página muestra con el cursor de mano; los clics sobre texto común o sobre una imagen sin enlace no se cuentan. Tres o más clics sobre el mismo elemento no interactivo en menos de un segundo son un clic repetido (rage click), y los clics de esa ráfaga no se cuentan además como clics sin respuesta. Cada lectura lleva solo una categoría de una lista cerrada (`link`, `button`, `image`, `media`, `heading`, `text`, `formfield`, `embed`, `other`).

El navegador envía el resumen de la visita (cada 60 segundos por defecto y al salir de la página) al servicio web `local_datacurso_heatmap_save_visits` del plugin, a través de `lib/ajax/service.php` de Moodle. El servidor vuelve a verificar la sesión, el curso, la matrícula, las capacidades y el formato del resumen, y guarda una fila por visita en `local_datacurso_heatmap_logs`, que se actualiza mientras la visita sigue. El usuario y la hora los fija el servidor, no el navegador, y el servidor verifica que la actividad sea del curso y que el estudiante pueda verla.

El plugin además lee las vistas de actividades del registro estándar de Moodle (`logstore_standard`) y, para cuestionarios, lecciones y actividades H5P, las duraciones que Moodle ya registra (intentos de cuestionario terminados, lecciones completadas, intentos de H5P) en lugar de la estimación del navegador. No crea esos registros. Moodle ya los guarda.

Una tarea programada (`classes/local/aggregator.php`) combina las dos fuentes en:

- una tabla diaria por estudiante, actividad y día (`local_datacurso_heatmap_daily`);
- una tabla por hora por curso y grupo, sin identificadores de usuario (`local_datacurso_heatmap_hourly`).

Estas tablas alimentan el reporte docente, los hallazgos basados en reglas (`classes/local/findings.php`), el resumen semanal para docentes y la vista institucional por categoría. Las vistas precalculadas del reporte (`local_datacurso_heatmap_snap`, `local_datacurso_heatmap_catsnap`) guardan solo agregados, nunca identificadores de usuario.

### 1.2 Mensajería

El plugin envía dos tipos de mensaje con el subsistema de mensajería de Moodle (`core_message`):

- **Mensajes de seguimiento** (proveedor `intervention`). Un docente con `local/datacurso_heatmap:intervene` escribe un mensaje a los estudiantes que todavía no abrieron una actividad. El docente ve la lista de esos estudiantes, puede sacar nombres y edita el texto antes de enviar. El plugin registra el envío (`local_datacurso_heatmap_interventions`) y, durante 7 días, cada destinatario y si volvió a la actividad (`local_datacurso_heatmap_intrecip`). Al cumplirse los 7 días se borran las filas por destinatario y quedan solo las cantidades.
- **Resumen semanal** (proveedor `weeklydigest`). Los docentes que pueden ver el reporte reciben, como mucho una vez por semana, los hallazgos principales de los cursos cuyo reporte abrieron hace poco. Tiene cifras agregadas y nombres de actividades, nunca nombres de estudiantes. El plugin guarda la última semana enviada como preferencia del usuario para no enviarlo dos veces.

Moodle guarda y entrega estos mensajes (notificación emergente y correo por defecto, según las preferencias de notificación de cada usuario). Por eso el contenido de los mensajes también queda en las tablas de mensajería de Moodle y lo cubre el proveedor de privacidad de la mensajería de Moodle.

### 1.3 Categorías de datos

- Identificadores de usuario, curso y actividad.
- Por visita: segundos activos, porcentaje máximo de scroll, la cantidad de clics repetidos y sin respuesta, y las horas en que el servidor recibió el resumen.
- Para los clics de frustración, la categoría del elemento de la lista cerrada.
- Un identificador aleatorio de la visita para descartar reintentos de red duplicados.
- Vistas tomadas del registro estándar de Moodle y las duraciones de intentos de cuestionario, lecciones e intentos de H5P.
- Para los mensajes de seguimiento: el remitente, los destinatarios durante 7 días, las cantidades y el mensaje en las tablas de mensajería de Moodle.
- **No se tratan**: coordenadas de pantalla o del mouse, teclas, texto escrito, contenido de la página, selectores CSS ni ninguna categoría especial de datos del artículo 9 del RGPD.

### 1.4 Fines

1. Mejorar el diseño instruccional del curso: qué actividades se usan y dónde los estudiantes abandonan o se traban.
2. Ayudar a los docentes a detectar estudiantes que pueden necesitar apoyo, con hallazgos agregados y mensajes de seguimiento que escribe y envía un docente.

### 1.5 Base jurídica

**[COMPLETAR]** La institución tiene que elegir y documentar su base jurídica: consentimiento, interés legítimo o misión de interés público, o un acuerdo de matrícula que ya cubra la analítica de aprendizaje, según la jurisdicción. El plugin admite dos modos, basados en una política opcional de la herramienta de políticas de Moodle (`tool_policy`):

- **Requiere autorización**: solo se registra a los usuarios que aceptaron la política elegida. Pensado para marcos que exigen autorización previa, expresa e informada.
- **Aviso + oposición**: se registra a todos los usuarios salvo a los que rechazaron la política, y pueden oponerse en cualquier momento. Pensado para marcos de interés legítimo o misión de interés público, o donde el acuerdo de matrícula ya cubre la analítica de aprendizaje.

Un interruptor general (`consentenabled`) viene desactivado. Mientras está desactivado no se verifica el consentimiento y se registra a todos los estudiantes matriculados que tienen `local/datacurso_heatmap:track`.

### 1.6 Responsable y contacto

**[COMPLETAR]** Nombre del responsable del tratamiento (la institución) y del delegado de protección de datos o punto de contacto, si lo hay.

### 1.7 Asistente de IA (opcional)

Esta sección aplica solo cuando el sitio usa el asistente de IA Jedomi (`local_jedomi`) y el administrador encendió uno de los ajustes de la pestaña **Análisis con IA** del plugin (los dos están apagados por defecto; los administradores del sitio siempre pueden usarlo).

- **Qué hace el plugin**: ofrece siete funciones de servicio web de solo lectura (`db/services.php`, `classes/external/`) que devuelven las mismas cifras agregadas que el reporte: alcance, vistas, tiempo activo medio, profundidad de scroll, frustración y hallazgos por actividad, estudiantes activos por hora y por día, la comparación de dos periodos y las cifras institucionales por categoría. El plugin no hace ninguna llamada de red.
- **Qué sale del sitio**: Jedomi ejecuta estas funciones como el usuario que conversa y envía sus resultados, junto con la conversación, al servicio de IA de Datacurso a través del proveedor `aiprovider_datacurso`. Los resultados contienen nombres de cursos, secciones, actividades, categorías y grupos con sus identificadores internos, conteos y porcentajes. Nunca contienen el nombre, el correo, el usuario, el identificador ni una cifra de un estudiante, ni la lista de estudiantes que no abrieron una actividad (solo cuántos). Jedomi agrega su mensaje de sistema (nombre y URL del sitio, rol del usuario en el chat, nombre e identificador del curso, título de la página) y la conversación, y el proveedor agrega el identificador del sitio, la URL del sitio, el idioma y un identificador seudónimo del usuario (un hash con clave, no el identificador de Moodle). Solo el chat web de Jedomi ofrece estas funciones; su canal de Telegram y sus agentes programados no.
- **Destinatario**: el servicio de IA de Datacurso, a través de Jedomi. Jedomi declara esta ubicación externa en su propia Privacy API (`jedomi_ai_service`). En Moodle, Jedomi guarda el chat web solo en la caché de sesión del usuario y registra las consultas SQL de sus propias herramientas 30 días por defecto (`profiler_retention_days`). **[COMPLETAR]** Rol del proveedor (encargado del tratamiento), ubicación de sus servidores, retención de las conversaciones y resultados de su lado, los modelos y subencargados que usa, las transferencias internacionales y el contrato o acuerdo de tratamiento de datos que lo cubre.
- **Medidas**:
  - Las mismas reglas del reporte: tamaño mínimo de grupo (ninguna cifra por debajo, "menos de N estudiantes" en su lugar), el filtro de consentimiento y los grupos separados. Excepción conocida: la función de hallazgos ignora el filtro de nivel de calificación y no oculta un nivel por debajo del tamaño mínimo de grupo (devuelve los hallazgos de todo el grupo o del curso); el mapa del curso y el detalle de una actividad sí lo ocultan. Cada función comprueba por su cuenta la capacidad del reporte (`viewreport`, o `viewinstitutional` por categoría), la disponibilidad del heatmap en el curso, el ajuste de IA y los grupos del usuario, sin confiar en el asistente.
  - Solo datos agregados: hay pruebas que fallan si una respuesta lleva una clave o un valor que identifique a un estudiante.
  - Las listas se cortan a 50 filas por defecto (200 como máximo).
  - Las cifras institucionales no se ordenan por números y la función le indica al asistente que no ordene docentes.
  - Jedomi oculta correos y campos de nombre en cada resultado antes de enviarlo (`anonymization_level`, basic por defecto) y, en su nivel más estricto, también nombres de usuario, otros identificadores y texto libre largo. Los identificadores numéricos nunca se ocultan.
- **La IA sugiere, no actúa**: las funciones solo leen. El asistente no puede enviar mensajes de seguimiento, cambiar el curso ni cambiar ajustes. Toda decisión sobre un curso o un estudiante queda en manos de una persona.
- **Riesgo residual**: el servicio de IA recibe nombres de cursos, secciones, actividades y grupos, que pueden describir el contenido del curso o, en el nombre de un grupo, a una persona. Si un usuario lo pide, el asistente igual podría ordenar los cursos por las cifras que recibió; la vista institucional y esta DPIA dicen que eso no debe usarse para evaluar docentes. Las herramientas propias de Jedomi quedan fuera de las reglas de este plugin: para un administrador del sitio, la herramienta de SQL de Jedomi puede leer las tablas de usuarios, y en una prueba le entregó a un administrador nombres de estudiantes y un ranking de docentes (con un docente, el control de SQL de Jedomi lo bloqueó). El mensaje de sistema de Jedomi no lleva la fecha de hoy, así que puede entender mal los periodos relativos.

---

## 2. Necesidad y proporcionalidad

### 2.1 Minimización de datos

- Solo existen las medidas de 1.1. El administrador puede desactivar cada uno, y el servidor descarta un tipo desactivado aunque una sesión vieja del navegador lo siga enviando.
- Las categorías de elemento son una lista cerrada. El servidor rechaza cualquier valor que no esté en ella.
- El tracker no usa cookies. Guarda en el `localStorage` del navegador los resúmenes de visita que el servidor todavía no confirmó, identificados por usuario, curso y visita, para enviarlos en una visita posterior; un resumen se elimina cuando el servidor lo guarda, y todo lo que tenga más de 7 días se descarta.
- A los docentes nunca se los registra: quedan excluidos quienes pueden ver el reporte, los invitados, los usuarios sin matrícula activa y los que cambiaron de rol.
- El seguimiento se puede desactivar por curso y por categoría.

### 2.2 Retención

- Resúmenes de visita: 14 días por defecto (`retentiondays`, de 1 a 3650). Se borran recién cuando ya se combinaron en los agregados.
- Agregados diarios y por hora: 365 días por defecto (`aggretentiondays`). Nunca pueden conservarse menos tiempo que los resúmenes de visita.
- Filas de seguimiento por destinatario: 7 días.
- Una tarea programada (`classes/task/purge_logs.php`) borra todos los días las filas vencidas.
- Las vistas del registro estándar de Moodle siguen la retención de registros de Moodle, no la del plugin.

### 2.3 Necesidad frente a alternativas menos invasivas

**[COMPLETAR]** Explique por qué hace falta un seguimiento a nivel de actividad para los fines declarados, en lugar de usar solo los informes de finalización y de registros que Moodle ya trae.

---

## 3. Riesgos para los derechos y libertades de los interesados

| Riesgo | Descripción | Nivel |
|---|---|---|
| Perfilado del comportamiento de aprendizaje | Los agregados y los hallazgos podrían usarse para etiquetar estudiantes más allá del fin pedagógico declarado. | **[COMPLETAR]** |
| Menores de edad | A los estudiantes menores se los puede registrar como a cualquiera. La aceptación o la oposición en su nombre usa la opción estándar de Moodle en `tool_policy`. El plugin no verifica la edad. | **[COMPLETAR]** |
| Efecto disuasorio | Saber que la actividad se observa, aunque sea en forma agregada, podría hacer que los estudiantes exploren el material con menos libertad. | **[COMPLETAR]** |
| Reidentificación en grupos pequeños | Una cifra de un grupo muy pequeño podría revelar lo que hizo una persona. | Reducido por el tamaño mínimo de grupo (ver 4.1). No eliminado en todos los casos, por ejemplo cuando el docente sabe exactamente quién está en un grupo. |
| Identificación de quienes no abrieron una actividad | Un docente que envía un mensaje de seguimiento ve qué estudiantes no abrieron una actividad. | Limitado a `local/datacurso_heatmap:intervene` (profesores con permiso de edición y gestores por defecto) y a ese único dato. **[COMPLETAR]** |
| Mensajes no deseados o excesivos | Se podrían enviar mensajes de seguimiento con demasiada frecuencia. | Reducido por límites por envío y por día (ver 4.1). Los destinatarios pueden gestionar la notificación en sus preferencias. |
| Evaluación del personal | Los agregados podrían usarse para comparar o clasificar docentes según la actividad de sus cursos. | Reducido por diseño (ver 4.1). El plugin no genera ningún ranking de docentes. |
| Análisis por un servicio de IA externo | Con el análisis con IA opcional encendido, cifras agregadas y nombres de cursos, secciones y actividades llegan al servicio de IA de Datacurso a través de Jedomi (ver 1.7). | Reducido por las medidas de 1.7. **[COMPLETAR]** |
| Datos personales por las herramientas propias del asistente | Para un administrador del sitio, la herramienta de SQL de Jedomi puede devolver nombres de estudiantes o un ranking de docentes, fuera de las funciones y reglas de este plugin (ver 1.7). | No lo reduce este plugin. Depende de los ajustes de Jedomi y de quién puede usarlo. **[COMPLETAR]** |
| Decisiones automatizadas (artículo 22 del RGPD) | Un hallazgo podría derivar en una consecuencia académica o disciplinaria sin intervención de una persona. | Reducido por diseño (ver 4.1). No existe esa automatización. |

---

## 4. Medidas para afrontar los riesgos

### 4.1 Medidas incluidas en el plugin

- **Tamaño mínimo de grupo**: no se muestra ninguna cifra ni hallazgo de un grupo, cohorte o curso con menos estudiantes que `mincohortsize` (5 por defecto). En ese caso la pantalla dice "menos de N estudiantes" en lugar de un número. Vale para el reporte del curso, el calendario, la comparación antes/después, la comparación entre cohortes y la vista institucional.
- **Sin coordenadas, texto ni selectores**: ver 1.1 y 2.1.
- **Sin cookies, almacenamiento mínimo en el dispositivo**: el tracker no usa cookies. Solo guarda de forma temporal, en el `localStorage` del navegador, los resúmenes de visita que el servidor todavía no confirmó, por un máximo de 7 días (ver 2.1).
- **Sin decisiones automatizadas**: los hallazgos son sugerencias que ve el docente. Cada mensaje de seguimiento lo escribe y lo envía un docente (la función de servicio web `local_datacurso_heatmap_send_intervention`, protegida con clave de sesión y verificación de capacidades). El servidor arma la lista de destinatarios por su cuenta y nunca confía en una lista enviada por el navegador. Hay límites. Sus valores por defecto son 200 destinatarios por envío, un envío por actividad y criterio por día, y 10 envíos por docente por curso en cualquier período de 24 horas. El administrador puede cambiarlos en la pestaña General de la configuración del plugin: de 1 a 5000 destinatarios, una espera de 5 minutos a 30 días antes de la misma actividad y criterio, y de 1 a 500 envíos por día.
- **Sin rankings en la vista institucional**: los cursos se listan solo por nombre, se filtran solo por estado, y un curso por debajo del tamaño mínimo muestra su estado sin números. La vista está restringida a `local/datacurso_heatmap:viewinstitutional` (gestores por defecto).
- **Controles de disponibilidad**: el administrador puede desactivar el seguimiento por curso y por categoría (`classes/local/availability.php`), por ejemplo en cursos con menores o en una facultad que no participa.
- **Derechos de los interesados**: `classes/privacy/provider.php` implementa la Privacy API de Moodle. La exportación y el borrado funcionan con las solicitudes de datos estándar de Moodle. Cuando se borran los datos de un docente, el remitente de sus mensajes de seguimiento queda anonimizado. La sección "Exportación y borrado" del README detalla qué se exporta y qué se borra en cada caso.
- **Modos de consentimiento**: ver 1.5. Cuando un usuario rechaza o retira su aceptación, una tarea en segundo plano borra los datos de seguimiento registrados sobre él como estudiante (`consentdeleteonwithdrawal`, activado por defecto): resúmenes de visita, totales diarios y filas de destinatario de seguimientos; los mensajes de seguimiento que envió como docente se conservan. Si el administrador eligió conservar los datos, estos quedan, pero el usuario deja de contarse en los reportes. En ambos casos no se registra actividad nueva.
- **Datos recogidos antes de activar el consentimiento**: el administrador tiene que elegir de forma explícita si los conserva o si borra los de los usuarios que no dieron su consentimiento. No se borra ni se conserva nada en silencio.

### 4.2 Medidas que necesitan una decisión institucional

**[COMPLETAR]**

- Responsable del tratamiento y contacto (sección 1.6).
- Base jurídica y su justificación (sección 1.5).
- Plazos de retención efectivamente usados, si difieren de los valores por defecto (14 y 365 días).
- Si hace falta una consulta previa a la autoridad de control porque el riesgo residual es alto (artículo 36 del RGPD): SÍ/NO y por qué.
- Texto final del aviso a estudiantes (ver `docs/consent-notice.es.md`), aprobado por el área jurídica.
- Quién atiende las solicitudes de los interesados y cómo (un contacto real, no el marcador del aviso).
- Si se enciende el análisis con IA, para quién, y el contrato con el proveedor del servicio de IA (sección 1.7).

---

## Anexo: notas de referencia por jurisdicción

Estas notas son solo orientativas y no reemplazan el análisis jurídico propio de la institución.

### Colombia: Ley 1581 de 2012 y Decreto 1377 de 2013

- La Ley 1581/2012 exige autorización previa, expresa e informada del titular, con las excepciones que la propia ley prevé. El modo **Requiere autorización** está pensado para cumplir ese requisito: solo se registra a quienes aceptaron la política.
- Para menores de edad, la ley exige que prevalezcan sus derechos y su interés superior. La aceptación en su nombre pasa por el proceso de Moodle de la institución (ver 1.5), no por el plugin.
- Los titulares pueden conocer, actualizar, rectificar y suprimir sus datos, y revocar una autorización. La Privacy API y la opción de retirar la aceptación de la política lo permiten (ver 4.1).
- La autoridad de control es la Superintendencia de Industria y Comercio (SIC). El Decreto 1377/2013 regula la autorización, los avisos de privacidad y las transferencias. **[COMPLETAR: verificar con el área jurídica si corresponde el registro en el RNBD.]**

### Brasil: LGPD (Lei 13.709/2018)

- La LGPD acepta varias bases legales además del consentimiento, entre ellas el interés legítimo. Eso podría encajar con el modo **Aviso + oposición**, sujeto a la ponderación de intereses que la LGPD exige para esa base.
- Reconoce derechos similares (acceso, corrección, eliminación, oposición, portabilidad), cubiertos por los mismos mecanismos de 4.1.
- El tratamiento de datos de niños y adolescentes tiene reglas más estrictas y en general requiere el consentimiento específico de al menos uno de los padres o del responsable legal. **[COMPLETAR: confirmar con el área jurídica cómo aplica a estudiantes menores de edad.]**
- La autoridad de control es la ANPD (Autoridade Nacional de Proteção de Dados). **[COMPLETAR: verificar si hace falta algún reporte o registro ante la ANPD.]**

---

Plantilla incluida con local_datacurso_heatmap. Cada sección marcada con [COMPLETAR] necesita una decisión de la institución antes de dar por terminada esta EIPD.
