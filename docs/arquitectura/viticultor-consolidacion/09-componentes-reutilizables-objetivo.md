# 09 · Componentes reutilizables objetivo (catálogo aprobado)

> Estado: auditoría de solo lectura (2026-11-19) · rama staging · HEAD 864d5dee · no se ha ejecutado código ni renderizado pantallas.

Propuesta: el catálogo pasa a vigente cuando lo apruebes (D-10); hasta entonces sirve de guía.

Este catálogo dice **qué piezas se usan para construir pantallas del viticultor** (y del productor, que reutiliza sus vistas, y de cualquier rol que comparta la pantalla). No redefine tokens ni colores: eso vive en el [Design System (doc 07)](../global/07-design-system-propuesto.md) §1. El inventario de la plataforma está en [04 · Vistas, layouts y estilos](../global/04-vistas-layouts-y-estilos.md) §4, y el patrón de listados en [patron-vista-listado.md](../../patron-vista-listado.md). Los defectos citados como UI-n están en [03-auditoria-ui-ux.md](03-auditoria-ui-ux.md).

## 0. Reglas de uso

1. **Antes de escribir marcado, buscar aquí** (CLAUDE.md §8). Si Flux o un `x-agro.*` lo resuelven, no se crea nada nuevo.
2. **Solo se pasan las props de la columna «Props».** Casi todos los `x-agro.*` **no imprimen `$attributes`**: lo que no sea una prop se descarta sin aviso. Esa es la causa de UI-5 a UI-11 (subtítulos, botones Volver/Cancelar, textos de botón y colores perdidos). La columna «Attr» indica si el componente reenvía atributos (`class`, `wire:*`, `data-cy`…).
3. Props en Blade: `kebab-case` se convierte a `camelCase` (`back-url` → `backUrl`). Los valores PHP llevan `:` **delante** del nombre (`:submit-label`, nunca `submit-:label`).
4. Estados: **Oficial** (usar) · **Variante** (usar solo en su caso) · **Heredado** (no usar en código nuevo; se retira por oleadas) · **Sin uso**.

Usos = vistas del viticultor más las compartidas (`plots`, `clients`, `sigpac`); entre paréntesis, total en `livewire/`. Rutas de ejemplo: sin prefijo, relativas a `resources/views/livewire/viticulturist/`; `plots/` cuelga de `resources/views/livewire/`; `components/` y `layouts/`, de `resources/views/`.

## 1. Componentes `x-agro.*`

### 1.1 Estructura de página

| Componente | Props (por defecto) | Attr | Usos | Ejemplo (viticultor) | Cuándo usar / no usar | Estado |
|---|---|---|---|---|---|---|
| `page-header` | `title`*, `description`=null · slot `actions` | No | 102 (228) | `certifications/index.blade.php:4` | Cabecera de **toda** página que no sea formulario. El botón «Volver» va en `actions` (`campaign/show.blade.php:21`). **No** admite `icon`, `subtitle` ni `back` (UI-5) | Oficial |
| `form-card` | `title`, `description`, `backUrl` (todas null) | No | 100 (161) | `advisory-memberships/create.blade.php:1` | Envoltorio de Create/Edit: pinta `page-header` con «Volver» y una `card`. No admite `icon` | Oficial |
| `form-section` | `title`*, `description`=null | No | 329 (559) | `advisory-memberships/create.blade.php:7` | Agrupa campos (`flux:fieldset`+`legend`). Rejilla interior `grid-cols-1 md:grid-cols-2 gap-6`. No admite `color` ni `class` (UI-11) | Oficial |
| `form-actions` | `cancelUrl`=null, `submitLabel`=«Guardar» | No | 100 (165) | `advisory-memberships/create.blade.php:64` | Pie del formulario con estado de carga incluido. Usar `:cancel-url` y `:submit-label`; `back-url` no existe (UI-9) | Oficial |
| `card` | `padding`=true, `color`=null, `title`=null · slots `header`, `footer` | Sí | 228 (548) | `certifications/index.blade.php:128` | Tarjeta de contenido o de fila de listado. `color` solo tiñe el `header`. Sustituye a los 23 `div bg-white rounded border` manuales (RA: cambia la sombra) | Oficial |
| `card-item-header` | `icon`*, `title`*, `subtitle`, `iconBg`=`bg-zinc-100`, `iconColor`=`text-zinc-500`, `size`=sm\|md, `radius`=full\|xl · slot derecho | No | 29 (75) | `advisory-memberships/index.blade.php:84` | Cabecera «icono en caja + título + subtítulo» dentro de `card`. Hay 82 cajas de icono manuales en 33 ficheros (`agri-insurance/index.blade.php:71`) | Oficial |
| `list-row` | — · slot | Sí | 5 (19) | `containers/show.blade.php:96` | Fila separada por borde dentro de una tarjeta | Oficial |
| `divider-vertical` | — | No | 23 (35) | `certifications/index.blade.php:67` | Separador entre filtros y acción primaria en la barra del listado | Oficial |

### 1.2 Métricas y estado

| Componente | Props (por defecto) | Attr | Usos | Ejemplo (viticultor) | Cuándo usar / no usar | Estado |
|---|---|---|---|---|---|---|
| `stat-card` | `label`*, `value`*, `description`, `icon`, `trend`, `color`=agro, `link`, `linkLabel` | No | 205 (474) | `campaign/show.blade.php:29` | **KPI oficial** (no navegable o con enlace secundario). Colores del mapa propio (doc 07 §2: un solo mapa) | Oficial |
| `stats-section` | `key`* (persistencia plegado), `label`=«Estadísticas», `columns`=2 (1-5) | No | 21 (41) | `certifications/index.blade.php:17` | Bloque plegable de `stat-card` en listados. `columns` ≥3 no es responsive (UI-24) | Oficial |
| `metric-cell` | `label`*, `value`*, `color`=zinc, `description`, `center`=false | No | 10 (10) | `campaign/index.blade.php:113` | Mini-métrica con fondo **dentro** de una tarjeta de listado. No para KPI de página | Variante |
| `kpi-tile` | `label`*, `value`*, `icon`*, `href`*, `color`=zinc, `active`=null | Sí | 0 (6, supervisor) | — | KPI **navegable** (enlace + `wire:navigate`, estado activo). Solo si el KPI lleva a otra pantalla; si no, `stat-card` | Variante |
| `progress-bar` | `percentage`=0, `label`, `currentValue`, `maxValue`, `unit`, `showValues`=true | No | 4 (14) | `containers/show.blade.php:39` | Ocupación o consumo con umbrales fijos (≥90 rojo, ≥70 naranja, ≥50 amarillo). No para progreso «bueno» como cumplimiento | Oficial |
| `status-badge` | `status`, `active`=true, `label`, `type`=default\|success\|warning\|danger\|info\|gray | No | 28 (77) | `campaign/show.blade.php:54` | Activo/inactivo (`:active`) o estado semántico (`type` + `:label`). **No** admite `color` ni slot (UI-7): para color libre usar `flux:badge` hasta corregirlo | Oficial (corrección pendiente) |

### 1.3 Tablas

| Componente | Props (por defecto) | Attr | Usos | Ejemplo (viticultor) | Cuándo usar / no usar | Estado |
|---|---|---|---|---|---|---|
| `data-table` | `headers`=[], `emptyMessage`=«No hay registros», `emptyDescription`, `emptyIcon` · slots `head`, `pagination`, `emptyAction` | No | 4 (29) | `pac/declarations/show.blade.php:78` | Datos densos o comparativos: incluye `card`, `overflow-x-auto` y estado vacío. Prop `:empty-message` (no `empty-:message`, UI-10). Le falta `scope` en `<th>` | Oficial |
| `table-row` / `table-cell` | `highlighted`=false / `align`=left | Sí | 4 / 20 (32 / 217) | `inventory/movements.blade.php:62-63` | Filas y celdas dentro de `data-table` | Oficial |
| `table` | slots `head`, `body` | No | 0 (1, admin) | — | Duplica `data-table` sin estado vacío | Heredado |
| `th` | — | Sí | 0 (8, admin) | — | Cabecera suelta para tablas de admin; converger con `data-table` | Variante (admin) |

### 1.4 Listados: búsqueda, filtros, carga, vacío y paginación

| Componente | Props (por defecto) | Attr | Usos | Ejemplo (viticultor) | Cuándo usar / no usar | Estado |
|---|---|---|---|---|---|---|
| `tabs` | `tabs`* (`clave => etiqueta` o `['label','count']`), `active`*, `wireMethod`=switchTab | No | 25 (38) | `certifications/index.blade.php:49` | Estados naturales del recurso (activas/archivadas). Sin `role="tab"` | Oficial |
| `search-input` | `placeholder`=«Buscar...» | Sí (input) | 25 (60) | `certifications/index.blade.php:61` | Búsqueda del listado con `wire:model.live.debounce.300ms`. Añadir `aria-label` (UI-25) | Oficial |
| `filter-button` | `modal`*, `count`=0 | Sí | 22 (32) | `certifications/index.blade.php:64` | Abre el `filter-modal` del listado y muestra el número de filtros | Oficial |
| `filter-modal` | `name`*, `title`, `icon`, `maxWidth`=sm, `hasActiveFilters`, `clearAction`, `applyLabel` | No | 28 (38) | `certifications/index.blade.php:253` | Modal de filtros. **Es el oficial**, no `x-agro.modal name="…-filters"` como dice el patrón (corregir el doc) | Oficial |
| `filter-chip` | `label`*, `wireRemove`*, `icon` | No | 60 (108) | `certifications/index.blade.php:79` | Filtro activo bajo la barra. Sustituye a los 17 chips manuales (UI-15) | Oficial |
| `filter-select` | `label`, `placeholder` · reenvía a `flux:select` | Sí | 38 (84) | `campaign/index.blade.php:206` | Select dentro de `filter-modal` o `filter-bar` | Oficial |
| `field-label` | `for` | No | 30 (63) | `certifications/index.blade.php:259` | Etiqueta pequeña en mayúsculas para filtros. En formularios, `flux:label` | Oficial |
| `filter-bar` | — · slot | Sí | 13 (45) | `financial-stats.blade.php:8` | Filtros **en línea** (paneles o pocos filtros). En listados con varios filtros, `filter-button` + `filter-modal` | Variante |
| `filter-input` | `placeholder`=«Buscar...» · reenvía a `flux:input` | Sí | 7 (31) | `billing/harvest-sale/index.blade.php:11` | Búsqueda dentro de `filter-bar`. En listados, `search-input` | Variante |
| `loading-grid` | `target`*, `cols`=4, `count`=8 | No | 17 (59) | `certifications/index.blade.php:90` | Esqueleto mientras recarga una rejilla de tarjetas (lo pide el patrón) | Oficial |
| `skeleton-card` | — | No | 2 (3) | — | Pieza interna de `loading-grid`; no usar suelta | Variante (interna) |
| `empty-state` | `title` (o `message`), `description`, `icon`=inbox · slot `action` | No | 87 (217) | `certifications/index.blade.php:98` | Vacío de todo listado o bloque | Oficial |
| `pagination` | `paginator`* | No | 57 (136) | `certifications/index.blade.php:248` | Paginación Livewire. Flechas sin etiqueta accesible (UI-25) | Oficial |

### 1.5 Acciones, overlays, avisos y navegación

| Componente | Props (por defecto) | Attr | Usos | Ejemplo (viticultor) | Cuándo usar / no usar | Estado |
|---|---|---|---|---|---|---|
| `action-button` | `variant`=default (view, edit, delete, archive, restore, activate, deactivate, map, info, generate, history, planting, send, download o un color), `icon` · con `href` pinta `<a>` | Sí | 166 (277) | `certifications/index.blade.php:215` | Acción de fila solo-icono. **Siempre** con `:title`; las destructivas con `wire:confirm`. No para acciones con texto: `flux:button` | Oficial |
| `modal` | `name`*, `maxWidth`=lg (sm-3xl), `closeable`=true · eventos `open-modal`/`close-modal` | No | 4 (6) | `settings.blade.php:607` | **Único envoltorio de modal** (doc 07). Le faltan `role="dialog"`, `aria-modal` y foco (UI-17). No escribir modales con `fixed inset-0` | Oficial (a11y pendiente) |
| `alert-banner` | `tone`=info (danger, warning, info, success, brand), `icon`, `title`, `message`, `actionLabel`, `actionRoute`, `dismissible` | No | 6 (6) | `plantings-dashboard.blade.php:100` | Aviso con borde lateral y acción en paneles. Para avisos dentro de formularios o tarjetas, `flux:callout` | Oficial |
| `alert-chip` | `color`=amber, `icon`, `href` | Sí | 0 (7, supervisor) | — | Aviso compacto clicable en paneles | Variante |
| `toast` | — | No | layout | `layouts/app.blade.php:154` | Contenedor global. Se dispara con el trait `WithToastNotifications`, nunca con `dispatch('notify')` (UI-19) | Oficial |
| `help-tip` | `text`*, `title`, `size`=xs\|sm | No | 0 (6, bodega) | — | Ayuda contextual «?» junto a una etiqueta. Es el único componente con ARIA completo; reutilizable por el viticultor | Variante |
| `quick-link` | `href`*, `icon`*, `label`*, `color`=agro, `description`, `locked`=false | Sí | 7 (24) | `dashboard.blade.php:298` | Accesos directos de panel | Oficial |
| `admin-quick-link` | `href`*, `icon`*, `label`*, `color`, `description` | No | 0 (14, admin) | — | Duplica `quick-link` con otro estilo | Variante (fusionar) |
| `harvest-nav` | — | No | 0 (4, bodega) | — | Subnavegación de vendimia de bodega | Específico de dominio |
| `upgrade-prompt` | `feature`, `description`, `price`, `icon`, `compact` | Sí | 0 (0) | — | Sin uso (doc 10) | Sin uso |

Fuera de `x-agro.*`: `x-page-header` (148 líneas, hex propios) es **Heredado** (`dashboard.blade.php:36`, único uso del viticultor). `x-related-links` no tiene usos. `x-activity-locked-badge` (2 usos: `digital-notebook/activity-audit-history.blade.php:11`, `pac-compliance-dashboard.blade.php:162`) es específico del cuaderno.

## 2. Componentes Flux más usados (base de controles)

| Componente | Usos | Variantes en uso | Ejemplo (viticultor) | Cuándo usar / no usar | Estado |
|---|---|---|---|---|---|
| `flux:field` + `flux:label` + control + `flux:error` (+ `flux:description`) | 1 367 / 1 399 / 1 265 / 222 | `flux:label required` | `advisory-memberships/create.blade.php:10-14` | **Todo** campo de formulario. No `@error` manual (55, 11 marcados distintos) | Oficial |
| `flux:input` | 840 | `type=date/number/email`, `icon` | `advisory-memberships/create.blade.php:12` | Texto, número y fecha (152 `type="date"`; no hay date-picker) | Oficial |
| `flux:select` (+ `.option`) | 483 | nativo; ningún `listbox`/`searchable` | `advisory-memberships/create.blade.php:24` | Listas cerradas. Para listas largas, decidir `variant="listbox" searchable` (RA) | Oficial |
| `flux:textarea` · `flux:checkbox` · `flux:switch` · `flux:radio` | 138 · 63 · 6 · 2 | — | `agri-insurance/create.blade.php:91` · `billing/harvest-sale/create.blade.php:91` · `plots/plantings/create.blade.php:79` | Controles restantes. Las 49 radio/checkbox crudas son tarjetas seleccionables (`support/create-ticket.blade.php:13`): patrón legítimo sin componente | Oficial |
| `flux:button` | 369 | `primary` 141, `ghost` 72, `outline` 65, `danger` 1; `size="sm"`, `icon`, `href` | `certifications/index.blade.php:10` | Toda acción con texto. Primaria: una por zona. Solo-icono: con `aria-label` o `tooltip` (14 sin ellas, UI-25) | Oficial |
| `flux:icon` | 499 | `variant="micro"`, `size-*` | `certifications/index.blade.php:137` | **Única** fuente de iconos. No `<svg>` inline (76) ni emoji como icono (188) | Oficial |
| `flux:badge` | 116 | `color` blue/green/red/amber/zinc…, `size="sm"` | `certifications/index.blade.php:145` | Etiquetas de tipo o categoría con color libre. `color="agro"` no existe en Flux | Oficial |
| `flux:callout` (+ `.heading`, `.text`) | 117 | `variant` success/warning/danger; `info` **no existe** (UI-21) | `agri-insurance/index.blade.php:17` | Avisos dentro de formularios y tarjetas. Para azul, `color="blue"` | Oficial |
| `flux:heading` / `flux:subheading` | 16 / 3 | `size` sm/lg | `digital-notebook/show-harvest.blade.php:51` | Títulos de bloque dentro de tarjetas. Título de página: `page-header` | Oficial |
| `flux:modal` | 3 | `wire:model` | `campaign-documents/index.blade.php:136` | Base prevista bajo `x-agro.modal` (doc 07). En código nuevo, `x-agro.modal` | Variante |
| `flux:dropdown` + `flux:menu` · `flux:breadcrumbs` | layout | — | `components/top-bar.blade.php:31,48` | Menús desplegables y migas del shell | Oficial |
| `flux:tooltip` | 3 | `:content` | `plots/show.blade.php:118` | Nombre accesible y ayuda de botones solo-icono o deshabilitados | Oficial |

## 3. Patrones de pantalla y pantallas de referencia

| Patrón | Pantalla de referencia | Piezas y orden | Evitar |
|---|---|---|---|
| **Listado** | `viticulturist/certifications/index.blade.php` (completo, solo piezas oficiales). La referencia de plataforma sigue siendo `plots/index.blade.php` | `page-header` (+ `flux:button` primario) :4 → `stats-section`+`stat-card` :17 → `tabs` :49 → `search-input` + `filter-button` + `divider-vertical` :61-67 → `filter-chip` :79 → `loading-grid` :90 → `empty-state` :98 / rejilla de `card` con `card-item-header`, `flux:badge` y `action-button` :128-215 → `pagination` :248 → `filter-modal` con `field-label`+`flux:select` :253 | Chips, modales y botones de fila manuales; `status-badge` con `color` |
| **Formulario Create/Edit** | `viticulturist/advisory-memberships/create.blade.php` (69 líneas) | `form-card` (`title`, `description`, `:back-url`) :1 → `<form wire:submit>` :6 → `form-section` :7 → rejilla `md:grid-cols-2` → `flux:field` (`flux:label required`, control, `flux:error`) :10-14 → `form-actions` (`:cancel-url`, `:submit-label`) :64 | `@error` manual, `submit-:label`, `back-url` en `form-actions`, `color` en `form-section` |
| **Detalle (Show)** | `viticulturist/campaign/show.blade.php` | `page-header` con acciones (primaria, Editar, Volver) :4-25 → rejilla responsive de `stat-card` :28 → `card` con slot `header` :41 → filas etiqueta/valor (sin componente, ver §4) :51-69 | `:back` en `page-header` (`harvests/show`, `pac/declarations/show`); `<h1>` manual (`pest-management/show`) |
| **Panel / Dashboard** | `viticulturist/financial-stats.blade.php` | `page-header` :2 → `filter-bar` :8 → `stat-card` :20-61 → bloques `card`. Accesos: `quick-link`; avisos: `alert-banner` (`plantings-dashboard.blade.php:100`) | `dashboard.blade.php` **no es referencia**: `x-page-header` heredado, 7 SVG, 10 emoji y enlaces con aspecto de botón |
| **Confirmación** | Simple: `wire:confirm` en `action-button` (`certifications/index.blade.php:224`). Con explicación o dato: `x-agro.modal` abierto con `$dispatch('open-modal', …)` (`settings.blade.php:607`) | Texto en forma de pregunta con `__()`; botón final `flux:button variant="danger"` | `confirm()` JS, modales `fixed inset-0`, archivar o desactivar sin confirmación (doc 03 §2.5) |

## 4. Huecos: patrones repetidos sin componente

| Patrón | Volumen medido (viticultor + compartidas) | ¿Ya lo resuelve algo? | Recomendación |
|---|---|---|---|
| **Fila etiqueta/valor** | 71 filas `flex justify-between` (25 ficheros) + 44 pares apilados (10) + 6 `<dt>` (2) + variante en línea (`campaign/show.blade.php:51-69`) | Parcial: `metric-cell` solo para la celda con fondo; Flux no tiene lista de descripción | **Hueco real (E-9).** Candidato a crear con el marcado de la variante mayoritaria (`justify-between`), migración SCP. Requiere aprobación (CLAUDE.md §8) |
| **KPI** | 116 valores KPI manuales (`text-2xl/3xl font-bold`) en 40 ficheros frente a 205 `stat-card` | **Sí**: `stat-card`; `kpi-tile` si el KPI navega | No crear. Adoptar por dominio (RA: los manuales tienen tamaños propios) |
| **Modal de confirmación** | 80 `wire:confirm` + 17 modales manuales | **Sí**: `wire:confirm` y `x-agro.modal` | No crear. Corregir la accesibilidad de `x-agro.modal` (SCP) y migrar los manuales |
| **Campos comunes del cuaderno (E-3)** | 16 de 16 Create/Edit del cuaderno repiten los mismos 9 campos (`plot_id`, `plot_planting_id`, `crew_id`, `crew_member_id`, `machinery_id`, `activity_date`, `workType`, `weather_conditions`, `notes`) | No (es de dominio, no una primitiva visual) | Parcial de dominio (`x-notebook.common-fields` o `@include`), ya aprobado como candidato E-3. SCP si el marcado coincide |
| **Insignia de estado con color** | 10 usos rotos de `status-badge` (32 en la plataforma) + 116 `flux:badge` | **Sí**, con corrección: `status-badge` sobre `flux:badge` | No crear: añadir `color` y slot a `status-badge` (UI-7, RA) |
| **Caja de icono + título** | 82 cajas manuales en 33 ficheros | **Sí**: `card-item-header` (dos tamaños y dos radios) | Migrar cuando coincidan tamaño y radio (SCP); el resto, RA |
| **Botón-texto «Limpiar todo»** | 23 en 2 variantes | No exacto (`flux:link` es para enlaces; `flux:button ghost` cambia el aspecto) | Decisión de doc 07 §2 (variante «link» oficial) |
| **Chip de filtro / tarjeta / modal manual** | 17 chips · 23 tarjetas · 17 modales | **Sí**: `filter-chip` · `card` · `modal` | Migrar (chips SCP; tarjetas y modales RA) |
| **Tarjeta seleccionable radio/checkbox** | 49 inputs crudos con `sr-only peer` (`support/create-ticket.blade.php:13`, `fertilization-plans/create.blade.php:66`) | No (Flux no tiene radio-card en la versión instalada) | Observar; crear solo si aparece un tercer dominio (hoy son 2-3 vistas) |

## 5. Límites de esta auditoría

- Las props se leyeron de cada `resources/views/components/agro/*.blade.php`. Los usos se contaron por expresión regular con un parser de etiquetas multilínea; puede haber falsos positivos en comentarios Blade.
- «Ejemplo» indica una vista del viticultor que usa la pieza según su contrato, no una revisión visual de la pantalla.
- Las referencias de pantalla se eligieron por cumplir el patrón con piezas oficiales y sin hallazgos UI-n abiertos. No se han renderizado.
- Que Flux no tenga lista de descripción ni radio-card se comprobó en `vendor/livewire/flux/stubs/resources/views/flux/` (versión instalada); Flux Pro no está instalado.

**Metodología (patrones usados):** `@props\(\[…\]\)` y presencia de `$attributes` en cada componente; `<x-agro\.NAME(?=[\s>/])` para usos y ejemplos; `<flux:[a-z.\-]+` con `variant="…"`/`color="…"`; parser de atributos por etiqueta frente a `@props` (atributos descartados); `<div class="flex (items-center )?justify-between…"><span…text-zinc-[45]00`, pares `text-xs text-zinc-[45]00` seguidos de `font-(medium|semibold|bold) text-zinc-[789]00`, `<dt\b` (filas etiqueta/valor); `text-(2xl|3xl)…font-bold` (KPI manual); `<div class="(p-1.5|p-2|w-8 h-8|w-9 h-9|w-10 h-10)…rounded-(lg|xl|full)…bg-*-(50|100)` (caja de icono); `wire:model…="(plot_id|crew_id|machinery_id|…)"` en `digital-notebook/(create|edit)-*.blade.php` (campos comunes).
