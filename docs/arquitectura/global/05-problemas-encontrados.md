# 05 · Problemas encontrados

Estado: **solo análisis**; nada se ha corregido. Ordenados según las prioridades de `CLAUDE.md` §1 (seguridad > corrección > integridad > arquitectura > reutilización > simplicidad > rendimiento > consistencia visual).

Columna **Ver.**: **R** = releído y confirmado por mí en el código; **A** = aportado por un agente con evidencia `fichero:línea` y no releído por mí; **M** = medición reproducible.
Columna **Dec.**: el problema requiere una decisión funcional tuya antes de corregirse (ver doc 09).

## 1. Seguridad y aislamiento de datos

| ID | Sev. | Ver. | Dec. | Problema | Evidencia |
|---|---|---|---|---|---|
| G-1 | Alta | R | Sí | **Tres vinculaciones por autoservicio sin consentimiento del vinculado.** (a) Un supervisor puede adscribir cualquier bodega o productor (`Supervisor/Oversight/Wineries/Index.php:71-110`) y a partir de ahí concederle o retirarle módulos (`Show.php:37`, `toggleAbility`). (b) Un supervisor puede añadir a su «pool» a cualquier viticultor o productor con login (`Concerns/WithGrowerLink.php:29-90`), tras buscarlo por nombre, email o DNI, y la búsqueda devuelve `email` y `dni`. (c) Una bodega puede vincular a cualquier viticultor (`Winery/Viticulturists/Invite.php:40-134`). Las consultas `forSupervisor`/`forWinery` de `PlotQueryBuilder` y `PlotPolicy` conceden después visibilidad de las parcelas | El propio código reconoce el problema: `Show.php:75` dice que `SupervisorWinery` «se crea por autoservicio sin validar ninguna relación real». Atenuante parcial en (c): un viticultor no puede estar vinculado a dos bodegas (`Invite.php`, bloque «ya vinculado a otra bodega»), pero la primera bodega que lo reclame lo obtiene |
| G-2 | Media | R | No | **Anuncios de bodega con destinatarios arbitrarios.** `selectedViticulturists` se valida solo como `array`, sin `.*` ni comprobar que pertenezcan a la bodega; se adjuntan y se notifican (`Winery/Announcements/Index.php:53-67`, reglas en l.120) | Una bodega puede enviar notificaciones a cualquier usuario con `can_login` |
| G-3 | Media | A | No | **Admin de solo lectura puede escribir** en Sigpac, Plots y Clients: sin comprobación `isReadOnly` y las Policies devuelven admin = true (`Sigpac/Create.php:249`, `Edit.php:178`, `Plots/*`, `Clients/*`) | Contradice `WithReadOnlyGuard` en `Admin/*` |
| G-4 | Media | R | No | **`Plots/Show::saveEnvironment`** exige solo `hasViticulturistAccess()` (`Plots/Show.php:81-113`), no `update`, y `env_campaign_id` no se valida. `updateOrCreate(campaign_id, plot_id)` sobrescribe la fila del propietario fijando `viticulturist_id = Auth::id()`. El `mount` solo exige `view`, que incluye parcelas de compañeros de bodega (G-7 N) | Un viticultor con acceso de lectura por bodega puede modificar el entorno de otra persona |
| G-5 | Media | A | No | **Las puertas de rol/plan no persisten en `/livewire/update`.** Solo `Authenticate` y `Authorize (can:)` son persistentes; `CheckRole`, `RequireAbility`, `CheckWineryAbility` y `RequireWinery` no | Riesgo acotado a cambios de rol o plan a mitad de sesión (I) |
| G-6 | Media | A/M | No | **Aislamiento por siete mecanismos** y cobertura de tests de Policy baja (9 tests, ~8 de 35 Policies). `$policies` en `AppServiceProvider` es código muerto | Doc 02 §3 y §6 |
| G-7 | Info | A | Sí | **Inconsistencias Policy ↔ ruta/lista**: `ClientPolicy::viewAny/create` excluye al supervisor aunque `clients.php:13` lo admite (L); el supervisor puede actualizar/borrar parcelas pero `HarvestPolicy` lo trata como solo lectura (L); `forSupervisor` incluye el pool directo pero `PlotPolicy` solo admite la cadena de bodega, por lo que esas parcelas aparecen y dan 403 (M); `forViticulturist` incluye parcelas de todos los viticultores de la bodega (N: visibilidad entre iguales) | `PlotPolicy.php:36-71,88-92`, `PlotQueryBuilder.php:32-55,104-115`, `HarvestPolicy.php:41` |
| G-8 | Media | A | Sí | **Web y API ven conjuntos de parcelas distintos** (viticultor: solo `viticulturist_id` en API frente a `forViticulturist` en web; supervisor: pivotes distintos) | `Api/Viticulturist/PlotController.php:23,168-250`, `SupervisorOversightController` |
| G-9 | Baja | A | No | **Fugas en hooks de Winery**: `find()` sin ámbito en hooks `updated*` que devuelven datos antes de la validación al guardar: `Harvest/Forecasts/Create.php:220-243` (`harvest_limit_kg`, rendimiento estimado), `Labeling/Create.php:81,97`, `Bottling/Create.php:175`, `Bottling/Edit.php:147,182`, `TastingNotes/Create.php:78`, `Edit.php:95`, `Billing/GrapePurchase/Edit.php:85` | Al guardar sí se valida, por lo que no hay escritura ajena; sí lectura de datos |
| G-10 | Baja | A | No | `Winery/Viticulturists/Show.php:38-90`: `sendInvitation`/`revokeInvitation` no exigen `can_login=false` sobre cuentas reales vinculadas por G-1c; el token es inerte porque `ClaimAccount` lo exige | |
| G-34 | Media | M/I | No | **Posible doble registro de listeners**: `event:list` muestra dos entradas para varios listeners vivos (p. ej. `GrantBetaAccessOnVerification`, que notifica `WelcomeToAgro365`). Causa probable: detección automática del framework más `$listen` del provider de la app. Efecto (correo de bienvenida duplicado) **no verificado** | Doc 10 §3 |
| G-11 | Pendiente | — | No | Abiertos de la Fase 0: S-5 a S-15 del doc 01 del viticultor, la caché `executive_dashboard_summary_{plotId}` no acotada por usuario y la posible `Dashboard::$allSigpacs` | Doc 06 del viticultor |

## 2. Corrección e integridad

| ID | Sev. | Ver. | Problema | Evidencia |
|---|---|---|---|---|
| G-12 | Media | M | Dos contratos incompatibles de `indexRoute()`: `Shared\AbstractCreate::resolveIndexRoute` remapea `winery.`→`producer.` y `Viticulturist\AbstractCreate` usa `rolePrefix()` (bug de contrato del doc 03 del viticultor §1.4) | `Shared/AbstractCreate.php:65-78`, `Viticulturist/AbstractCreate.php:29-34` |
| G-13 | Media | A | La vinculación entrega↔recepción de cosecha existe dos veces | `Viticulturist/Harvests/CreateDelivery.php:225-276` y `Observers/HarvestObserver.php:215-251` |
| G-14 | Media | A | Tres servicios de stock solapados (`ContainerStockService` 1 043 líneas, `WineContainerStockService` 543, `UnifiedStockService`); `ContainerStockService` llama a `Auth::id()` unas 30 veces (estado global oculto) | Doc 03 §5 |
| G-15 | Media | A | Lógica de negocio en `render()` y `save()`: `Winery/Financial/Stats::render` (264 líneas), `Viticulturist/FinancialStats::render` (197), `Admin/Dashboard::buildStats` (153), `HarvestSale/Edit::save` (123), `Plots/Create::save` (111), `Auth/Register::register` (151) | Doc 03 §5 |
| G-16 | Baja | M | `producer.dashboard` declarada dos veces | `web.php:228`, `producer.php:46` |

## 3. Arquitectura y reutilización

| ID | Sev. | Ver. | Problema | Evidencia |
|---|---|---|---|---|
| G-17 | Media | M | **Create/Edit duplicados dentro de cada rol**: 84 parejas con similitud media 0,71; 57 parejas ≥ 0,70 suman 14 004 líneas (Viticulturist 47, Winery 32) | Doc 03 §2 |
| G-18 | Media | M | **Tres familias paralelas de traits de facturación** (similitudes 0,74–0,93) | Doc 03 §6 |
| G-19 | Baja | M | **Copias entre roles**: `producer/settings` ≈ `viticulturist/settings` (0,90–0,95, 651 líneas), `Producer/Meteorology` ≈ `Winery/Meteorology` (PHP 0,96; 26 líneas de diferencia), 4 `OnboardingChecklist` (Blade 0,70–0,81), `UnderConstruction` ×2 (0,87) | Docs 03 §3 y 04 §5 |
| G-20 | Baja | M | **Capas muertas**: 5 Actions, `PlotRepository`, 4 DTOs sin uso, `DateRange`, 3 enums, 4 eventos y 5 listeners, 4 jobs, `RouteHelpers`, aliases de middleware (`check.beta`, `api.check.beta`, `require.complete`), `$policies` de `AppServiceProvider` | Doc 03 §7 (confianza alta, no absoluta: sin referencias dinámicas) |
| G-21 | Baja | M | Las bases de Winery son cascarones (17 líneas); 58 componentes de Viticulturist y 33 de Winery con nombre Create/Edit/Index no extienden base | Doc 03 §4 |
| G-22 | Baja | M | **Cobertura de bases desigual** (facturas, cosecha, depósitos, PAC, maquinaria sin base); cuaderno con una cuarta base propia | Doc 03 §3 |
| G-23 | Baja | M | **Incongruencia documental**: los docs dicen que el patrón real es inyección en `boot()`; los datos dicen `app()` (120) frente a `boot()` (8 componentes) | Doc 03 §5 |
| G-24 | Info | M | 114 ficheros de `app/` superan 250 líneas (27 > 400, 6 > 600) | Doc 03 §1 |

## 4. Diseño y experiencia visual

| ID | Sev. | Ver. | Problema | Evidencia |
|---|---|---|---|---|
| G-25 | Media | M | **No hay tokens semánticos**: sin colores de estado (éxito/aviso/peligro/info), radio, espaciado ni escala tipográfica. 586 usos de `green-*` en paralelo a `agro-*` (1 520), 3 961 usos de otras paletas (rojo, azul, ámbar…) elegidas caso a caso | Doc 04 §2-§3 |
| G-26 | Media | M | **Tres mapas de color independientes** (`stat-card`, `card`, `status-badge`) y la **paleta de capítulos duplicada** en `sidebar.blade.php:7-34` y `components/page-header.blade.php:12-30` | Doc 04 §3 |
| G-27 | Media | M | **Cuatro mecanismos de modal** (`x-agro.modal` 7, `filter-modal` 39, `flux:modal` 31, 38 manuales) | Doc 04 §4 |
| G-28 | Baja | M | 30 vistas con `<table>` crudo, ~124 insignias manuales, 325 `<button>` crudos con 30 variantes de clases, ~100 tarjetas manuales | Doc 04 §4 |
| G-29 | Baja | M | **214 clases `dark:` sin efecto** (el modo oscuro está desactivado) | Doc 04 §2 |
| G-30 | Baja | M | Componentes heredados o sin uso: `x-page-header` (148 líneas, 8 usos), shim `components/app-layout` (en uso); `agro.upgrade-prompt` sin uso; `x-agro.table` con 1 uso. `components/layouts/app` **sí está en uso** (layout por defecto de Livewire) | Doc 04 §1, §4 |
| G-31 | Media | M | **Accesibilidad**: winery con 0 `aria-*` y 0 `sr-only`; 38 modales manuales sin rol de diálogo visible (I); `sm:` casi ausente en viticulturist y producer | Doc 04 §6 |
| G-32 | Baja | M | **El patrón de listados completo solo lo cumple ~10 %** (15/149); admin, producer y supervisor, 0 | Doc 04 §7 |
| G-33 | Baja | M | Fuentes cargadas con pesos distintos entre layouts, fondos distintos (`zinc-50`/`agro-50`) y 55 páginas públicas con `<html>` propio | Doc 04 §1 |

## 5. Lectura transversal

1. **La plataforma no tiene un problema masivo de copias por rol**; tiene un problema de **contratos implícitos y diversos** (cómo se acota, cómo se resuelve una ruta, cómo se colorea un estado). Se arregla unificando contratos, no fusionando pantallas.
2. **Lo más urgente sigue siendo seguridad, pero de otra clase**: ya no son identificadores manipulables en Livewire, sino **relaciones de acceso creadas sin consentimiento** (G-1). Corregirlo exige una decisión funcional (doc 09).
3. **El mayor coste de mantenimiento** está en Create/Edit duplicados (G-17) y en servicios/componentes con lógica pesada (G-14, G-15).
4. **El diseño es casi coherente** (Flux + `x-agro.*`); lo que falta son tokens y una única respuesta para modal, badge y tabla.
