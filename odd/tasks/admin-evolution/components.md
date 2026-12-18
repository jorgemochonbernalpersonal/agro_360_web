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
