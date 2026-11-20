# 03 · Auditoría UI/UX del viticultor

> Estado: auditoría de solo lectura (2026-11-19) · rama staging · HEAD 864d5dee · no se ha ejecutado código ni renderizado pantallas.

Fuentes de verdad (no se repiten aquí, se enlazan): [Design System](../global/07-design-system-propuesto.md) · [Vistas, layouts y estilos (plataforma)](../global/04-vistas-layouts-y-estilos.md) · [Patrón de listado](../../patron-vista-listado.md) · [Decisiones D-5, D-6, D-10](../global/09-decisiones-pendientes-y-limites.md) · [E-3 y E-9](../03-inventario-reutilizacion.md). El catálogo de componentes aprobados está en [09-componentes-reutilizables-objetivo.md](09-componentes-reutilizables-objetivo.md).

Marcas: **V** = verificado leyendo código · **H** = hipótesis (necesita renderizar o ejecutar). Propuestas: **SCP** = sin cambio perceptible · **RA** = requiere aprobación (cambia lo que ve el usuario). Todo lo del viticultor lo hereda el productor (reutiliza estas vistas con `roleRoute()`).

Convención de rutas: sin prefijo, relativas a `resources/views/livewire/viticulturist/`; `plots/`, `clients/` y `sigpac/` cuelgan de `resources/views/livewire/` (vistas compartidas); `components/` y `layouts/`, de `resources/views/`; `app/`, `routes/` y `resources/js/`, de la raíz.

## 0. Alcance medido

| Conjunto | Medida |
|---|---|
| Vistas `livewire/viticulturist/**` | 220 |
| Vistas compartidas que usa el viticultor (`plots/**`, `clients/**`, `sigpac/**`) | 18 |
| Rutas GET Livewire del viticultor (`viticulturist.*`, `plots.*`, `sigpac.*`, `remote-sensing.*`) | 202, servidas por 194 vistas de página |
| Listados (vistas que sirven rutas `.index`) | 59 vistas para 65 rutas (`digital-notebook/activity-index` sirve las 7 del cuaderno) |
| Páginas de formulario (Create/Edit) | 104 |
| Entradas del menú (`ViticulturistMenu.php`) | 79 (76 rutas únicas) |

## 1. Resumen

El viticultor ya usa el sistema existente de forma mayoritaria: 190 de 194 páginas abren con `x-agro.page-header` o `x-agro.form-card`, 95 de 104 formularios siguen `form-card → form-section → form-actions`, 1 142 `flux:error` frente a 55 `@error`, y todas las acciones `delete`/`destroy` llevan `wire:confirm`. Los problemas más graves **no son de estilo sino de contrato**: los componentes `x-agro.*` no imprimen `$attributes` ni declaran ciertas props, y las vistas les pasan atributos que se descartan sin aviso (subtítulos, botones Volver/Cancelar, textos de botón, colores de estado). Le siguen la accesibilidad (modales sin rol de diálogo, 43 botones solo-icono sin nombre), las notificaciones que se pierden (`notify` sin oyente) y la deuda visual concentrada en Teledetección (emoji, SVG, hex, `green-*`).

## 2. Hallazgos

### 2.1 Navegación, layout y cabeceras

| ID | Sev. | Hallazgo y medida | Ejemplos | Propuesta |
|---|---|---|---|---|
| UI-1 | Alta (V/H) | **Dos `toggleSidebar` en conflicto.** `resources/js/sidebar.js:7` define `window.toggleSidebar` (alterna `-translate-x-full` en el primer `<aside>`, que es el raíl de escritorio `hidden lg:flex`). Se carga como módulo diferido y sobrescribe la función inline que sí abre el cajón móvil despachando `mobile-nav-toggle`. H: en la primera carga la hamburguesa no abre el menú; tras `wire:navigate` el script inline se reejecuta y vuelve a funcionar | `components/sidebar.blade.php:327`, `:1066`; `components/top-bar.blade.php:25` | Una sola función (la que despacha el evento). Corrección funcional; verificar en móvil |
| UI-2 | Media (V) | **Candado del menú incoherente con el gate real.** 0 entradas rotas (las 76 rutas existen), pero 3 entradas sin `locked` llevan a rutas con `require.ability:financial_stats` (redirigen a suscripción en plan gratuito): Notificaciones, VeriFactu (`wip`) y el paso de onboarding «Añade productos fitosan.». Además `locked` usa `hasActiveAccess()` y la ruta `hasPlanAbility()` (`app/Models/Traits/HasBetaAccess.php:95,234`): pueden divergir (H) | `app/Helpers/Navigation/ViticulturistMenu.php:23,120,326`; `routes/viticulturist.php:128,390` | Derivar `locked` de la misma ability que la ruta. RA (cambia candados visibles) |
| UI-3 | Baja (V) | **Rutas sin entrada.** `viticulturist.winery-requests.index` es una pantalla completa sin enlace en menú ni en vistas (huérfana). `invoices.index`, `invoices.harvest.index` y `warehouse.stock.analytics` solo se alcanzan desde botones internos (legítimo) | `winery-requests/index.blade.php`; `invoices/index.blade.php:51`; `warehouse/index.blade.php:59` | Decisión funcional: enlazar o retirar `winery-requests` |
| UI-4 | Media (V) | **Migas vacías en el 54 % de las páginas.** `BreadcrumbHelper` (684 líneas) no tiene caso por defecto: 109 de 202 rutas de página no generan ninguna miga (todo el bloque medioambiental, normativa, PAC, `harvests.*`, `pest-management.*`…). Guarda además 77 SVG en la clave `icon` que la barra superior nunca pinta | `app/Helpers/BreadcrumbHelper.php:682` (retorno sin fallback); `components/top-bar.blade.php:31-42` | Borrar los `icon` muertos: SCP. Fallback desde el menú: RA (aparecen migas) |
| UI-5 | Alta (V) | **`x-agro.page-header` descarta atributos.** Solo acepta `title`, `description` y el slot `actions`, y no imprime `$attributes`. Se le pasan `icon` (36 usos, nunca visibles), `subtitle` (4: el texto descriptivo **no se muestra**), `back`/`back-url` (2: las páginas de detalle quedan **sin botón Volver**) e `icon-color` (2) | subtítulo perdido: `campaign-sign/index.blade.php:4`, `commercial-authorizations/index.blade.php:4`, `cue-exports/index.blade.php:4`, `exploitations/index.blade.php:4`; sin Volver: `harvests/show.blade.php:6`, `pac/declarations/show.blade.php:6` | Quitar `icon`/`icon-color`: SCP. `subtitle`→`description` y botón Volver en `actions`: RA |
| UI-6 | Baja (V) | **Cabeceras manuales.** 4 de 194 páginas: 3 `<h1>` a mano y 1 `x-page-header` heredado (con SVG y hex propios). `under-construction.blade.php:19` tiene un cuarto `<h1>` | `pest-management/show.blade.php:16`, `quick-entry.blade.php:9`, `remote-sensing/plot-analysis.blade.php:6`, `dashboard.blade.php:36` | Migrar a `x-agro.page-header`: RA (cambia tamaño y color del título) |

### 2.2 Contratos de componentes rotos por atributos mal escritos

| ID | Sev. | Hallazgo y medida | Ejemplos | Propuesta |
|---|---|---|---|---|
| UI-7 | Alta (V) | **`x-agro.status-badge` ignora `color` y el slot.** Sin `type`, siempre pinta el punto verde «activo»; sin `label`, escribe «Activa». En el viticultor: 10 usos en 8 vistas pasan `color` (el estado se ve como activo aunque sea vencido o rechazado); 2 de ellos pasan además el texto como slot (se ve «Activa» en lugar del estado). 32 casos en toda la plataforma | `agri-insurance/index.blade.php:78`, `pac/declarations/index.blade.php:42`, `pac/dashboard.blade.php:74`; slot: `harvest-declarations/index.blade.php:120`, `container-returns/index.blade.php:128` | Admitir `color` y slot sobre `flux:badge` (doc 07: un solo mapa de color). RA |
| UI-8 | Alta (V) | **`submit-:label` no es un atributo válido** (la `:` va al principio): el botón dice «Guardar» en vez del texto previsto. 9 formularios del viticultor y 2 de clientes | `billing/harvest-sale/create.blade.php:214`, `machinery/edit.blade.php:278`, `marketed-harvests/create.blade.php:108`, `supplies/create.blade.php:94`, `clients/create.blade.php:225` | `:submit-label`. RA (cambia el texto visible al previsto) |
| UI-9 | Media (V) | **`form-actions :back-url`** (la prop es `cancel-url`): 4 formularios **sin botón Cancelar**. `submit-method` (2) también se descarta | `inventory/create-stock.blade.php:105`, `inventory/edit-stock.blade.php:98`, `digital-notebook/estimated-yields/create.blade.php:231`, `digital-notebook/estimated-yields/edit.blade.php:252` | `:cancel-url`. RA |
| UI-10 | Baja (V) | **`data-table empty-:message`**: el mensaje vacío propio no se muestra (sale «No hay registros»). El propio `docs/patron-vista-listado.md:153` documenta `empty-:message` como válido | `inventory/movements.blade.php:59`, `personal/show.blade.php:141`, `sigpac/uses-index.blade.php:30` | `:empty-message` y corregir la nota del patrón. RA |
| UI-11 | Baja (V) | **`form-section` descarta `color` (59) y `class` (4)**: no aplica ningún color | `digital-notebook/create-harvest.blade.php:81`, `phytosanitary-products/create.blade.php:160` | Quitar los atributos: SCP |

### 2.3 Botones, tablas, formularios, filtros y selectores

| ID | Sev. | Hallazgo y medida | Ejemplos | Propuesta |
|---|---|---|---|---|
| UI-12 | Media (V) | **Botones.** `flux:button` 305 (97 ficheros), `x-agro.action-button` 145, `<button>` crudo 120 en 63 ficheros con **72 cadenas de clases distintas** (118 sin estilo `focus:`), 24 `<a>` con aspecto de botón. El botón-texto «Limpiar todo» se repite 23 veces en 2 variantes. Hay duplicados exactos de `action-button` escritos a mano. Comparativa: bodega 47 `<button>` crudos | duplicados: `machinery/index.blade.php:177`, `warehouse/index.blade.php:459`; texto: `campaign/index.blade.php:77`, `containers/index.blade.php:51`; enlaces: `dashboard.blade.php:25,72,156` | Duplicados exactos → `action-button`: SCP. Variante oficial «link»: RA (doc 07 §2) |
| UI-13 | Baja (V/H) | **Tablas.** 7 `<table>` crudas (+1 en clientes) y 4 `data-table`. 7 de 8 con `overflow-x-auto`; `invoices/show` sin él (H: desborde en móvil). **0 `<th scope>`** (incluido `components/agro/data-table.blade.php:13`) | `campaign-comparison/index`, `cue-exports/index`, `grape-traceability/index`, `invoices/show.blade.php:59` | `scope="col"` en `data-table`: SCP. Envolver `invoices/show`: SCP en escritorio |
| UI-14 | Baja (V) | **Formularios.** 95/104 con `form-card` (91 %). Sin él: `campaign` create/edit, `invoices` create/edit, `official-reports/create`, `viticulturists` create/edit, `sigpac` create/edit. `@error` manual: 55 usos con 11 marcados distintos frente a 1 142 `flux:error`. 73 `<input>` crudos (49 radio/checkbox como tarjetas seleccionables, 13 de texto/fecha/email/contraseña sin Flux) | `harvests/show.blade.php:269`; `official-reports/create.blade.php:151` | `@error`→`flux:error`: RA leve (cambia tamaño/tono del error) |
| UI-15 | Baja (V) | **Filtros.** Coherentes: `filter-modal` 24, `filter-chip` 57, `filter-button` 21, `search-input` 24. Pero 17 chips escritos a mano con las clases exactas de `filter-chip`, y el patrón documenta `x-agro.modal name="…-filters"` mientras la práctica (28) es `x-agro.filter-modal` | `biodiversity-records/index.blade.php:104-126`, `personal/unified-index.blade.php:74` | Chips manuales → componente: SCP. Actualizar el patrón al uso real (doc) |
| UI-16 | Baja (V) | **Selectores.** `flux:select` 430 frente a 4 `<select>` crudos; ningún selector con búsqueda (`variant="listbox"`/`searchable`: 0) | `digital-notebook.blade.php:13`, `personal/workers/index.blade.php:65` | Migrar los 4: RA leve |

### 2.4 Modales, notificaciones, alertas y estados

| ID | Sev. | Hallazgo y medida | Ejemplos | Propuesta |
|---|---|---|---|---|
| UI-17 | Alta (V) | **Cinco mecanismos de modal**: `x-agro.filter-modal` 28, `x-agro.modal` 4, `flux:modal` 3, 17 modales manuales `fixed inset-0` en 14 ficheros (Livewire con `@if`, Alpine y uno en JS puro con `onclick`+`classList`) y 2 overlays de carga. **Solo 1 tiene `role="dialog"`/`aria-modal`**. `x-agro.modal` no declara rol, título accesible ni trampa de foco | manuales: `invoices/edit.blade.php:547,600,632`, `invoices/index.blade.php:335,388`, `official-reports/partials/*` (5), `containers/create.blade.php:161` (JS puro), `calendar.blade.php:283`, `plots/edit.blade.php:282`; `flux:modal`: `campaign-documents/index.blade.php:136`; único accesible: `onboarding-welcome.blade.php:8` | Añadir `role="dialog" aria-modal="true"` y foco al componente: SCP. Migrar manuales a `x-agro.modal`: RA por dominio |
| UI-18 | Media (H) | **`bg-opacity-*` no existe en Tailwind 4** (instalado 4.1.18): 9 ficheros con fondos de modal pensados translúcidos que se pintarían opacos | `official-reports/partials/_preview-modal.blade.php:5`, `support/index.blade.php:115`, `containers/create.blade.php:161`, `onboarding-welcome.blade.php:19` | `bg-zinc-500/75`: RA (restaura el diseño previsto, cambia lo de hoy) |
| UI-19 | Alta (V) | **Notificaciones que se pierden.** `dispatch('notify', …)` aparece 32 veces en 12 ficheros de Teledetección (11 componentes y 1 trait), más 2 en Meteorología (`app/Livewire/Winery/Meteorology/Index.php:100`, que también sirve `viticulturist.meteorology.index`, y la copia del productor), y **no hay ningún oyente** en `resources/` ni en Flux. El sistema real es el evento `toast` (`resources/js/toast.js:19`, trait `WithToastNotifications`, 367 llamadas en el ámbito) | `app/Livewire/Viticulturist/RemoteSensing/Dashboard.php:271-308`, `.../RemoteSensing/PlotNdviCard.php`, `.../RemoteSensing/AdvancedAnalysisCard.php:59` | Usar `toastSuccess/toastError`. RA (aparecen mensajes que hoy no se ven) |
| UI-20 | Media (H) | **Mensaje duplicado.** El trait dispara el `toast` y además flashea la sesión (`app/Livewire/Concerns/WithToastNotifications.php:12-13`); el layout vuelve a convertir el flash en toast en la siguiente carga completa (`layouts/app.blade.php:145-152`) y 6 vistas lo pintan también como callout. El contenedor de toasts no tiene `role="status"`/`aria-live` y su botón cerrar no tiene etiqueta | `calendar.blade.php:3-10`, `campaign/create.blade.php:3`, `machinery/show.blade.php:3`; `components/agro/toast.blade.php:2,53` | `aria-live` y etiqueta: SCP. Unificar flash/toast: RA |
| UI-21 | Baja (V) | **Callout con variante inexistente.** `flux:callout variant="info"` (45 en el ámbito, 73 en total) no existe en Flux: cae en el estilo neutro blanco, no en azul | `advisory-memberships/index.blade.php:16`, `cue-exports/index.blade.php:14`; `vendor/livewire/flux/stubs/resources/views/flux/callout/index.blade.php:21-27` | Decidir: `color="blue"` (RA) o quitar el atributo (SCP) |
| UI-22 | Media (V) | **Estados de carga y vacío.** 23 de 59 listados sin ningún feedback de carga. 5 listados sin las piezas oficiales de contenido/vacío (3 resuelven el vacío con texto propio, 2 con tarjetas manuales). Los 94 formularios con `form-actions` sí tienen estado de carga | sin carga: `advisory-memberships/index`, `energy-usages/index`, `residue-analyses/index`, `subcontracting/index`; vacío propio: `winery-access/index.blade.php:77`, `notifications/index.blade.php:52` | `x-agro.loading-grid`: RA leve (solo visible al cargar) |

### 2.5 Confirmación de operaciones destructivas

Medida (V): 121 `wire:click` con verbo destructivo en el ámbito. Tras descartar 30 falsos positivos (cerrar o cancelar modales), quedan **91**: 66 con `wire:confirm` y **25 sin confirmación**. Todas las llamadas `delete`/`destroy` tienen `wire:confirm`.

| Tipo | N | Persiste en BD | Casos (`ruta:línea`) |
|---|---|---|---|
| `archive()` | 1 | Sí | `containers/index.blade.php:129` |
| `toggleActive()` (activar/desactivar) | 13 en 9 vistas | Sí (reversible) | `campaign/index.blade.php:149`, `digital-notebook/containers/index.blade.php:153,159`, `digital-notebook/estimated-yields/index.blade.php:146`, `machinery/index.blade.php:177`, `phytosanitary-products/index.blade.php:114`, `warehouse/index.blade.php:459`, `plots/index.blade.php:344,346`, `plots/plantings/index.blade.php:347,349`, `clients/index.blade.php:228,230` |
| `removeLine/removeItem/removeAddress/removeSigpacCode` | 11 | No (formulario sin guardar) | `billing/harvest-sale/create.blade.php:172`, `billing/harvest-sale/edit.blade.php:195`, `fertilization-plans/create.blade.php:171`, `fertilization-plans/edit.blade.php:181`, `harvest-declarations/create.blade.php:77`, `harvest-declarations/edit.blade.php:106`, `invoices/create.blade.php:209`, `invoices/edit.blade.php:285`, `clients/create.blade.php:131`, `clients/edit.blade.php:128`, `sigpac/create.blade.php:180` |

Incoherencia: `advisory-memberships/index.blade.php:135-137` sí pide confirmación para «Desactivar». Propuesta (UI-23, Media): `wire:confirm` en `archive` y en la rama «desactivar» de `toggleActive`. RA (aparece un diálogo). Las 11 de formulario no lo necesitan.

### 2.6 Responsive, accesibilidad, iconos y color

| ID | Sev. | Hallazgo y medida | Ejemplos | Propuesta |
|---|---|---|---|---|
| UI-24 | Media (H) | **Responsive.** `sm:` 50 usos frente a `md:` 497; 23 rejillas de ≥3 columnas sin breakpoint; `x-agro.stats-section columns=4/5` aplica `grid-cols-4/5` también en móvil (`components/agro/stats-section.blade.php:4-10`) | `billing/harvest-sale/create.blade.php:126` (`grid-cols-12`), `containers/show.blade.php:41`, `fertilization-plans/index.blade.php:161`; `phytosanitary-alerts/index.blade.php:17`, `planned-works/index.blade.php:17`, `soil-analyses/index.blade.php:11` | Breakpoint en `stats-section` (`grid-cols-2 lg:grid-cols-N`): RA solo en móvil |
| UI-25 | Alta (V) | **Botones solo-icono sin nombre accesible: 43** (14 `flux:button` + 29 `<button>`). `action-button` (166) depende de `title` (4 sin él); `filter-chip`, `pagination`, el cierre de `filter-modal` y el de `toast` no tienen etiqueta. En el viticultor hay 3 `aria-*` y 11 `sr-only` (todos de radios ocultos) | `plots/index.blade.php:421`, `personal/unified-index.blade.php:77`, `sigpac/codes-index.blade.php:59`, `quick-entry.blade.php:6`; `agri-insurance/index.blade.php:128` | `aria-label` (desde `title`) en los componentes y en los 43: SCP |
| UI-26 | Media (H) | **Expresiones PHP en atributos Alpine.** `:title="__('…')"`/`:placeholder="__('…')"` en 14 etiquetas HTML crudas: Blade no las evalúa y Alpine intenta ejecutar `__` como JS (no existe): atributo vacío y error de consola | `official-reports/index.blade.php:142`, `harvests/index.blade.php:266`, `biodiversity-records/index.blade.php:78` | `title="{{ __('…') }}"`: RA leve (aparece tooltip/placeholder) |
| UI-27 | Baja (V) | **Iconografía mixta.** `flux:icon` 411; `<svg>` inline 76 en 22 ficheros (en el resto de roles: 0); **emoji como icono 188 en 36 ficheros** (⚠ 19, 📅 14, ✓ 13, 💧 12, 🛰 11) | `remote-sensing/plot-analysis.blade.php:6`, `pest-management/show.blade.php:22`, `remote-sensing/plot-ndvi-card.blade.php:4`, `dashboard.blade.php:37` | `flux:icon`: RA (cambia el aspecto) |
| UI-28 | Media (V) | **Color.** `agro-*` 666; `green-*` 210 en 65 ficheros (sobre todo «éxito»: `text-green-600` 64) + emerald/lime 69; paletas de estado sueltas: red 430, blue 352, amber 303, yellow 123, orange 112, purple 93. Hex 13 en 5 ficheros y 8 `style=` de color, todo en Teledetección. `gray-*` 1 | `remote-sensing/plot-analysis.blade.php:131`, `remote-sensing/plot-ndvi-card.blade.php:51`, `remote-sensing/plot-image-history.blade.php:25`; `remote-sensing/executive-dashboard.blade.php:96` | Tokens de estado del doc 07 §1.1 (equivalentes primero, D-10) |
| UI-29 | Baja (V) | **`dark:` sin efecto**: 19 clases en 2 vistas, más los componentes `x-agro.table`/`th` y `plots/edit.blade.php:283`. El modo oscuro está desactivado (`resources/css/app.css:3-4`, `data-flux-appearance="light"`) | `winery-messages/index.blade.php:27`, `invoices/grape-purchase/index.blade.php:68` | Borrar: SCP (pendiente de D-5) |
| UI-30 | Baja (H) | **Peso tipográfico no cargado.** El layout carga Instrument Sans 400/500/600 (`layouts/app.blade.php:56`) y el viticultor usa `font-bold` 451 veces en 107 ficheros: negrita sintetizada por el navegador | — | Cargar 700 (doc 07 §1.2): RA leve |
| UI-31 | Baja (V) | **CSS y dependencias.** Paleta de capítulos en hex duplicada (`components/sidebar.blade.php:7-55` y `components/page-header.blade.php:11+`); bloque `<style>` de 83 líneas en `components/sidebar.blade.php:978-1061`; Chart.js desde CDN **sin versión fijada** (`inventory/analytics.blade.php:127`) | — | Fijar versión: SCP. Paleta en un solo sitio (doc 07 §4): SCP |

## 3. Cumplimiento del patrón de listado

Fuente: [`patron-vista-listado.md`](../../patron-vista-listado.md). Mínimo = cabecera + contenido + vacío (+ paginación si pagina); completo = mínimo + métricas + búsqueda + filtro + carga.

| Medida (59 vistas de listado) | Valor |
|---|---|
| Mínimo con piezas oficiales | **54 (92 %)** |
| Completo | **17 (29 %)** (+ `activity-index`, completo salvo métricas, sirve 7 rutas) |
| Con métricas / pestañas / búsqueda / filtros / chips / carga | 37 / 21 / 30 / 31 / 23 / 36 |
| Sin búsqueda ni filtro | 24 |

- **No cumplen el mínimo con piezas oficiales (5):** `campaign-sign/index`, `pac/eco-schemes/index`, `winery-access/index` (vacío con texto propio); `notifications/index`, `winery-messages/index` (contenido en tarjetas manuales, sí usan `empty-state`).
- **Completos (17):** `plots`, `plots/plantings`, `clients`, `campaign`, `certifications`, `container-returns`, `fertilization-plans`, `harvest-byproducts`, `harvest-declarations`, `harvests`, `invoices`, `machinery`, `pac/surfaces`, `phytosanitary-alerts`, `planned-works`, `soil-analyses`, `support`.
- **Sin feedback de carga (23):** `advisory-memberships`, `announcements`, `campaign-sign`, `cue-exports`, `denomination`, `energy-usages`, `exploitations`, `field-applicators`, `field-equipment`, `invoices/grape-purchase`, `invoices/harvest`, `marketed-harvests`, `notifications`, `pac/eco-schemes`, `phenology`, `plot-costs`, `plot-environments`, `residue-analyses`, `residue-managements`, `subcontracting`, `winery-access`, `winery-messages` y `meteorology` (vista de bodega reutilizada).
- Desviaciones del documento del patrón frente al uso real: el modal de filtros es `x-agro.filter-modal` (no `x-agro.modal`), y la prop de vacío de `data-table` es `empty-message` (no `empty-:message`). Hay que corregir el documento, no las vistas.

## 4. Plan de consolidación visual (lotes pequeños)

Reglas: un lote por PR; primero los SCP; captura antes/después por tipo de pantalla (doc 07 §6.4); cada lote afecta también al productor. Ningún lote RA empieza sin aprobación.

| Lote | Alcance | Tipo | Hallazgos |
|---|---|---|---|
| L0 · Componentes | `action-button` (`aria-label` desde `title`), `modal` (`role="dialog"`, `aria-modal`, foco), `filter-chip`, `pagination`, `filter-modal`, `toast` (`aria-live`, etiqueta), `data-table` (`scope`), `search-input` (`aria-label`) | SCP | UI-17, 20, 25, 13 |
| L1 · Limpieza muerta | Quitar `icon`/`icon-color` de `page-header`, `color`/`class` de `form-section`, `dark:` (si D-5), `icon` de `BreadcrumbHelper`; fijar la versión de Chart.js | SCP | UI-5, 11, 29, 4, 31 |
| L2 · Duplicados exactos | Chips manuales → `filter-chip`; botones de alternar → `action-button` (machinery, warehouse) | SCP | UI-15, 12 |
| L3 · Contratos rotos | `submit-:label`, `back-url`, `empty-:message`, `subtitle`, Volver en 2 detalles, `status-badge` con `color`/slot, `:title="__()"` en HTML crudo | RA | UI-5, 7, 8, 9, 10, 26 |
| L4 · Navegación | `toggleSidebar` único; candado = ability de la ruta; migas por defecto | RA (UI-1 es corrección) | UI-1, 2, 4 |
| L5 · Feedback | `notify`→`toast`; flash sin duplicar; `wire:confirm` en archivar/desactivar | RA | UI-19, 20, 23 |
| D-Cuaderno | 16 Create/Edit + `activity-index`: campos comunes (E-3), quitar `color` de `form-section` | SCP→RA | UI-11 |
| D-Medioambiente/Normativa | 23 listados sin carga, `subtitle` perdidos, `callout info` | RA leve | UI-5, 21, 22 |
| D-Facturación | 5 modales manuales de `invoices` → `x-agro.modal`; `submit-:label` de `billing` | RA | UI-8, 17 |
| D-Informes oficiales | 6 modales manuales + `bg-opacity` | RA | UI-17, 18 |
| D-PAC | `status-badge` (6 usos), `back-url` | RA | UI-5, 7 |
| D-Teledetección | Emoji, SVG, hex, `green-*`, `notify`, `<h1>` | RA (el lote de mayor cambio visual) | UI-6, 19, 27, 28 |
| L6 · Transversal | `stats-section` responsive, peso 700 de la fuente, tokens de estado (tras D-10/D-6) | RA | UI-24, 28, 30 |
| Al tocar cada pantalla | Ruta huérfana, `@error`→`flux:error`, selects crudos, flash duplicado | RA leve | UI-3, 14, 16, 20 |

## 5. Límites de esta auditoría

- Análisis estático: no se renderizó ninguna pantalla ni se ejecutaron tests. Contraste, desbordes en móvil, fondos con `bg-opacity`, la hamburguesa y el error de Alpine son **H** hasta verlos en un navegador.
- Los recuentos por expresión regular pueden incluir comentarios Blade o texto (los emoji, por ejemplo, pueden estar en cadenas traducibles).
- El análisis de atributos descartados se basa en las `@props` y en si cada componente imprime `$attributes`. Blade convierte `kebab-case` en `camelCase` (`back-url` es válido en `form-card`); `submit-:label` y `empty-:message` no lo son.
- Las páginas se emparejaron con sus rutas a partir de `php artisan route:list --json` (solo lectura) y del `view()`/`resolveViewName()` de cada clase. Las 7 rutas del cuaderno que heredan de `AbstractActivityIndex` se resolvieron a mano.
- Las destructivas se clasificaron por el nombre del método. Un método inocuo con nombre neutro que borre datos no aparecería.

**Metodología (patrones usados):** `<x-agro\.NAME(?=[\s>/])` por componente con un parser de etiquetas multilínea que respeta comillas (atributos frente a `@props`); `<flux:[a-z.\-]+`; `<button\b`, `<table\b`, `<th\b[^>]*scope=`, `overflow-x-auto`; `fixed inset-0`, `role="dialog"`, `aria-modal`, `aria-label=`, `sr-only`; `wire:click="…(delete|destroy|remove|archive|revoke|reject|deactivate|toggleActive|cancel|close|reset…)` sin `wire:confirm` en la misma etiqueta; `dispatch\('notify'` frente a `Livewire.on\('toast'`; `(bg|text|border|…)-(green|emerald|lime|gray|zinc|agro|red|blue|amber…)-\d`, `#[0-9a-f]{6}`, `style="[^"]*(color|background)`, `(?<![\w-])dark:`, emoji por rangos Unicode U+1F300–U+1FAFF y U+2600–U+27BF, `<svg\b`; `(sm|md|lg|xl):grid-cols-`; `(bg|text|…)-opacity-\d+`; rutas del menú (`'route' => …` con `{$prefix}`→`viticulturist`) cruzadas con `route:list` y su middleware; patrones `roleRouteIs('…')` de `BreadcrumbHelper` cruzados con `fnmatch` sobre las rutas de página.
