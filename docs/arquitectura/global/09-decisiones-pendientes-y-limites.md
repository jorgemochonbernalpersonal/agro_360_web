# 09 · Decisiones pendientes y límites de la auditoría

## 0. Decisiones ya tomadas por el propietario

| ID | Decisión | Efecto |
|---|---|---|
| D-1 | **Dirección aprobada:** solicitud y aceptación explícita para toda vinculación que conceda acceso a datos. Reutilizar `NotebookAccessRequest` donde encaje | Falta el **diseño** por tipo de relación (quién solicita, acepta, rechaza y revoca) antes de implementar; no se cambian las reglas actuales hasta entonces |
| D-2 | **Conservar los vínculos existentes**: sin migrarlos ni eliminarlos automáticamente | Se prepara inventario y estrategia de regularización para revisión |
| D-3 | **Mínimo privilegio**: no ampliar la visibilidad entre miembros de una bodega sin confirmación funcional | G-7 (N) queda como pregunta funcional, no como ampliación |
| D-9 | Se pueden **auditar** las capas muertas; **no eliminarlas todavía** | C-3 queda en verificación |
| D-10 | **Formalizar el Design System existente** (Flux + `x-agro.*`); la primera etapa conserva exactamente el aspecto visual actual | V-1 y V-2 solo con tokens equivalentes; sin rediseño |
| C-4 | Aplicar únicamente las aclaraciones de `CLAUDE.md` compatibles con las normas y la arquitectura | Sin duplicar reglas; `CLAUDE.md` sigue siendo la referencia principal |
| S-B | Comenzar de forma incremental: reproducir con test, confirmar, causa raíz, corrección mínima, accesos legítimos y denegados, tests/PHPStan/Pint | Un hallazgo por vez y sin tocar las reglas de vinculación |

Las filas de la sección 1 que coinciden con estas decisiones se mantienen como historial; el estado vigente es el de esta tabla.

## 1. Decisiones planteadas en la auditoría

Ninguna se ha tomado por defecto; cada una indica qué bloquea y mi recomendación.

| ID | Decisión | Bloquea | Recomendación |
|---|---|---|---|
| **D-1** | **¿Cómo se consiente una vinculación?** Supervisor→bodega, supervisor→viticultor y bodega→viticultor hoy se crean sin aceptación del vinculado (G-1). Opciones: (a) solicitud + aceptación en la app, reutilizando el patrón de `NotebookAccessRequest`; (b) invitación por email con token; (c) solo un admin crea vínculos | S-A | (a): ya existe el patrón para el cuaderno |
| **D-2** | **¿Qué se hace con los vínculos que ya existen?** Mantenerlos (grandfathering), pedir confirmación retroactiva o revisarlos con un admin | S-A | Mantenerlos y marcarlos para revisión; no cortar accesos en producción sin avisar |
| **D-3** | **Fuente de verdad de la visibilidad de parcelas** para supervisor (pool directo frente a cadena de bodega) y entre compañeros de bodega, y alineación de la API (G-7, G-8) | S-D | Que la Policy y el listado salgan del mismo alcance; confirmar si la visibilidad entre iguales de la bodega es intencionada |
| **D-4** | **Puertas de rol/plan en Livewire**: hacer persistente el middleware o comprobar en componentes sensibles (G-5) | S-E | Comprobar en los componentes sensibles; el coste de hacerlo global es alto |
| **D-5** | **Modo oscuro**: activarlo o eliminar las 214 clases `dark:` (G-29) | V-5 | Eliminarlas mientras no haya intención de ofrecerlo |
| **D-6** | **Escala `agro-400/500`**: normalizarla a la curva de Tailwind (cambia el aspecto) o conservarla | V-2 | Conservarla en esta fase; los tokens equivalentes primero |
| **D-7** | **Quién valida PAC/HarvestDeclarations** (aprobada/rechazada) | C-2 | Pendiente de la decisión provisional ya vigente |
| **D-8** | **Roles que ven comentarios internos de Soporte** más allá del admin | — | Pendiente de la decisión provisional ya vigente |
| **D-9** | **Aprobar la limpieza de capas muertas** (C-3) y las aclaraciones de `CLAUDE.md` (C-4) | C-3, C-4 | Aprobar C-4 primero (sin riesgo) |
| **D-10** | **¿Aprobar el Design System (doc 07) como fuente de verdad** y enlazarlo en `CLAUDE.md` §7? | V-1 | Sí, tras revisarlo |

## 2. Lo que el agente de roles no verificó

- El espacio de nombres de Viticulturist (cubierto por los docs previos y la Fase 0).
- Las habilidades de las ~25 Policies de plantilla y los 47 usos de `@can` en vistas.
- La manipulación desde el cliente de propiedades públicas con modelo.
- El uso real de `organization_id` para acotar datos.
- Comportamiento dinámico: no se ejecutó ninguna mutación ni test.
- Si la app móvil depende de que la API no aplique `verified`/`password.changed`.

## 3. Límites generales de esta auditoría

- **Análisis estático.** No se arrancó la aplicación, no se renderizaron pantallas y no se ejecutó la suite. Nada de lo descrito como «funciona» o «falla» se ha comprobado en ejecución.
- **Cifras de similitud** son estructurales (por líneas): código reordenado puntúa menos, así que algunas parejas de 0,2–0,4 podrían ser forks parciales.
- **Capas muertas**: comprobadas por nombre en `app`, `routes`, `config`, `tests`, `resources` y `database`; no cubren referencias dinámicas por cadena, `<livewire:>` ni jobs despachados por nombre.
- **Recuentos de uso de servicios y componentes** son por coincidencia de texto y pueden incluir docblocks o prefijos.
- **Releídos por mí**: G-1 (a, b, c), G-2, G-4, el array `$policies` muerto, el layout sin uso, `upgrade-prompt`, eventos sin disparar, `PlotRepository` y la diferencia real de Meteorología. **No releídos**: el resto de hallazgos de los agentes; los marcados **A** en el doc 05 deben confirmarse antes de corregirse.
- **Corrección durante la redacción**: en la primera redacción del doc 05 figuraba una suma de paletas de estado errónea; se sustituyó por el valor medido (3 961 usos de «otras paletas»).

## 4. Relación con tareas abiertas anteriores

| Tarea | Estado |
|---|---|
| `memory_limit` (doc 07 del viticultor §1) | Solo investigada; sin cambios |
| 61 fallos preexistentes | Sin diagnosticar |
| Aclaraciones de `CLAUDE.md` (doc 07 §2) | Propuestas; sin aplicar |
| Borrado de `app/Actions` | Pendiente de tu aprobación; ahora incluido en C-3 |
| Fase 1 (`indexRoute()`) | Aprobada en orden; no iniciada: es C-1 |
| `HarvestDeclarations` | No iniciado |
