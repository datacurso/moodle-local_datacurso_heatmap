# DataCurso Heatmap

`local_datacurso_heatmap` le muestra a los docentes cómo usan los estudiantes las actividades de un curso. Registra un resumen por cada visita a una página de actividad (profundidad de scroll, tiempo activo y, si se habilitan, clics de frustración), las combina con las vistas que Moodle ya registra y las convierte en un mapa del curso, un calendario por fecha y hora, una comparación antes/después y una lista de hallazgos. Los docentes ven datos agregados y los grupos pequeños se ocultan. La única excepción es la lista de estudiantes que todavía no abrieron una actividad, que ven los docentes con permiso de edición cuando les envían un mensaje de seguimiento.

[Read in English](README.md)

## Requisitos

- Moodle 4.5 a 5.1.
- PHP: el que admita su versión de Moodle, es decir, 8.1 a 8.3 en Moodle 4.5 y 8.2 a 8.4 en Moodle 5.0 y 5.1.
- MySQL, MariaDB o PostgreSQL, en las versiones que pida su versión de Moodle.
- El cron tiene que estar corriendo. La agregación, la retención, las instantáneas, el resumen semanal y la vista institucional dependen de tareas programadas.
- Conviene tener habilitado el registro estándar (`logstore_standard`). El alcance y las vistas salen de ahí.

No necesita otros plugins.

Probado en Moodle 4.5 con PostgreSQL 14 y PHP 8.1, Moodle 5.0 con MySQL 8.4 y PHP 8.2, y Moodle 5.1 con PostgreSQL 16 y PHP 8.3 y con MariaDB 10.11 y PHP 8.4.

## Instalación

Instálelo desde el ZIP en *Administración del sitio > Extensiones > Instalar complementos*. También puede descomprimirlo a mano en `local/datacurso_heatmap` (en Moodle 5.1 es `public/local/datacurso_heatmap`) y después ejecutar la actualización desde *Administración del sitio > Notificaciones* o con `php admin/cli/upgrade.php`.

El plugin no necesita claves de API ni servicios externos.

## Qué se registra

El seguimiento queda activado apenas se instala el plugin. Desde ese momento se registra a todos los estudiantes matriculados en las páginas de actividad. Si primero quiere revisar la configuración, configurar el consentimiento o limitar el plugin a algunos cursos, desactívelo justo después de instalar: en *Administración del sitio > Extensiones > Extensiones locales > DataCurso Heatmap > General*, desmarque **Habilitar el seguimiento**. Mientras está desactivado, el tracker no se carga y el servidor descarta todo lo que recibe.

El tracker corre solo en la página propia de cada actividad (una página, un cuestionario, un foro, etc.), no en la página del curso. Registra:

- Profundidad de scroll: el porcentaje máximo de la página hasta el que bajó el estudiante.
- Tiempo activo: los segundos con la página visible y con foco. El tiempo deja de contar después de 30 segundos sin interacción. Los cuestionarios, las lecciones y las actividades H5P toman en cambio su tiempo activo de las duraciones propias de Moodle: un intento de cuestionario terminado, una lección completada y un intento de H5P.
- Clics de frustración: un clic sin respuesta es un clic sobre algo que parece clicable pero no hace nada, como un enlace sin destino, un botón deshabilitado o un elemento que se muestra con el cursor de mano; hacer clic en texto común o en una imagen sin enlace no cuenta. Tres o más clics sobre el mismo elemento no interactivo en menos de un segundo cuentan como un clic repetido, y los clics de esa ráfaga no cuentan además como clics sin respuesta. Vienen desactivados. Se habilitan en **Tipos de eventos registrados**. De cada uno se guarda solo una categoría general del elemento, como texto, imagen, enlace o botón.

Los clics comunes no se registran. Nunca registra coordenadas, teclas, texto escrito, contenido de la página ni selectores CSS. No usa cookies. Un resumen de visita que el sitio todavía no confirmó se guarda en el almacenamiento local del navegador hasta 7 días y se envía en la siguiente visita.

Las vistas no las registra el tracker. Se leen del registro estándar de Moodle, así que también incluyen vistas anteriores a la instalación del plugin, hasta donde llegue ese registro.

Solo se registra a quien cumple todo esto: tiene sesión iniciada y no es invitado, tiene matrícula activa en el curso, tiene `local/datacurso_heatmap:track`, no tiene `local/datacurso_heatmap:viewreport` y no está usando *Cambiar rol a*. A los docentes nunca se los registra.

Los eventos se envían en lotes, cada 60 segundos por defecto y cuando el estudiante sale de la página. La entrega no está garantizada. Si se cierra el navegador o se corta la red, se pueden perder eventos.

## Consentimiento y privacidad

La verificación de consentimiento es opcional y viene desactivada. Mientras está desactivada, se registra a todos los estudiantes que cumplen las condiciones de arriba. Para activarla se necesita la herramienta de políticas (`tool_policy`) como gestor de políticas del sitio, y una política opcional para usuarios con sesión iniciada con una versión vigente.

La pestaña **Privacidad** de la configuración tiene dos modos:

- **Requiere autorización**: solo se registra a los estudiantes que aceptaron la política elegida. Nadie queda registrado hasta que acepte.
- **Aviso + oposición**: se registra a todos los estudiantes salvo a los que rechazaron la política. Los estudiantes ven la política y pueden oponerse cuando quieran.

Cuando un estudiante rechaza o retira su aceptación, una tarea en segundo plano borra sus datos del mapa de calor. Se puede cambiar para conservar los datos existentes y solo dejar de registrar actividad nueva. La primera vez que se activa el consentimiento también se decide, una sola vez, qué pasa con los datos registrados hasta ese momento: conservarlos o borrar los de los estudiantes que no dieron su consentimiento. No se borra nada hasta que se elija.

En la misma pestaña hay enlaces a un modelo de aviso de consentimiento y a una plantilla de DPIA, en inglés y en español. Son plantillas, no asesoría legal.

Los grupos y los niveles de calificación con menos estudiantes que el **Tamaño mínimo de grupo** (5 por defecto) no se muestran. Esto vale para el mapa, la comparación entre niveles de calificación, el calendario, la comparación antes/después y los cursos de la vista institucional. Con grupos separados, cada docente ve solo sus grupos, salvo que tenga `moodle/site:accessallgroups`.

El plugin implementa la Privacy API de Moodle: la exportación y el borrado de datos funcionan con las solicitudes de datos estándar.

## Capacidades

| Capacidad | Contexto | Roles por defecto | Qué permite |
|---|---|---|---|
| `local/datacurso_heatmap:track` | Curso | Estudiante | Ser registrado. Los roles de estudiante personalizados también la necesitan. |
| `local/datacurso_heatmap:viewreport` | Curso | Profesor sin permiso de edición, Profesor, Gestor | Abrir el reporte del curso y descargarlo. |
| `local/datacurso_heatmap:intervene` | Curso | Profesor, Gestor | Enviar un mensaje de seguimiento a los estudiantes que no abrieron una actividad. |
| `local/datacurso_heatmap:viewinstitutional` | Categoría | Gestor | Abrir la vista institucional de una categoría. |

La configuración, la pestaña Salud de datos y los documentos modelo son solo para administradores del sitio.

Los docentes abren el reporte desde el enlace **DataCurso Heatmap** en la navegación del curso.

## Configuración

La página está en *Administración del sitio > Extensiones > Extensiones locales > DataCurso Heatmap* y tiene seis pestañas.

- **General**: el interruptor del seguimiento, los tipos de eventos registrados, cada cuánto envía eventos el navegador (60 s), el tiempo de inactividad (30 s), un límite por usuario (600 eventos por minuto), el resumen semanal para docentes y la vista institucional, cada uno con su tiempo máximo, y los límites de los mensajes de seguimiento: 200 destinatarios por mensaje, 10 mensajes por docente por curso por día y 24 horas antes de volver a apuntar a la misma actividad.
- **Disponibilidad**: active o desactive el mapa de calor por curso y por categoría. La regla del curso tiene prioridad sobre la de su categoría. En un curso desactivado no se registra nada y el reporte muestra un aviso. Los datos existentes se conservan.
- **Privacidad**: el consentimiento, como se explica arriba.
- **Retención y rendimiento**: los eventos crudos se conservan 14 días y los agregados diarios y horarios 365 días. Los agregados nunca pueden conservarse menos tiempo que los eventos crudos. Acá también están el tamaño de lote y el tiempo máximo de la agregación, las instantáneas del reporte, cuántas vistas del reporte se pueden calcular a la vez (2) y durante cuántos días se preparan por adelantado los cursos vistos hace poco (14).
- **Niveles de calificación**: los umbrales de nota del nivel de notas altas (80% del rango de notas del curso o más) y del nivel en riesgo (menos de 60%), y el tamaño mínimo de grupo. El filtro del reporte se llama "Nivel de calificación" para no confundirlo con las cohortes del sitio.
- **Salud de datos**: cantidad de filas, las últimas corridas de agregación y de purga, atraso, progreso del backfill y avisos, por ejemplo cuando el cron no está corriendo.

## Tareas programadas

| Tarea | Horario por defecto | Qué hace |
|---|---|---|
| Combinar datos de interacción en agregados diarios | Cada 15 minutos | Combina los eventos nuevos y las vistas nuevas del registro en las tablas diarias y horarias, cierra la ventana de seguimiento de 7 días de los mensajes enviados y prepara el reporte de los cursos vistos hace poco. |
| Eliminar datos vencidos del mapa de calor | Todos los días, entre las 03:00 y las 04:00 | Borra los eventos crudos más viejos que la retención de crudos, solo si ya se combinaron, y los agregados más viejos que la retención de agregados. |
| Construir la vista institucional | Todos los días a las 03:15 | Reconstruye las categorías que un gestor abrió hace poco. |
| Resumen semanal del mapa de calor para docentes | Los lunes, entre las 06:00 y las 07:00 | Le envía a cada docente una notificación con los hallazgos principales de los cursos cuyo reporte abrió hace poco. Las semanas sin hallazgos no envían nada. |

El trabajo más largo sigue en tareas ad hoc, y el botón **Actualizar ahora** del reporte encola una corrida de agregación. Cada docente puede desactivar el resumen semanal en sus preferencias de notificaciones.

## El reporte

El reporte del curso tiene cuatro pestañas, cada una con sus propios filtros:

- **Mapa del curso**: cada sección y actividad coloreada según alcance, tiempo, profundidad de scroll o frustración. Frustración tiene su propia escala roja, donde más color significa un peor resultado. Al hacer clic en una actividad se abre un panel de detalle.
- **Actividad por hora**: estudiantes activos por hora para cada fecha, más una tendencia diaria. Las horas anteriores a los datos conservados se marcan como fuera del período disponible.
- **Antes / después**: cada actividad en el período actual contra el anterior o contra un período a elección.
- **Hallazgos**: observaciones basadas en reglas, como actividades frías, caídas en una sección, lectura superficial, frustración alta, brechas entre niveles de calificación y entregas hechas sin ver el material. Cada una trae posibles causas.

El reporte también tiene una tarjeta de análisis con IA. Esta versión no incluye ningún proveedor de IA, así que el botón muestra un mensaje que dice que el análisis todavía no está disponible.

## Vista institucional

Los gestores tienen una vista agregada por categoría, y una de todo el sitio en *Administración del sitio > Informes > Vista institucional*. Muestra participación, alcance promedio, cursos sin actividad, actividades frías y una tendencia de 30 días, y después las subcategorías y los cursos de la categoría con su estado.

Está pensada para no clasificar personas. Los cursos se listan solo por nombre, se filtran solo por estado, y un curso con pocos estudiantes muestra su estado sin números. El alcance cuenta matrículas, no personas.

La vista se construye de noche y la primera vez que se abre una categoría. Solo se calculan los cursos con seguimiento y con actividad en los últimos 60 días; los demás muestran su estado (sin seguimiento, fuera de período o sin actividad) sin números, y los cursos sin actividad no cuentan en la participación ni en el alcance promedio. Se puede desactivar en la pestaña General.

## Exportaciones

Cada pestaña del reporte tiene una descarga en Excel y en PDF que coincide con la vista en pantalla, con los filtros aplicados. La vista institucional tiene su propia exportación en Excel y PDF. Cada descarga queda registrada como evento.

## Límites

- Las cifras diarias se agrupan por día UTC. En sitios fuera de UTC, los números diarios cerca de la medianoche pueden caer en el día vecino. El calendario usa datos por hora y es exacto en la zona horaria del docente.
- El tiempo activo es una estimación. No mide atención, asistencia ni aprendizaje.
- Los datos salen del navegador del estudiante. Los límites y los controles del servidor reducen el abuso, pero un estudiante igual puede alterar sus propios eventos.
- Los clics de frustración se detectan dentro de la región principal de la página (`#region-main`). Los temas que eliminan esa región no generan datos de frustración.

## Actualización

Desde 1.0.2, el plugin no tiene pasos de actualización: sus tablas se definen solo al instalarlo. Una versión que cambia las tablas, como la propia 1.0.2, requiere reinstalarlo: desinstale el plugin (esto borra sus datos), agregue la carpeta nueva y ejecute la actualización. La configuración vuelve a sus valores por defecto, así que anótela antes. Una versión que no cambia las tablas se instala encima de la anterior reemplazando la carpeta y ejecutando la actualización, y conserva todos los datos.

Las versiones anteriores a 0.7.0 usaban el nombre de componente `local_datcursoheatmap`. La instalación nueva encuentra los datos viejos y los adopta: tablas, configuración, permisos, preferencias de mensajería y tareas. Hágalo en este orden:

1. Haga un backup de la base de datos.
2. Borre la carpeta vieja `local/datcursoheatmap` (`public/local/datcursoheatmap` en Moodle 5.1). No desinstale el plugin viejo desde Moodle, porque eso borra sus tablas.
3. Agregue la carpeta nueva `local/datacurso_heatmap`.
4. Ejecute la actualización.

Si la carpeta vieja sigue ahí, la instalación se detiene sin cambiar nada.

## Desinstalación

Desinstálelo desde *Administración del sitio > Extensiones > Vista general de extensiones*. Moodle borra las tablas del plugin, así que se pierden todos los datos del mapa de calor. Exporte antes lo que quiera conservar. Los mensajes ya enviados a estudiantes y docentes quedan en sus mensajes de Moodle.

## Documentación

- [Cómo funciona](docs/how-it-works.es.md): vistas, métricas, privacidad, consentimiento, disponibilidad, exportaciones, el resumen semanal y los mensajes de seguimiento, para administradores y docentes. [In English](docs/how-it-works.md).
- [Referencia técnica](docs/technical.es.md): fuentes de datos, flujo de datos, tablas, tareas, opciones que afectan la carga y consumo de recursos medido, para desarrolladores y administradores de sistemas. [In English](docs/technical.md).

## Licencia

GNU GPL v3 o posterior. Ver [LICENSE.txt](LICENSE.txt).

Copyright 2026 DataCurso.
