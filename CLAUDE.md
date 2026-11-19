# CLAUDE.md — Normas de ingeniería de la plataforma vitícola

## 1. Principios generales

Este repositorio es una plataforma de gestión vitícola multirol desarrollada con PHP 8.2, Laravel 12 y Livewire 3.

El código debe ser mantenible, seguro, coherente, reutilizable y fácil de comprender.

Prioridades, en este orden:

1. Seguridad y aislamiento de datos.
2. Corrección funcional.
3. Integridad y compatibilidad de datos.
4. Coherencia arquitectónica.
5. Reutilización real.
6. Simplicidad y legibilidad.
7. Rendimiento.
8. Consistencia visual.

No sacrificar seguridad o claridad por reducir líneas de código.

No introducir funcionalidades, dependencias o abstracciones sin necesidad demostrada.

## 2. Arquitectura

- Mantener una arquitectura orientada a dominios funcionales.
- No duplicar módulos completos por rol.
- Reutilizar la lógica de negocio entre Livewire, API y otros consumidores.
- Respetar las convenciones existentes cuando sean correctas.
- Utilizar Services como patrón principal existente.
- No introducir Actions, Repositories, interfaces o capas adicionales por defecto.
- Aplicar responsabilidad única y separación de responsabilidades.
- Preferir composición frente a herencia cuando reduzca el acoplamiento.
- No crear clases base genéricas sin casos de reutilización reales.
- Las bases existentes de formularios y listados (`Shared`, `Viticulturist` y `Winery`: `AbstractCreate`, `AbstractEdit`, `AbstractIndex`) son un patrón vigente: el código nuevo de esos dominios las extiende. No se crean más bases sin reutilización demostrada.
- Para compartir una vista o un componente entre roles se utilizan `roleRoute()` y `roleRouteIs()` (`app/Helpers/helpers.php`), no copias por rol.
- No introducir lógica de dominio en componentes visuales.

## 3. Tamaño y limpieza del código

- Objetivo máximo de 250 líneas por archivo PHP de aplicación, aplicable al código nuevo o modificado. El código existente por encima del límite se aborda por oleadas, sin refactorizar solo por la métrica.
- Objetivo de 30 líneas por método.
- Evitar métodos con demasiados parámetros o anidaciones profundas.
- Extraer responsabilidades cuando la separación tenga significado funcional.
- No fragmentar artificialmente clases para cumplir una métrica.
- Documentar excepciones justificadas.
- No crear archivos innecesarios.
- No mantener código muerto ni código comentado.
- No dejar imports, variables o métodos sin utilizar.
- No duplicar lógica por comodidad.

### Comentarios

- Por defecto, no añadir comentarios explicativos dentro del código.
- Utilizar nombres expresivos y métodos pequeños.
- Eliminar comentarios redundantes y obsoletos.
- No añadir comentarios que simplemente repitan lo que hace el código.
- Permitir comentarios para explicar decisiones no evidentes, restricciones externas, compatibilidad o seguridad.
- Mantener PHPDoc cuando aporte contratos, tipos, genéricos o información requerida por herramientas.
- Conservar avisos legales y licencias.
- No eliminar comentarios existentes indiscriminadamente durante cambios ajenos a ellos.

## 4. Laravel y PHP

- Utilizar PHP moderno compatible con la versión mínima del proyecto.
- Aprovechar type hints, tipos de retorno y enums cuando corresponda.
- Mantener controladores y componentes enfocados.
- Utilizar validación del lado servidor.
- Respetar transacciones cuando existan operaciones relacionadas.
- Evitar consultas N+1.
- Utilizar Eloquent y sus relaciones de forma coherente.
- No introducir consultas SQL sin parametrización.
- No cambiar contratos públicos sin analizar consumidores.
- No modificar migraciones aplicadas sin una estrategia explícita.

## 5. Livewire 3

- Utilizar Livewire para interfaces que necesitan interacción y estado.
- Utilizar Blade para elementos visuales sin estado interactivo propio.
- Mantener componentes pequeños y enfocados.
- Extraer lógica de dominio reutilizable a Services.
- Tratar las propiedades públicas y parámetros de acciones como entradas no confiables.
- Utilizar #[Locked] donde corresponda (identificadores y rutas de archivo que el cliente no debe modificar), sin sustituir controles de autorización.
- Validar y autorizar todas las operaciones sensibles en servidor.
- Evitar consultas innecesarias durante el ciclo de vida Livewire.
- No duplicar componentes por rol si pueden reutilizarse sin comprometer claridad o seguridad.

## 6. Roles, permisos y seguridad

- Inventariar los roles y capacidades reales del proyecto.
- Utilizar Policies y mecanismos de autorización del servidor. La migración desde comprobaciones inline hacia Policies es incremental: no se reescribe código existente sin motivo funcional o de seguridad.
- No confiar en menús ocultos como mecanismo de seguridad.
- Autorizar acceso, modificación, eliminación y transiciones de estado.
- Aplicar correctamente el alcance de datos de cada usuario.
- Validar identificadores, archivos, rutas y valores recibidos del cliente.
- No asumir que un recurso pertenece al usuario autenticado.
- No introducir accesos entre usuarios sin una regla funcional confirmada.
- Aplicar el principio de mínimo privilegio.
- Mantener cobertura de tests para accesos legítimos y denegados.

## 7. Design System y experiencia visual

La plataforma debe tener una identidad visual única y coherente.

- Reutilizar colores, tokens, tipografía, espaciados y componentes existentes.
- No introducir colores arbitrarios cuando exista un token adecuado.
- No duplicar estilos visuales por rol.
- Mantener consistencia entre tablas, botones, formularios, modales y navegación.
- Utilizar componentes Blade compartidos para primitivas visuales.
- Utilizar patrones Livewire compartidos cuando exista comportamiento realmente común.
- Respetar responsive, accesibilidad y estados de interacción.
- No rediseñar pantallas fuera del alcance solicitado.
- No crear un Design System paralelo sin auditar el actual.

La fuente de verdad del Design System es `docs/arquitectura/global/07-design-system-propuesto.md`, que formaliza el sistema existente (Flux y `x-agro.*`). El patrón de listados está en `docs/patron-vista-listado.md`. La primera etapa conserva el aspecto visual actual.

## 8. Reutilización

Antes de crear cualquier componente:

1. Buscar implementaciones existentes.
2. Identificar el comportamiento que realmente se comparte.
3. Evaluar diferencias entre dominios y roles.
4. Reutilizar o adaptar componentes existentes cuando sea apropiado.
5. Crear una abstracción nueva solo si mejora la mantenibilidad.

No perseguir reutilización del 100 %.

Las diferencias funcionales legítimas deben conservarse.

No diseñar sistemas de configuración genéricos para resolver un único caso.

## 9. Testing y análisis estático

Principio: **ejecutar las pruebas mínimas suficientes para verificar la funcionalidad solicitada y sus dependencias directamente afectadas.**

Antes de dar una tarea por terminada:

- Ejecutar primero los tests específicos del comportamiento modificado.
- Añadir tests de regresión para los defectos corregidos y los comportamientos afectados.
- Verificar casos de autorización positiva y negativa; si se modifica una Policy, los roles afectados.
- Si se modifica un componente compartido, comprobar sus consumidores directamente afectados.
- Ejecutar Pint sobre los archivos PHP modificados.
- Ejecutar PHPStan con la configuración del proyecto (`php -d memory_limit=2G vendor/bin/phpstan analyse --no-progress`), con alcance proporcional a los cambios.
- Separar errores nuevos de problemas preexistentes comparando contra `HEAD`. Los fallos preexistentes se documentan aparte; no se investigan ni se corrigen fuera del alcance sin autorización.

La suite completa no se ejecuta por defecto. Se amplía la cobertura solo con una justificación técnica concreta: cambios en contratos compartidos, autorización transversal, esquema de base de datos o comportamientos usados por otros módulos. Si la suite completa no cabe en un solo proceso, se ejecuta por bloques de carpetas.

Al informar, documentar siempre qué tests se ejecutaron y sus resultados, cuáles no y por qué, y las limitaciones de la verificación. No afirmar ausencia de regresiones en toda la aplicación cuando solo se ha probado una parte.

No modificar tests para ocultar defectos.

No rebajar las reglas de calidad para conseguir resultados verdes.

No afirmar que una prueba pasó sin haberla ejecutado.

### Entorno de pruebas

- La base de datos de tests es un contenedor Docker (`agro365_mariadb_test`, puerto 3308) configurado en `.env.testing`; hay que arrancarlo antes de ejecutar tests.
- No ejecutar pruebas simultáneas sobre la misma base de datos: provocan fallos en cascada.
- No usar `--parallel` (no está instalado `paratest`).

## 10. Base de datos

- No modificar datos reales sin autorización.
- No ejecutar migraciones destructivas automáticamente.
- Utilizar el entorno de test para pruebas automatizadas.
- No utilizar bases de datos de producción para experimentos.
- Mantener compatibilidad de los datos.
- Revisar integridad referencial y efectos colaterales.
- Nunca incluir credenciales o información sensible en commits.

## 11. Git, commits y autoría

### Identidad

Los nuevos commits deben utilizar la identidad Git del propietario del repositorio, previamente verificada mediante:

- git config user.name
- git config user.email

Si `git config` no tiene identidad configurada en el repositorio, preguntar al propietario cuál usar antes de crear commits.

No inventar nombres ni correos.

No alterar la autoría de commits existentes.

No añadir atribuciones automáticas como Co-Authored-By: Claude a los commits nuevos.

No incluir menciones a asistentes de IA en los mensajes de commit salvo que sean necesarias por una política aplicable o una instrucción explícita.

### Organización de commits

- Commits pequeños, atómicos y coherentes.
- Separar correcciones de seguridad, refactorizaciones y funcionalidades.
- No mezclar cambios funcionalmente independientes.
- Utilizar mensajes descriptivos en español.
- Preferir el formato Conventional Commits.

Ejemplos:

fix(support): restringir acceso a tickets del usuario

fix(pac): validar transiciones de estado

refactor(harvest): extraer lógica compartida

test(plots): cubrir acceso a parcelas ajenas

docs(architecture): documentar componentes compartidos

### Operaciones Git

- Revisar git status antes de modificar o preparar commits.
- Examinar el diff antes de cada commit.
- No añadir archivos ajenos al alcance.
- No utilizar git add . indiscriminadamente.
- No ejecutar git reset --hard, git clean o rebase destructivo sin autorización.
- No modificar el historial existente sin autorización explícita.
- No hacer push, force push, merge o crear tags sin autorización explícita.
- No registrar secretos o archivos sensibles.
- Mantener la rama actual salvo instrucción contraria.

## 12. Forma de trabajo

Para cada tarea:

1. Comprender el alcance.
2. Revisar el código existente y su documentación.
3. Identificar dependencias y consumidores.
4. Proponer el cambio mínimo coherente.
5. Añadir o adaptar pruebas.
6. Implementar sin ampliar innecesariamente el alcance.
7. Ejecutar comprobaciones.
8. Revisar diff y posibles regresiones.
9. Informar de resultados, riesgos y pendientes.
10. Solicitar autorización para operaciones Git no aprobadas.

No aprovechar una corrección pequeña para realizar refactorizaciones generales.

No declarar una tarea terminada si quedan errores nuevos introducidos por el cambio.

## 13. Documentación

- Mantener una fuente de verdad por cada decisión arquitectónica.
- No duplicar documentación entre varios archivos.
- Documentar decisiones importantes y sus razones.
- Mantener inventarios y diagramas alineados con el código real.
- No crear documentación innecesaria para cambios triviales.
- Registrar excepciones arquitectónicas justificadas.

## 14. Instrucciones permanentes

Antes de implementar cualquier nueva funcionalidad, comprobar si puede construirse reutilizando componentes, patrones, estilos y servicios existentes.

El objetivo es una plataforma multirol coherente, no un conjunto de aplicaciones independientes.

Una solución sencilla, segura y mantenible tiene prioridad sobre una abstracción compleja.

Toda nueva funcionalidad debe respetar las convenciones globales y preservar el comportamiento de los demás roles.

## 15. Explicación técnica y aprendizaje

El propietario del proyecto quiere comprender el código, las decisiones arquitectónicas y los patrones utilizados.

Al finalizar cada tarea de implementación, refactorización o corrección, proporcionar una explicación didáctica en español.

### 1. Qué se ha hecho
- Explicar el problema o necesidad original.
- Resumir los cambios realizados.
- Identificar los archivos y componentes afectados.

### 2. Por qué se ha hecho así
- Justificar las decisiones técnicas.
- Explicar por qué se ha elegido ese patrón.
- Indicar si se han considerado alternativas.
- Explicar cómo encaja con la arquitectura Laravel y Livewire existente.

### 3. Cómo funciona el código
- Explicar el flujo de ejecución paso a paso.
- Identificar qué hace cada clase, método o componente importante.
- Mostrar fragmentos pequeños del código real cuando ayuden a comprenderlo.
- Explicar conceptos relevantes de PHP, Laravel, Livewire, Eloquent o Policies.

### 4. Reutilización y arquitectura
- Indicar qué partes pueden reutilizarse en otros roles.
- Explicar las dependencias entre componentes.
- Identificar qué se ha mantenido específico del dominio y por qué.

### 5. Seguridad y pruebas
- Explicar los riesgos que resuelve el cambio.
- Describir qué comprueban los tests.
- Indicar cómo se ha verificado que no existen regresiones detectadas.

### 6. Qué debo aprender
Finalizar con una sección titulada "Qué debes aprender de este cambio", incluyendo entre 2 y 5 conceptos prácticos relacionados con la tarea.

### Reglas de las explicaciones
- Utilizar un lenguaje claro y pedagógico.
- No asumir que el propietario conoce todos los detalles técnicos.
- Explicar los términos técnicos cuando aparezcan por primera vez.
- Evitar explicaciones genéricas sin relación con el código real.
- No repetir archivos completos innecesariamente.
- No añadir comentarios educativos al código de producción: las explicaciones deben estar en el informe final.
- Adaptar la profundidad a la complejidad del cambio.
- Para auditorías sin implementación, explicar los hallazgos, su importancia y las decisiones recomendadas.
- Para cambios pequeños, ofrecer explicaciones breves.
- Para cambios arquitectónicos, profundizar en los patrones y sus consecuencias.

El objetivo es que cada tarea sirva tanto para mejorar la plataforma como para aprender ingeniería de software.
