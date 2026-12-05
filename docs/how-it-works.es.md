# Cómo funciona DataCurso Heatmap

Esta guía es para administradores del sitio y docentes. Describe qué muestra la versión 1.0.2, de dónde salen los números y qué oculta a propósito. La mirada para desarrolladores y administradores de sistemas está en [technical.es.md](technical.es.md).

[Read in English](how-it-works.md)

## Contenido

- [De dónde salen los datos](#de-dónde-salen-los-datos)
- [Quién cuenta como estudiante](#quién-cuenta-como-estudiante)
- [El reporte del curso](#el-reporte-del-curso)
- [Métricas](#métricas)
- [Hallazgos](#hallazgos)
- [La vista institucional](#la-vista-institucional)
- [Protecciones de privacidad](#protecciones-de-privacidad)
- [Consentimiento](#consentimiento)
- [Disponibilidad por curso y categoría](#disponibilidad-por-curso-y-categoría)
- [Exportaciones](#exportaciones)
- [El resumen semanal](#el-resumen-semanal)
- [Mensajes de seguimiento](#mensajes-de-seguimiento)
- [Qué configura el administrador](#qué-configura-el-administrador)
- [Cuando el cron no corre](#cuando-el-cron-no-corre)
- [Límites conocidos](#límites-conocidos)

## De dónde salen los datos

El plugin combina dos fuentes.

1. **Su propio tracker.** Un script pequeño corre en el navegador del estudiante en la página propia de una actividad (una página, un cuestionario, un foro, etc.). No se carga en la página del curso. Registra un resumen por visita: el punto más profundo de scroll alcanzado, el tiempo activo y, si un administrador lo habilita, clics repetidos y clics sin respuesta. Los clics comunes no se registran. Nunca registra el texto de la página, el contenido de formularios, coordenadas ni los selectores CSS de la página. Envía lo que reunió aproximadamente una vez por minuto, y otra vez cuando el estudiante sale de la página o la oculta.
2. **El log estándar de Moodle.** Cada vez que un estudiante abre una actividad, Moodle escribe una entrada "course module viewed" en su log estándar. El plugin lee esas entradas para contar vistas. Esta parte no depende del script del navegador.

Una tarea programada combina las dos fuentes en totales diarios y por hora cada 15 minutos. El reporte se arma con esos totales, nunca con los resúmenes de visita crudos.

## Quién cuenta como estudiante

El plugin llama a este grupo la *población rastreable* de un curso. Un usuario está en ella cuando se cumple todo esto:

- tiene una matriculación activa en el curso,
- tiene `local/datacurso_heatmap:track` ahí (el rol estudiante la tiene por defecto),
- **no** tiene `local/datacurso_heatmap:viewreport` ahí, así que docentes y gestores nunca se cuentan, aunque también tengan un rol de estudiante,
- si el consentimiento está activo, las reglas de consentimiento permiten rastrearlo (ver [Consentimiento](#consentimiento)).

Al elegir un grupo, solo cuentan sus miembros. Todos los porcentajes del reporte usan esta población como base.

## El reporte del curso

**Quién lo ve:** usuarios con `local/datacurso_heatmap:viewreport` en el curso. Por defecto son el profesor sin permiso de edición, el profesor y el gestor. En la navegación del curso aparece un enlace **DataCurso Heatmap** cuando el mapa de calor está disponible en ese curso.

El reporte tiene cuatro pestañas. Cada una guarda sus propios filtros de período, grupo y nivel de calificación, así que cambiar una no cambia las otras.

| Pestaña | Período máximo | Período por defecto |
|---|---|---|
| Mapa del curso | 180 días | Desde el inicio del curso, con un tope de 180 días |
| Actividad por hora | 31 días | Últimos 30 días |
| Antes / después | 90 días por período | Últimos 30 días, comparados con el período de la misma duración justo anterior |
| Hallazgos | 180 días | Desde el inicio del curso, con un tope de 180 días |

Un período más largo se recorta al máximo, y la pestaña lo avisa.

En un curso con grupos separados, un docente sin `moodle/site:accessallgroups` solo ve sus propios grupos. Si no está en ningún grupo, las pestañas no muestran nada en lugar de mostrar los números de todo el curso.

El filtro de *nivel de calificación* tiene tres valores: todos los participantes, notas altas y en riesgo. Usa el total del curso en el libro de calificaciones. Un estudiante con el 80% o más del rango de calificación está en notas altas, y uno por debajo del 60% está en riesgo. Los que quedan en el medio, y los que no tienen total del curso, no están en ninguna de las dos. Los dos umbrales se pueden cambiar. El filtro no está disponible si el curso no tiene un total del curso utilizable.

### Mapa del curso

El mapa muestra las secciones del curso y sus actividades, armadas a partir de la estructura del curso. Una sección que solo tiene elementos sin página propia, como etiquetas, se deja afuera. Las actividades ocultas y restringidas aparecen con una marca. Cada actividad se colorea según la métrica que elijas: alcance, tiempo en la actividad o profundidad de scroll. También se ofrece frustración, pero solo cuando alguna actividad del período tiene datos de frustración. La escala de colores usa límites fijos, así que el mismo color significa lo mismo en cualquier curso y período:

| Métrica | Límites entre colores |
|---|---|
| Alcance | 20%, 40%, 60%, 80% |
| Profundidad de scroll | 20%, 40%, 60%, 80% |
| Tiempo en la actividad | 5, 15, 30, 60 minutos |
| Frustración | 0,5, 1, 2, 4 eventos por estudiante |

El primer escalón es siempre un cero real. Una actividad sin ningún dato se dibuja con un patrón aparte, igual que una actividad con vistas pero sin tiempo medido en la métrica Tiempo en la actividad ("Sin datos", nunca "0 min"). Alcance, tiempo y profundidad de scroll van de verde oscuro a naranja intenso. Frustración tiene su propia escala de rojo claro a rojo oscuro, porque más frustración es un peor resultado: cuanto más intenso el rojo, peor. La leyenda lo indica cuando se elige Frustración.

Al hacer clic en una actividad se abre un panel de detalle con su alcance, el tiempo promedio, cuántos estudiantes todavía no la abrieron, una comparación entre los niveles de notas altas y en riesgo (solo cuando los dos son lo bastante grandes para mostrarse; si el curso no tiene total del curso, indica que no hay niveles que comparar), la tendencia frente al período de igual duración inmediatamente anterior al del mapa, en un libro sus capítulos, los hallazgos relacionados y, para quien puede enviarlos, el historial y el botón de mensajes de seguimiento.

### Actividad por hora

Una fila por cada fecha real (hasta 31) y una columna por hora, en la zona horaria de quien mira. Cada celda es la cantidad de estudiantes distintos que estuvieron activos en esa hora. "Activo" significa que el estudiante tuvo un evento del tracker o abrió una actividad según el log estándar. Debajo de la grilla hay una tendencia diaria de estudiantes activos distintos. El filtro de nivel de calificación no se aplica aquí, porque los totales por hora no guardan el detalle por estudiante.

### Antes / después

Compara el período de la pestaña con un segundo período que no se puede superponer con el primero. Para cada actividad muestra las vistas antes y después, el alcance antes y después, el cambio de alcance y el tiempo promedio por estudiante con tiempo medido. El cambio se da en puntos porcentuales y como porcentaje relativo, por ejemplo "de 75% a 35% (−40 puntos, −53%)"; el porcentaje relativo se omite cuando el primer valor es 0. Los indicadores sobre la tabla muestran el alcance promedio y el tiempo promedio entre las actividades, y cuántas actividades perdieron 20 puntos de alcance o más.

### Hallazgos

Una lista de observaciones automáticas sobre el período, agrupadas por gravedad. Ver [Hallazgos](#hallazgos).

### Antigüedad de los datos y el botón Actualizar ahora

El reporte muestra "Datos de hace ...". La antigüedad se cuenta desde el más viejo de dos momentos: cuando se armó la vista preparada más vieja de la página y cuando la tarea de combinación completó su última ejecución. Así, una vista armada hoy con totales que hace días no se combinan muestra su antigüedad real. Cuando no se usó ninguna vista preparada, muestra "Actualizado ...", contado desde la última ejecución de la tarea de combinación. Si la tarea de combinación nunca corrió, dice "Todavía no se conoce la antigüedad de los datos." El botón **Actualizar ahora** le pide a Moodle que corra la tarea de combinación apenas la tome el cron. Se puede usar una vez cada 5 minutos por curso.

Algunas vistas se preparan de antemano. Cuando una vista todavía no está lista, la pestaña muestra "Calculando…" y se carga sola cuando la vista está lista. Mientras espera, consulta cada 5 segundos y en cada consulta intenta armar ella misma una vista faltante, así que para eso no depende del cron. Después de 36 consultas (unos 3 minutos) deja de esperar y muestra un mensaje.

## Métricas

| Métrica | Qué mide | Cómo se calcula |
|---|---|---|
| Alcance | Cuántos estudiantes pasaron por la actividad | Estudiantes con al menos una vista en el log estándar, o algo de tiempo activo registrado en esa actividad en el período, dividido por la población rastreable. Se muestra como porcentaje y como "alcanzados / población". |
| Tiempo en la actividad | Cuánto tiempo le dedicaron | Total de segundos activos registrados en la actividad, dividido por la cantidad de estudiantes con tiempo medido. Con vistas pero sin tiempo medido muestra "Sin datos". |
| Profundidad de scroll | Hasta dónde bajaron en la página | La mediana del scroll más profundo de cada estudiante en el período, entre los estudiantes con una lectura de scroll. La profundidad de scroll es cuánto de la página estuvo en pantalla, como porcentaje de su alto. Una página más corta que la ventana cuenta como 100%. |
| Frustración | Clics que parecen no llevar a nada | Clics repetidos más clics sin respuesta en la actividad, divididos por los estudiantes con alguna señal en ella, frustración incluida. Solo si el seguimiento de frustración está activo. |
| Vistas | Cuántas veces se abrió la actividad | Cantidad de entradas "course module viewed" en el log estándar. La usa el hallazgo de actividad fría. |

Cómo mide el tracker el tiempo y la frustración:

- **El tiempo activo** solo cuenta mientras la página está visible y la ventana tiene el foco, y se corta cuando pasa el tiempo de inactividad (30 segundos por defecto, que el administrador puede fijar entre 5 y 600) desde la última tecla, pulsación del puntero, scroll o movimiento del mouse del estudiante. Un solo envío informa como máximo una hora de tiempo.
- **Los cuestionarios, las lecciones y los H5P** toman en cambio su tiempo activo de las duraciones propias de Moodle: un intento de cuestionario terminado, una lección completada y un intento de H5P, en el día en que terminaron.
- **Un libro** guarda su tiempo activo y su profundidad de scroll por capítulo. Las cifras del libro siguen cubriendo el libro entero, y su panel de detalle lista cada capítulo visible con cuántos estudiantes lo leyeron, su tiempo promedio y la mediana de su scroll más profundo.
- **La profundidad de scroll** es el mayor porcentaje de la página alcanzado. Solo se envía cuando sube.
- **Clic repetido:** tres o más clics en menos de un segundo sobre el mismo elemento, dentro del área de contenido principal, cuando ese elemento no es interactivo. Cada ráfaga se informa una vez, y sus clics no se cuentan además como clics sin respuesta.
- **Clic sin respuesta:** un clic suelto, dentro del área de contenido principal, sobre un elemento que parece clicable (un enlace, botón, campo de formulario, rol de control o cursor de mano) pero no es interactivo (no es un enlace con dirección, un botón o campo de formulario habilitado, una etiqueta `label`, un `summary`, un elemento con rol de botón, enlace, pestaña o ítem de menú, un elemento con atributo onclick ni uno con tabindex no negativo).

De los clics repetidos y sin respuesta solo se guarda un tipo de elemento general, uno de: enlace, botón, imagen, multimedia, título, texto, campo de formulario, contenido incrustado, otro.

## Hallazgos

Todas las reglas usan solo totales agregados. Los umbrales están fijos en el código. Una regla se omite cuando hay menos estudiantes que el tamaño mínimo de grupo.

| Hallazgo | Cuándo aparece |
|---|---|
| Actividad fría | Las vistas de una actividad están en el 25% o menos de la mediana de vistas de las actividades del curso. Necesita al menos dos actividades y una mediana mayor que cero. |
| Caída por sección | El alcance de una sección cae 40 puntos porcentuales o más respecto del período de la misma duración justo anterior. |
| Brecha entre niveles de calificación | En una actividad, el tiempo promedio del nivel en riesgo es la mitad o menos que el del nivel de notas altas. Los dos niveles necesitan al menos el mínimo de estudiantes alcanzados en esa actividad. |
| Lectura superficial | En una página o libro, la mediana del scroll más profundo de cada estudiante está por debajo del 40%. Solo cuentan los estudiantes con una lectura real de scroll, y tienen que ser al menos el mínimo. |
| Frustración alta | En una actividad, el promedio de clics repetidos más clics sin respuesta por estudiante es 3 o más. |
| Entregó sin ver el material | En una tarea o cuestionario, el 30% o más de los estudiantes que entregaron por primera vez en el período no habían visto ninguno de los materiales (un archivo, página, URL, libro o carpeta visible y sin restricciones de acceso) ubicados antes en la misma sección, hasta el día UTC de su primera entrega. Solo en cursos organizados en secciones. |
| Tendencia antes/después | El alcance de una actividad cambia 20 puntos porcentuales o más entre los dos períodos de la pestaña Antes / después. Se muestra en la pestaña Hallazgos. |

La gravedad es alta, advertencia o información. Depende de cuánto se aleja el valor del umbral, medido contra el propio umbral. La redacción solo enuncia hechos medidos.

## La vista institucional

**Quién la ve:** usuarios con `local/datacurso_heatmap:viewinstitutional`. Por defecto solo la tiene el rol gestor. Se verifica en cada categoría, y la página de todo el sitio se verifica a nivel sitio. Las páginas de categoría se enlazan desde la navegación de la propia categoría. La página de todo el sitio está en *Administración del sitio > Informes*.

Para una categoría y todo lo que tiene debajo, la vista muestra:

- cuántos cursos hay en cada estado,
- participación: estudiantes activos como proporción de la población rastreable, sobre los cursos que se pueden contar,
- alcance medio: el promedio, sobre esos cursos, de la proporción de estudiantes activos de cada curso,
- cursos sin actividad, y actividades frías con su proporción sobre el total de actividades y un desglose por tipo de actividad,
- una tendencia de 30 días contra los 30 días anteriores, para los cursos presentes en los dos períodos, más cuántos cursos entraron y salieron,
- las subcategorías (20 por página) y los cursos propios de la categoría (50 por página) como tablas de informes de Moodle (informes de sistema del generador de informes), ordenadas solo por nombre, con filtros por nombre y, en los cursos, por estado. Las cifras se guardan en JSON, así que ninguna columna salvo el nombre se puede ordenar, lo que también evita que la vista clasifique cursos.

Cada curso recibe un estado por cada ventana de 30 días, el primero que corresponda:

| Estado | Significado |
|---|---|
| Sin seguimiento | El mapa de calor no está disponible en el curso |
| Fuera de período | El curso está oculto, empieza después de la ventana o terminó antes |
| Privacidad | Menos estudiantes que el mínimo, porque el consentimiento dejó afuera a algunos |
| Sin estudiantes | Ningún estudiante rastreable |
| Pocos estudiantes | Menos estudiantes que el mínimo |
| Sin actividad | Suficientes estudiantes, ninguno activo |
| Activo | Suficientes estudiantes, al menos uno activo |

Solo los cursos "Sin actividad" y "Activo" suman números a los totales. Cuando los totales cubren menos estudiantes que el mínimo, las cifras se reemplazan por "Pocos datos". En esta vista no aparece el nombre de ningún docente ni estudiante.

La página nunca calcula nada al abrirse. Los datos se reconstruyen todas las noches a las 03:15, hora del servidor, para las categorías que alguien abrió en los últimos 14 días (la opción *Ventana de precálculo de instantáneas*), o para todas las categorías si en ese tiempo alguien abrió la página de todo el sitio. La primera vez que se abre una categoría, la página encola una construcción y muestra "Calculando…" hasta que termina.

La página muestra "Actualizado ...", contado desde el más viejo de dos momentos: cuando se armaron las cifras de la categoría y cuando la tarea de combinación completó su última ejecución. Mientras las cifras se preparan, o si la tarea de combinación nunca corrió, dice "Todavía no se conoce la antigüedad de los datos."

## Protecciones de privacidad

### Tamaño mínimo de grupo

El tamaño mínimo de grupo (por defecto 5) es un piso por debajo del cual el plugin no muestra números de un grupo de estudiantes. Qué pasa por debajo:

- **Mapa del curso:** se oculta el mapa entero para ese período, grupo o nivel de calificación, con el mensaje "Menos de N estudiantes aportando: los datos se ocultan para proteger su privacidad."
- **Niveles de notas altas y en riesgo:** si se elige un nivel con menos miembros que el mínimo, aparece ese mismo mensaje en lugar del mapa, y el panel de detalle no compara los dos niveles.
- **Calendario y tendencia diaria:** se ocultan.
- **Hallazgos:** la regla se omite (cada regla revisa su propio conteo, ver la tabla de arriba).
- **Vista institucional:** el curso conserva su estado pero no suma números, y los totales pequeños muestran "Pocos datos".

### En un lugar los docentes sí ven nombres

La ventana de mensajes de seguimiento lista, con su nombre, a los estudiantes que no abrieron la actividad elegida en el período elegido. Solo la pueden abrir usuarios con `local/datacurso_heatmap:intervene` (por defecto, profesores con permiso de edición y gestores). Esta lista **no** está limitada por el tamaño mínimo de grupo. Es el único lugar donde el plugin muestra estudiantes individuales. El panel de detalle también muestra cuántos estudiantes no abrieron la actividad.

### Qué no se guarda

El tracker no envía ningún id de usuario (el servidor lo toma de la sesión), ni texto de la página, ni valores de formularios, ni coordenadas, ni selectores CSS. Si una versión anterior del tracker todavía envía un selector, el servidor lo revisa y lo descarta; no se guarda nada tomado de la página. Los reportes, las instantáneas, los totales por hora y la vista institucional no guardan ids de usuario.

## Consentimiento

El consentimiento viene **desactivado**. Un administrador lo activa en la pestaña **Privacidad** de la configuración del plugin y elige una política de la herramienta de políticas de Moodle (`tool_policy`). Un enlace **Gestionar políticas** debajo del selector abre la administración de políticas de Moodle. El plugin lee la respuesta de cada estudiante a la versión actual de esa política.

| Modo | A quién se rastrea |
|---|---|
| Requiere autorización | Solo a quienes aceptaron la política |
| Aviso + oposición | A todos menos a quienes la rechazaron |

Si la política no se puede leer (falta la herramienta de políticas, no hay política elegida, la política se borró o no tiene versión actual), "Requiere autorización" no rastrea a nadie y "Aviso + oposición" rastrea a todos. La pestaña Privacidad muestra el estado de la política elegida y avisa cuando algo está mal, por ejemplo cuando la política no es opcional o el sitio no usa la herramienta de políticas como gestor de políticas.

Para un estudiante que no se puede rastrear: el tracker no se carga, lo que se envíe se rechaza, sus registros quedan afuera de la combinación y no se cuenta en la población.

Cada pestaña muestra una nota debajo de los filtros con cuántos estudiantes no se incluyen y por qué, por ejemplo "6 estudiantes no se incluyen porque se opusieron al seguimiento" ("Un estudiante no se incluye..." cuando hay uno solo), o "Menos de N estudiantes..." cuando el número es menor que el tamaño mínimo de grupo. Cuando quedan tan pocos estudiantes que el reporte no muestra cifras, la nota lo explica en todas las pestañas. La nota también se agrega a las exportaciones.

**Retiro.** Cuando un estudiante rechaza o revoca la política elegida, corre una tarea en segundo plano en el siguiente cron. Por defecto borra, en todos los cursos, los datos registrados sobre ese estudiante: sus resúmenes de visita, sus totales diarios y las filas de seguimiento que lo nombran como destinatario. Los mensajes de seguimiento que envió como docente se conservan y lo siguen nombrando como remitente, porque la política de consentimiento trata sobre el seguimiento de su actividad. Si el administrador eligió conservar los datos al retirar el consentimiento, los datos quedan, el estudiante deja de contarse y se descartan las vistas preparadas del curso.

**Datos juntados antes de activar el consentimiento.** El administrador decide una sola vez si conservarlos o borrarlos. El borrado corre en segundo plano, curso por curso, y solo cuando la política está en un estado válido.

La pestaña Privacidad también enlaza un modelo de aviso de consentimiento y una plantilla de EIPD, en inglés y en español, que los administradores pueden leer y descargar. Son plantillas, no asesoramiento legal.

## Disponibilidad por curso y categoría

En la pestaña **Disponibilidad** un administrador puede limitar el plugin a algunos cursos. Hay dos ajustes, uno para cursos y otro para categorías, cada uno una lista desplegable estándar de Moodle con tres modos:

- **Todos los cursos** / **Todas las categorías** (por defecto): sin restricción.
- **Ocultar en cursos** / **categorías seleccionados**: apagado en los de la lista.
- **Mostrar solo en cursos** / **categorías seleccionados**: encendido solo en los de la lista.

Reglas:

- Una categoría incluye todas sus subcategorías.
- Cuando un curso está en la lista del ajuste de cursos, decide el ajuste de cursos, diga lo que diga el de categorías.
- Cada ajuste guarda como máximo 500 ids. "Mostrar solo en seleccionados" con la lista vacía no se puede guardar, y una lista vacía siempre se comporta como "Todos".
- La pestaña muestra un resumen en vivo del efecto.

En un curso donde el mapa de calor está apagado: el tracker no se carga, lo que se envíe se rechaza, las vistas del log estándar dejan de combinarse, desaparece el enlace de navegación, el reporte muestra un aviso (con un enlace a la pestaña Disponibilidad de la configuración para los administradores), se rechazan los mensajes de seguimiento y el botón de actualizar, no se preparan vistas de antemano, el resumen semanal lo omite y la vista institucional lo muestra como "Sin seguimiento". Los datos ya registrados se conservan. La actividad del tiempo en que el curso estuvo apagado no se recupera cuando se vuelve a encender.

## Exportaciones

Cada pestaña del reporte del curso se puede descargar en Excel (`.xlsx`) o PDF, con los mismos filtros que la pantalla. El Excel es una sola hoja con la tabla principal primero y las demás tablas debajo; los títulos y encabezados de las tablas del PDF usan el color del tema del sitio. Los dos incluyen los datos del reporte: el período, el grupo, el nivel de calificación, la antigüedad de los datos (el mismo texto de la tarjeta de estado), el tamaño mínimo de grupo, la nota de consentimiento si la hay, el nombre de quien exportó y la fecha. Una descarga nunca calcula nada: si una vista todavía se está preparando, se vuelve al reporte con un mensaje para intentarlo de nuevo en un momento. Cada descarga queda registrada como un evento `report_exported`.

La vista institucional también se puede descargar en Excel o PDF, para la categoría que se está viendo o para todo el sitio, con el mismo permiso. La hoja de Excel empieza con los cursos de la categoría (con las subcategorías cuando no tiene cursos propios, como todo el sitio) y el PDF va del resumen al detalle en las páginas que necesita, sin secciones vacías. Queda registrada como un evento `institutional_exported`. La tabla de cursos ofrece además la descarga propia de Moodle (CSV, Excel y otros formatos); esa descarga no queda registrada como `institutional_exported`.

## El resumen semanal

Todos los lunes a las 06:xx, hora del servidor (el minuto se elige al azar cuando se instala la tarea), el plugin prepara un mensaje por docente.

- Cubre los cursos cuyo reporte alguien abrió en los últimos 14 días (la opción *Ventana de precálculo de instantáneas*), donde el docente tiene `viewreport` y una matriculación activa. En un curso con grupos separados, además necesita `moodle/site:accessallgroups`.
- Para cada curso lista los 3 hallazgos principales de los últimos 7 días, los más graves primero, hasta 20 cursos recientes que tengan hallazgos. El resto se resume como "+N más".
- Un curso cuya vista de los últimos 7 días no está lista se omite esa semana. El resumen nunca calcula vistas por su cuenta.
- No se envía ningún mensaje si no hay hallazgos. Cada docente recibe como máximo uno por semana ISO.
- Se envía por la mensajería de Moodle como "Resumen semanal de hallazgos del mapa de calor". Cada docente lo puede apagar en sus preferencias de notificación. Los administradores lo pueden apagar para todos en la configuración del plugin o en la configuración de notificaciones de Moodle.

## Mensajes de seguimiento

Desde el panel de detalle de una actividad, un usuario con `local/datacurso_heatmap:intervene` puede escribirles a los estudiantes que no la abrieron en el período elegido.

- La ventana lista a esos estudiantes con su nombre, todos marcados. El docente puede desmarcar algunos y editar el asunto y el texto.
- Al enviar, el servidor vuelve a armar la lista con los datos actuales y solo envía a quienes siguen en ella. Una solicitud modificada no puede sumar otros estudiantes.
- Límites: como máximo 200 destinatarios por mensaje, como máximo 10 mensajes por docente por curso en cualquier período de 24 horas, y no se puede volver a apuntar a la misma actividad durante 24 horas. Los tres límites se pueden cambiar en la pestaña **General** de la configuración del plugin.
- Los mensajes salen por la mensajería de Moodle como "Intervención de seguimiento docente", por defecto como notificación y por correo.
- Durante 7 días el plugin observa si cada destinatario vuelve al curso; solo cuentan los regresos dentro de esos 7 días. Después guarda solo "N contactados, M volvieron" y borra las filas de seguimiento por estudiante. Ese historial se ve junto al botón.
- Cada envío queda registrado como un evento `intervention_sent`, con la cantidad de destinatarios pero sin sus nombres.
- El registro guardado de un envío tiene la actividad, la regla, la ventana de fechas y el grupo, el remitente y los conteos. No guarda el asunto ni el texto. Cuando se borran los datos de un curso con las herramientas de privacidad de Moodle, estos registros quedan con sus conteos y se quita el remitente. Lo mismo pasa con los registros de un docente cuando se borran sus datos.

## Qué configura el administrador

Toda la configuración está en *Administración del sitio > Extensiones > Extensiones locales > DataCurso Heatmap*.

| Pestaña | Opción | Por defecto |
|---|---|---|
| General | Habilitar el seguimiento | Activado |
| General | Tipos de eventos registrados (Profundidad de scroll, Tiempo activo, Frustración) | Profundidad de scroll y tiempo activo activados, frustración desactivada |
| General | Intervalo de envío del cliente | 60 segundos (5 a 300) |
| General | Tiempo de inactividad | 30 segundos (5 a 600) |
| General | Límite de eventos (por usuario y por minuto) | 600 (60 a 10000) |
| General | Resumen semanal para docentes | Activado |
| General | Tiempo máximo del resumen semanal | 60 segundos (10 a 300) |
| General | Habilitar la vista institucional | Activado |
| General | Tamaño de lote de construcción institucional | 50 cursos (1 a 1000) |
| General | Presupuesto de tiempo de construcción institucional | 60 segundos (10 a 300) |
| General | Límites de los mensajes de seguimiento: destinatarios por mensaje, mensajes por docente por curso por día, espera antes de la misma actividad | 200, 10, 24 horas |
| Disponibilidad | Disponibilidad por curso, Disponibilidad por categorías | Todos los cursos, todas las categorías |
| Privacidad | Habilitar el seguimiento con consentimiento | Desactivado |
| Privacidad | Modo de base legal | Requiere autorización |
| Privacidad | Política de privacidad | Ninguna |
| Privacidad | Borrar datos al retirar el consentimiento | Borrar |
| Privacidad | Datos existentes | Sin decidir |
| Retención y rendimiento | Período de retención (eventos crudos) | 14 días (1 a 3650) |
| Retención y rendimiento | Retención agregada | 365 días (1 a 3650, nunca menos que la retención de eventos crudos) |
| Retención y rendimiento | Tamaño de lote de agregación | 50000 filas (1000 a 200000) |
| Retención y rendimiento | Presupuesto de tiempo de agregación | 120 segundos (10 a 300) |
| Retención y rendimiento | Habilitar instantáneas del reporte | Activado |
| Retención y rendimiento | Cálculos simultáneos bajo demanda | 2 (1 a 8) |
| Retención y rendimiento | Ventana de precálculo de instantáneas | 14 días (1 a 365) |
| Niveles de calificación | Umbral de notas altas | 80% |
| Niveles de calificación | Umbral de riesgo | 60% |
| Niveles de calificación | Tamaño mínimo de grupo | 5 (1 a 1000) |
| Salud de datos | Panel con la última combinación, el retraso, la cantidad de filas y los avisos | - |

El seguimiento queda activo apenas se instala el plugin. Si quiere configurar antes el consentimiento o la disponibilidad, desactive **Habilitar el seguimiento** justo después de instalar. Mientras está desactivado, el tracker no se carga y el servidor ignora lo que recibe.

Capacidades y sus roles por defecto:

| Capacidad | Qué permite | Roles por defecto |
|---|---|---|
| `local/datacurso_heatmap:track` | Ser rastreado | Estudiante |
| `local/datacurso_heatmap:viewreport` | Reporte del curso, resumen semanal | Profesor sin permiso de edición, profesor, gestor |
| `local/datacurso_heatmap:intervene` | Mensajes de seguimiento y la lista de estudiantes que no abrieron una actividad | Profesor, gestor |
| `local/datacurso_heatmap:viewinstitutional` | Vista institucional y su exportación | Gestor |

## Cuando el cron no corre

Casi todo lo que pasa después de la visita depende de las tareas programadas de Moodle. Si el cron se detiene:

- El tracker sigue enviando y el servidor sigue guardando eventos crudos.
- No llega nada nuevo al reporte, porque la tarea de combinación no corre. El reporte sigue mostrando lo combinado hasta la última ejecución. Su texto "Datos de hace ..." nunca es más nuevo que esa última ejecución, así que la antigüedad que muestra sigue creciendo. La pestaña **Salud de datos** también muestra cuándo corrió la última combinación.
- El botón **Actualizar ahora** encola una tarea que también necesita el cron.
- Las vistas que faltan se siguen armando cuando un docente abre una pestaña o espera en ella. Las vistas desactualizadas se siguen mostrando con su antigüedad, porque se reconstruyen en segundo plano. La excepción es una vista armada con otro tamaño mínimo de grupo u otra configuración de consentimiento: nunca se muestra y se vuelve a armar como una vista faltante.
- Los eventos crudos nunca se borran, así que la tabla de eventos crudos sigue creciendo. La tarea de retención también necesita el cron, y solo borra eventos que la combinación ya procesó.
- No se envía el resumen semanal, la vista institucional no se reconstruye (una categoría abierta por primera vez queda en "Calculando…"), no se cierran los seguimientos y no se procesan los retiros de consentimiento.
- La pestaña **Salud de datos** avisa "La tarea de agregación no se está ejecutando" cuando la tarea nunca corrió o su última ejecución tiene más de 30 minutos. También avisa cuando un administrador deshabilitó la tarea de combinación.

## Límites conocidos

- **Los días son días UTC.** Los totales diarios se guardan por día UTC. Los bordes de un período elegido en otra zona horaria se redondean a días UTC completos, y la tendencia diaria se rotula con la fecha UTC. La actividad por hora es la excepción: usa totales por hora y los muestra en la zona horaria de quien mira.
- **Solo se rastrean las páginas de actividad.** El tracker se agrega solo en páginas cuyo tipo de página empieza con `mod-` y que pertenecen a una actividad. La página del curso, el área personal y las demás páginas no se rastrean.
- **Sin JavaScript no hay señales del tracker.** Si JavaScript está desactivado o el script está bloqueado, no hay datos de tiempo, scroll ni frustración de ese estudiante. Las vistas igual vienen del log estándar de Moodle, así que el alcance las sigue contando.
- **Las vistas necesitan el log estándar.** Si `logstore_standard` está deshabilitado, no se registran vistas y el reporte avisa que los datos son parciales.
- **No dentro de marcos.** El tracker no arranca cuando la página de la actividad se carga dentro de un iframe.
- **Un tracker por página.** Cada página de actividad abierta corre su propio tracker y envía por su cuenta.
