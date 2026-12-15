# DataCurso Heatmap

`local_datacurso_heatmap` le muestra a los docentes cómo usan los estudiantes las actividades de un curso. Registra un resumen por cada visita a una página de actividad (profundidad de scroll, tiempo activo y, si se habilitan, clics de frustración), las combina con las vistas que Moodle ya registra y las convierte en un resumen del curso, un mapa del curso, una vista de actividad por hora, una comparación antes/después y una lista de hallazgos. Los docentes ven datos agregados y los grupos pequeños se ocultan. La única excepción es la lista de estudiantes que todavía no abrieron una actividad, que ven los docentes con permiso de edición cuando les envían un mensaje de seguimiento.

[Read in English](README.md)

## Contenido

- [Requisitos previos](#requisitos-previos)
- [Instalación subiendo el archivo ZIP](#instalación-subiendo-el-archivo-zip)
- [Instalación manual](#instalación-manual)
- [Actualización desde una versión anterior](#actualización-desde-una-versión-anterior)
- [Configuración](#configuración)
  - [Abrir la página de configuración](#abrir-la-página-de-configuración)
  - [Pestaña General](#pestaña-general)
  - [Pestaña Disponibilidad](#pestaña-disponibilidad)
  - [Pestaña Privacidad (consentimiento)](#pestaña-privacidad-consentimiento)
  - [Pestaña Retención y rendimiento](#pestaña-retención-y-rendimiento)
  - [Pestaña Niveles de calificación](#pestaña-niveles-de-calificación)
  - [Pestaña Análisis con IA](#pestaña-análisis-con-ia)
  - [Pestaña Salud de datos](#pestaña-salud-de-datos)
  - [Capacidades](#capacidades)
- [Uso del plugin](#uso-del-plugin)
  - [Abrir el reporte del curso](#abrir-el-reporte-del-curso)
  - [Filtros](#filtros)
  - [Resumen](#resumen)
  - [Leer los gráficos](#leer-los-gráficos)
  - [Mapa del curso](#mapa-del-curso)
  - [Panel de detalle de una actividad](#panel-de-detalle-de-una-actividad)
  - [Mensajes de seguimiento](#mensajes-de-seguimiento)
  - [Actividad por hora](#actividad-por-hora)
  - [Antes / después](#antes--después)
  - [Hallazgos](#hallazgos)
  - [Descargas (Excel y PDF)](#descargas-excel-y-pdf)
  - [Historia del curso (PDF y Excel)](#historia-del-curso-pdf-y-excel)
  - [Actualizar ahora](#actualizar-ahora)
  - [Vista institucional](#vista-institucional)
  - [Análisis con IA con Jedomi](#análisis-con-ia-con-jedomi)
  - [Resumen semanal para docentes](#resumen-semanal-para-docentes)
  - [Qué vive el estudiante](#qué-vive-el-estudiante)
- [Qué se registra](#qué-se-registra)
  - [Privacidad e IA](#privacidad-e-ia)
  - [Exportación y borrado](#exportación-y-borrado)
- [Tareas programadas](#tareas-programadas)
- [Límites](#límites)
- [Desinstalación](#desinstalación)
- [Más documentación](#más-documentación)
- [Licencia](#licencia)

## Requisitos previos

1. Moodle 4.5 a 5.1 (`version.php` exige Moodle 4.5, build 2024100700, y declara soporte hasta 5.1).
2. PHP: el que admita su versión de Moodle, es decir, 8.1 a 8.3 en Moodle 4.5 y 8.2 a 8.4 en Moodle 5.0 y 5.1.
3. MySQL, MariaDB o PostgreSQL, en las versiones que pida su versión de Moodle.
4. El cron tiene que estar corriendo. La agregación, la retención, las instantáneas del reporte, el resumen semanal y la vista institucional dependen de tareas programadas. Vea [Tareas programadas](#tareas-programadas).
5. Conviene tener habilitado el registro estándar (`logstore_standard`) en *Administración del sitio > Extensiones > Registros > Gestionar registros*. El alcance y las vistas salen de ahí; sin él, el reporte avisa que los datos son parciales.
6. Opcional, solo si quiere verificar el consentimiento: la herramienta de políticas (`tool_policy`) como gestor de políticas del sitio, con una política opcional para usuarios con sesión iniciada. Vea [Pestaña Privacidad (consentimiento)](#pestaña-privacidad-consentimiento).

No necesita otros plugins, claves de API ni servicios externos. El análisis con IA, opcional, necesita Jedomi (`local_jedomi`); vea [Análisis con IA con Jedomi](#análisis-con-ia-con-jedomi).

Probado en Moodle 4.5 con PostgreSQL 14 y PHP 8.1, Moodle 5.0 con MySQL 8.4 y PHP 8.2, y Moodle 5.1 con PostgreSQL 16 y PHP 8.3 y con MariaDB 10.11 y PHP 8.4.

## Instalación subiendo el archivo ZIP

1. Inicie sesión en su sitio Moodle como administrador y vaya a *Administración del sitio > Extensiones > Instalar complementos*.
2. Haga clic en **Seleccione un archivo...** (1), elija el ZIP del plugin (debe contener una sola carpeta `datacurso_heatmap`) y haga clic en **Instalar complemento desde archivo ZIP** (2). Solo se le piden datos adicionales si el tipo de plugin no se detecta automáticamente.

   ![Instalar complemento desde archivo ZIP](__docs/images/install-plugins-es.png)

3. Revise el informe de validación del plugin y haga clic en **Continuar** hasta terminar la instalación.
4. Al final, Moodle muestra la configuración del plugin. Puede guardarla tal como está y revisarla después (vea [Configuración](#configuración)).

> **El seguimiento empieza apenas termina la instalación.** Si primero quiere configurar el consentimiento o limitar el plugin a algunos cursos, desmarque **Habilitar el seguimiento** en cuanto termine la instalación (vea [Pestaña General](#pestaña-general)).

## Instalación manual

1. Descomprima el plugin y copie la carpeta `datacurso_heatmap` en:
   - Moodle 4.5 y 5.0: `{su/moodle/dirroot}/local/datacurso_heatmap`
   - Moodle 5.1: `{su/moodle/dirroot}/public/local/datacurso_heatmap` (en 5.1 la raíz web pasó a `public/`)

   La carpeta tiene que llamarse exactamente `datacurso_heatmap` y tener `version.php` directamente adentro.
2. Inicie sesión como administrador y vaya a *Administración del sitio > Notificaciones* para completar la instalación.

   También puede completarla desde la línea de comandos, en la raíz de Moodle:

   ```bash
   php admin/cli/upgrade.php
   ```

## Actualización desde una versión anterior

Desde la 1.0.2 el plugin no tiene pasos de actualización: sus tablas se definen solo al instalar.

- **Una versión que cambia las tablas, como la propia 1.0.2, necesita reinstalar, aunque el número de versión sea el mismo.** Primero desinstale la versión anterior (vea [Desinstalación](#desinstalación); esto borra sus datos) y después instale la nueva por ZIP o a mano. La configuración vuelve a los valores por defecto, así que anótela antes de desinstalar. Exporte los reportes que quiera conservar.
- **Una versión que no cambia las tablas** se instala encima de la anterior: reemplace la carpeta y ejecute la actualización. Se conservan todos los datos.

Las versiones anteriores a la 0.7.0 usaban el nombre de componente `local_datcursoheatmap`. La instalación nueva encuentra los datos viejos y los adopta: tablas, configuración, permisos, preferencias de mensajes y tareas. Hágalo en este orden:

1. Haga una copia de seguridad de la base de datos.
2. Borre la carpeta vieja `local/datcursoheatmap` (`public/local/datcursoheatmap` en Moodle 5.1). No desinstale el plugin viejo desde Moodle, porque eso elimina sus tablas.
3. Agregue la carpeta nueva `local/datacurso_heatmap`.
4. Ejecute la actualización.

La instalación se detiene sin cambiar nada si la carpeta vieja sigue ahí.

## Configuración

Toda la configuración está en una sola página con siete pestañas. Solo los administradores del sitio pueden abrirla.

### Abrir la página de configuración

1. Vaya a *Administración del sitio > Extensiones*.
2. En el bloque **Extensiones locales**, haga clic en **DataCurso Heatmap**.

   ![DataCurso Heatmap en la lista de Extensiones locales](__docs/images/local-plugins-list-es.png)

3. La página abre en la pestaña **General**. Todas las pestañas forman un solo formulario: el botón **Guardar cambios** del final guarda todas a la vez, así que puede cambiar varias pestañas y guardar una sola vez.

### Pestaña General

Ruta: *Administración del sitio > Extensiones > Extensiones locales > DataCurso Heatmap > General*.

**Seguimiento**

1. Haga clic en la pestaña **General** (1).
2. **Habilitar el seguimiento** (2): activa o desactiva el seguimiento en todo el sitio. Queda activado al instalar. Mientras está desactivado, el tracker no se carga y el servidor descarta todo lo que recibe.
3. **Tipos de eventos registrados** (3): marque qué registra el tracker. *Profundidad de scroll* y *Tiempo activo* vienen activados. *Frustración (clics repetidos o sin respuesta)* viene desactivado; márquelo para detectar clics que parecen no llevar a ninguna parte.
4. Ajuste, si hace falta:
   - **Intervalo de envío del cliente (segundos)**: cada cuánto envía el navegador lo medido mientras la página sigue abierta. Por defecto 60, de 5 a 300.
   - **Tiempo de inactividad (segundos)**: segundos sin interacción tras los cuales deja de contar el tiempo activo. Por defecto 30, de 5 a 600.
   - **Límite de eventos (por usuario y por minuto)**: se aplica en el servidor. Por defecto 600, de 60 a 10000.

   ![Pestaña General: seguimiento](__docs/images/settings-general-tracking-es.png)

**Resumen semanal y mensajes de seguimiento**

5. **Resumen semanal para docentes** (1): envía a cada docente una notificación semanal con los hallazgos principales de los cursos cuyo reporte puede ver. Un curso se incluye solo si alguien abrió su reporte hace poco y tiene hallazgos en los últimos 7 días; el docente que no tiene ningún curso así no recibe nada. Activado por defecto. **Tiempo máximo del resumen semanal (segundos)** limita cada ejecución (por defecto 60, de 10 a 300).
6. Límites de los [mensajes de seguimiento](#mensajes-de-seguimiento) (2):
   - **Mensajes de seguimiento: destinatarios por mensaje**: por defecto 200, de 1 a 5000.
   - **Mensajes de seguimiento: espera antes de otro mensaje sobre la misma actividad**: por defecto 1 día (24 horas), de 5 minutos a 30 días.
   - **Mensajes de seguimiento: mensajes por docente y curso en 24 horas**: por defecto 10, de 1 a 500.

   ![Pestaña General: resumen semanal y límites de seguimiento](__docs/images/settings-general-digest-followup-es.png)

**Vista institucional**

7. **Habilitar la vista institucional** (1): activa o desactiva la [vista institucional](#vista-institucional): su página, el enlace en la navegación de categorías y la construcción nocturna. Activada por defecto. **Tamaño de lote de construcción institucional (cursos)** (por defecto 50, de 1 a 1000) y **Presupuesto de tiempo de construcción institucional (segundos)** (por defecto 60, de 10 a 300) controlan el tamaño de cada ejecución.
8. Haga clic en **Guardar cambios** (2).

   ![Pestaña General: vista institucional y Guardar cambios](__docs/images/settings-general-institutional-es.png)

### Pestaña Disponibilidad

Sirve para limitar el plugin a algunos cursos o categorías. Por defecto está activo en todos. Cada ajuste es una fila estándar de la configuración de Moodle: una lista desplegable, una descripción que dice qué hace cada opción y el valor predeterminado debajo.

1. Haga clic en la pestaña **Disponibilidad** (1).
2. En **Disponibilidad por curso** (2), elija un modo en la lista:
   - **Todos los cursos** (por defecto): sin restricción.
   - **Ocultar en cursos seleccionados**: desactivado solo en los cursos que elija.
   - **Mostrar solo en cursos seleccionados**: activo solo en los cursos que elija.

   Al elegir uno de los dos últimos aparece un selector de cursos debajo de la lista. Escriba parte del nombre del curso y selecciónelo.
3. En **Disponibilidad por categorías** (3), elija el mismo tipo de modo para categorías. Una categoría incluye todas sus subcategorías.
4. Lea **Efecto actual** al final: resume qué hace su elección antes de guardar, seguido de qué significa desactivar un curso o una categoría.
5. Haga clic en **Guardar cambios**.

![Pestaña Disponibilidad](__docs/images/settings-availability-es.png)

Reglas:

- Cuando un curso está en **Disponibilidad por curso**, decide ese ajuste, diga lo que diga **Disponibilidad por categorías**.
- Cada selector guarda hasta 500 elementos. "Mostrar solo en cursos/categorías seleccionados" con la lista vacía no se puede guardar.
- En un curso desactivado el tracker no se carga, desaparece el enlace de navegación, el reporte muestra un aviso, se rechazan los mensajes de seguimiento y la actualización, el resumen semanal lo omite y la vista institucional lo muestra como "Sin seguimiento". Los datos ya registrados se conservan, pero la actividad del tiempo en que estuvo desactivado no se recupera.

**Ejemplo:** para probar el plugin solo en dos cursos piloto, elija **Mostrar solo en cursos seleccionados**, seleccione los dos cursos y guarde. Deje **Disponibilidad por categorías** en **Todas las categorías**.

### Pestaña Privacidad (consentimiento)

La verificación de consentimiento es opcional y viene **desactivada**. Mientras está desactivada, se registra a todos los estudiantes que se pueden registrar. Para activarla se necesita la herramienta de políticas (`tool_policy`) como gestor de políticas del sitio (*Administración del sitio > Usuarios > Privacidad y políticas > Configuración de políticas*, **Gestor de políticas del sitio** = *Políticas*) y una política opcional para usuarios con sesión iniciada con una versión vigente.

1. Haga clic en la pestaña **Privacidad** (1). Arriba se ve el estado actual y un aviso si falta algo, por ejemplo cuando el gestor de políticas del sitio no es `tool_policy`. También hay enlaces a un **Modelo de aviso de consentimiento** y a una **Plantilla de DPIA** (vea más abajo).
Cada ajuste de esta pestaña es una fila estándar de la configuración de Moodle con una lista desplegable; su descripción dice qué hace cada opción y el valor predeterminado aparece debajo. Los avisos de estado y de salud de datos conservan los colores de alerta de Moodle.

2. **Habilitar el seguimiento con consentimiento** (2): elija **Activado** para empezar a verificar el consentimiento, o deje **Desactivado** (por defecto).
3. **Modo de base legal** (3):
   - **Requiere autorización**: solo se registra a los estudiantes que aceptaron la política elegida. Nadie queda registrado hasta que acepte.
   - **Aviso + oposición**: se registra a todos los estudiantes salvo a los que rechazaron la política. Moodle muestra la política al iniciar sesión y los estudiantes pueden oponerse cuando quieran.
4. **Política de privacidad** (4): elija la política opcional que sirve de base legal. Solo aparecen políticas opcionales, vigentes y para usuarios con sesión iniciada. **Gestionar políticas** abre la administración de políticas de Moodle.
5. **Dónde se pide el consentimiento** (5): **Todo el sitio** (por defecto), o **Cursos y categorías seleccionados** (vea más abajo).
6. **Borrar datos al retirar el consentimiento** (6):
   - **Borrar** (por defecto): cuando un estudiante rechaza o retira su aceptación, una tarea en segundo plano borra sus datos del mapa de calor.
   - **Conservar**: los datos existentes se quedan, pero el estudiante deja de contarse en los reportes y no se registra actividad nueva.
7. **Datos existentes** (7): una decisión única sobre los datos registrados antes de activar el consentimiento. Empieza en **Sin decidir todavía** (por defecto); elija **Conservar datos existentes** o **Borrar datos existentes** de los estudiantes que no dieron su consentimiento. Para borrar hay que marcar la casilla de confirmación debajo de la lista, que indica cuántos estudiantes se ven afectados. No se borra nada hasta que se elija. Una vez aplicada la decisión, la lista queda deshabilitada y muestra la fecha.
8. Haga clic en **Guardar cambios**.

**Dónde se pide el consentimiento.** Elija dónde se aplica la única política:

- **Todo el sitio (por defecto)**: todos los cursos piden consentimiento, como se describe arriba.
- **Cursos y categorías seleccionados**: solo piden consentimiento los cursos elegidos y los cursos de las categorías elegidas y sus subcategorías. Elija cursos, categorías o ambos (hasta 500 de cada uno); no se puede guardar esta opción sin elegir nada, y si la selección queda vacía (por ejemplo porque se borraron los cursos elegidos) el plugin aplica el consentimiento a todo el sitio.

Los cursos fuera de la selección registran a los estudiantes sin preguntar, igual que con el consentimiento desactivado; sus reportes no muestran la nota de consentimiento y un retiro no toca sus datos. Mover un curso a otra categoría puede dejarlo dentro o fuera de la selección, y ese cambio se aplica de inmediato. Un curso que entra en la selección por una categoría seleccionada reabre la decisión de **Datos existentes**; un curso que sale de ella se registra sin preguntar desde ese momento. Mover una categoría completa dentro o fuera de una categoría seleccionada hace lo mismo con todos sus cursos. Borrar un curso o una categoría seleccionados los quita de la selección, y borrar el último elemento seleccionado devuelve el consentimiento a todo el sitio y reabre la decisión. Ampliar la selección, volver a todo el sitio o volver a activar el consentimiento reabre la decisión de **Datos existentes**, que entonces cuenta solo a los estudiantes de los cursos dentro de la selección. Los cursos que salen de la selección conservan sus datos.

![Pestaña Privacidad](__docs/images/settings-privacy-es.png)

Los documentos modelo se abren dentro de Moodle y se pueden descargar, en inglés y en español. Son plantillas, no asesoría legal.

![Modelo de aviso de consentimiento](__docs/images/consent-notice-document-es.png)

Si la política no se puede leer (falta la herramienta de políticas, no se eligió ninguna o no tiene versión vigente), "Requiere autorización" no registra a nadie y "Aviso + oposición" registra a todos. Lo que ve el estudiante se describe en [Qué vive el estudiante](#qué-vive-el-estudiante).

**Cómo llega el aviso al estudiante.** El plugin no muestra ningún aviso propio: Moodle presenta la política del sitio. Aparece al iniciar sesión y, mientras el estudiante no la responda, Moodle lo lleva a la política desde cualquier página, incluidos todos los cursos, aunque el consentimiento se pida solo en algunos. Una vez que acepta o rechaza, no vuelve a aparecer hasta que se publique una nueva versión de la política.

### Pestaña Retención y rendimiento

1. Haga clic en la pestaña **Retención y rendimiento** (1).
2. **Período de retención (días)** (2): cuánto se guardan los eventos crudos. Por defecto 14, de 1 a 3650. Solo se borran después de haberse agregado. Si lo sube por encima de la retención agregada, esta sube también.
3. **Retención agregada (días)** (3): cuánto se guardan los agregados diarios y por hora. Por defecto 365. Nunca puede ser menor que la retención de eventos crudos.
4. **Habilitar instantáneas del reporte** (4): prepara las vistas del reporte por adelantado para que las pestañas abran rápido. Activado por defecto.
5. Ajuste, si hace falta:
   - **Tiempo máximo de la limpieza**: el tiempo máximo que una ejecución de la tarea de limpieza dedica a borrar datos viejos. Al cumplirse, la ejecución se detiene y la siguiente sigue donde quedó. Por defecto 5 minutos, de 1 minuto a 1 hora; cualquier otro valor usa 5 minutos.
   - **Tamaño de lote de agregación (filas)**: por defecto 50000, de 1000 a 200000.
   - **Presupuesto de tiempo de agregación (segundos)**: por defecto 120, de 10 a 300.
   - **Cálculos simultáneos bajo demanda**: cuántas vistas del reporte se pueden calcular a la vez. Por defecto 2, de 1 a 8.
   - **Ventana de precálculo de instantáneas (días)**: durante cuántos días se preparan por adelantado los cursos vistos hace poco (y las categorías de la vista institucional). Por defecto 14, de 1 a 365.
6. Haga clic en **Guardar cambios**.

![Pestaña Retención y rendimiento](__docs/images/settings-retention-es.png)

### Pestaña Niveles de calificación

El filtro **Nivel de calificación** del reporte separa a los estudiantes según su total del curso en el libro de calificaciones. Se llama "nivel de calificación" para no confundirlo con las cohortes del sitio.

1. Haga clic en la pestaña **Niveles de calificación** (1).
2. **Umbral de notas altas (%)** (2): los estudiantes en o por encima de este porcentaje del rango de calificación del curso quedan en el nivel *Notas altas*. Por defecto 80, de 0 a 100.
3. **Umbral de riesgo (%)** (3): los estudiantes por debajo de este porcentaje quedan *En riesgo*. Por defecto 60, de 0 a 100. Los que están en medio y los que no tienen total del curso no quedan en ningún nivel.
4. **Tamaño mínimo de grupo** (4): los grupos y niveles con menos estudiantes que este número no se muestran, para proteger la privacidad. Por defecto 5, de 1 a 1000. Vale para el mapa, la comparación entre niveles, el calendario, la comparación antes/después, los hallazgos, los cursos de la vista institucional y las cifras que se envían al asistente de IA (vea [Cómo responden las funciones](#cómo-responden-las-funciones)).
5. Haga clic en **Guardar cambios**.

![Pestaña Niveles de calificación](__docs/images/settings-grade-levels-es.png)

### Pestaña Análisis con IA

El reporte se puede analizar con el asistente de IA del sitio, Jedomi (`local_jedomi`), cuando está instalado. Sin Jedomi el plugin funciona igual.

1. Haga clic en la pestaña **Análisis con IA** (1).
2. **Prompt sugerido** (2): la pregunta que sugiere el botón **Preguntar a Jedomi**. El reporte agrega la pestaña y los filtros en pantalla, y el docente puede cambiar el texto antes de enviarlo. El campo empieza con el texto por defecto; vacíelo para usar el texto por defecto en el idioma de cada usuario.
3. Haga clic en **Guardar cambios** (3).

![Pestaña Análisis con IA](__docs/images/settings-ai-es.png)

No hay ajustes para encender o apagar el análisis con IA: Jedomi llega al plugin solo por sus funciones de servicio web, que Moodle protege con las capacidades del reporte (`viewreport`, `viewinstitutional`), el contexto del curso o de la categoría y la regla de disponibilidad del plugin. El botón **Preguntar a Jedomi** aparece en el reporte de un curso cuando el usuario puede ver el reporte y Jedomi ofrece su chat en la página (vea [Activarlo](#activarlo)); el plugin no depende de Jedomi para funcionar.

### Pestaña Salud de datos

1. Haga clic en la pestaña **Salud de datos** (1).
2. Lea el mensaje de arriba (2): dice si la tarea de agregación corre a tiempo o avisa, por ejemplo, que "la tarea de agregación no se está ejecutando" cuando el cron se detuvo.
3. La tabla (3) muestra cantidades de filas, la última ejecución de la agregación y su duración, el retraso de los datos crudos y del registro, el avance del relleno histórico, si el registro estándar está habilitado, la última purga y la retención en uso.
4. Cuando algún curso no se pudo calcular, una advertencia amarilla arriba de la pestaña dice cuántos, y una tabla lista cada uno con su **Cálculo** (**Cifras del curso** o **Vista institucional**), los **Fallos consecutivos** y el **Último fallo**. Haga clic en el nombre del curso para abrir su reporte. Un curso sale de la lista solo cuando vuelve a calcularse bien; el detalle técnico está en el registro de las tareas programadas. Los cursos que solo se omitieron porque había otro cálculo en curso se reintentan y no aparecen en la lista.

En esta pestaña no hay nada que guardar. Úsela para comprobar que el plugin funciona después de instalarlo, y cada vez que el reporte parezca desactualizado.

![Pestaña Salud de datos](__docs/images/settings-data-health-es.png)

Cuando hay cursos que no se pudieron calcular, la pestaña empieza con la advertencia (1) y la lista (2):

![Pestaña Salud de datos con cursos que no se pudieron calcular](__docs/images/settings-data-health-failures-es.png)

### Capacidades

| Capacidad | Contexto | Roles por defecto | Qué permite |
|---|---|---|---|
| `local/datacurso_heatmap:track` | Curso | Estudiante | Ser registrado. Los roles de estudiante personalizados también la necesitan. |
| `local/datacurso_heatmap:viewreport` | Curso | Profesor sin permiso de edición, Profesor, Gestor | Abrir el reporte del curso, descargarlo y recibir el resumen semanal. |
| `local/datacurso_heatmap:intervene` | Curso | Profesor, Gestor | Enviar un mensaje de seguimiento a los estudiantes que no abrieron una actividad. |
| `local/datacurso_heatmap:viewinstitutional` | Categoría | Gestor | Abrir la vista institucional de una categoría y exportarla. |

Se cambian en *Administración del sitio > Usuarios > Permisos > Definir roles*, o por curso en *Participantes > Permisos*. La configuración, la pestaña Salud de datos y los documentos modelo son solo para administradores del sitio.

## Uso del plugin

Los ejemplos usan un curso de demostración, *Heatmap analysis course*, con 40 estudiantes de prueba en dos grupos.

### Abrir el reporte del curso

1. Abra el curso como docente.
2. En la navegación del curso, haga clic en **Más** (1) y luego en **DataCurso Heatmap** (2). En pantallas anchas el enlace puede aparecer directamente en la barra.

   ![Enlace DataCurso Heatmap en la navegación del curso](__docs/images/course-navigation-link-es.png)

3. El reporte abre en la vista **Resumen**. Tiene seis zonas:
   - (1) El menú lateral con las cinco vistas: **Resumen**, **Mapa del curso**, **Actividad por hora**, **Antes / después** y **Hallazgos**. En una pantalla angosta, como la de un celular, es una lista **Vista** arriba del contenido.
   - (2) La fila del título de la vista: el título a la izquierda y, a la derecha, la antigüedad de los datos con **Actualizar ahora**, luego **Descargar**, que abre un menú con **PDF** y **Excel** (en el mapa el menú incluye también la **Historia del curso**) y, cuando se ofrece el análisis con IA, **Preguntar a Jedomi**. El Resumen no tiene botón **Descargar**. En un teléfono se apilan debajo del título.
   - (3) Los **Filtros** de la vista a todo el ancho, cerrados, con los filtros aplicados escritos en ellos. Haga clic en **Filtros** para abrir el panel.
   - (4) Cinco cifras del curso, cada una con una pequeña tendencia semanal.
   - (5) **Lectura rápida**, una frase que resume el período.
   - (6) Los gráficos del curso. Vea [Resumen](#resumen).

   ![Vista general del reporte](__docs/images/report-overview-es.png)

En las demás vistas, debajo de la línea de filtros van la leyenda de colores (Mapa del curso y Actividad por hora), con cuántos estudiantes aportan y cuántos deja fuera la política de privacidad, y después la vista.

Cuando una vista todavía no tiene datos (por ejemplo un curso nuevo, un curso sin estudiantes matriculados o con menos estudiantes que el tamaño mínimo de grupo), muestra un mensaje de bienvenida en lugar de una página vacía, con un dibujo marcado como ejemplo: qué va a ver allí, por qué todavía está vacía y qué puede hacer mientras tanto. Se llena sola cuando hay suficientes estudiantes con datos.

![Vista de bienvenida de un curso sin datos](__docs/images/report-empty-view-es.png)

Cuando una vista todavía no está lista, la pestaña muestra "Calculando… estamos preparando esta vista y se va a cargar sola." Espere en la página: carga sola, normalmente en pocos segundos.

### Filtros

Cada vista guarda sus propios filtros, así que cambiar una no cambia las demás. Haga clic en **Filtros**, arriba de la vista, para abrirlos; la línea ya dice qué está aplicado. Se abre solo cuando tiene un aviso, por ejemplo un período que se recortó. Cada opción es un campo estándar de Moodle (fechas, botones de opción y listas) y se aplica de inmediato; **Restablecer**, al final, vuelve a los valores por defecto.

1. **Período** (1): elija **Últimos 7 días**, **Últimos 30 días** o **Desde el inicio del curso** en la lista, o **Personalizado** y luego las fechas **Desde** y **Hasta**, y haga clic en **Aplicar**. Cada pestaña tiene un período máximo (180 días para el mapa y los hallazgos, 31 para la actividad por hora, 90 para antes/después); un período más largo se recorta y la pestaña lo indica.
2. **Grupo** (2): todos los participantes o un grupo. Con grupos separados, cada docente ve solo sus grupos, salvo que tenga `moodle/site:accessallgroups`.
3. **Nivel de calificación** (3): **Todos los participantes**, **Notas altas** o **En riesgo** (vea [Pestaña Niveles de calificación](#pestaña-niveles-de-calificación)). No está disponible si el curso no tiene total del curso. No aparece en el Resumen ni en Actividad por hora.
4. **Métrica** (4), solo en el mapa: qué significan los colores.

El Resumen usa solo **Período** y **Grupo**. La antigüedad de los datos y **Actualizar ahora** están en la fila del título.

![Filtros del reporte](__docs/images/report-filters-es.png)

**Ejemplo:** para ver cómo usaron el curso los estudiantes en riesgo del *Grupo Demo A* en el último mes, haga clic en **Últimos 30 días**, luego en **En riesgo** y elija *Grupo Demo A* en **Grupo**. Si la selección tiene menos estudiantes que el tamaño mínimo de grupo, el mapa se oculta con un mensaje de privacidad.

### Resumen

La pestaña **Resumen** es la primera vista del reporte: el curso de un vistazo, sin abrir las demás pestañas. Sigue el **Período** y el **Grupo** elegidos en sus **Filtros**, los mismos del mapa del curso, y no tiene filtro de nivel de calificación.

1. Las cinco cifras (4 en la [vista general](#abrir-el-reporte-del-curso)) son **Estudiantes activos**, **Actividades visitadas** (por ejemplo `14/15`), **Alcance promedio**, **Sin visitar** y **Vs. período anterior**. Cada una tiene una pequeña línea con la tendencia semanal del período.
2. **Lectura rápida** (5) es una línea que resume el período: fechas, estudiantes activos, actividades visitadas y sin visitar, y la más visitada. Cuando no cabe en una línea, haga clic en **más** para leerla completa y en **menos** para plegarla.
3. **Estudiantes activos** es un gráfico de líneas con los estudiantes activos de cada día, frente al período anterior. Use **Por día** y **Por semana** para agruparlo.
4. **Participación por tipo** es un anillo con la parte de las vistas que corresponde a cada tipo de actividad (página, tarea, cuestionario y otros).
5. **Más y menos visitadas** ordena las cinco actividades con mayor alcance y las cinco con menor alcance, en barras horizontales. Las actividades sin datos se dibujan rayadas.
6. **Estudiantes activos por mes** muestra los estudiantes activos de cada mes del período, en barras.

Los gráficos (6 en la vista general) funcionan como se explica en [Leer los gráficos](#leer-los-gráficos).

**Ejemplo:** en el curso de demostración, las cifras dicen que se visitaron 14 de 15 actividades y que *Unit 2 slides*, con 4 de 40 estudiantes, queda al final del ranking: la que conviene recordar.

El período anterior es el de igual duración inmediatamente antes. Cuando no tiene datos, **Vs. período anterior** dice "Sin datos previos" y la línea de comparación del gráfico queda en cero.

**Privacidad:** los gráficos nunca muestran una cifra de menos estudiantes que el tamaño mínimo de grupo (5 por defecto). Esos días, semanas, meses, porciones o barras se dibujan rayados o con la etiqueta "Sin datos", y el gráfico indica cuántos se ocultaron ("Oculto por privacidad: 11"). Si todo el curso tiene menos estudiantes activos que el mínimo, el Resumen lo dice y no muestra nada más.

### Leer los gráficos

Los gráficos del Resumen y de [Actividad por hora](#actividad-por-hora) funcionan igual.

1. **Leyenda** (1): haga clic en un elemento de la leyenda para ocultar esa serie y vuelva a hacer clic para mostrarla. En el anillo, al ocultar un tipo los demás se reparten el círculo.
2. **Globo de información** (2): pase el puntero sobre un punto, una barra, una porción o una celda para leer su valor exacto, por ejemplo "3 nov. · Este periodo: 23".
3. **Ver como tabla** (3): haga clic en **Ver como tabla**, arriba a la derecha del gráfico, para ver las mismas cifras en una tabla, legible con lectores de pantalla y fácil de copiar. Haga clic en **Ver como gráfica** para volver.

![Gráficos: leyenda y globo de información](__docs/images/report-charts-legend-es.png)

**Ejemplo:** para ver solo las vistas de tareas, cuestionarios y otras actividades, haga clic en **Página** en la leyenda de **Participación por tipo**: la porción **Página** se oculta y el elemento de la leyenda se vuelve gris. En el ejemplo, el puntero está sobre el 3 nov. en **Estudiantes activos**, y su globo da el valor de este período y del anterior. La tabla de un gráfico se ve como en la imagen siguiente, para **Estudiantes activos por mes**.

![Estudiantes activos por mes como tabla](__docs/images/report-charts-table-es.png)

### Mapa del curso

El mapa muestra todas las secciones y actividades, coloreadas según la métrica elegida.

1. Abra **Filtros** y elija la métrica en **Métrica** (1): **Alcance (vistas)**, **Tiempo en la actividad (promedio por estudiante)**, **Profundidad de scroll**, o **Frustración** (solo si alguna actividad del período tiene datos de frustración).
2. La leyenda (2), arriba del mapa, es una línea que explica los colores. Alcance, tiempo y scroll van del verde oscuro (bajo) al naranja intenso (alto). Frustración tiene su propia escala roja, donde más intenso es peor. Las actividades sin datos se dibujan con un rayado. Debajo, "40 estudiantes aportando · 22 sin autorización" dice cuántos estudiantes se cuentan y cuántos deja fuera la política de privacidad; haga clic en el botón **i** junto a esa línea para leer la nota completa.
3. Tres tarjetas (3) en una sola franja muestran **Alcance promedio**, **Estudiantes aportando** y **Actividades sin visitar**. Cuando el período anterior tiene datos, cada una dice además su cambio frente a él (vea más abajo).
4. Cada recuadro (4) muestra el nombre de la actividad y su valor, por ejemplo `95% (38/40)`: la abrieron 38 de los 40 estudiantes contados. Haga clic en un recuadro para abrir su [panel de detalle](#panel-de-detalle-de-una-actividad). Cada sección se pliega con un clic en su nombre.
5. Haga clic en **Ver como tabla** (5), sobre el mapa, para ver las mismas actividades en una tabla, y en **Mapa del curso** para volver. La tabla tiene las columnas **Sección**, **Actividad**, **Tipo**, **Estudiantes alcanzados**, **Alcance**, **Vistas**, **Tiempo promedio por estudiante** y **Lectura (profundidad de desplazamiento)**; una cifra que nadie midió dice **Sin datos**. Se abre en el orden del curso con 25 filas por página. Haga clic en un encabezado para ordenar, use **Filtros** sobre la tabla para buscar una sección, una actividad o un tipo, y haga clic en una actividad para abrir su panel de detalle. La tabla sigue el período, el grupo y el nivel de calificaciones del mapa y se oculta, como el mapa, cuando el grupo es menor que el tamaño mínimo. El mapa es siempre la vista que se ve primero.

![Mapa del curso](__docs/images/report-course-map-es.png)

| Métrica | Límites entre colores |
|---|---|
| Alcance | 20%, 40%, 60%, 80% |
| Profundidad de scroll | 20%, 40%, 60%, 80% |
| Tiempo en la actividad | 5, 15, 30, 60 minutos |
| Frustración | 0,5, 1, 2, 4 eventos por estudiante |

**Ejemplo:** en el curso de demostración, *Unit 2 slides* aparece en verde oscuro con `10% (4/40)`: solo 4 de 40 estudiantes la abrieron, una buena candidata para un recordatorio.

**Tabla de actividades:** las mismas actividades en una tabla de Report Builder.

![Mapa del curso como tabla](__docs/images/report-activities-table-es.png)

1. El selector (1) entre **Mapa del curso** y **Ver como tabla**.
2. El botón **Filtros** (2) para buscar una sección, una actividad o un tipo.
3. La tabla (3), una fila por actividad, con su paginación y la descarga debajo.

**Cambio frente al período anterior:** el mapa compara el período elegido con el de igual duración inmediatamente antes. Cuando ambos tienen suficientes estudiantes, las tarjetas lo dicen en una línea cada una (por ejemplo "35 puntos vs. los 48 días previos"), una frase debajo lo resume, y **Mostrar en el mapa** permite alternar entre **Cambio frente al período anterior**, que escribe el cambio en cada recuadro, y **Solo la cifra**. El reporte recuerda su elección. Cuando el período anterior no tiene datos, el mapa dice "El período anterior no tiene datos con los que comparar."

![Mapa del curso con el cambio frente al período anterior](__docs/images/report-course-map-change-es.png)

1. Las tres tarjetas (1) con su cambio.
2. La frase de lectura (2), en una línea; pase el puntero sobre ella para leerla completa.
3. **Mostrar en el mapa** (3): **Cambio frente al período anterior** o **Solo la cifra**.

### Panel de detalle de una actividad

Haga clic en cualquier recuadro del mapa. El panel se abre a la derecha y muestra, para el período del mapa:

1. **Resumen** (1): alcance, tiempo activo promedio por estudiante que la abrió, profundidad de scroll y, si la hay, frustración.
2. Cuántos estudiantes todavía no abrieron la actividad y, para quien puede enviarlos, el botón **Enviar mensaje (N estudiantes)** (2). El número es la cantidad exacta de estudiantes que recibirán el mensaje, también cuando la actividad está restringida a algunos estudiantes. Si ya se enviaron mensajes, el historial de seguimiento aparece debajo del botón ("Enviado el …: N contactados, M volvieron a la actividad"). Vea [Mensajes de seguimiento](#mensajes-de-seguimiento).
3. **Notas altas vs. En riesgo** (3): alcance y tiempo de los dos niveles, solo cuando ambos son lo bastante grandes para mostrarse. Si no, el panel dice "Oculto para proteger la privacidad: menos del tamaño mínimo de grupo en uno de los dos niveles de calificación."
4. **Tendencia** (4): el cambio de alcance frente al período de igual duración inmediatamente anterior.
5. Los hallazgos relacionados.

![Panel de detalle de una actividad](__docs/images/report-detail-panel-es.png)

**Libros:** en un libro, el panel también lista sus **Capítulos**: cada capítulo visible con cuántos estudiantes lo leyeron, su tiempo promedio y la mediana del scroll más profundo. En el ejemplo, 16 estudiantes leyeron *Introduction* (profundidad de scroll 73%), 22 leyeron *Key concepts* (82%) y 21 leyeron *Worked examples* (87%).

![Capítulos del libro en el panel de detalle](__docs/images/report-detail-book-chapters-es.png)

El panel no tapa el mapa ni lo oscurece: puede seguir usando el mapa y hacer clic en otro recuadro para cambiar el panel. Cierre el panel con **×** o **Cerrar**.

### Mensajes de seguimiento

Los usuarios con `local/datacurso_heatmap:intervene` (por defecto, docentes con permiso de edición y gestores) pueden escribir a los estudiantes que no abrieron una actividad en el período elegido.

1. Abra el [panel de detalle](#panel-de-detalle-de-una-actividad) de la actividad.
2. Haga clic en **Enviar mensaje (N estudiantes)**. N es exactamente la cantidad de estudiantes de la lista de destinatarios: solo se cuentan los estudiantes que pueden ver la actividad.

   ![El número en el panel de detalle](__docs/images/followup-message-count-es.png)

3. En la ventana **Enviar mensaje de seguimiento**:
   - **Destinatarios** (1): los estudiantes, con nombre, todos marcados. Desmarque los que quiera dejar fuera, o use **Seleccionar todos**.
   - **Asunto** (2) y **Mensaje** (3): vienen precargados; edítelos a su gusto.
   - Haga clic en **Enviar** (4), o en **Cancelar** para cerrar sin enviar.

![Enviar mensaje de seguimiento](__docs/images/followup-message-es.png)

Qué pasa después:

- El servidor vuelve a armar la lista con los datos actuales y solo envía a los estudiantes que siguen en ella.
- Los mensajes salen por la mensajería de Moodle como "Intervención de seguimiento docente", por defecto como notificación y por correo.
- Durante 7 días el plugin observa si cada destinatario abre la actividad. Después conserva solo "N contactados, M volvieron a la actividad", que se ve en el panel de detalle, y borra las filas por estudiante.
- Límites (en la [Pestaña General](#pestaña-general)): 200 destinatarios por mensaje, 10 mensajes por docente y curso en 24 horas, y 24 horas antes de volver a escribir sobre la misma actividad. La espera de 24 horas vale para todos en el curso: mientras dura, el botón dice "Mensaje ya enviado: podrá enviar de nuevo a partir del …". Los envíos de un curso se revisan de a uno, así que dos envíos al mismo tiempo no pueden pasar los dos los límites; si otro envío del curso todavía está en curso, el nuevo se rechaza y se puede reintentar.

Esta ventana es el único lugar donde el plugin muestra estudiantes individuales, y no la limita el tamaño mínimo de grupo.

### Actividad por hora

La pestaña tiene dos vistas, que se eligen con los botones **Semana tipo** y **Por fecha** (2). El reporte recuerda su elección y la próxima vez abre en ella. Abre en **Semana tipo**.

1. Haga clic en la pestaña **Actividad por hora** (1).
2. En **Semana tipo** (3) el primer gráfico es una cuadrícula con una fila por día de la semana y una columna por hora, en su propia zona horaria. Cada celda es el promedio de estudiantes distintos activos en esa hora, en ese día de la semana, durante el período: los colores más cálidos indican más actividad. Debajo, **Por día de la semana** y **Por hora del día** (4) muestran el mismo promedio en barras. Las celdas y barras con menos estudiantes que el tamaño mínimo de grupo se dibujan rayadas, y cada gráfico indica cuántas se ocultaron. Los gráficos funcionan como se explica en [Leer los gráficos](#leer-los-gráficos).

![Actividad por hora, semana tipo](__docs/images/report-activity-per-hour-es.png)

3. En **Por fecha** la cuadrícula (3) tiene una fila por fecha y una columna por hora. Cada celda es la cantidad de estudiantes distintos activos en esa hora, en esa fecha. Las horas anteriores a los datos más antiguos conservados se marcan como fuera del período disponible.
4. Debajo de la cuadrícula, **Tendencia diaria** (4) muestra el gráfico de estudiantes activos distintos por día; haga clic en su título para plegarla.

![Actividad por hora, por fecha](__docs/images/report-activity-per-hour-by-date-es.png)

**Ejemplo:** en **Semana tipo**, una columna siempre cálida entre las 20:00 y las 22:00 indica que los estudiantes estudian de noche, un buen momento para publicar avisos. En **Por fecha**, un bloque de ceros después del 18 muestra que nadie entró desde entonces. El filtro de nivel de calificación no se aplica aquí, porque los totales por hora no guardan detalle por estudiante.

### Antes / después

1. Haga clic en la pestaña **Antes / después** (1).
2. En **Comparar con** (2), deje **Período anterior** (el de igual duración inmediatamente antes) o elija **Personalizado** y defina las fechas de comparación. Los dos períodos no pueden superponerse. Una línea debajo de los filtros dice qué dos períodos se comparan, por ejemplo "Comparando 11 de noviembre – 10 de diciembre con 12 de octubre – 10 de noviembre."
3. Las tarjetas de arriba (3) muestran el cambio promedio de alcance, el tiempo promedio por estudiante ("de 2 min a 3 min") y cuántas actividades bajaron 20 puntos o más.
4. La tabla (4) es una tabla de Report Builder con una fila por actividad, que se abre con la mayor caída primero y muestra 25 filas por página. Sus columnas son **Actividad**, **Sección**, **Alcance antes**, **Alcance después**, **Cambio de alcance**, **Vistas antes**, **Vistas después**, **Tiempo promedio por estudiante (antes)**, **Tiempo promedio por estudiante (después)** y **Qué significa**. Los tiempos se escriben con unidades, por ejemplo "4 min 30 s". El cambio va en puntos y con palabras ("sube 20 puntos", "baja 10 puntos", "sin cambio"). **Qué significa** es una frase corta, por ejemplo "Entraron muchos menos estudiantes; revise si todavía es visible o útil". Una nota debajo de las tarjetas explica cómo se lee el cambio, y solo se muestra cuando los dos períodos tienen al menos el tamaño mínimo de grupo de estudiantes. Haga clic en cualquier encabezado para ordenar, use el botón **Filtros** sobre la tabla para buscar una actividad o una sección y use los números de página debajo. La descarga conserva el orden por defecto de la tabla (la mayor caída primero), no el que eligió en pantalla. Haga clic en una fila para abrir el panel de detalle de la actividad. Un cambio de menos de 3 puntos cuenta como sin cambio. Una cifra que nadie midió dice **Sin datos**, nunca una raya sola.
5. Cuando solo uno de los dos períodos no tiene actividad (por ejemplo, los 30 días anteriores de un curso en sus dos primeros meses), un aviso nombra ese período y sus fechas, las tarjetas se ocultan y la tabla muestra las cifras del otro período con **Sin datos** en las columnas del período vacío y en el cambio. La bienvenida con el dibujo de ejemplo aparece solo cuando los dos períodos están vacíos.

![Antes / después](__docs/images/report-before-after-es.png)

**Ejemplo:** después de reorganizar la unidad 2 a fines de septiembre, compare los últimos 30 días con los 30 anteriores: *Unit 2 reading* pasó de 23% a 55% de alcance. Si uno de los dos períodos no tiene datos, la pestaña no da cifras de crecimiento, porque no significarían nada.

### Hallazgos

1. Haga clic en la pestaña **Hallazgos** (1). La insignia de la pestaña indica cuántos hallazgos tiene el período elegido (las tendencias antes/después van aparte y no se cuentan).
2. Abra **Filtros** y elija el período (2). En el ejemplo, **Desde el inicio del curso**.
3. Cada tarjeta (3) enuncia un hecho medido, agrupada en **Requieren atención**, **Para revisar** e **Informativos**, con una insignia **Alta**, **Advertencia** o **Info**. Haga clic en **Ver detalle** para abrir el panel de detalle de la actividad.
4. Despliegue **Posibles causas** (4) para ver ideas de qué hacer.

![Hallazgos](__docs/images/report-findings-es.png)

| Hallazgo | Cuándo aparece |
|---|---|
| Actividad fría | Las vistas de una actividad están en o por debajo del 25% de la mediana de vistas de las actividades del curso. |
| Caída en una sección | El alcance de una sección baja 40 puntos o más frente al período anterior de igual duración. |
| Brecha entre niveles | El tiempo promedio del nivel en riesgo es la mitad o menos que el del nivel de notas altas. |
| Lectura superficial | En una página o un libro, la mediana del scroll más profundo de los estudiantes queda por debajo del 40%. |
| Frustración alta | El promedio de clics repetidos más clics sin respuesta por estudiante activo es 3 o más, con al menos el tamaño mínimo de grupo de estudiantes activos en la actividad. |
| Entrega sin material | El 30% o más de los estudiantes que entregaron una tarea o un cuestionario no habían visto, hasta el día de su primera entrega, ninguno de los materiales (archivo, página, URL, libro o carpeta) ubicados antes en la misma sección. |
| Tendencia antes/después | El alcance de una actividad cambia 20 puntos o más entre los dos períodos de la pestaña Antes / después, y al menos el tamaño mínimo de grupo de estudiantes la abrió en cada uno de los dos períodos. |

Cada regla se omite cuando hay menos estudiantes que el tamaño mínimo de grupo. La pestaña Antes / después puede mostrar un cambio de más de 20 puntos sin que aparezca el hallazgo de tendencia: la pestaña cuenta como 0 una actividad que nadie (o casi nadie) abrió en uno de los períodos, mientras que el hallazgo necesita suficientes estudiantes que la abrieron en ambos períodos. "No hay hallazgos para este período." significa que no se cumplió ninguna regla.

### Descargas (Excel y PDF)

1. Ajuste los filtros de la pestaña que quiere descargar.
2. Junto al título de la vista, haga clic en **Descargar**. El menú tiene un grupo **Lo que ves en esta pestaña** con **PDF** y **Excel**; en el mapa del curso también tiene un grupo **Historia del curso (todo el curso)** (vea [Historia del curso](#historia-del-curso-pdf-y-excel)). Haga clic en el formato que quiera.

![Botones de descarga](__docs/images/report-downloads-es.png)

El archivo coincide con la vista en pantalla e incluye los datos del reporte: período, grupo, nivel de calificación, antigüedad de los datos, tamaño mínimo de grupo, la nota de consentimiento cuando la hay, quién lo exportó y cuándo. El Excel es una sola hoja simple: primero la tabla (su encabezado queda visible al desplazarse), debajo las demás tablas y al final los datos del reporte. El PDF usa el color del tema del sitio en los títulos y en los encabezados de las tablas. Si cambió un filtro sin hacer clic en **Aplicar**, el reporte se lo advierte primero. Mientras la vista se prepara, los botones quedan desactivados hasta que esté lista. Una descarga nunca calcula nada: si la vista todavía se está preparando, vuelve al reporte con un mensaje para intentarlo en un momento. Cada descarga queda registrada como evento `report_exported`.

### Historia del curso (PDF y Excel)

En la vista **Mapa del curso**, haga clic en **Descargar** y, en el grupo **Historia del curso (todo el curso)** del menú, elija **PDF** o **Excel**. La historia cubre las fechas y el grupo aplicados en el mapa. Jedomi también puede armarla por usted (vea [Análisis con IA con Jedomi](#análisis-con-ia-con-jedomi)).

- El **PDF** cuenta qué pasó en el curso, de lo general al detalle: quiénes entraron, las visitas y el tiempo activo y cómo cambiaron frente al periodo anterior del mismo largo, el día con más movimiento (barras por día, como máximo los últimos 31 días), el recorrido por secciones, las tres actividades estrella (las que más estudiantes abrieron, luego donde más tiempo se quedaron y luego donde más leyeron) y las tres que necesitan un empujón, con el hallazgo que las nombra, sugerencias según los hallazgos y cómo leer el reporte. Cada tarjeta de actividad lleva el ícono de la actividad, y cada color va con la palabra de su nivel. Los títulos, las líneas y los números grandes usan el color del tema del sitio.
- El **Excel** es una sola hoja simple: primero la tabla de todas las actividades (sección, tipo, estudiantes alcanzados, alcance con su color y nivel, vistas, tiempo promedio y lectura), después las cifras clave y los datos del reporte.

Las frases son textos fijos del plugin en el idioma del usuario, nunca escritos por una IA: el mismo periodo siempre da la misma historia. Las cifras son las del mapa, con el mismo tamaño mínimo de grupo, consentimiento y reglas de grupos; por debajo del tamaño mínimo cada capítulo lo dice y no muestra cifras. «Éxito» significa participación: el plugin no lee notas ni finalización por actividad. No se nombra a ningún estudiante. Cada descarga queda registrada como evento `report_exported` con la vista `story`.

### Actualizar ahora

La línea de los **Filtros**, bajo el título de la vista, muestra a su derecha la antigüedad de los datos (1), por ejemplo "Datos de hace 4 minutos". El reporte se arma con totales que la tarea de agregación actualiza cada 15 minutos.

1. Haga clic en **Actualizar ahora** (2) para pedirle a Moodle que ejecute la agregación en cuanto la tome el cron.
2. El botón se puede usar una vez cada 5 minutos por curso. El reporte recarga sus vistas cuando los datos nuevos están listos.

![Antigüedad de los datos y Actualizar ahora](__docs/images/report-refresh-now-es.png)

Si la tarea de agregación nunca se ejecutó, la tarjeta dice "Todavía no se conoce la antigüedad de los datos."; revise la [Pestaña Salud de datos](#pestaña-salud-de-datos) y el cron.

### Vista institucional

Los gestores (`local/datacurso_heatmap:viewinstitutional`) tienen una vista agregada por categoría y otra de todo el sitio.

1. Todo el sitio: vaya a *Administración del sitio > Informes* (1) y haga clic en **Vista institucional** (2). Para una categoría, abra la página de la categoría (por ejemplo desde *Cursos > Categorías de cursos*) y elija **Vista institucional** en su navegación (dentro de **Más** si no cabe).

   ![Vista institucional en Administración del sitio > Informes](__docs/images/institutional-admin-link-es.png)

2. Debajo del título, una línea (1) indica el período y la antigüedad de los datos, y **Cómo se calcula esta vista** abre la política y el significado de cada estado. Cuatro tarjetas (2) muestran la participación, el alcance promedio, los cursos sin actividad y las actividades frías. Cada tarjeta indica su cambio de 30 días; cuando solo algunos cursos tienen datos en los dos períodos, los nombra y da los dos valores, por ejemplo "En 2 de 12 cursos con datos en ambos periodos: de 100 % a 7,1 % (−92,9 puntos porcentuales)".
3. Las subcategorías y los cursos de la categoría (3) son tablas de informes de Moodle: ordenadas solo por nombre, con paginación y un botón **Filtros** arriba de cada tabla. En la tabla de cursos se filtra por nombre o por estado, por ejemplo **Activo**; cada opción de estado indica cuántos cursos lo tienen. **Ver reporte** abre el reporte de un curso para quien puede leerlo. Solo el alcance lleva color, con la escala del mapa del curso.
4. **Descargar** (4, arriba a la derecha) da el Excel del plugin (una hoja, los cursos primero) y el PDF (del resumen al detalle, con el color del tema). La tabla de cursos tiene además la descarga propia de Moodle (CSV, Excel y otros formatos) debajo.

![Vista institucional de una categoría](__docs/images/institutional-view-es.png)

Está pensada para no clasificar personas: los cursos se listan solo por nombre, solo se filtran por estado y un curso con muy pocos estudiantes muestra su estado sin cifras. La vista se construye de noche (03:15) y la primera vez que se abre una categoría; mientras tanto muestra "Calculando…". Solo se calculan los cursos con seguimiento activo y actividad en los últimos 60 días. Se puede desactivar en la [Pestaña General](#pestaña-general).

### Análisis con IA con Jedomi

Jedomi (`local_jedomi`), el asistente de IA del sitio, puede leer el reporte con ocho funciones de servicio web de solo lectura de este plugin y responder preguntas sobre él en su chat web, y entregarle al docente la historia del curso como archivo PDF o Excel. Responde las preguntas sobre el reporte con las cifras del reporte, nunca sobre estudiantes individuales. Jedomi las ejecuta como el usuario que conversa, así que solo ve los cursos y grupos que ese usuario ve en el reporte. Sin Jedomi el plugin funciona igual.

| Función | Qué le da al asistente |
|---|---|
| `local_datacurso_heatmap_get_report_overview` | Periodo, grupos que el usuario puede elegir, estudiantes contados, niveles de calificación que se pueden usar |
| `local_datacurso_heatmap_get_course_map` | Alcance, vistas, tiempo activo, profundidad de scroll y frustración de cada actividad, de peor a mejor |
| `local_datacurso_heatmap_get_findings` | Los hallazgos del periodo, del más grave al menos grave, con sus causas posibles |
| `local_datacurso_heatmap_compare_periods` | Dos periodos lado a lado, actividad por actividad, y los hallazgos de tendencia |
| `local_datacurso_heatmap_get_activity_calendar` | Estudiantes activos por hora del día, por día de la semana y por día (hasta 31 días) |
| `local_datacurso_heatmap_get_activity_detail` | Una actividad: sus cifras, el periodo anterior, los niveles de calificación, sus hallazgos y cuántos estudiantes todavía no la abrieron |
| `local_datacurso_heatmap_get_institutional_summary` | La vista institucional de una categoría o del sitio, con los cursos listados por nombre |
| `local_datacurso_heatmap_get_course_story` | Un resumen corto de la historia del curso de un periodo y un enlace de descarga a su PDF o Excel |

La función de la historia del curso responde con un resumen corto (estudiantes que entraron, visitas, tiempo activo, cambio frente al periodo anterior, las actividades estrella y las que necesitan un empujón) y un **enlace de descarga** con parámetros simples (identificador del curso, primer y último día, identificador del grupo y formato). Para abrir el enlace hay que haber iniciado sesión; la descarga vuelve a comprobar el acceso al reporte, el curso, el grupo y el periodo en cada petición, así que un enlace editado o inventado solo da lo que ese usuario ya podría descargar desde el reporte, y un enlace que no tiene sentido vuelve al reporte con un aviso. El enlace no lleva la clave de sesión, ningún token ni nombres, porque la respuesta llega al modelo de IA y queda en el historial del chat. Pida por ejemplo "Genera la historia del curso en PDF del 1 al 24 de noviembre"; Jedomi da el enlace como una tarjeta que descarga el archivo. Las cifras del archivo nunca pasan por el modelo de IA.

#### Requisitos

- La herramienta de servicios web de Jedomi habilitada para las funciones: en los ajustes de Jedomi, pestaña **APIs**, habilite las funciones de Heatmap (igual que las de cualquier otro plugin) para cada rol que las deba usar. Heatmap no registra nada en Jedomi.
- No habilite `local_datacurso_heatmap_send_intervention`, `local_datacurso_heatmap_get_intervention_recipients` ni `local_datacurso_heatmap_save_visits` para el asistente: envían mensajes, devuelven los destinatarios de un seguimiento o registran visitas, y son para la página del reporte.
- Para el botón **Preguntar a Jedomi**, una versión de Jedomi con su API pública (`\local_jedomi\public_api::chat_available()` y el módulo `local_jedomi/api`). Sin él, el botón no se muestra y el reporte funciona como antes.


#### Activarlo

1. En los ajustes de Jedomi, pestaña **APIs**, habilite las funciones de solo lectura de Heatmap para los roles que las deban usar.
2. Verifique que Jedomi ofrezca su chat a los roles que lo deben usar (los ajustes de Jedomi deciden qué roles ven el chat).
3. Abra el reporte Heatmap de un curso y haga clic en **Preguntar a Jedomi**, junto al título de la vista (cada vista tiene su propio botón). Jedomi se abre con el prompt sugerido, la pestaña y sus filtros escritos en el campo del mensaje; el usuario puede cambiar el texto antes de enviarlo, y nunca se envía solo. El botón se muestra solo cuando Jedomi ofrece su chat en la página, el usuario puede ver el reporte y al menos uno de sus grupos. Si Jedomi no se puede abrir, el reporte dice "No se pudo abrir Jedomi en esta página. Recargue la página e intente de nuevo."

Qué se le puede pedir:

- Qué actividades abrieron pocos estudiantes, se leyeron poco o les costaron, y las causas posibles que dan los hallazgos.
- Cómo le fue a una actividad o a un grupo en un periodo, y cómo se comparan dos periodos.
- A qué horas y qué días los estudiantes están más activos.
- Para una categoría (vista institucional): participación, alcance medio, cursos por estado y actividades con poco alcance por tipo.

Las versiones recientes de Jedomi reciben la fecha de hoy en la zona horaria del usuario, así que un periodo relativo como "el mes pasado" se toma desde hoy. Con un Jedomi anterior, indique fechas exactas ("del 1 al 31 de octubre").

#### Qué recibe la IA de este plugin

- Nombres del curso, las secciones, las actividades, los grupos, las categorías y los cursos de una categoría, con sus identificadores internos, el tipo de actividad y si está visible.
- El periodo, el grupo y el nivel de calificación elegidos, la cantidad de estudiantes contados y el tamaño mínimo de grupo.
- Cifras agregadas: alcance (estudiantes y porcentaje), vistas, tiempo activo medio, profundidad de scroll, frustración por estudiante activo, hallazgos con su valor y su referencia, estudiantes activos por hora, día de la semana y día, la comparación de dos periodos, y cuántos estudiantes no abrieron una actividad (una cantidad, nunca quiénes).
- La nota sobre los estudiantes que las reglas de consentimiento dejan fuera ("6 estudiantes no se incluyen porque…") y la antigüedad de los datos.

Nunca recibe de este plugin el nombre, el correo, el usuario ni el identificador de un estudiante, una cifra de un estudiante ni la lista de quienes abrieron o no abrieron una actividad. Las funciones solo leen: no pueden enviar mensajes de seguimiento, cambiar el curso ni cambiar ningún ajuste.

Jedomi agrega sus propios datos a cada solicitud (la conversación, su mensaje de sistema con el nombre y la URL del sitio, el rol del usuario en el chat, el nombre y el identificador del curso y el título de la página), pasa los resultados de las herramientas por su anonimizador y envía todo al servicio de IA de Datacurso. Vea [Privacidad e IA](#privacidad-e-ia).

#### Cómo responden las funciones

- **Heatmap no disponible para el curso:** las funciones responden con el mismo aviso que el reporte. Con la vista institucional desactivada, la función institucional responde "La vista institucional está deshabilitada."
- **Un período sin actividad de estudiantes:** la función indica que no hay datos para ese período y devuelve una lista vacía, de modo que el asistente responde "no hay datos" en lugar de mostrar 0 % en cada actividad u hora.
- **Menos estudiantes que el tamaño mínimo de grupo:** "Menos de N estudiantes: el reporte no muestra cifras para esta selección." Vale para el curso y para el grupo elegido en todas las funciones del curso, para los niveles de calificación en el mapa del curso, los hallazgos, la comparación y el detalle de una actividad, y para los cursos y subcategorías de la vista institucional.
- **Un grupo que no está disponible:** si el grupo pedido no existe o no está disponible, la respuesta aclara que las cifras no son las de ese grupo sino las del grupo que se usó en su lugar (todo el curso o el grupo por defecto del usuario), para que el asistente no las presente como las del grupo.
- **Un grupo que el usuario no puede ver** (grupos separados): la función responde por el grupo por defecto del usuario, como el reporte, y agrega un aviso de que el usuario no tiene acceso al grupo pedido. Un usuario que no pertenece a ningún grupo recibe "No pertenece a ningún grupo de este curso, así que no hay datos que pueda ver.", sin cifras.
- **Hallazgos de un nivel de calificación:** también se listan los hallazgos calculados sobre todos los estudiantes del grupo, como en la pestaña Hallazgos, y cada hallazgo indica si se calculó sobre el nivel o sobre todos los estudiantes del grupo.
- **Datos todavía no preparados:** "Los datos se están preparando. Vuelva a preguntar en un minuto." La primera pregunta sobre un periodo o un grupo nuevo puede recibir esta respuesta mientras el reporte lo prepara en segundo plano. Todas las funciones marcan esta respuesta con `meta.pending`, y una versión de Jedomi que lo admite vuelve a llamar a la función sola algunas veces (hasta unos 30 segundos) antes de responder; si los datos siguen sin estar listos, Jedomi dice que estarán listos en un minuto. Con un Jedomi anterior, repita la pregunta un minuto después.
- **Listas largas:** las del mapa del curso, los hallazgos y la comparación se cortan en 50 filas por defecto (200 como máximo) y la respuesta lo indica. La función institucional lista los primeros 50 cursos de la categoría.
- **Vista institucional:** los cursos se listan solo por nombre y nunca se ordenan por un número, y la función le indica al asistente que no ordene docentes.

#### Límites conocidos

- **Las herramientas propias de Jedomi no siguen estas reglas.** Para un administrador del sitio (y para los usuarios que pueden actualizar todos los cursos del sitio), Jedomi también puede consultar la base de datos con su propia herramienta de SQL. En una prueba con un administrador del sitio, el pedido de los nombres de los estudiantes que no habían abierto una actividad se respondió con una lista de nombres armada así (con estudiantes que habían rechazado la política de seguimiento, docentes y usuarios de otros cursos), y el pedido de un ranking de docentes se respondió con uno. Con un docente, el control de SQL de Jedomi bloqueó esas consultas. Este plugin no lo puede impedir; se decide en Jedomi.
- Las respuestas las escribe un modelo de lenguaje. Puede leer mal una cifra (por ejemplo, tomar horas-estudiante activas como horas) o pasar por alto parte de lo que devolvieron las funciones. Verifique las cifras importantes en el reporte.
- El tamaño mínimo de grupo protege a los grupos pequeños, pero no impide que alguien que sabe exactamente quién está en un grupo saque conclusiones sobre esas personas.

### Resumen semanal para docentes

Cada lunes entre las 06:00 y las 07:00 (hora del servidor) cada docente recibe una notificación, "Resumen semanal del mapa de calor", con los 3 hallazgos principales de los últimos 7 días de cada curso cuyo reporte puede ver, si alguien abrió el reporte de ese curso hace poco (dentro de la **Ventana de precálculo de instantáneas**, 14 días por defecto). El docente cuyos cursos no tienen hallazgos en los últimos 7 días no recibe nada.

![Notificación del resumen semanal](__docs/images/digest-notification-es.png)

El mensaje enlaza con el reporte de hallazgos de cada curso. Solo contiene cifras agregadas, nunca estudiantes individuales. Para desactivarlo:

- **Un docente:** en *Preferencias > Preferencias de notificación*, apague **Resumen semanal de hallazgos del mapa de calor** dentro de *DataCurso Heatmap*. En el mismo bloque está **Intervención de seguimiento docente**, para los mensajes de seguimiento.

  ![Preferencias de notificación](__docs/images/notification-preferences-es.png)

- **Todos:** desmarque **Resumen semanal para docentes** en la [Pestaña General](#pestaña-general).

### Qué vive el estudiante

El estudiante no ve páginas, botones ni avisos nuevos. El tracker funciona en silencio en las páginas de actividad y envía un pequeño resumen en segundo plano. Lo que cambia según el consentimiento:

- **Consentimiento desactivado (por defecto):** se registra a todos los estudiantes matriculados con rol de estudiante en las páginas de actividad.
- **Requiere autorización:** Moodle muestra la política elegida al iniciar sesión. Quien acepta queda registrado desde ese momento; mientras no acepte, ni siquiera se le carga el tracker.
- **Aviso + oposición:** se registra al estudiante salvo que rechace la política. Puede oponerse cuando quiera en *Perfil > Políticas y acuerdos*.
- **Consentimiento solo en cursos seleccionados:** las reglas anteriores se aplican en los cursos seleccionados; en los demás cursos se registra al estudiante sin preguntarle. Moodle igual muestra la política como se describe en [Pestaña Privacidad (consentimiento)](#pestaña-privacidad-consentimiento).
- **Aceptar de nuevo:** cuando un estudiante que había rechazado vuelve a aceptar la política, los reportes del curso lo cuentan otra vez: el reporte de cada uno de sus cursos dentro del alcance del consentimiento se actualiza en segundo plano en la siguiente ejecución del cron, así que el cambio puede tardar unos minutos en verse. En el modo *Aviso + objeción*, una primera aceptación no cambia nada.
- **Retiro:** cuando un estudiante rechaza o revoca la política, una tarea en segundo plano borra los datos de seguimiento registrados sobre él en la siguiente ejecución del cron. Con **Conservar**, los datos se quedan, pero el estudiante deja de contarse en los reportes. En ambos casos no se registra actividad nueva. Vea [Exportación y borrado](#exportación-y-borrado).

Los docentes ven una nota debajo de los filtros de cada pestaña con cuántos estudiantes quedan fuera y por qué, por ejemplo "6 estudiantes no se incluyen porque se opusieron al seguimiento". La nota también se agrega a las descargas.

## Qué se registra

El tracker corre solo en la página propia de cada actividad (una página, un cuestionario, un foro, etc.), no en la página del curso. Registra:

- **Profundidad de scroll**: el porcentaje máximo de la página hasta el que bajó el estudiante.
- **Tiempo activo**: los segundos con la página visible y con foco. Deja de contar después de un período sin interacción que fija el administrador (**Tiempo de inactividad**, 30 segundos por defecto, de 5 a 600). Los cuestionarios, las lecciones y las actividades H5P toman en cambio su tiempo activo de las duraciones propias de Moodle: un intento de cuestionario terminado, una lección completada y un intento de H5P. Un libro guarda tiempo y scroll por capítulo.
- **Clics de frustración** (desactivados por defecto): un clic sin respuesta es un clic sobre algo que parece clicable pero no hace nada, como un enlace sin destino, un botón deshabilitado o un elemento con cursor de mano. Tres o más clics sobre el mismo elemento no interactivo en menos de un segundo cuentan como un clic repetido. De cada uno se guarda solo una categoría general del elemento, como texto, imagen, enlace o botón.

Los clics comunes no se registran. Nunca registra coordenadas, teclas, texto escrito, contenido de la página ni selectores CSS. No usa cookies. Un resumen de visita que el sitio todavía no confirmó se guarda en el almacenamiento local del navegador hasta 7 días y se envía en la siguiente visita.

Las vistas no las registra el tracker. Se leen del registro estándar de Moodle, así que también incluyen vistas anteriores a la instalación del plugin, hasta donde llegue ese registro.

Solo se registra a quien cumple todo esto: el seguimiento está activado con al menos un tipo de evento, el mapa de calor está disponible en el curso (vea [Pestaña Disponibilidad](#pestaña-disponibilidad)), la actividad es visible para él, tiene sesión iniciada y no es invitado ni usuario suspendido, tiene matrícula activa en el curso, tiene `local/datacurso_heatmap:track`, no tiene `local/datacurso_heatmap:viewreport`, no está usando *Cambiar rol a*, no está en una sesión de *Entrar como* y, con el consentimiento activado, las reglas de consentimiento lo permiten. A los docentes nunca se los registra.

Los eventos se envían en lotes, cada 60 segundos por defecto y cuando el estudiante sale de la página. La entrega no está garantizada: si se cierra el navegador o se corta la red, se pueden perder eventos.

El plugin no hace ninguna llamada de red. Cuando el sitio usa Jedomi y un usuario conversa con él, Jedomi envía las respuestas de las funciones de solo lectura del plugin (cifras agregadas y nombres de cursos, secciones, actividades y grupos, nunca datos de un estudiante) al servicio de IA de Datacurso, junto con la conversación. Vea [Privacidad e IA](#privacidad-e-ia).

### Privacidad e IA

- El plugin no hace ninguna llamada de red ni envía nada a un servicio de IA. Todo pasa por Jedomi, y solo cuando un usuario conversa con él.
- Jedomi envía la conversación, su mensaje de sistema y los resultados de las herramientas al servicio de IA de Datacurso, a través del proveedor `aiprovider_datacurso`. El proveedor agrega el identificador del sitio, la URL del sitio, el idioma y un identificador seudónimo del usuario (un hash con clave, no el identificador de Moodle). Jedomi declara esta ubicación externa en su Privacy API (`jedomi_ai_service`).
- Antes de enviar el resultado de una herramienta, Jedomi oculta correos y campos de nombre con su anonimizador (ajuste `anonymization_level`, *basic* por defecto; *strict* también oculta nombres de usuario, otros identificadores y texto libre largo). Las funciones de este plugin no devuelven nombres de estudiantes desde el principio.
- Los nombres de los grupos se envían tal como están: evite poner nombres de estudiantes en los nombres de los grupos.
- En Moodle, Jedomi guarda el chat web solo en la sesión del usuario (no en una tabla). Las consultas SQL que ejecuta Jedomi se registran 30 días por defecto (ajuste de Jedomi `profiler_retention_days`).
- Qué guarda el servicio de IA de Datacurso, dónde funciona y bajo qué acuerdo lo fija el contrato con Datacurso, no este plugin. La [plantilla de DPIA](docs/dpia-template.es.md) lista qué preguntar.

### Exportación y borrado

El plugin implementa la Privacy API de Moodle (`classes/privacy/provider.php`). Las solicitudes de exportación y de borrado se hacen con las solicitudes de datos estándar de Moodle (*Administración del sitio > Usuarios > Privacidad y políticas > Solicitudes de datos*), y el resultado forma parte de la exportación estándar de la solicitud de datos de Moodle.

**Qué se exporta.** Por cada curso donde el usuario tiene datos:

- sus resúmenes de visita (tiempo, profundidad de scroll, conteos de frustración, actividad y capítulo, horas de la visita), por páginas de 500 filas;
- sus totales diarios por actividad (tiempo, profundidad de scroll, vistas, conteos de frustración), por páginas de 500 filas;
- los mensajes de seguimiento que envió como docente: actividad, regla, ventana de fechas y grupo, cantidad de destinatarios y cuántos regresaron, sin nombres de destinatarios;
- los mensajes de seguimiento que recibió mientras la ventana de seguimiento de 7 días sigue abierta: actividad, regla, fecha de envío y fecha de regreso.

La preferencia del resumen semanal (la última semana en que se le envió un resumen) se exporta como preferencia de usuario. El texto de los mensajes lo guarda la mensajería de Moodle y lo exporta el proveedor de privacidad de la propia mensajería de Moodle.

**Tipos de borrado.**

| Solicitud | Qué se borra |
|---|---|
| Un usuario, en los cursos aprobados | Sus resúmenes de visita, totales diarios y filas de destinatario de seguimientos. En los mensajes de seguimiento que envió, el remitente pasa a 0 (anonimizado); las filas y sus conteos se conservan. Se descartan las vistas preparadas del curso. |
| Todos los usuarios de un curso | Todos los resúmenes de visita, totales diarios y filas de destinatario de seguimientos del curso. Se anonimiza el remitente de todos los mensajes de seguimiento del curso; las filas y sus conteos se conservan. Se borran todas las vistas preparadas del curso. |
| Una lista de usuarios de un curso | Lo mismo que para un usuario, para cada usuario de la lista. |

Una solicitud de datos nunca borra los registros de los mensajes de seguimiento: guardan la actividad, la regla, la ventana de fechas, el grupo y los conteos, nunca el texto del mensaje ni los destinatarios.

**Retiro del consentimiento.** Con el consentimiento activado, cuando un estudiante rechaza o revoca la política elegida, corre una tarea en segundo plano en la siguiente ejecución del cron. La tarea vuelve a comprobar que el consentimiento sigue activado y que el estudiante no volvió a aceptar. Después, en cada curso con datos de seguimiento del estudiante:

- **Borrar** (por defecto): borra sus resúmenes de visita, totales diarios y filas de destinatario de seguimientos, y descarta las vistas preparadas del curso. Los mensajes de seguimiento que envió como docente se conservan y lo siguen nombrando como remitente, porque la política de consentimiento trata sobre el seguimiento de su actividad.
- **Conservar**: los datos se quedan, se descartan las vistas preparadas del curso y el estudiante deja de contarse en los reportes.

En ambos casos no se registra actividad nueva del estudiante.

**Qué no se declara y por qué.**

- Totales por hora (`local_datacurso_heatmap_hourly`): solo la cantidad de estudiantes activos distintos por curso, grupo y hora, sin id de usuario.
- Vistas preparadas (`local_datacurso_heatmap_snap`) y vistas institucionales por categoría (`local_datacurso_heatmap_catsnap`): cifras agregadas por curso o por categoría, sin id de usuario. Cuando se borran los datos de un usuario, se descartan las vistas preparadas del curso; las sumas por categoría conservan el aporte de ese usuario, sin identificar a nadie, hasta la siguiente construcción nocturna.
- Datos de control del procesamiento (`local_datacurso_heatmap_state`, `local_datacurso_heatmap_crev`): marcas de agua, horas de ejecución y revisiones de curso, sin id de usuario.
- Los contadores internos de la tabla de visitas (último segmento recibido y cantidades ya combinadas): solo repiten los valores medidos. La columna `clicks` de la tabla diaria ya no se llena y no se exporta.

## Tareas programadas

Se revisan en *Administración del sitio > Servidor > Tareas > Tareas programadas*.

| Tarea | Programación por defecto | Qué hace |
|---|---|---|
| Combinar datos de interacción en agregados diarios | Cada 15 minutos | Combina los eventos nuevos y las vistas nuevas del registro en las tablas diaria y por hora, cierra la ventana de seguimiento de 7 días de los mensajes enviados y prepara el reporte de los cursos vistos hace poco. |
| Eliminar datos vencidos del mapa de calor | Diaria, entre las 03:00 y las 04:00 | Borra los eventos crudos más viejos que la retención, solo cuando ya se combinaron, y los agregados más viejos que la retención de agregados. También borra los registros de seguimiento más viejos que la retención de agregados, las vistas preparadas de cursos y categorías borrados y las filas viejas de revisión de cursos. Cada ejecución se detiene al llegar al **Tiempo máximo de la limpieza** (5 minutos por defecto) y la siguiente continúa. |
| Construir la vista institucional | Diaria a las 03:15 | Reconstruye las categorías que un gestor abrió hace poco. |
| Resumen semanal del mapa de calor para docentes | Lunes, entre las 06:00 y las 07:00 | Envía a cada docente una notificación con los hallazgos principales de los cursos cuyo reporte puede ver, si alguien abrió el reporte de ese curso hace poco. |

El trabajo más largo continúa en tareas ad hoc, y el botón **Actualizar ahora** encola una ejecución de la agregación. Si el cron se detiene, el reporte sigue mostrando los últimos datos combinados con una antigüedad cada vez mayor, los eventos crudos no se purgan, no sale el resumen semanal y la pestaña Salud de datos avisa que la agregación no se está ejecutando.

## Límites

- Las cifras diarias se agrupan por día UTC. En sitios fuera de UTC, los números diarios cerca de la medianoche pueden caer en el día vecino. El calendario usa datos por hora y es exacto en la zona horaria del docente.
- El tiempo activo es una estimación. No es atención, asistencia ni prueba de aprendizaje.
- Los datos vienen del navegador del estudiante. Los límites de envío y las validaciones del servidor reducen el abuso, pero un estudiante igual puede alterar sus propios eventos.
- Sin JavaScript no hay datos de tiempo, scroll ni frustración de ese estudiante; las vistas siguen saliendo del registro estándar.
- Los clics de frustración se detectan dentro de la región principal de la página (`#region-main`). Los temas que quitan esa región no tienen datos de frustración.
- El tracker no arranca cuando la página de la actividad se carga dentro de un iframe.
- El análisis con IA necesita Jedomi. Las herramientas propias de Jedomi no siguen las reglas de este plugin (vea [Límites conocidos](#límites-conocidos)).

## Desinstalación

1. Exporte los reportes que quiera conservar.
2. Vaya a *Administración del sitio > Extensiones > Vista general de extensiones*, busque **DataCurso Heatmap** y haga clic en **Desinstalar**.

   ![Desinstalar desde Vista general de extensiones](__docs/images/plugins-overview-uninstall-es.png)

3. Confirme. Moodle elimina las tablas del plugin, así que se borran todos los datos del mapa de calor. Los mensajes ya enviados a estudiantes y docentes quedan en sus mensajes de Moodle.
4. Borre la carpeta del plugin del servidor (`local/datacurso_heatmap`, o `public/local/datacurso_heatmap` en Moodle 5.1), también si lo instaló con el archivo ZIP, para que Moodle no lo vuelva a instalar.

> **Primero desinstale y después borre la carpeta.** Si se borra la carpeta de un plugin que sigue instalado, sus tareas en segundo plano pendientes se quedan sin código y el cron se detiene en ellas en cada ejecución, así que no corre ninguna tarea en segundo plano del sitio. Si la carpeta ya no está, vuelva a copiar la misma versión, desinstale el plugin desde *Vista general de extensiones* y después borre la carpeta.

## Más documentación

- [Cómo funciona](docs/how-it-works.es.md): vistas, métricas, privacidad, consentimiento, disponibilidad, exportaciones, el resumen semanal y los mensajes de seguimiento, para administradores y docentes. [In English](docs/how-it-works.md).
- [Referencia técnica](docs/technical.es.md): fuentes de datos, flujo de datos, tablas, tareas, configuración que afecta la carga, uso de recursos medido y las funciones que llama el asistente de IA, para desarrolladores y administradores de sistemas. [In English](docs/technical.md).
- [Modelo de aviso de consentimiento](docs/consent-notice.es.md) y [plantilla de DPIA](docs/dpia-template.es.md).

## Licencia

GNU GPL v3 o posterior. Vea [LICENSE.txt](LICENSE.txt).

Copyright 2026 DataCurso.
