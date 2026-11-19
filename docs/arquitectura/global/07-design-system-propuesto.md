# 07 · Propuesta de Design System común

Estado: **aprobado como dirección (D-10)**; la primera etapa **conserva exactamente el aspecto visual actual** (tokens equivalentes, sin rediseño). Origen: **propuesta** (CLAUDE.md §7: «no crear un Design System paralelo sin auditar el actual»). Esta es la auditoría; al aprobarse, este documento pasa a ser la fuente de verdad del Design System y `docs/patron-vista-listado.md` queda como su capítulo de listados (no se duplica, §13).

## 0. Punto de partida: ya existe un Design System implícito

Hay que **formalizarlo, no inventarlo**:

| Pieza | Estado real |
|---|---|
| Base de controles | **Flux UI** (3 170 controles de formulario frente a 152 crudos), con el acento ya remapeado al verde de marca |
| Color de marca | Escala `agro-50…900` en `@theme` (`resources/css/app.css`), 1 520 usos |
| Primitivas | 43 componentes `x-agro.*`; los núcleos (`card`, `page-header`, `empty-state`, `pagination`, `form-*`) con adopción alta y reparto por todos los roles |
| Patrón de pantalla | `docs/patron-vista-listado.md`: se cumple el mínimo en el 87 %, el completo en ~10 % |
| Shell | Un solo layout autenticado y un solo sidebar role-aware |

Falta: **tokens semánticos**, **una respuesta única** para modal, tabla e insignia, y **documentar** qué es oficial.

## 1. Tokens

Se mantiene el mecanismo actual (`@theme` de Tailwind 4 en `app.css`); no se añade `tailwind.config.js`.

### 1.1 Color

| Familia | Propuesta | Hoy |
|---|---|---|
| Marca | `agro-50…900` (se conserva). Se deja de usar `green-*` para marca | `green-*` en paralelo, 586 usos |
| Neutros | `zinc-*` como único neutro (`gray-*` desaparece) | zinc 6 890, gray 133 |
| Estado | **Nuevos tokens semánticos**: `--color-success`, `--color-warning`, `--color-danger`, `--color-info` (+ variantes `-subtle` y `-strong`), mapeados a verde, ámbar, rojo y azul | 3 961 usos de otras paletas sueltas |
| Dominio | Colores de capítulo/menú en **un solo sitio** (hoy duplicados en `sidebar` y `page-header`) | Dos copias con hex |
| Alias heredados | `agro-green`, `-dark`, `-light`, `-bg`, `-bright` se migran a la escala y se retiran | 1 764 usos de `var(--color-agro-green…)` en landing |

Reglas: sin `-[#hex]` en vistas de la app (hoy solo 5); sin `style=` para color (excepto PDFs y emails, donde es obligatorio); los tonos de la escala `agro-400/500` (`#6bcf7f`, `#4a7c59`) no siguen la curva de Tailwind: **decisión de diseño** si se normalizan (cambia el aspecto, doc 09 D-6).

### 1.2 Resto de tokens

| Token | Propuesta |
|---|---|
| Tipografía | Instrument Sans (ya). Un solo conjunto de pesos (400/500/600/700) en todos los layouts |
| Escala de texto | Tres niveles para la app: título de página, sección, cuerpo. Hoy existe `x-agro.page-header`; los `<h1>` manuales de dashboards se sustituyen |
| Radio y espaciado | Un radio de tarjeta y uno de control; la rejilla de espaciado la fija Tailwind (se documenta, no se redefine) |
| Sombras / transiciones | Se conservan las existentes (3 y 4) |
| Modo oscuro | **Decisión**: o se activa de verdad o se eliminan las 214 clases `dark:` y la variante (doc 09 D-5) |

## 2. Componentes oficiales

Un único componente oficial por necesidad. «Sustituye a» marca lo que se migra por oleadas, no en un commit global.

| Necesidad | Oficial | Sustituye a | Observaciones |
|---|---|---|---|
| Layout autenticado | `layouts/app` | `components/app-layout` (shim heredado). `components/layouts/app` se conserva: es el layout por defecto de Livewire | Alinear fuentes y fondo con guest/tools |
| Cabecera de página | `x-agro.page-header` | `x-page-header` heredado (8 usos), `<h1>` manuales | |
| Tarjeta | `x-agro.card` | ~100 `div` manuales | Un solo mapa de color (ver abajo) |
| KPI | `x-agro.stat-card` (+ `kpi-tile` del supervisor como variante si se justifica) | | Compartir mapa de color con `card` |
| Formulario | `x-agro.form-card` / `form-section` / `form-actions` + Flux | | Ya es estándar en viticultor y bodega |
| Tabla | `x-agro.data-table` (+ `table-row`/`table-cell`) | 30 `<table>` crudas; `x-agro.table` (1 uso) | Debe incluir desbordamiento horizontal (hoy 54 `overflow-x-auto`) |
| Insignia de estado | `x-agro.status-badge` | ~124 `<span>` manuales | Alimentado por los tokens de estado |
| Botón | `flux:button` para acciones; `x-agro.action-button` para acciones de fila (13 variantes) | 325 `<button>` crudos | Las acciones de texto pequeño necesitan variante `link` oficial |
| Modal | **Un solo envoltorio**: `x-agro.modal` sobre `flux:modal` | 4 mecanismos actuales | Con rol de diálogo y foco gestionados (G-31) |
| Filtros | `filter-modal`, `filter-bar`, `filter-chip`, `filter-select` | | Ya consistente |
| Estado vacío | `x-agro.empty-state` | | Ya consistente |
| Paginación | `x-agro.pagination` | | Ya consistente |
| Confirmación | `wire:confirm` | | Ya consistente |

**Los tres mapas de color** (`stat-card`, `card`, `status-badge`) se reducen a **uno**, que lee los tokens semánticos. Es el cambio de mayor retorno visual con menor riesgo.

## 3. Patrones de pantalla

Por tipo, no por rol. Se amplía `docs/patron-vista-listado.md` con las otras tres familias que ya existen:

| Patrón | Estructura | Estado hoy |
|---|---|---|
| Listado | cabecera → estadísticas (si procede) → pestañas → búsqueda/filtros/chips → contenido (tarjeta o tabla) → estado vacío → paginación | Mínimo 87 %, completo 10 %. Winery y admin divergen más |
| Formulario | `form-card` → `form-section`(es) → `form-actions` | Ya estándar |
| Detalle | cabecera → pestañas → tarjetas | Sin documentar |
| Panel | Cabecera + KPIs + bloques | Cada rol tiene el suyo (legítimo); se documenta el esqueleto común |

**Regla de cumplimiento:** el patrón completo es objetivo para listados nuevos o tocados; el mínimo (cabecera + contenido + estado vacío) es obligatorio. No se rediseñan pantallas fuera del alcance (CLAUDE.md §7).

## 4. Navegación

- Se mantiene **un único sidebar role-aware** y el menú por rol (`NavigationHelper`).
- Mover los «capítulos» por rol, hoy hardcodeados en `sidebar.blade.php:158`, al menú de cada rol (los datos junto al rol), para que el Blade no conozca a los roles. Sin efecto visual.
- Revisar el cajón móvil frente a `sidebar.js` (riesgo I).

## 5. Accesibilidad mínima obligatoria

- Todo modal con rol de diálogo, título accesible y gestión de foco (se resuelve una vez, en `x-agro.modal`).
- Tablas con cabeceras reales (`<th scope>`) y desbordamiento horizontal.
- Iconos solo-botón con `aria-label`; texto para lectores en estados representados solo por color.
- Cierre de la brecha de winery (0 `aria-*`).

## 6. Cómo se gobierna

1. Fuente de verdad: **este documento** más el patrón de listados; se enlaza desde `CLAUDE.md` §7 cuando lo apruebes.
2. Un componente nuevo solo si no existe equivalente (CLAUDE.md §8) y se registra en un catálogo corto.
3. **Test guardarraíl** (ya hay uno para `roleRoute`; la misma técnica sirve aquí): fallan los `-[#hex]`, los `style="color` y los `green-*` de marca en `resources/views/livewire` y `components`, con una lista de excepciones que solo puede decrecer.
4. Revisión visual: una captura por tipo de patrón antes y después de cada oleada.

## 7. Cómo no hacerlo

- No «re-skinnear» la plataforma: los tokens se introducen primero **equivalentes** a los valores actuales; el cambio de aspecto es una decisión aparte.
- No migrar por búsqueda y sustitución masiva: se migra por dominio, con revisión visual.
- No tocar las vistas de PDF, emails ni landing (doble sistema justificado: colores en línea por compatibilidad).
