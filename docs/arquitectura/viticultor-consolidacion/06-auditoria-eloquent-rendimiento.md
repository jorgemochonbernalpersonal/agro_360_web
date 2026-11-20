# 06 · Auditoría Eloquent, consultas, cachés, jobs e integridad — rol viticultor

> Estado: auditoría de solo lectura (2026-11-19) · rama staging · HEAD 864d5dee · no se ha ejecutado código, tests ni consultas.

Documentos previos que este amplía (no se repiten): [01 Radiografía](../01-radiografia-viticultor.md) (§F Rendimiento, T3, T4) · [04 Arquitectura objetivo §7](../04-arquitectura-objetivo.md) · [06 Fase 0](../06-fase0-seguridad.md) (S-2) · [07 Tareas independientes](../07-tareas-independientes.md) (§1 `memory_limit`) · [global/03](../global/03-componentes-y-servicios.md) · [global/05 (G-34)](../global/05-problemas-encontrados.md) · [global/10](../global/10-verificacion-capas-muertas.md).

**Método.** Lectura de `app/`, `routes/`, `database/migrations/`, vistas y del código de `vendor` que fija el comportamiento (Laravel 12.43.1, Livewire 3.7.3). Únicos comandos: `php artisan event:list` y `php artisan route:list` (solo lectura). **L** = confirmado leyendo; **H** = hipótesis cuyo coste real depende del volumen de datos o del plan de ejecución, que no se ha medido. No hay tiempos: nada se ha cronometrado.

**Dos mecanismos que explican varios hallazgos (L):**

- Livewire 3.7.3 rehidrata una propiedad `Model` con `newQueryForRestoration($key)->firstOrFail()` **sin sus relaciones** (`vendor/livewire/livewire/src/Features/SupportModels/ModelSynth.php:65`) y una `EloquentCollection` con una consulta por ids, también sin relaciones (`EloquentCollectionSynth.php:66-72`). Todo `->load()` hecho en `mount()` se pierde en la segunda petición y la vista vuelve a cargar cada relación de forma perezosa.
- `Model::preventLazyLoading()` solo está activo fuera de producción (`app/Providers/AppServiceProvider.php:166`) y Laravel solo marca los modelos que llegan en un resultado de más de una fila (`vendor/.../Eloquent/Builder.php:472-474`). En producción los N+1 son silenciosos; en local solo explotan si hay ≥2 filas, que los tests rara vez crean.

## 0. Resumen

1. **Caché geográfica sin usuario (RND-19, L):** los filtros CCAA/provincia/municipio de `Plots\Index` se cachean 24 h con una clave común a todos los usuarios y roles. El primero que entra fija lo que ven los demás.
2. **Caché de bodegas obsoleta tras desvincular (RND-20, L):** `user_{id}_wineries` (1 h) no se invalida al borrar `WineryViticulturist`; `UserRegistrationService` la usa para vincular sub-viticultores nuevos.
3. **Doble listener (G-34) confirmado por lectura (RND-29, L):** `GrantBetaAccessOnVerification` se ejecuta dos veces por verificación → dos `WelcomeToAgro365`.
4. **Stock fitosanitario sobreconsumido al editar una dosis (RND-30, L):** al subir la dosis se descuenta la dosis total otra vez, no la diferencia.
5. **Escrituras en lecturas:** `getOrCreateActiveForYear` sigue en 39 sitios (14 `mount()` de listados, 1 `render()`, 2 GET de API) y **reactiva** la campaña del año desactivando la elegida por el usuario (RND-18). Ver una parcela además consulta APIs externas y **escribe** NDVI (posiblemente estimado) que dispara alertas (RND-14).
6. **Rendimiento:** los peores patrones por interacción son `Plots\Show` (transacción con bloqueo y ~15 cargas perezosas por cada interruptor `wire:model.live`), `Calendar` (~30 consultas por cambio de mes) y el formulario de tratamiento (10 campos `wire:model.live`). Ninguno está medido.

## 1. Modelos y relaciones

| ID | Hallazgo | Evidencia | Nivel |
|---|---|---|---|
| RND-1 | `PlotQueryBuilder::forViticulturist` combina 4 ramas con `OR` (igualdad + 3 `IN (subconsulta)`, dos con autojoin de `winery_viticulturist`). MariaDB no aplica semi-join a subconsultas dentro de un `OR`, así que es probable un recorrido de **toda** la tabla `plots` (todos los inquilinos). Se usa 53 veces (39 en Livewire); `Plots\Index::render` lo ejecuta hasta 8 veces por render | `app/Models/Builders/PlotQueryBuilder.php:71-115`; `app/Livewire/Plots/Index.php:78,153-160,164` | L (estructura) / H (coste) |
| RND-2 | `scopeForViticulturist` está copiado e **idéntico** en 22 modelos (`CueExport` usa `whereHas`). No tiene coste de rendimiento; el trait sigue pendiente de la decisión A4 | `grep "function scopeForViticulturist" app/Models` | L |
| RND-3 | Ningún modelo declara `$with`, `$appends` ni `$withCount` (correcto). Los accesores que consultan están protegidos por agregados (`Plot` `oldest_planting_year`/`total_vines` :252-277; `Machinery::activities_count` :107-112). `Plot::getTrainingSystemNamesAttribute` (:282-292) consulta siempre, pero no tiene consumidores. `PlotGeometry::getWktCoordinates()` lanza **una consulta por geometría** (`ST_AsText`) aunque la geometría ya venga precargada | `app/Models/Plot.php`; `app/Models/PlotGeometry.php:160-172` | L |
| RND-4 | Solo `InvoiceItem` usa `SoftDeletes`. `PlotObserver::deleted/restored/forceDeleted` están vacíos y los dos últimos nunca se disparan. `Plot::scopeForUser` (:426-429) queda tapado por el builder (doc 04 §7) | `app/Observers/PlotObserver.php:48-67` | L |

## 2. Consultas en Livewire

| ID | Componente | Problema | Evidencia | Nivel |
|---|---|---|---|---|
| RND-5 | `Plots\Show` (compartido) | `render()` llama a `getOrCreateActiveForYear` en **cada** petición, y `mount()` ya lo había llamado: 2 transacciones con `lockForUpdate` por GET. Tres interruptores `wire:model.live` provocan una ida y vuelta: `$plot` llega sin las 9 relaciones de `mount()`, la vista recarga de forma perezosa ~12 relaciones, y `multiplePlotSigpacs` hace N+1 (`plotGeometry`, `sigpacCode`) + 1 `ST_AsText` por fila | `app/Livewire/Plots/Show.php:57-67,189,193-207,222`; `resources/views/livewire/plots/show.blade.php:84-101,183-199,261-305,608,640,650` | L |
| RND-6 | `Calendar` (+ `WithCalendar*`) | Cada `previousMonth`/`nextMonth`/`selectDate` recalcula: 9 `COUNT` separados, ~10 consultas de eventos (con `catch` vacío), actividades del mes, próximas y recientes (5–6 relaciones cada una), parcelas con todas las columnas, campañas y `Campaign::find`. Son ~30 consultas. `selectDate` añade otras ~10 en `getEventsForDate`, que vuelve a calcular el periodo entero de un día | `app/Livewire/Viticulturist/Calendar.php:131-181,90-108`; `app/Livewire/Concerns/WithCalendarEvents.php:19-197`; `WithCalendarActivities.php:11-65` | L |
| RND-7 | `DigitalNotebook\CreatePhytosanitaryTreatment` | 10 campos `wire:model.live`, incluidos los numéricos `dose_per_hectare`, `area_treated` y `wind_speed`, sin `blur`. Cada ida y vuelta vuelve a consultar productos, plagas y aplicadores, más `renderData()` (parcelas, cuadrillas, maquinaria, campaña, viticultores, trabajadores): ≈10 consultas. `availablePlantings` es una `EloquentCollection` pública que pierde `grapeVariety` → N cargas perezosas | `.../create-phytosanitary-treatment.blade.php:14,33-36,79,142,148,215,295,364,392,427,450`; `CreatePhytosanitaryTreatment.php:171-179`; `AbstractActivityForm.php:64-74,79-113,288-298` | L |
| RND-8 | `PacComplianceDashboard` | Con `timeRange='all'` carga **todas** las actividades del usuario con 9 relaciones, sin límite. En `calculateHarvestMetrics`, por cada cosecha: `$harvest->activity` perezoso + `$activity->plot` + 1 consulta del último tratamiento ≈ 3 consultas por cosecha. Los productos se cargan enteros para contarlos | `PacComplianceDashboard.php:73-82,119,190`; `app/Services/Validators/WithdrawalPeriodValidator.php:28-49` | L |
| RND-9 | `Harvests\Index` | Cada pulsación de búsqueda (debounce 300 ms) o cambio de filtro repite 7 consultas y la agregación en PHP de 5 fuentes. La búsqueda se hace en PHP después de cargarlo todo. Está acotado por añada y viticultor | `app/Livewire/Viticulturist/Harvests/Index.php:57-250`; `harvests/index.blade.php:56,389,396` | L / H (volumen) |
| RND-10 | `FinancialStats` | La subconsulta `MAX(id) … GROUP BY harvest_id` recorre `harvest_stocks` **entera** (todos los inquilinos) en cada cambio de `selectedYear`. `$harvests` carga todas las añadas del usuario con relaciones anidadas. Seis `whereYear('invoice_date')` impiden usar rangos de índice | `FinancialStats.php:145-158,34,57,73,106,118,185` | L / H |
| RND-11 | `Plots\Index` (compartido) | Precarga `plotGeometry` (columna geométrica binaria) para las 12 tarjetas, pero la vista solo comprueba `plot_geometry_id`. Hace 6 consultas de estadísticas, cada una con el `OR` de RND-1. El `distinct()` sobra (no hay joins) y obliga a contar sobre una tabla derivada. Colateral funcional: `viticulturist:id,name` no trae `role`, así que el accesor `wineries` devuelve vacío y el nombre de la bodega no aparece nunca | `Plots/Index.php:102,112-115,147,153-161`; `plots/index.blade.php:181-186`; `HasHierarchy.php:143-147` | L |
| RND-12 | `Dashboard`, `PlantingsDashboard` | Solo se cargan una vez (sin interacción). `Plot::forUser()->get()` trae todas las columnas para contar y sumar (`Dashboard.php:29-48`); `whereMonth/whereYear(created_at)` (:56-57); `sigpacCodes()->exists()` sobre la primera parcela (:137). `PlantingsDashboard` hidrata tratamientos con plaga y producto solo para contarlos (:87-93) | (ver celda) | L |
| RND-15 | `OnboardingChecklist` | En cada visita al dashboard, aunque el onboarding esté completo: 4 `firstOrCreate` (con INSERT en la primera visita), comprobaciones `exists()`, `count` y otros 4 `getOrCreate` ≈ 8–12 consultas | `OnboardingChecklist.php:29-58,148-173` | L |
| RND-13 | `remote-sensing` | `PlotWeatherCard` y `PlotNdviCard` (dentro de `Plots\Show`) llaman a servicios externos de forma **síncrona** en `mount()`: 4 llamadas, cada una con `Http::timeout(30)`. No hay ningún `#[Lazy]` en la app. `RemoteSensing\Dashboard::requestDataForDate` llama a Copernicus dentro de la petición (timeouts de 20 + 60 s). En `ExecutiveDashboard`, `public array $mapData` lleva el WKT de todas las parcelas en el snapshot de cada ida y vuelta | `show.blade.php:511,514`; `PlotWeatherCard.php:30-90`; `WeatherService.php:153,225,287`; `RemoteSensing/Dashboard.php:277-278`; `CopernicusSentinel2Service.php:125,214`; `ExecutiveDashboard.php:37,254-290` | L |
| RND-16 | `Personal\UnifiedIndex` | El N+1 en Blade (`COUNT` por viticultor) sigue presente | `resources/views/livewire/viticulturist/personal/unified-index.blade.php:130-132` | L |

**RND-17 (correcto):** `AbstractActivityIndex::render` (paginación + 1 agregado `SUM(CASE…)`, `AbstractActivityIndex.php:113-170`) y `DigitalNotebook` (estadísticas en una sola consulta, `AgriculturalActivityRepository.php:35-62`).

## 3. Escrituras en peticiones de lectura

`Campaign::getOrCreateActiveForYear()` (`app/Models/Campaign.php:132-187`) abre una transacción, hace `SELECT … FOR UPDATE` y puede **activar** o **crear** filas. Recuento en HEAD: **39 llamadas** (sin contar la definición):

| Contexto | Nº | Sitios |
|---|---|---|
| `mount()` de listados (GET) | 14 | `Calendar:47`, `DigitalNotebook:35`, `CampaignDocuments/Index:43`, `CampaignSign/Index:40`, `{ContainerReturns,EnergyUsages,FertilizationPlans,HarvestByproducts,HarvestDeclarations}/Index`, `MarketedHarvests/Index:22`, `PlotEnvironments/Index:17`, `ResidueAnalyses/Index:19`, `ResidueManagements/Index:19`, `Warehouse/Index:61` |
| `mount()` de altas (GET) | 11 | `AbstractActivityForm::mountCreate:122`, `CreateHarvest:34`, `{ContainerReturns,EnergyUsages,FertilizationPlans,HarvestByproducts,HarvestDeclarations,PlotEnvironments,ResidueAnalyses,ResidueManagements,WaterConcessions}/Create` |
| `render()` / carga | 2 | `Plots/Show.php:189` (**cada** petición) y `:222` (`loadEnvironment` desde `mount`) |
| API GET | 2 | `Api/Viticulturist/CampaignController::active:34` (`GET campaigns/active`), `ComplianceController::index:27` (`GET compliance`) |
| Escrituras legítimas | 7 | 4 `store` de la API (EstimatedYield, Notebook, ResidueAnalysis, ResidueManagement), `Api/Winery/GrapeReceptionController:103`, `Plots/Show::saveEnvironment:93`, `Producer/Harvest/PromoteToReception:150` |
| Infraestructura | 3 | `UserObserver:20,58`, `GrapeReceptionService:29` |

**RND-18 (L / H).** Efectos además del coste:

- **Cambia el estado al navegar.** Si la campaña del año existe pero está inactiva, la activa y desactiva las demás (`Campaign.php:150-158`, `activate()` :116-124). Un usuario que activó a mano la campaña anterior (`Campaign\Index::toggleActive`) la pierde al abrir cualquiera de los 14 listados.
- **Posible bloqueo mutuo (H).** El `SELECT … FOR UPDATE` sin fila toma un bloqueo de hueco en `campaigns_user_year_idx`. Dos primeras peticiones concurrentes del mismo usuario (dos pestañas, prefetch de `wire:navigate`) pueden bloquearse al hacer el `INSERT`. El `catch` devuelve `null` (:177-186) y la pantalla redirige con «No se pudo obtener la campaña activa».
- **Sin red de seguridad en BD.** No hay `UNIQUE(viticulturist_id, year)` (`2025_12_17_103333_create_campaigns_table.php:27-29`; `CampaignService.php:19-23` comprueba y luego inserta).

**Otras escrituras en GET (L):**

- **RND-14:** `PlotNdviCard::mount` (:29-50) → `NasaEarthdataService::getLatestData($plot, false)` (:73-91). Si no hay fila de hoy, llama a ORNL/NASA o genera datos **estimados** y los **guarda**. Eso dispara `PlotRemoteSensingObserver::saved` (:17-56), que notifica a los usuarios con umbral, también con NDVI estimado.
- `OnboardingChecklist` (RND-15).

## 4. Cachés

| Clave | Dónde | TTL | ¿Usuario en clave? | Invalidación | Valoración |
|---|---|---|---|---|---|
| `filter_plots_autonomous_communities`, `…_provinces_{ca}`, `…_municipalities_{prov}` (y `filter_*` en `Sigpac\CodesIndex`) | `Concerns/WithGeoFiltering.php:21,39,58`; prefijo `Plots/Index.php:26-29` | 24 h | **No** (se calcula con `Plot::forUser(Auth::user())`) | Ninguna | **RND-19 (L)** fuga entre inquilinos y roles + filtros erróneos |
| `user_{id}_wineries`, `user_{id}_supervisor` | `Traits/HasHierarchy.php:106,152` | 3600 s | Sí | `User::saved` (`User.php:339-340`); `SupervisorViticulturist.php:83-84`. **No** al crear o borrar `WineryViticulturist` (solo `has_winery`, `WineryViticulturist.php:263-268`) | **RND-20 (L)** |
| `viticulturists_visible_{id}` | `Concerns/WithUserFilters.php:59` | 300 s | Sí | Ninguna | **RND-21 (L)** guarda modelos `User` completos de **otros** usuarios |
| `executive_dashboard_summary_{plotId}` | `RemoteSensing/ExecutiveDashboard.php:120-140` | 300 s | No | `refreshData`/`generateData` (:161,187) | **RND-22 (L)**, ver veredicto |
| `municipality_geometries_{mun}_user_{id}` | `MunicipalityMapController.php:36-40` | 24 h | Sí | Ninguna real: los modelos olvidan `plot_geometries_{plotId}` (`MultipartPlotSigpac.php:55-65`, `PlotGeometry.php:221`), clave que solo usa el `PlotMapController` muerto | **RND-23 (L)** mapa obsoleto 24 h |
| `dashboard_alerts_{id}` | `DashboardAlertsService.php:24` | 300 s | Sí | Ninguna | **RND-24** aceptable (textos `__()` fijados en el idioma de la primera petición) |
| `vit_dashboard:{id}:{año}` (API) | `Api/Viticulturist/DashboardController.php:22-25` | 60 s | Sí | Solo `store`/`destroy` de la API (`NotebookController.php:224-227`), no `update` ni Livewire | **RND-24** aceptable por TTL |
| `nav_badge_notebook_access_{id}`, `nav_onboarding_pending_{id}`, `nav_badge_support_{id}` | `Navigation/ViticulturistMenu.php:43,135,291` | 60–120 s | Sí | Eventos de `NotebookAccessRequest.php:90`, `PlotObserver.php:27`, `SupportTicket.php:256`, `OnboardingChecklist` | Correcto |
| `weather_/forecast_/soil_/solar_{plotId}`, `ornl_modis_{plotId}` | `WeatherService.php:38-107`; `NasaEarthdataService.php:380-421` | 1–24 h | No (dato público por coordenadas) | `forceRefresh` | Correcto |

- **RND-19 (L).** Lo calcula el primer usuario que abre `Plots\Index` (un admin ve todas las parcelas) y se sirve 24 h a todos. Expone nombres de CCAA, provincias y municipios donde otros tienen parcelas, y oculta las del usuario actual. No hay test. **Mejora:** incluir `Auth::id()` en `geoCachePrefix()` u omitir la caché (son 3 consultas baratas).
- **RND-20 (L).** Durante la hora siguiente a desvincular una bodega:
  - `UserRegistrationService.php:118` (`$creator->wineries->first()`) **vincula el sub-viticultor nuevo a una bodega que ya desvinculó al creador**.
  - `WineryViticulturist::scopeVisibleTo/isVisibleTo` (:155,247), `Personal\UnifiedIndex:80` y `Viticulturists\Create:30,41,90` usan datos caducados.

  **Mejora:** olvidar `user_{viticulturist_id}_wineries` (y `viticulturists_visible_*` de los afectados) en el mismo `$flush` de `WineryViticulturist::booted`.
- **RND-21 (L contenido / H exposición).** `->with('viticulturist')` serializa modelos `User` enteros (hash de `password`, `remember_token`, `sif_cert_password` cifrado; `$hidden` no se aplica al serializar el objeto) en la tabla `cache` (`config/cache.php:18,42-48`) o en Redis. Lo mismo hace `user_{id}_supervisor`. En cambio, `user_{id}_wineries` ya limita las columnas (`HasHierarchy.php:166-169`). **Mejora:** guardar solo `id` y `name`.
- **Veredicto sobre la caché sin usuario de `ExecutiveDashboard` (RND-22):**
  - **No sirve datos de otro usuario.** La lectura va detrás de `findOwnedPlot()` (:213), introducido en S-2, y el contenido solo depende de la parcela: el umbral de cada usuario no interviene.
  - **La comparten varios usuarios legítimos.** `forViticulturist` da acceso a la misma parcela al dueño, al padre y a los viticultores de la misma bodega (RND-1), así que la clave compartida es coherente con la autorización actual.
  - **Residuo:** `last_update` guarda un `diffForHumans()` (:138) en el idioma de la primera petición y congelado 5 min.
  - **Riesgo latente:** si cambia el alcance de `forUser`, revisar la clave (ya señalado en doc 06 §5).
- **RND-25 (L).** `RemoteSensingCacheService::clearAll()` usa `Cache::tags` (:223-226), que el almacén `database` no admite. Hoy no tiene llamadas: es una trampa latente.

## 5. Jobs y colas

| Job | Despacho | tries / backoff / timeout | Unicidad | `failed()` | Observación |
|---|---|---|---|---|---|
| `UpdatePlotSentinel2Job` | `ExecutiveDashboard::generateData:176-185` (1 por recinto y clic), `UpdateAllPlotsRemoteSensingCommand:60` | 3 / 120 / 90 | **No** | Sí (log) | **RND-26** |
| `UpdatePlotNdviJob` | `RemoteSensing/Dashboard::requestInitialData:304`, `UpdateNdviCommand:81`, `UpdateAllPlotsNdviJob:51` | 3 / 60 / 120 | **No** | Sí | **RND-26** |
| `UpdateAllPlotsNdviJob` | `UpdateNdviCommand:130` | 1 / – / 600 | No | Sí | Carga todas las parcelas activas con `get()` (:35-39); escalona 5 s |
| `GenerateOfficialReportJob` | `OfficialReports/Create:170`, `WithOfficialReportBatch:46` | 3 / [60,120,300] / 600 | No | Sí (marca `failed`) | **RND-28 (H)**: no comprueba `processing_status` antes de regenerar (:37-70); `ini_set('memory_limit')` persistente (doc 07 §1) |
| `GeocodePlotJob` | `PlotObserver:87` con `afterCommit()` | por defecto | Caché negativa | No | Correcto |
| `ExportDataJob`, `GenerateReportJob`, `SendBulkNotificationsJob`, `GenerateRemoteSensingDataJob`, `ProcessSatelliteImageJob` | **Ninguno** | — | — | — | Muertos (global/10 §1) |

- **RND-26 (L).** Un doble clic en «Generar datos» encola 2·N trabajos. Cada uno vuelve a llamar a Copernicus y descuenta cupo (`incrementCopernicusUsage(5)`, `CopernicusSentinel2Service.php:81`). El almacenamiento sí es idempotente gracias al `UNIQUE(plot_id, multipart_plot_sigpac_id, image_date, image_source)` (`2026_03_15_021431_…:18-21`). **Mejora:** `ShouldBeUnique` con `uniqueId = plotId:sigpacId` y `uniqueFor` de unos minutos.
- **RND-27 (L).** El worker se programa así: `queue:work --max-time=50` cada minuto con `withoutOverlapping(2)` (`routes/console.php:9-13`). El argumento son **minutos**, no horas como dice el comentario. Con jobs de 600 s se solapan workers. Con la cola `database` no duplica trabajo, porque `retry_after = 660` supera el `timeout` mayor y `after_commit = true` (`config/queue.php:43-47`). Solo hay que corregir el comentario.

## 6. Observers y eventos

**RND-29 · G-34: confirmado por lectura (L), no ejecutado.**

- **Qué muestra `event:list`.** `App\Listeners\X` y `App\Listeners\X@handle` aparecen bajo `Verified`, `Login` y los cuatro eventos muertos; `SendEmailVerificationNotification` aparece dos veces bajo `Registered`.
- **Origen de las dos entradas.**
  - `Application::configure()` llama a `withEvents()` (`vendor/.../Foundation/Application.php:243`), que registra el `EventServiceProvider` del framework (`ApplicationBuilder.php:98-117`). Ese proveedor descubre `app/Listeners`, porque `shouldDiscoverEvents()` solo es verdadero para la clase base (`Support/Providers/EventServiceProvider.php:136-139`).
  - `app/Providers/EventServiceProvider.php:29-65` vuelve a declararlos en `$listen`. Su `shouldDiscoverEvents()=false` solo afecta a esa subclase.
- **Por qué se ejecutan las dos.** `Dispatcher::listen` añade sin deduplicar (`Events/Dispatcher.php:130`) y ambas cadenas se resuelven a `[Clase, 'handle']` (`:545-547`, `Str::parseCallback`).
- **Efecto.**
  - `GrantBetaAccessOnVerification` corre dos veces por cada `Verified` (`routes/auth.php:27`, `Api/AuthController.php:107`) → **dos `WelcomeToAgro365`** (`ShouldQueue`). `grantBetaAccess()` no se duplica porque está protegido por `isBetaUser()`.
  - `EnsureViticulturistSelfRecord` está vacío: inocuo.
  - El duplicado de `Registered` no tiene efecto: la app no lanza `Registered`.
- **Mejora.** `->withEvents(discover: false)` en `bootstrap/app.php` o retirar de `$listen` los listeners vivos. Debe ir con un test que dispare `Verified` y cuente las notificaciones.

| ID | Observer / flujo | Problema | Evidencia | Nivel |
|---|---|---|---|---|
| RND-30 | `PhytosanitaryTreatmentObserver::updated` | Si la dosis sube, `adjustStockForTreatment` llama a `consumeStock($treatment)`, que descuenta **`total_dose` completo** y no la diferencia. No hay test del camino `updated` (el fichero de test solo cubre `created`). `consume()` lee y escribe sin `lockForUpdate` → actualización perdida con tratamientos concurrentes (H) | `app/Observers/PhytosanitaryTreatmentObserver.php:25-31,50,101-103`; `ProductStock.php:104-121`; `tests/Feature/PhytosanitaryTreatmentObserverTest.php:35,90,142` | L |
| RND-31 | API `NotebookController::store` | Crea la actividad, el detalle y el consumo de stock (vía observer) **sin transacción**, mientras que Livewire usa `NotebookActivityService` dentro de `DB::transaction` → registros parciales si falla el detalle | `Api/Viticulturist/NotebookController.php:106-137,231`; `app/Services/NotebookActivityService.php:16,29` | L |
| RND-32 | `Plots\Edit::confirmUpdate` | Borra en bloque `MultipartPlotSigpac::where(...)->delete()` y se salta los eventos del modelo: no recalcula el centroide del municipio ni invalida la caché | `app/Livewire/Plots/Edit.php:176`; `MultipartPlotSigpacObserver.php:22-25`; `MultipartPlotSigpac.php:62-65` | L |
| — | `MultipartPlotSigpacObserver::created` | Recalcula `AVG(ST_Y/ST_X)` de todas las parcelas del municipio, de forma síncrona y por cada vínculo creado | `MultipartPlotSigpacObserver.php:27-52` | H (coste) |
| — | Observers con notificaciones (`HarvestObserver:199,260`, `PlotRemoteSensingObserver:53`) | Con `after_commit=true` las notificaciones encoladas esperan al commit (correcto). Las 14 clases de observer se registran una sola vez | `config/queue.php:47`; `event:list` | L |

## 7. Esquema

| ID | Tabla(s) | Hallazgo | Evidencia | Nivel |
|---|---|---|---|---|
| RND-33 | `plots`, `agricultural_activities`, `campaigns` | **Índices redundantes** según las migraciones: `plots.viticulturist_id` ×3 + `(viticulturist_id, active)` ×2 con nombres distintos; `agricultural_activities`: `idx_aa_plot/type/date` duplican los del `create`, y además `plot_id`, `viticulturist_id`, `campaign_id` y `activity_date` son prefijos de compuestos. La tabla más escrita mantiene ~17 índices | `2025_12_16_181532:30,36`; `2025_12_17_150000:17,20`; `2025_12_17_220419:22-42`; `2025_12_31_165000:24-28`; `2026_02_15_174423:21-38`; `2025_12_17_095118:31-34` | L (DDL) / H (estado real) |
| RND-34 | `agricultural_activities` | Índice candidato `(viticulturist_id, activity_type, activity_date)` para los 9 listados del cuaderno (`forViticulturist + ofType + is_locked + ORDER BY activity_date DESC LIMIT 12` y su agregado), que hoy usan `(viticulturist_id, activity_date)` filtrando por tipo. No existe esa combinación. **Solo** tras `EXPLAIN` con volumen real y compensado con RND-33 | `DigitalNotebook/AbstractActivityIndex.php:117-160` | H |
| RND-35 | `campaigns` | Sin `UNIQUE(viticulturist_id, year)`; la unicidad depende de la comprobación en aplicación y del bloqueo de RND-18 | `create_campaigns_table.php:27-29`; `CampaignService.php:19-23` | L / H (duplicados existentes) |
| RND-36 | FK hacia `campaigns` y `plots` | Borrar una campaña solo está bloqueado si tiene actividades o aforos (`Campaign/Index.php:64-88`), pero **13+ tablas regulatorias caen en cascada**: `harvest_declarations`, `marketed_harvests`, `residue_analyses/managements`, `campaign_documents`, `phytosanitary_container_returns`, `fertilization_plans`, `energy_usages`, `phenology_observations`, `plot_environments`, `harvest_byproducts`… `pac_declaration_items.plot_id` → `cascadeOnDelete` mientras la cabecera guarda totales (`2026_03_07_234000:18-19,30`); `plot_audit_logs` se borra con la parcela (`2025_12_25_105238:16`). `agricultural_activities.plot_id` sin `onDelete` (RESTRICT) protege el cuaderno | `grep constrained('campaigns')` en `database/migrations` | L (definición) / H (frecuencia) |
| RND-37 | `plot_environments` (F-3) | **Estado en HEAD:** `PlotEnvironments\Create` usa `updateOrCreate` sobre `(campaign_id, plot_id)`, que coincide con `unique_campaign_plot_env` → el duplicado secuencial ya no da 500; queda la carrera de un doble envío (H). `Plots\Show::saveEnvironment` usa otra clave (con `viticulturist_id`) y no comprueba `can('update')` (solo `hasViticulturistAccess`): **derivar a seguridad** | `PlotEnvironments/Create.php:63-70`; `2026_02_22_300007:35`; `Plots/Show.php:79-101` | L |
| RND-38 | columnas `nullable` | `agricultural_activities.campaign_id` es `nullable` y `QuickEntry` puede escribir `null` → la actividad no aparece en listados ni estadísticas filtrados por campaña. `plots.viticulturist_id` es `nullable` con `nullOnDelete` → si se borra el usuario, la parcela queda huérfana y solo la ve el admin | `2025_12_17_103345:16`; `QuickEntry.php:61`; `AgriculturalActivityRepository.php:37-38`; `2025_12_16_181532:22,30` | L |

## 8. Tabla priorizada

| ID | Área | Archivo:línea | Problema | Evidencia | Mejora propuesta | Impacto esperado | Riesgo | L/H |
|---|---|---|---|---|---|---|---|---|
| RND-19 | Caché / seguridad | `Concerns/WithGeoFiltering.php:21,39,58` | Clave sin usuario, 24 h | Prefijo fijo `filter_plots` | Usuario en la clave o sin caché | Alto (fuga + filtros correctos) | Bajo | L |
| RND-20 | Caché / integridad | `Models/WineryViticulturist.php:263`; `UserRegistrationService.php:118` | `wineries` caducada 1 h tras desvincular | Solo se olvida `has_winery` | Olvidar `user_{vid}_wineries` en el mismo `$flush` | Alto (vínculos erróneos) | Bajo | L |
| RND-30 | Observer / stock | `PhytosanitaryTreatmentObserver.php:101-103` | Sobreconsumo al subir la dosis | `consumeStock` usa `total_dose` | Consumir la diferencia + test | Alto (stock correcto) | Medio | L |
| RND-29 | Eventos | `bootstrap/app.php:10`; `Providers/EventServiceProvider.php:29-65` | Listeners dobles | `event:list` + `Dispatcher.php:130` | `withEvents(false)` + test | Medio (correo duplicado) | Bajo | L |
| RND-18 | Escrituras GET | `Models/Campaign.php:132-187` (39 llamadas) | Bloqueo + INSERT/activación al navegar | §3 | `Campaign::activeFor()` de solo lectura (doc 04 §7) | Alto (estado estable, sin bloqueos) | Medio | L/H |
| RND-14 | Escrituras GET / latencia | `PlotNdviCard.php:29-50`; `NasaEarthdataService.php:73-91` | Llamada externa + escritura + alertas al ver una parcela | §3 | Separar lectura y obtención; obtener solo vía job | Alto | Medio | L |
| RND-13 | Latencia | `PlotWeatherCard.php:30-90` | 4 HTTP síncronos en `mount` | `Http::timeout(30)` | `#[Lazy]` en las tarjetas | Alto (página de parcela) | Bajo | L |
| RND-31 | Transacciones | `Api/.../NotebookController.php:106-137` | Escrituras parciales | Sin `DB::transaction` | Reutilizar `NotebookActivityService` | Medio | Bajo | L |
| RND-36 | Esquema | `Campaign/Index.php:64-88`; FK cascade | Borrado de registros regulatorios | 13+ cascadas | Ampliar la guarda de borrado (sin migrar) | Alto (integridad legal) | Bajo | L/H |
| RND-21 | Caché / datos sensibles | `WithUserFilters.php:59`; `HasHierarchy.php:106` | Usuarios completos en caché | `with('viticulturist')` | Cachear `id`/`name` | Medio | Bajo | L/H |
| RND-26 | Jobs | `ExecutiveDashboard.php:176-185`; `UpdatePlotSentinel2Job.php:18` | Duplicados por clic | Sin `ShouldBeUnique` | `ShouldBeUnique` + `uniqueFor` | Medio (cupo Copernicus) | Bajo | L |
| RND-5 | Livewire | `Plots/Show.php:189,193-207` | Transacción + ~15 cargas perezosas por interruptor | §2 | Campaña resuelta en `mount` (id), `loadMissing` en `render`, WKT en 1 consulta | Alto en esa pantalla | Bajo | L |
| RND-6 | Livewire | `Calendar.php:157-167`; `WithCalendarEvents.php:191-197` | ~30 consultas por interacción | 9 `COUNT` | 1 `GROUP BY activity_type`; reutilizar eventos del mes | Medio | Bajo | L |
| RND-8 | Livewire | `PacComplianceDashboard.php:73-82,190` | Carga ilimitada + 3 consultas/cosecha | §2 | Precargar `harvest.activity.plot`, últimos tratamientos en lote, limitar `all` | Medio–alto (H volumen) | Bajo | L |
| RND-7 | Livewire | `create-phytosanitary-treatment.blade.php:142,148,392` | Ida y vuelta por tecla en numéricos | `wire:model.live` | `.blur` y `availablePlantings` como array | Medio | Bajo | L |
| RND-10 | Consulta | `FinancialStats.php:152-158` | `GROUP BY` sobre toda `harvest_stocks` | Subconsulta sin filtro | Filtrar la subconsulta por `harvest_id` del usuario; `whereBetween` | Medio (H) | Bajo | L/H |
| RND-1 | Builder | `PlotQueryBuilder.php:71-115` | `OR` + 3 `IN` en cada `forUser` | 53 usos | Resolver ids visibles una vez por petición y `whereIn` | Alto si `plots` crece (H) | Medio | H |
| RND-33 | Índices | migraciones citadas | Índices duplicados | DDL | `SHOW INDEX` → migración que quite duplicados exactos | Medio (escritura) | Medio | H |
| RND-34 | Índices | `AbstractActivityIndex.php:117-160` | Índice no óptimo | No existe `(vit, type, date)` | Crear solo tras `EXPLAIN` | Bajo–medio | Medio | H |
| RND-35 | Esquema | `create_campaigns_table.php:27-29` | Sin unicidad | Solo control en app | Auditar duplicados → `UNIQUE` | Medio (integridad) | Medio | H |
| RND-11 | Livewire | `Plots/Index.php:112-115,147,153-161` | Geometría precargada sin uso, `distinct`, 6 estadísticas | §2 | Quitar `plotGeometry` y `distinct`; 1 consulta de estadísticas | Medio | Bajo | L |
| RND-9 | Livewire | `Harvests/Index.php:57-250` | Recalcula todo por búsqueda | §2 | Filas en un servicio con caché corta por (usuario, añada) | Bajo–medio | Medio | L/H |
| RND-23 | Caché | `MunicipalityMapController.php:36-40` | Mapa obsoleto 24 h | Clave nunca olvidada | Olvidar en `MultipartPlotSigpac`/`PlotGeometry` | Bajo | Bajo | L |
| RND-32 | Observer | `Plots/Edit.php:176` | Borrado en bloque sin eventos | §6 | Borrar por modelo | Bajo | Bajo | L |
| RND-38 | Esquema | `QuickEntry.php:61` | Actividades sin campaña | `nullable` | Asignar campaña al guardar | Bajo–medio | Bajo | L |
| RND-28 | Jobs | `GenerateOfficialReportJob.php:37-70` | Reintento no idempotente | Sin guarda de estado | Salir si ya está `completed` | Bajo | Bajo | H |
| RND-12/15/16 | Livewire | `Dashboard.php:29,56`; `OnboardingChecklist.php:29-58`; `unified-index.blade.php:130` | Consultas menores / N+1 en Blade | §2 | Agregados SQL; comprobar `isOnboardingComplete` primero; `GROUP BY` en el componente | Bajo | Bajo | L |
| RND-22/25/27 | Caché / cola | `ExecutiveDashboard.php:138`; `RemoteSensingCacheService.php:223`; `routes/console.php:11` | Idioma en caché; `tags` latente; comentario erróneo | §4–5 | Guardar fecha y no texto; borrar `clearAll`; corregir el comentario | Bajo | Bajo | L |

## 9. Candidatos de alto impacto y bajo riesgo

1. **RND-19:** incluir el usuario en `geoCachePrefix()` (o quitar la caché). Cierra una fuga entre inquilinos y arregla los filtros; cambio de una línea con un test de dos usuarios.
2. **RND-20:** añadir `Cache::forget("user_{$wv->viticulturist_id}_wineries")` al `$flush` de `WineryViticulturist`. Evita vincular sub-viticultores a una bodega que ya rompió el vínculo; test: desvincular → crear sub-viticultor → sin fila en `winery_viticulturist`.
3. **RND-13:** `#[Lazy]` en `PlotWeatherCard` y `PlotNdviCard`. Saca hasta 4 llamadas HTTP síncronas del GET de la ficha de parcela sin tocar la lógica (requiere un `placeholder()`).

Siguientes en la lista, también baratos: **RND-5** (quitar `getOrCreateActiveForYear` de `Plots\Show::render`), **RND-6** (un `GROUP BY` en `Calendar`) y **RND-29** (una línea en `bootstrap/app.php` + test).

## 10. Límites de esta auditoría

- **Volumen de datos:** no se ha consultado ninguna base de datos. El coste real de RND-1, RND-8, RND-9, RND-10, RND-33 y RND-34 depende del tamaño de `plots`, `agricultural_activities` y `harvest_stocks`, y de la distribución por usuario.
- **Planes de ejecución:** la afirmación sobre `OR` + `IN` (RND-1) y la utilidad del índice de RND-34 requieren `EXPLAIN`/`ANALYZE` en MariaDB con datos representativos. El estado real de los índices (RND-33) requiere `SHOW INDEX`; las migraciones con `try/catch` silencioso pueden haber divergido entre entornos.
- **Recuento de consultas por petición:** las cifras («~30», «≈10») salen de leer el código. Para confirmarlas hacen falta Debugbar o Telescope (no instalados según `composer.json`) o `DB::listen` en local, interactuando con cada pantalla.
- **Concurrencia:** los bloqueos mutuos de RND-18 y las actualizaciones perdidas de RND-30 no se han reproducido; requieren pruebas con dos conexiones.
- **G-34:** el doble envío se deduce del código del framework y de `event:list`; no se ha ejecutado ningún test ni se ha mirado la tabla `jobs`/`notifications` de producción. Tampoco se ha comprobado si producción usa `event:cache` (no cambiaría el resultado: el `$listen` de la app se registra igualmente).
- **Producción:** no se conocen `CACHE_STORE`, `QUEUE_CONNECTION` ni la frecuencia real del cron; se ha supuesto la configuración por defecto (`database`).
- Fuera de alcance y derivado: la falta de `can('update')` en `Plots\Show::saveEnvironment` (RND-37) y el alcance de `forViticulturist` entre viticultores de la misma bodega (RND-1) son cuestiones de autorización, no de rendimiento.
