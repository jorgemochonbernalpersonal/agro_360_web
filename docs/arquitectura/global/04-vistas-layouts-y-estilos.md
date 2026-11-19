# 04 · Vistas, layouts, estilos y componentes Blade (estado actual)

Estado: **solo análisis estático** de `resources/views` (644 ficheros Blade), `resources/css`, `resources/js` y `app/Helpers/Navigation`. No se renderizó nada en un navegador: contraste, comportamiento móvil real y accesibilidad efectiva no están verificados.
Marcas: **V** = verificado en código; **I** = inferido.

## 1. Layouts y navegación

| Layout | Usado por | Nota |
|---|---|---|
| `layouts/app.blade.php` (158 líneas) | Todos los roles autenticados | Es el único shell autenticado (V). `config/livewire.php:41` apunta a `components.layouts.app`, que es un `@include` de 4 líneas |
| `components/layouts/app.blade.php` | ~170 páginas Livewire sin atributo de layout | **En uso**: es el layout por defecto de Livewire (`config/livewire.php:41`) y hace `@include('layouts.app')`. Su comentario «Unused» es incorrecto (V; corregido tras la verificación D-9) |
| `components/app-layout.blade.php` | 3 componentes + 8 `<x-app-layout` | Shim heredado de 4 líneas, en uso |
| `layouts/guest.blade.php` (34) | 3 componentes de auth | |
| `layouts/tools.blade.php` (61) | 8 páginas públicas de herramientas | |
| Páginas con `<html>` propio | 55 ficheros (contenido, blog, legal, `welcome`, `faqs`, `map`, errores…) | Cada una repite cabecera, fuentes y GTM |

Incoherencias menores (V): `app` carga Instrument Sans 400/500/600 y guest/tools 400–700; el fondo es `bg-zinc-50` en app y `bg-agro-50` en guest.

**Menú.** Un único componente role-aware `components/sidebar.blade.php` (1 069 líneas) llama a `NavigationHelper::getMenu()` (`app/Helpers/NavigationHelper.php:27`), que despacha por rol: `ViticulturistMenu`, `WineryMenu`, `ProducerMenu`, `DOMenu` (supervisor) y `buildAdminMenu` (inline). Los «capítulos» por rol están escritos a mano en el Blade (`sidebar.blade.php:158`, `match($user->role)`); el productor tiene 7 ramas propias (pestaña Viñedo/Bodega). El admin no tiene capítulos (I).

| Rol | Ítems con ruta | Fichero de menú |
|---|---|---|
| Viticulturist | 80 | 342 líneas |
| Winery | 84 | 235 |
| Producer | 50 | 172 |
| Supervisor | 23 | 93 |
| Admin | 17 | inline |

**Barra superior** compartida (`top-bar.blade.php`, 109 líneas) con migas de pan de `BreadcrumbHelper` (684 líneas). **Móvil:** raíl de iconos de 64 px con flyout en escritorio y cajón aparte (`lg:hidden`, `sidebar.blade.php:739`). `resources/js/sidebar.js` hace `toggleSidebar()` sobre el primer `aside`; no he comprobado que coincida con el cajón Alpine (riesgo I).

**Cabeceras de página.** `x-agro.page-header` (17 líneas, 230 usos) frente al heredado `x-page-header` (148 líneas, colores hex por capítulo, 8 usos, 7 fuera de la app). Algunos dashboards (supervisor y bodega) escriben un `<h1>` a mano.

## 2. Pila de estilos (V)

- **Tailwind 4 «CSS-first»**: sin `tailwind.config.js` ni `postcss.config`. `resources/css/app.css` (248 líneas) contiene un bloque `@theme`, variante `dark` por clase, animaciones, el hero de la landing (~25 reglas `.hero-agro*`), skeleton, toast y scrollbar.
- **Vite 7**; JS mínimo (Alpine llega con Livewire). `resources/js/` solo tiene `app.js`, `bootstrap.js`, `csrf*.js`, `sidebar.js`, `toast.js` y utilidades.
- **Flux UI (`livewire/flux` ^2.9) es la base de formularios y botones**: 2 363 `flux:label`, 2 235 `flux:field`, 2 052 `flux:error`, 1 449 `flux:input`, 941 `flux:button`, 886 `flux:select`, 321 `flux:badge`, 191 `flux:callout`, 31 `flux:modal`. El acento de Flux se remapea al verde de marca (`--color-accent: var(--color-agro-500)`). Solo hay 152 `<input` crudos frente a 3 170 de Flux.
- **Tokens definidos hoy**: fuente Instrument Sans; escala `agro-50…900` (`#f0fdf4 #dcfce7 #bbf7d0 #86efac #6bcf7f #4a7c59 #3d6b4a #2d5016 #1a3a0e #0f2508`; los tonos 400 y 500 no siguen la curva verde de Tailwind); alias heredados `agro-green`, `-dark`, `-light`, `-bg`, `-bright`; `agro-action` y su hover; semánticos `agro-blue`, `agro-brown`, `agro-yellow` (+ `-light`); 3 sombras y 4 transiciones. **No hay tokens de espaciado, radio, escala tipográfica ni colores de estado** (éxito, aviso, peligro, información).
- **Modo oscuro desactivado en la práctica** (V/I): `data-flux-appearance="light"`, `color-scheme: light` y nada añade la clase `.dark` (comprobado: sin conmutadores en `resources/js`, layouts ni sidebar). Aun así hay **214 clases `dark:`** (169 en winery, sobre todo `alerts/dashboard` 59, `wines/show` 32, `wines/timeline` 21): estilos muertos.

## 3. Coherencia de color y tokens

Recuentos de clases en la capa de aplicación (511 ficheros: livewire, components, layouts):

| Medida | Valor |
|---|---|
| `agro-*` (escala + alias) | 1 520 |
| `green/emerald/lime` en paralelo | 586 (en su mayoría «éxito»: `text-green-600` 127, `text-green-700` 60, `bg-green-50` 52…) |
| Neutros `zinc` / `gray` | 6 890 / 133 |
| Paletas de estado | red 1 141, blue 794, amber 758, orange 269, violet 226, yellow 215, purple 214, indigo 169, teal 67 |
| Valores arbitrarios `[...]` | 507 (`-[#hex]` solo 5) |
| `style=` en línea | 270 (sidebar 39; 364 más en informes/emails, legítimos) |
| Hex en la app | 100 (sidebar 57, `page-header` 12) |

Por rol (`agro` / `green` / `style=`): viticulturist 666 / 279 / 103 · winery 301 / 80 / 64 · supervisor 119 / 54 / 30 · admin 77 / 0 / 6 · producer 63 / 56 / 9. Admin es el más disciplinado con el verde de marca; viticulturist concentra el uso paralelo de `green-*` (teledetección: `plot-analysis` 18, `plot-ndvi-card` 17, `tabs/compare` 15, calendario 13).

**La misma paleta de capítulos está duplicada** en `sidebar.blade.php:7-34` y `components/page-header.blade.php:12-30` (`#4ade80 #c2855a #60a5fa #22d3ee #fb923c`…). Hay **tres mapas semánticos de color independientes**: `stat-card` (9 colores, líneas 3-13), `card` (7, líneas 4-12) y `status-badge` (mapea a Flux).

## 4. Catálogo de componentes Blade compartidos (`x-agro.*`)

Usos medidos por `<x-agro.nombre` (corregidos de falsos positivos por prefijo).

| Componente | Usos | Ficheros | Reparto v/w/s/a/p |
|---|---|---|---|
| card | 568 | 242 | 201/166/52/49/53 |
| form-section | 562 | 173 | 291/217/0/0/13 |
| stat-card | 474 | 119 | 189/128/69/56/16 |
| action-button | 277 | 91 | 145/93/12/3/3 |
| page-header | 230 | 230 | 90/75/22/20/9 |
| empty-state | 218 | 172 | 80/74/37/9/10 |
| table-cell | 217 | 16 | casi solo winery (158) |
| form-actions / form-card | 165 / 161 | 165 / 160 | solo viticulturist y winery |
| pagination | 136 | 128 | |
| filter-chip / filter-select / filter-modal | 108 / 84 / 38 | | |
| status-badge | 77 | 46 | |
| data-table | 29 | 15 | winery 20 |
| modal | 7 | 7 | |

- **Sin uso:** `agro.upgrade-prompt` (0, verificado). `x-agro.table` tiene 1 uso (verificado) mientras su hermano `table-row` tiene 32.
- **Componentes de un solo rol:** `kpi-tile` (supervisor), `help-tip` (winery), `admin-quick-link` y `th` (admin).
- **`form-section`, `form-actions` y `form-card` no los usan ni supervisor ni admin** (consecuente: no tienen Create/Edit).

**Patrones aún escritos a mano:**

| Patrón | Hecho |
|---|---|
| Tablas | 30 ficheros de `livewire/` con `<table>` crudo (admin 7, viticulturist 7, winery 10, producer 6, shared 3). Solo 54 `overflow-x-auto` en total |
| Modales | **4 mecanismos**: `x-agro.modal` 7, `x-agro.filter-modal` 39, `flux:modal` 31 y 38 manuales con `fixed inset-0` (~25 ficheros) |
| Insignias | `flux:badge` 321, `status-badge` 77 y ~124 `<span class="rounded-full px-…">` manuales |
| Botones | Flux domina; 325 `<button` crudos (viticulturist 120, winery 47, shared 60), con 30 cadenas de clases distintas |
| Tarjetas | `x-agro.card` 568 frente a ~100 `div` manuales `bg-white rounded-xl border` |
| Confirmaciones | Consistente: `wire:confirm` 207 frente a 2 `confirm(` |
| Paginación | Consistente: `x-agro.pagination` 136 |
| Estados vacíos | Consistente: `empty-state` 218 |

## 5. Duplicación de pantallas entre roles

Baja entre roles (35 rutas coinciden), con pocas excepciones (similitud de shingles de 4 líneas):

| Pareja | Similitud |
|---|---|
| `producer/settings` ↔ `viticulturist/settings` (651 vs 613 líneas) | **0,90–0,95**: clon casi exacto |
| `producer/meteorology/index` ↔ `winery/meteorology/index` | 0,69–0,91 |
| onboarding-checklist (5 roles, 84–101 líneas) | 0,70–0,81 entre parejas |
| `producer/invoices/edit` ↔ `viticulturist/invoices/edit` (803 vs 642) | 0,42–0,64 |
| `producer/invoices/create` ↔ `viticulturist/invoices/create` | 0,35–0,54 |

Los cinco dashboards (236–432 líneas) solo comparten 0,05–0,17: están hechos a mano por rol y es razonable. **La mayor duplicación visual está entre Create y Edit de un mismo dominio**: 75 carpetas con ambos (19 709 líneas), y en 65 comparten ≥ 50 % (`phytosanitary-products` 0,96, `soil-analyses` 0,95, `fermentation-controls` 0,94, `residue-managements` 0,93, parcelas 0,83).

## 6. Accesibilidad y responsive (indicadores)

| Indicador | Valor |
|---|---|
| `aria-*` | 56 (winery: 0; viticulturist: 3) |
| `sr-only` | 22 (winery: 0) |
| `role=` | 24 |
| `focus:` / `focus-visible:` | 341 |
| Breakpoints `sm:` / `md:` / `lg:` / `xl:` | 339 / 1 045 / 532 / 86 |
| `overflow-x-auto` | 54 |
| `wire:loading` | 429 |

Fortalezas: el sidebar marca `aria-current="page"`, el hamburguesa tiene `aria-label`, Flux enlaza campo y etiqueta, hay tratamiento de `prefers-reduced-motion`. Carencias: los 38 modales manuales no muestran `aria-modal`/rol de diálogo (I, sin revisar uno a uno); `sm:` casi no se usa en viticulturist (50) ni en producer (7).

## 7. ¿Se sigue `docs/patron-vista-listado.md`?

Sobre 149 vistas `livewire/**/index.blade.php` (cota superior: no todas son listados):

- Mínimo obligatorio (cabecera + contenido + estado vacío): **130 de 149 (87 %)**. Los incumplimientos son sobre todo 8 páginas de admin sin estado vacío.
- **Patrón completo** (estadísticas + búsqueda + filtro + carga + paginación): **15 de 149 (~10 %)**: viticulturist 12, winery 2, shared 1, supervisor/admin/producer 0.
- Winery y admin divergen más: estadísticas en 14 de 47 y 0 de 16.

## 8. Qué no se pudo verificar

Apariencia renderizada y contraste reales, comportamiento móvil real, si `data-table` envuelve el desbordamiento, roles ARIA de cada modal manual, qué listados deben paginar y si el modo oscuro está inactivo en todas las páginas. Los recuentos por regex pueden confundir prefijos (`card` frente a `card-item-header`); se corrigieron los de la tabla de componentes pero no se revisaron a mano todos.
