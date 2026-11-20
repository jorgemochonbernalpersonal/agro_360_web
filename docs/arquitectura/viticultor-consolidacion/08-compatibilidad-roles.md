# 08 — Compatibilidad del rol viticultor con Producer, Winery, Supervisor y Admin

> Estado: auditoría de solo lectura (2026-11-19) · rama staging · HEAD 864d5dee · la auditoría original no ejecutó código ni tests.
> **Estado actualizado el 20/11/2026:** ROL-17 (BUG-24) y TST-11 están hechos (`22164f1e`, `6d867b45`, `88f88e59`). El estado consolidado, con los pendientes y las vinculaciones, está en [10](10-roadmap-consolidacion.md) §3, §3.1.1 y §7.

Documentos previos: [01 Radiografía](../01-radiografia-viticultor.md) · [02 Mapa de dependencias](../02-mapa-dependencias.md) · [04 Arquitectura objetivo](../04-arquitectura-objetivo.md) · [global/02 Roles, rutas y autorización](../global/02-roles-rutas-y-autorizacion.md) · [global/05 Problemas](../global/05-problemas-encontrados.md) · [global/09 Decisiones](../global/09-decisiones-pendientes-y-limites.md)

**Leyenda.** **L** = confirmado leyendo el código, con `ruta:línea`, sin reproducción. **H** = hipótesis pendiente: depende de datos, de la intención funcional o del comportamiento en ejecución. **R** = reproducido mediante una prueba ejecutada: rojo antes de corregir y verde después (desde el 2026-11-20); «L → R» indica que el hallazgo se leyó primero y se reprodujo después. Las cifras de rutas salen de `php artisan route:list --json` (1 304 rutas); las de similitud, de comparar líneas no vacías con `difflib`. Base anterior: `a3aadd7c`. Ya corregido desde entonces (no se repite aquí): S-1/S-1b, S-2, S-3, S-4/S-7, G-2, G-3 en Policies de Plot/Client/PlotPlanting y G-4.

**Principio aplicado:** compartir implementación no significa compartir permisos. Cada hallazgo distingue lo que se comparte (vista, lógica o permisos) de lo que debe seguir siendo distinto.

## 0. Cifras clave

| Métrica | Valor | Nivel |
|---|---|---|
| Rutas `producer.*` | 349: **163 → `Viticulturist\*`** (163 clases únicas), 132 → `Winery\*`, **10 → `Producer\*`**, 10 → `Clients\*`, 7 → `Plots\*`, 23 controllers (12 de `Controllers\Viticulturist`), 4 closures | L |
| Rutas `viticulturist.*` | 200, **todas** con `role:viticulturist,producer` (`routes/viticulturist.php:41`); 183 tienen la misma acción en `producer.*`; 17 no | L |
| Clases `Producer\*` | 12 (10 enrutadas + `OnboardingChecklist` e `IntegratedEstate\PlotTable` embebidas); **4 forks** de clases de otro rol | L |
| Misma clase con puertas distintas V↔P | 10 clases | L |
| `indexRoute()` en `Viticulturist\*` | 49; **34 devuelven el nombre completo** → el producer acaba en `/viticulturist/*` tras guardar (F-2 sigue abierto) | L |
| Destinos literales del panel viticultor en código compartido | 5 `redirectRoute` (PAC), 2 middlewares, 18 `route('viticulturist.*')` en 12 notificaciones | L |
| `isViticulturist()` en código compartido | 4 sitios; 3 cambian el dato guardado cuando actúa un producer | L |
| Colisiones de sufijo en `roleRoute()` (mismo sufijo, clase distinta V/P) | 11 | L |
| `viticulturistRoleRedirect`/`roleRedirect` con sufijo literal | 70; **70/70 resuelven** para ambos prefijos | L |
| Tests que ejercitan componentes V como producer | 6 clases por nombre o ruta + barrido GET de 108 de las 163 rutas P→V; **0 escrituras** | L |
| CI | Ejecuta `Unit` y `Feature`; **la suite `Api` (24 ficheros, 349 tests) no se ejecuta** | L |

## 1. Producer

### 1.1 Rutas y puertas por grupo (tareas a y c)

| Fichero | Grupos de middleware (rutas) | Evidencia |
|---|---|---|
| `routes/producer.php` | `role:producer` 53 · `+require.ability:financial_stats` 283 · `+financial_stats+EnsureProducerBuysExternalGrape` 13 | `producer.php:40,76,188,408,428…` |
| `routes/viticulturist.php` | `role:viticulturist,producer` 48 · `+financial_stats` 136 · `+financial_stats+require.winery` 13 · `+require.winery` 2 · `+require.supervisor` 1 | `viticulturist.php:41,62,116,128,152,174,276,342,465` |

De las 178 acciones presentes en ambos ficheros, **168 tienen las mismas puertas** (salvo el rol). Las 10 que difieren:

| Clase | `viticulturist.*` | `producer.*` | Lectura |
|---|---|---|---|
| `Harvests\Index`, `Harvests\Show` | `require.winery`, **sin** plan | `financial_stats`, sin `require.winery` | Inversión: el viticultor con bodega lo tiene en plan gratuito; el producer lo paga (`viticulturist.php:116` vs `producer.php:491-492`). Decisión de negocio (H) |
| `Harvests\CreateDelivery`, `EditDelivery`, `MarketedHarvests\{Index,Create,Edit}`, `GrapeTraceability\Index`, `HarvestsPdfController`, `HarvestDeliveryAlbaranController` | `financial_stats` + `require.winery` | `financial_stats` | Probablemente legítimo: el producer es su propia bodega (H) |

**ROL-1 · Media · L.** El producer entra en las 200 rutas del panel viticultor, no solo en las suyas. Hay 17 rutas `viticulturist.*` cuya acción no aparece en `producer.*`: `Dashboard`, `Settings`, `Announcements`, `Containers\*` (4), `Denomination`, `Invoices\GrapePurchase`, `Viticulturists\{Create,Edit}` (3 rutas), `WineryAccess`, `WineryMessages`, `WineryRequests`, `Winery\Meteorology` y `InventoryExportController`. `ProducerMenu` no enlaza ninguna de ellas: es un **segundo panel accesible por URL**, que contradice el mínimo privilegio (`CLAUDE.md` §6). Hoy, además, es la red que evita que ROL-2, ROL-3 y ROL-4 terminen en 403. **Restringir `viticulturist.php` a `role:viticulturist` antes de corregir esos tres convertiría saltos de panel en errores 403.** Que el producer necesite `WineryRequests`/`WineryAccess` (si vende uva a otra bodega) es una decisión funcional (H).

### 1.2 Clases `Producer\*` frente a sus originales (tarea b)

| Clase Producer | Original | Similitud PHP / Blade | Líneas P/orig. (PHP) | Diferencia | ¿Legítima? |
|---|---|---|---|---|---|
| `Meteorology\Index` | `Winery\Meteorology\Index` | **0,95 / 0,91** | 132/131 | Namespace, textos de log y nombre de vista | **No: duplicado puro** (G-19). Además, el original filtra `Plot::where('viticulturist_id', Auth::id())` (`Winery/Meteorology/Index.php:29,50,88,124`): es lógica de viticultor, y la ruta del viticultor ya lo usa (`viticulturist.php:270`) |
| `Settings` | `Viticulturist\Settings` | 0,69 / **0,95** | 55/41 | Pestaña General con `compra_uva_externa` (`Producer/Settings.php:48-57`) | Sí, la pestaña. **Deriva:** falta el listener `signature-updated` (`Viticulturist/Settings.php:22`); el efecto en la UI es H |
| `OnboardingChecklist` | `Viticulturist\OnboardingChecklist` | 0,52 / 0,70 | 135/140 | `PRODUCER_STEPS` frente a `ALL_STEPS` | Sí; la estructura es un fork (4 copias por rol, G-19) |
| `Invoices\{Create,Edit,Index}` | `Viticulturist\Invoices\*` | 0,28-0,38 / 0,16-0,64 | 98-183 / 194-307 | `invoice_type = producer_sale` (uva + lotes de vino), traits `WithProducerInvoice*` (0,48 y 0,68 frente a los de V) | Sí en dominio; fork parcial de traits (G-18) |
| `Dashboard`, `FullTraceability`, `IntegratedCampaign`, `IntegratedEstate(+PlotTable)`, `Harvest\PromoteToReception` | — | `Dashboard` frente a V: 0,09 | — | Pantallas propias del híbrido | Sí |

### 1.3 Comprobaciones cableadas que tratan mal al producer (tarea d)

| ID | Sitio | Patrón | Efecto real para el producer | Nivel |
|---|---|---|---|---|
| **ROL-2** · Media | 34 `indexRoute()` (p. ej. `Certifications/Create.php:68`) + `Viticulturist/AbstractCreate.php:30-38`, `AbstractEdit.php:30-38` | Nombre completo `viticulturist.X.index`; el candidato `producer.viticulturist.X.index` no existe y cae al nombre literal | Tras guardar en 17 dominios (34 formularios), aterriza en `/viticulturist/X`. Caso agravado: `MarketedHarvests\{Create,Edit}` → `viticulturist.marketed-harvests.index` lleva `require.winery`; un producer sin vínculo propio como viticultor (`HasHierarchy.php:176-193`) rebota a `viticulturist.dashboard` con el aviso «requiere estar vinculado a una bodega» (`RequireWinery.php:18-21`). La cadena es L; el rebote depende de los datos (H) | L |
| **ROL-3** · Baja | `Pac/Declarations/Create.php:32,43,84`, `Edit.php:33,82` | `redirectRoute('viticulturist.pac.declarations.*')` | Salto al panel viticultor tras crear o editar una declaración PAC | L |
| **ROL-4** · Baja | `RequireWinery.php:19`, `RequireSupervisor.php:19`; `ReportGeneratedNotification.php:49-51`, `ReportFailedNotification.php:48` (las recibe quien genera el informe, `GenerateOfficialReportJob.php:328,362`) | `route('viticulturist.*')` fijo | Producer → `Viticulturist\Dashboard` (pantalla exclusiva del viticultor) o a informes en `/viticulturist`. Aparte: el correo a soporte enlaza `viticulturist.support.index` (`SupportTicketCreatedNotification.php:40`), que da 403 a un admin | L |
| **ROL-5** · Baja | `CreatePruning.php:44`, `CreatePostHarvest.php:59`, `CampaignService.php:30` | `if ($user->isViticulturist())` | El producer nunca rellena `winery_viticulturist_id`. Solo 2 de los 8 formularios del cuaderno lo rellenan, así que la incoherencia no es exclusiva del producer. Efecto en informes de bodega: H | L/H |
| **ROL-6** · Baja | `Plots/Plantings/Create.php:84`, `Edit.php:106` | `! hasWineryAccess()` | El producer queda exento de exigir `vine_count`/`density` en **sus propias** plantaciones (se le trata como bodega). ¿Es intencionado? (H) | L/H |
| **ROL-7** · Media | `personal/unified-index.blade.php:61,281` | `roleRoute('viticulturist.viticulturists.create')` | Para el producer resuelve a `producer.viticulturists.create` = `Winery\Viticulturists\Create`, tras `EnsureProducerBuysExternalGrape` (`producer.php:408-410`). Cambia la semántica (subviticultor → viticultor externo) y da **403 si `compra_uva_externa=false`**. El guardarraíl no lo detecta porque fija `compra_uva_externa=true` (`ProducerNavigationIntegrityTest.php:27`) | L |
| **ROL-17** · Alta | `routes/producer.php:547,679,707`; `routes/viticulturist.php:378` | Nombre del parámetro de URI distinto del argumento de `mount()` (`{record}` frente a `$insurance`/`$cost`; `{harvestDeclaration}` frente a `$declaration`) | Livewire inyecta un modelo vacío y `authorizeOwnership()` responde 403: el producer no puede editar seguros agrarios ni costes de parcela, y nadie (V ni P) puede editar declaraciones de cosecha desde la URL real. Detalle, método y casos fuera del viticultor en [07 BUG-24](07-auditoria-bugs.md) (añadido en la síntesis) | L → **R**; **CORREGIDO** (`22164f1e`, `88f88e59`) |
| Sin efecto | `DashboardAlertsService.php:225`; `ViticulturistMenu.php:321` (prefijo fijo en el onboarding, solo lo usa el viticultor); `Calendar.php:180`, `Campaign/Create.php:57,63`, `EstimatedYields/Create.php:110`, `AbstractActivityIndex.php:206` (ternarios correctos) | — | Correctos o legítimos | L |

**Colisiones de sufijo (11, L).** `containers.{index,create,edit,show}`, `dashboard`, `denomination.index`, `invoices.grape-purchase.index`, `meteorology.index`, `settings`, `viticulturists.{create,index}` apuntan a clases distintas en V y en P. La mayoría son deliberadas: por ejemplo, `roleRoute('viticulturist.containers.create')` en `create-harvest.blade.php:129` lleva al producer a los depósitos de bodega, que usan el mismo modelo `Container` con `user_id`. ROL-7 es la única con efecto negativo confirmado.

### 1.4 Policies y alcance de datos (tarea e)

- **Alcance = viticultor (L).** `PlotQueryBuilder::forUser` aplica al producer `forViticulturist` (`PlotQueryBuilder.php:24`). `PlotPolicy` comparte la rama con el viticultor (`PlotPolicy.php:22,52`). `findOwned` y `WithOwnershipRules` usan `viticulturist_id = Auth::id()`, y su docblock lo justifica. Por eso el aislamiento entre producers es el mismo que entre viticultores.
- **Policies (L).** `Plot`, `PlotPlanting`, `Harvest`, `Client` e `Invoice` enumeran `producer`. `Campaign`, `AgriculturalActivity`, `Crew` y `Machinery` usan `hasViticulturistAccess()`. `HarvestPolicy::manageAsWinery` excluye a propósito al producer como viticultor (`HarvestPolicy.php:50-58`). Latente: `WineTransfer`, `WineLoss` y `WineFermentationControl` excluyen al producer en `viewAny`/`create`, pero no tienen llamadas (grep).
- **ROL-8 · Media · L/H — producer con compra de uva externa.** En web no ve las parcelas de sus viticultores externos (`forViticulturist` no incluye `winery_id = producer`; `winery.plots.*` lo redirige a `/plots`, `RedirectProducerToViticulturistPlots`). En cambio, la API `/api/v1/winery/plots` (`api.role:winery,producer`, `api.php:167`) sí se las da cuando `notebook_access=true` (`Api/Winery/PlotController.php:25-27`). Es una divergencia web/API (relacionada con G-8 y D-3).
- **ROL-9 · Alta · L — S-5 sigue abierto y afecta a dos roles.** `Inventory\Movements::$stockId` es público y solo se valida en `mount` (`Movements.php:15,39,50`); está enrutado en `viticulturist.*` y en `producer.*`. En `Viticulturist`, `Plots`, `Clients` y `Concerns` hay **49 propiedades públicas `*Id`** (35 ficheros) y **1** `#[Locked]` (`Machinery/Edit`; desde SEG-1, **2**, con `RemoteSensing/Dashboard`).

### 1.5 Navegación (tarea f) y ruta duplicada (tarea g)

- **Sin rutas inexistentes (L).** Todas las rutas de `ProducerMenu`, `ViticulturistMenu` y `WineryMenu`, con el prefijo sustituido, existen. `ProducerMenu` usa 4 rutas compartidas legítimas: `plots.plantings.index`, `sigpac.codes`, `plots.territory` y `remote-sensing.dashboard` (`ProducerMenu.php:93-102`).
- **El menú depende del rol, no de la URL** (`NavigationHelper.php:28-31`). En los saltos de ROL-2 a ROL-4 el producer conserva su menú, pero ningún ítem queda activo (L).
- **ROL-10 · Baja · L.** De los 75 ítems con prefijo `producer.` en `ProducerMenu` y `WineryMenu`, 68 están tras `financial_stats` y no llevan el indicador `locked`. Las secciones que vienen de `ViticulturistMenu` sí lo reciben (`$producerLocked`, `ProducerMenu.php:34-46`). «Clientes» y «Clientes Bodega» (`producer.php:101,110`) montan el mismo `Clients\Index` con el mismo alcance `user_id`: muestran la misma lista dos veces.
- **ROL-11 · Info · L (G-16).** `producer.dashboard` aparece en `web.php:224-226` y en `producer.php:46` con la misma clase y el mismo middleware; `route:list` muestra una sola, porque gana la segunda. Borrar `web.php:224-226` no cambia nada en ejecución.
- **ROL-12 · Baja · L.** `producer.plots.*` (`producer.php:61-65,587-591`) no tiene los `can:` de `plots.*` (`plots.php:24-32`). Lo compensan las comprobaciones en `mount` (`Plots/Create.php:92`, `Edit.php:101`, `Plantings/Create.php:61`, `Edit.php:63`), pero `Authorize` es middleware persistente en Livewire y el `mount` no (G-5). `producer/plots/{plot}/plantings` ignora `{plot}`: `Plantings\Index` no tiene `mount` y lista todas las plantaciones visibles.

## 2. Winery, Supervisor y Admin

| Rol | Vía hacia datos del viticultor | Filtro | Diferencia web/API | Nivel |
|---|---|---|---|---|
| Winery | Pivote `winery_viticulturist` → `plots.*` (`forWinery`, `PlotPolicy`); edita solo viticultores *ghost* propios (`PlotPolicy.php:157-183`) | **Web: sin `notebook_access`** (`PlotQueryBuilder.php:58-65`) | API: exige `notebook_access=true` (`Api/Winery/PlotController.php:25-27`) → **ROL-13 · Media**, pendiente de D-1/D-3 | L |
| Winery | Cuaderno: `Winery\FieldActivities\Index` | `notebook_access=true` (`FieldActivities/Index.php:64-67`); el producer añade sus propias actividades (`:69-71`) | Coherente con `Api/Winery/FieldActivityController.php:23` | L |
| Winery | `remote-sensing.*` (`role:viticulturist,producer,winery`) y tarjetas RS embebidas en `plots/show.blade.php:511,514` | `Plot::forUser` / `can:view,plot` | — | L |
| Supervisor | `supervisor_viticulturist` / `supervisor_winery` → `Supervisor\Oversight\*` y `plots.*` (`forSupervisor`) | `notebook_access` en Oversight (`Oversight/Notebook/Index.php:75`); `PlotPolicy` solo la cadena de bodega (G-7) | API propia (`api.php:844`) | L |
| Admin | `plots.*`, `clients.*`, `sigpac.*`, `Admin\*` | Todo (Policies con admin = true) | — | L |

**ROL-14 · Media · L — denegación en `viticulturist.*`.** Las 200 rutas llevan `CheckRole:viticulturist,producer`, así que un GET de winery, supervisor o admin recibe 403. **Solo 2 tests lo comprueban**: `CheckRoleMiddlewareTest.php:138-160` (admin → `viticulturist.dashboard`) y `QuickEntryTest.php:34-42` (winery → `quick-entry`). No existe una matriz. `CheckRole` no persiste en `/livewire/update` (G-5).

**ROL-15 · Media · L — admin de solo lectura y escrituras compartidas que siguen abiertas.**
- `Plots\Plantings\Index::toggleActive` (`Plantings/Index.php:45-50`) escribe con `Plot::forUser` (alcance de **lectura**) y sin `can('update')`. Lo pueden usar: el admin de solo lectura (ve todo); una bodega sobre cuentas reales que `PlotPolicy` no le deja editar; un viticultor o producer sobre plantaciones de compañeros de bodega (`PlotQueryBuilder.php:104-116`); y un supervisor sobre su pool directo. No hay test.
- `Plots\Index::generateAllMapsForMunicipality` (`Index.php:284,295`) genera geometrías para todas las parcelas `forUser` sin `can('update')`, a diferencia de `generateMap` (`:233`).
- Cubierto por c0d1331c: `PlotPolicy`, `ClientPolicy` y `PlotPlantingPolicy` (8 tests en `ReadOnlyAdminSharedWritesTest`). SIGPAC queda cubierto de forma indirecta mediante `can('update', $plot)` (`Sigpac/Create.php:259`, `Edit.php:188`). `HarvestPolicy::update` da admin = true sin comprobar solo lectura (`HarvestPolicy.php:36-38`), pero no hay pantalla de admin que lo alcance (H).

**ROL-16 · Info · L.** `Viticulturist\Plots\PlotAuditHistory` **no es huérfano**, al contrario de lo que dice el doc 02 §5: se embebe en `plots/index.blade.php:426` y autoriza `view` en `mount` (`PlotAuditHistory.php:40`). `PlotNdviCard::refreshData` se ejecuta desde `plots.show` sin la puerta de plan `remote_sensing` que sí tienen las rutas `remote-sensing.*`; si eso es intencionado es H.

**Diferencias legítimas que hay que conservar:** la bodega solo edita viticultores *ghost* y ve el cuaderno con consentimiento; el supervisor es de solo lectura en cosechas (`HarvestPolicy.php:36-41`); el admin de solo lectura ve todo y no escribe nada; las secciones del viticultor dependen de `hasWinery()` y `hasSupervisor()` (`ViticulturistMenu.php:38,49,105,111`); el producer opera su bodega sin `require.winery`, con facturas mixtas, `compra_uva_externa` y onboarding propio.

## 3. Tests

### 3.1 Cobertura por dominio del viticultor

206 clases concretas (220 ficheros con bases y traits): **139** referenciadas por algún test, **154** contando nombres de ruta, **52 sin ninguna referencia**. Hay 1 033 métodos de test en 153 ficheros de `tests/Feature/Viticulturist`.

| Sin test de componente (L) | Clases |
|---|---|
| Dominios completos | `PlannedWorks` (3), `Warehouse`+`Warehouses`+`Supplies` (5), `CampaignDocuments`, `CampaignSign`, `CampaignComparison`, `GrapeTraceability`, `Announcements`, `WineryRequests`, `Settings` (+`Taxes`, `Invoicing`) |
| Vistas de detalle | `Campaign\Show`, `Harvests\Show`, `Invoices\Show`, `Machinery\Show`, `Containers\Show`, `Personal\{Show,Edit}`, `Inventory\{Movements,Analytics}`, `Invoices\GrapePurchase\Index`, `Support\CreateTicket`, `DigitalNotebook\EstimatedYields\Index` |
| Teledetección | 13 de 16 (tarjetas y widgets) |
| Estrato compartido | `Plots\MapExplorer`, `Plots\Plantings\Index`, `Clients\{Show,Edit,Insights}` y los 5 de `Sigpac\*`: 0 tests. `Plots\Index` y `Plots\Show`: 1 fichero cada uno |

### 3.2 Estado por tipo de test

| Tipo | Estado (L) |
|---|---|
| Producer ejercitando componentes V | `ProducerRoutesTest` (renderizado de 6 pantallas V), `HarvestSaleRedirectTest` (`roleRoute`, 3 tests). El barrido `ProducerNavigationIntegrityTest` cubre por GET 108 de las 163 rutas P→V; las 55 con parámetros y **todas las escrituras** quedan fuera. Fuera de `Plots/Plantings`, el único `Livewire::test` de un componente V como producer está en `SupportTicketOwnershipTest` |
| Redirecciones tras guardar | 82 `assertRedirect` en `tests/Feature/Viticulturist`, todas con rol viticultor; 0 con producer |
| Negativos (IDOR, 403) | 170 métodos en 109 de 153 ficheros. De 105 acciones públicas con parámetro id (V, Plots, Clients), **≈33 vivas no se llaman en ningún test** (heurístico): `Campaign\Index::{delete,toggleActive}`, `Containers\Index::{archive,unarchive,delete}`, `Invoices\Index::cancel`, 4 acciones de `Warehouse\Index`, 5 transiciones de `PlannedWorks\Index`, `WineryRequests::{sendRequest,cancelRequest}`, `Plots\Plantings\Index::toggleActive`, `Clients\Index::toggleActive`, `Machinery\Index::toggleActive` |
| Policies | 10 ficheros (~118 tests). **Producer: 0 casos** en `PlotPolicyTest` (27), `CampaignPolicyTest` (12), `AgriculturalActivityPolicyTest` (12), `CrewPolicyTest` (11) y `MachineryPolicyTest` (11); solo `CellarOwnershipPolicyTest` (lado bodega) |
| Middleware de plan | `RequireAbility`, `RequireWinery`, `RequireSupervisor`: **0 tests** (grep de clase, `subscription.manage`, `upgrade_required` y texto del aviso). `EnsureProducerBuysExternalGrape`: 9 (`ExternalGrapeMiddlewareTest`). Las bases de test crean usuarios con beta activa (`ViticulturistTestCase.php:26-31`, `ProducerTestCase.php:22-28`), así que la puerta de plan nunca falla en los tests |
| Guardarraíles | `ProducerNavigationIntegrityTest`: solo GET sin parámetros; solo busca `href`/`action` hacia `/winery` o `/viticulturist`; **acepta cualquier 3xx sin mirar su destino** (`:46-48`); `compra_uva_externa=true` (`:27`). `NavigationMenuTest` (24) comprueba secciones, no la existencia de rutas. Desde `6d867b45` existe `Routing/LivewireRouteModelBindingTest` (enlace de los modelos de `mount()` con los parámetros de ruta; `KNOWN_PENDING` vacío). Sigue sin haber guardarraíl de `#[Locked]`, de matriz rol × ruta ni de redirección por rol |
| API del viticultor | 4 ficheros: `NotebookApiTest` (37), `PlotApiTest` (13), `ContainerReturnApiTest` (11), `Viticulturist/HarvestSaleInvoiceApiTest` (8), más parte de `ApiRoleMiddlewareTest` (17). Cubren unos 5 de 54 controllers |
| **CI** | `.github/workflows/tests.yml:82-83` (`--testsuite=Unit`) y `:92-93` (`--testsuite=Feature`). `phpunit.xml:19-24` excluye `tests/Feature/Api` de `Feature` y lo declara como suite `Api`, que el workflow no invoca: **`tests/Feature/Api` no se ejecuta en CI** (24 ficheros, 349 tests). `tests/Browser` tampoco se ejecuta |

### 3.3 Tests focalizados propuestos (priorizados)

| ID | Nombre | Qué asevera | Riesgo que cubre |
|---|---|---|---|
| **TST-1** | `Producer/PostSaveRedirectContractTest` | Recorre por reflexión las 49 subclases de `Viticulturist\Abstract{Create,Edit}` y, para cada rol (viticultor y producer), comprueba que `resolveIndexRoute()` empieza por su prefijo y `Route::has()`. Sin base de datos más allá del usuario | ROL-2 (F-2), el rebote de `MarketedHarvests` y regresiones al unificar el contrato (doc 04 §4). Hoy fallaría en 34 casos: debe acompañar a la corrección C-1 |
| **TST-2** | `Middleware/ViticulturistRouteRoleMatrixTest` | (a) Estático: toda ruta `viticulturist.*` lleva `CheckRole` con exactamente `viticulturist,producer`. (b) Dinámico: un GET sin parámetros como winery, supervisor, admin y admin de solo lectura devuelve 403 | ROL-14; que una ruta nueva salga sin rol; base para decidir ROL-1 |
| **TST-3** | `Tools/LivewireLockedIdPropertiesTest` | Las propiedades públicas `*Id`/`*_id` de `Viticulturist`, `Plots` y `Clients` que no sean campos de formulario llevan `#[Locked]` o están en una lista de excepciones (baseline de 49) que solo puede decrecer | ROL-9, clase S-5/S-2 (doc 04 §8) |
| **TST-4** | `Plots/SharedWritesAuthorizationTest` | `Plantings\Index::toggleActive` y `Index::generateAllMapsForMunicipality`: 403/404 para admin de solo lectura, bodega sobre cuenta real, compañero de bodega y supervisor de pool; OK para el dueño | ROL-15 (residuo de G-3, escritura sobre datos ajenos) |
| **TST-5** | `Middleware/RequireAbilityTest`, `RequireWineryTest`, `RequireSupervisorTest` | Plan `free` frente a activo: redirección a `subscription.manage` o JSON 403 `upgrade_required`; viticultor con o sin bodega o supervisor; destino para el producer | 0 tests hoy; bypass de monetización; ROL-4 |
| **TST-6** | CI: paso `php artisan test --testsuite=Api` | La suite `Api` corre en cada push o PR | 349 tests invisibles, incluidos los 26 de la API de vinculaciones de F1-2; H-4/H-5 de la API del viticultor. Estado en [10](10-roadmap-consolidacion.md) §3.1.1 |
| **TST-7** | `Producer/SharedComponentWritesTest` | Como producer, en 4 componentes representativos (`Certifications\Create` sobre base, `Machinery\Create` sin base, `CreatePruning` del cuaderno, `Pac\Declarations\Create`): el registro queda con `viticulturist_id = producer`, la redirección va a `producer.*` y un producer B recibe 403/404 sobre el registro de A | Ruta de escritura del producer, hoy sin cubrir; ROL-2/3 |
| **TST-8** | `Policies/ProducerPolicyParityTest` | Con un data provider sobre `Plot`, `PlotPlanting`, `Campaign`, `AgriculturalActivity`, `Crew`, `Machinery`, `Client`, `Invoice` y `Harvest`: el producer dueño puede, otro producer no; mismos casos que el viticultor | Que un refactor de Policies quite `'producer'` de un `match` |
| **TST-9** | Ampliar `ProducerNavigationIntegrityTest` | Que el `Location` de un 3xx no apunte a `/viticulturist` ni a `/winery`; segunda pasada con `compra_uva_externa=false` | ROL-7 y los rebotes de `RequireWinery` |
| **TST-11** · **HECHO** | `Routing/LivewireRouteModelBindingTest` (`6d867b45`; nombre y sentido distintos de la propuesta original, añadida en la síntesis) | Para toda ruta cuyo controlador es un componente Livewire con `mount()`, cada argumento modelo (`UrlRoutable` sin valor por defecto) tiene un parámetro de ruta con su nombre o su forma snake_case. Estático (reflexión sobre las rutas); `KNOWN_PENDING` vacío desde `88f88e59` | ROL-17 / BUG-24 en V, P y W; que una ruta nueva reintroduzca el modelo vacío |
| **TST-10** | `Winery/PlotVisibilityParityTest` (caracterización) | Documenta qué parcelas ve la bodega en web y en API con `notebook_access=false` | ROL-13 y ROL-8 mientras D-3 no se decida |

Verificación de cada uno (`CLAUDE.md` §9): ejecutar solo el fichero nuevo con `agro365_mariadb_test` arrancado, sin `--parallel` y en un único proceso; TST-1, TST-2a, TST-3 y TST-9 son además baratos (sin escrituras).

## 4. Tabla de compatibilidad

| Pieza compartida | Roles consumidores | Qué comparte | Diferencia legítima | Riesgo al consolidar | Test que lo protegería |
|---|---|---|---|---|---|
| `routes/viticulturist.php` (`role:viticulturist,producer`) | V, P | Rutas y puertas | P tiene su propio `producer.*` | Cerrar a P convierte ROL-2/3/4 en 403 | TST-2, TST-1 |
| `Viticulturist\Abstract{Create,Edit}` + `indexRoute()` | V, P (49 formularios) | Lógica y redirección | Ninguna | Cambiar el contrato toca 34 ficheros; los 82 `assertRedirect` de V siguen valiendo | TST-1, TST-7 |
| `WithRoleAwareRedirect` (70 llamadas) | V, P / W, P | Redirección | — | Bajo: 70/70 resuelven | TST-1 (ampliable) |
| `roleRoute()`/`roleRouteIs()` | 5 roles (vistas) | Vista | Alias `producerRouteSuffix`; 11 colisiones de sufijo | Reordenar la resolución cambia las 11 colisiones | TST-9, `HarvestSaleRedirectTest` |
| `PlotQueryBuilder::forUser` | 5 roles | Alcance de datos | P = viticultor; W por pivote; S por pool o cadena | Cualquier cambio altera la visibilidad de 5 roles (D-3) | `PlotPolicyTest` + TST-8, TST-10 |
| `PlotPolicy` / `PlotPlantingPolicy` | 5 roles | Permisos | W solo *ghosts*; admin de solo lectura | Las acciones que no consultan la Policy la saltan (ROL-15) | `PlotPolicyTest`, `PlantingPolicyTest`, `ReadOnlyAdminSharedWritesTest`, TST-4 |
| `HarvestPolicy` | 5 roles | Permisos | `manageAsWinery` solo bodega; supervisor de solo lectura | Fusionar ramas V/W | TST-8 (hoy 0) |
| `Plots\*` | 5 roles | Vista y lógica | Ternarios de redirección por rol; validación de cepas | ROL-6, ROL-12, ROL-15 | TST-4 |
| `Clients\*` | V, P, W, admin (+S en ruta) | Vista y lógica (`user_id`) | `ClientPolicy` excluye S (G-7) | Lista duplicada para P (ROL-10) | Faltan Show/Edit/Insights |
| `Winery\FieldActivities\Index` | W, P, V | Lógica | `notebook_access`; P añade lo propio | Bajo; ya distingue los 3 roles | Falta test por rol |
| `Winery\Meteorology` / `Producer\Meteorology` | V, W / P | Fork 0,95 | Ninguna | Bajo: enrutar P a la clase original | `Producer/MeteorologyTest` (existe) |
| `Settings` V / P | V / P | Fork Blade 0,95 | Pestaña `compra_uva_externa` | Medio (Verifactu, firma) | Falta |
| `Invoices` V / P y traits | V / P | Fork parcial | `producer_sale` mixta | Alto (fiscal) | `MixedInvoiceEditTest`, `InvoiceNumberingTest` |
| `OnboardingChecklist` ×4 | V, P, W, S | Fork | Pasos por rol | Bajo | Falta |
| `Viticulturist\RemoteSensing\*` | V, P, W (+5 roles vía `plots.show`) | Vista y lógica | Puerta `remote_sensing` solo en las rutas | Exponer la puerta en tarjetas embebidas (H) | 1 test |
| Notificaciones con `route('viticulturist.*')` | V, P, soporte | Enlaces | — | El producer cae en el panel V; el admin recibe 403 | Falta |
| `RequireWinery` / `RequireSupervisor` | V, P (solo en `/viticulturist`) | Puertas | No aplican en `producer.*` | El destino `viticulturist.dashboard` | TST-5 |
| API `/api/v1/viticulturist` | V, P | Lógica y permisos | — | Sin puerta de plan (H-5) y fuera del CI | TST-6 |
| `ProducerMenu` ← secciones de `ViticulturistMenu`/`WineryMenu` | P | Navegación | Indicador `locked` | Ítems de pago sin candado (ROL-10) | `NavigationMenuTest` |

## 5. Candidatos de alto impacto y bajo riesgo

1. **Contrato de `indexRoute()` (C-1, ya aprobado en orden en global/09 §4) + TST-1.** La opción más pequeña es que `Viticulturist\Abstract{Create,Edit}::resolveIndexRoute()` quite el prefijo `viticulturist.` antes de componer el nombre (2 ficheros), en lugar de editar 34. Corrige ROL-2, incluido el rebote de `MarketedHarvests`. También es requisito previo para decidir ROL-1.
2. **Autorización en las dos escrituras de Plots (ROL-15) + TST-4.** Añadir `can('update', $planting->plot)` en `Plantings\Index::toggleActive` y filtrar por `update` en `generateAllMapsForMunicipality`: unas pocas líneas que cierran el residuo de G-3 y una escritura sobre datos ajenos en 5 roles.
3. **Ejecutar la suite `Api` en CI (TST-6).** Es una línea de YAML. Antes hay que medir en local si la suite está en verde: no se ha medido entera y ya se conoce un fallo preexistente (detalle y estado en [10](10-roadmap-consolidacion.md) §3.1.1).

Siguientes candidatos: TST-5 (middlewares de plan), enrutar `producer.meteorology.index` a `Winery\Meteorology\Index` y borrar el fork, y borrar el duplicado `web.php:224-226` (ROL-11).

## Límites de esta auditoría

- **Estático.** No se ha ejecutado ningún test, ni tinker, ni la aplicación, ni consultas a la base de datos. El único comando de la aplicación fue `php artisan route:list --json`, que arranca el framework para listar rutas. Todo lo marcado «efecto» o «rebota» se ha deducido leyendo la cadena de código.
- **Heurísticas.** La cobertura por clase busca el FQCN o el nombre de ruta en `tests/`, y no detecta usos dinámicos ni componentes por alias de cadena. Las «acciones sin test» se basan en `->call('método'` sobre el FQCN: las acciones heredadas (`AbstractActivityIndex::delete`) y las de traits se descontaron a mano. La similitud es por líneas: el código reordenado puntúa menos.
- **No verificado:** los datos reales (si los producers tienen vínculos como viticultor, lo que condiciona el rebote de ROL-2); el comportamiento de Livewire 3.7 con propiedades de modelo; las ~25 Policies de bodega; si la app móvil depende de la divergencia web/API (ROL-8, ROL-13); y la intención funcional de ROL-1, ROL-5, ROL-6 y de la inversión de plan en `Harvests`.
- Las **vinculaciones F1-2** (`Api/Winery/ViticulturistController.php`, `Services/Link*` y `tests/Feature/Links/*`) se leyeron solo por grep y quedan fuera de alcance (su estado está en [10](10-roadmap-consolidacion.md) §7). Las cifras de `tests/Feature/Api` incluyen `ViticulturistLinkRequestTest.php`, entonces no versionado.
- Las referencias de línea corresponden a `864d5dee` más el árbol de trabajo actual; confírmalas antes de actuar.
