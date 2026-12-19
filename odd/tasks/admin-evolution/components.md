# Inventario y reutilización de componentes de Admin

Estado a 2026-12-18. Medido sobre `resources/views/livewire/admin` (21 vistas) y `resources/views/components/agro` (40 componentes). Los números son usos reales encontrados con búsqueda de texto.

## Uso actual en Admin

| Patrón | Componente compartido | Usos | Alternativa cruda en Admin |
|---|---|---|---|
| Cabecera | `x-agro.page-header` | 37 en 20 vistas | — (adopción completa) |
| Tarjeta estadística | `x-agro.stat-card` | 56 | — |
| Contenedor | `x-agro.card` | 49 | — |
| Celdas de tabla | `x-agro.table-cell`, `th`, `table-row` | 34 / 8 / 5 | `<table>` directo en 6 vistas (7 usos): catalogs, leads, notifications, security-log, subscriptions, users |
| Tabla completa | `x-agro.data-table` | 4 | las 6 anteriores no la usan |
| Paginación | `x-agro.pagination` | 9 | 1 vista con `->links()` directo |
| Estado vacío | `x-agro.empty-state` | 9 | — |
| Filtros | `x-agro.filter-select` / `filter-input` / `filter-bar` | 18 / 10 / 10 | `<flux:select>` directo en 6 vistas (11 usos) |
| Etiquetas de estado | `x-agro.status-badge` | 15 en 4 vistas | `<flux:badge>`: 55 usos en 14 vistas |
| Acciones de fila | `x-agro.action-button` | 3 en 2 vistas | `<flux:button>`: 93 usos en 20 vistas |
| Modales | — | — | `<flux:modal>` 10 usos en 8 vistas |
| Confirmaciones | `wire:confirm` nativo | 30 usos en 13 vistas | no hay componente de confirmación |
| Alertas | `x-agro.alert-banner` / `<flux:callout>` | 7 en 3 vistas | colores de fondo a mano (`bg-red-50`…) en 9 vistas |

## Clasificación

**Conservar**: `page-header`, `stat-card`, `card`, `empty-state`, `pagination`, `filter-bar`, `filter-input`, `filter-select`. Están extendidos y consistentes.

**Reutilizar (migrar el código crudo de Admin hacia lo que ya existe)**:
- Las 6 vistas con `<table>` directo hacia `x-agro.data-table` + `th` + `table-row` + `table-cell`.
- `flux:badge` de estados (activo/inactivo, estado de ticket, prioridad) hacia `x-agro.status-badge`, **después** de comprobar que sus variantes cubren los casos de Admin. No se migra a ciegas: son 55 usos y muchos son etiquetas decorativas, no estados.
- `flux:select` de filtros hacia `x-agro.filter-select`.

**Consolidar**: la caja de aviso con colores a mano (9 vistas) y `x-agro.alert-banner`. Primero hay que decidir una única forma.

**Simplificar**: las acciones de fila mezclan `x-agro.action-button` (iconos semánticos) con `flux:button` ghost + `tooltip`. En `users/index` conviven ambos en la misma fila, con comportamiento accesible distinto.

**Sustituir**: nada. No hay componente obsoleto demostrado.

**Crear, solo con necesidad demostrada**: un componente de confirmación. Hoy son 30 `wire:confirm` con textos sueltos, sin modal homogéneo. Antes de crearlo hay que decidir si la confirmación nativa del navegador es aceptable para acciones destructivas. No se ha creado nada.

## Hallazgo con impacto fuera de Admin (requiere autorización)

`x-agro.action-button` se usa en **91 vistas de todos los roles**. Sus variantes (`view`, `deactivate`, `delete`…) pintan solo un icono y **no añaden nombre accesible**; los lectores de pantalla anuncian "botón" sin más. Comprobado en navegador en Admin → Usuarios (el enlace de detalle y el botón de desactivar no tenían nombre).

- Hecho dentro de Admin: `users/index` pasa `aria-label` explícito (`ff500425`).
- Propuesta para el componente compartido: derivar un `aria-label` por defecto desde la variante (`view` → "Ver", `delete` → "Eliminar"…) cuando el llamador no pase uno, con textos traducibles. Es un cambio pequeño y seguro de forma, pero toca la interfaz de todos los roles y las traducciones, así que **no se ha aplicado**. Hace falta un test que recorra las variantes.

## Reglas para las siguientes unidades
- No crear una biblioteca paralela para Admin.
- Cada migración hacia un componente compartido va en su propio commit, con una captura antes y después (la revisión visual ya es posible: ver `ui-audit.md`).
- No se modifica ningún componente de `components/agro` sin analizar sus consumidores en otros roles.

## Resultado de la cuarta iteración, segunda parte (COMP-01 / COMP-02)

| Componente | Estado | Decisión |
|---|---|---|
| `x-agro.data-table` | Reutilizado en `leads` (`b2dc9e32`); corregido el estado vacío (`51d367a2`) | Los slots Livewire siempre llevan marcadores `<!--[if BLOCK]-->`, por lo que `isNotEmpty()` nunca era falso; ahora usa `hasActualContent()`. 11 consumidores fuera de Admin revisados con tests. |
| Tablas crudas restantes | Se mantienen: `security-log` (mono, compacta), `subscriptions` (dos tablas resumen con totales), historial de `notifications`, `catalogs` (edición en línea), `organizations`, `users` (UX-05) | Diferencias legítimas; migrarlas empeoraría densidad o perdería la edición en línea. |
| `x-agro.action-button` | Nombre accesible por defecto en variantes semánticas si no hay `aria-label`/`aria-labelledby`/`title` (`be679b7a`) | 277 usos; la revisión independiente midió que solo 5 botones ganan nombre nuevo; variantes de color y `planting` no reciben nombre genérico. |
| `x-agro.tabs` | `overflow-x-auto` (`42d4949c`); Catálogos migrado a ella con `switchTab` validado | 38 consumidores; test del componente y consumidores fuera de Admin ejecutados. |
| `x-agro.filter-button` + `filter-modal` | Reutilizados en Usuarios (`7ac13d4e`) | Sustituyen 6 controles apilados en móvil. |
| `flux:dropdown` | Menú «Más acciones de :name» en Usuarios | Mantiene `wire:confirm` y las condiciones de visibilidad originales. |
| `status-badge`, confirmaciones, alertas, stat cards | Sin cambios | Los 30 `wire:confirm` y las cajas de alerta se mantienen: sin un componente claramente superior no se crea ninguno. Componentes nuevos creados: **ninguno**. |

Duplicación eliminada: marcado de tabla, paginación y estado vacío de `leads`; filtros en línea de Usuarios; pestañas a mano de Catálogos. No se mide por líneas.

Pendientes: 5 usos de `empty-:message` con errata fuera de Admin (`sigpac/uses-index`, `viticulturist/inventory/movements`, `viticulturist/personal/show`, `winery/viticulturists/show`); títulos genéricos «Ver» en `sigpac/uses-index` y `viticulturist/containers/show`; derivar `aria-label` de `title` (propuesta transversal opcional).

## Estado actualizado el 19/12/2026
- `x-agro.filter-modal`: el botón de cerrar tiene nombre accesible. 37 consumidores; `FilterModalAccessibilityTest`.
- `x-agro.filter-button`: «Filtros» pasa por `__()`.
- `x-agro.tabs`: el anillo de foco no se recorta en Chromium.
- `x-agro.action-button`: no sobrescribe `aria-label`, `aria-labelledby` ni `title`.
- `x-agro.pagination` / paginación de Livewire: anterior y siguiente sin nombre (pendiente, no tocado).
- Posibles conflictos con staging: ninguno en componentes.

## ADMIN-EVOLUTION-05-A
- `livewire/admin/users/partials/delete-account-modal`: modal único para lista y ficha.
- `App\Services\Accounts`: `AccountRetentionPolicy` y `AccountDeletionService`, para cualquier operación que borre una cuenta.
- `x-sidebar` / `x-top-bar`: el menú móvil se abre con el evento `mobile-nav-toggle` e informa con `mobile-nav-state`.
