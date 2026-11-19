# 10 · Verificación de capas muertas (D-9)

Estado: **solo auditoría; no se ha eliminado nada** (decisión D-9). Amplía el doc 03 §7 incorporando referencias dinámicas.
Método: grep de todo el repositorio (app, routes, resources, config, tests, database, bootstrap, composer.json, ficheros de herramientas) más lectura del código del framework que descubre eventos y proveedores. No se ejecutaron tests ni jobs. **V** = verificado leyendo; **I** = inferido.

## 1. Veredictos

| Candidato | Veredicto | Evidencia | Riesgo al eliminar |
|---|---|---|---|
| `DeleteActivityAction`, `LockPlotAction`, `UnlockPlotAction`, `ClearUserCacheAction` | Sin uso confirmado | Sin referencias fuera de su fichero, tests incluidos | Ninguno |
| `CreateSubscriptionFromPaymentAction` + `PendingSubscriptionData` | Sin uso (el DTO solo lo usa la Action) | `CreateSubscriptionFromPaymentAction.php:5,23` | Eliminar juntos |
| `PlotRepository` | Solo su registro en el provider | `RepositoryServiceProvider.php:6,17-18`; sin interfaz en `app/Contracts` | Quitar el binding y el `use` a la vez. `AgriculturalActivityRepository` **está en uso** (`Viticulturist/DigitalNotebook.php:8`) |
| DTOs `ActivityFiltersData`, `IrrigationNeedDTO`, `RemoteSensingDataDTO`, `WeatherDataDTO` | Sin uso confirmado | Sin referencias | Ninguno |
| `ReportGenerationData` | Solo lo usa un job que nunca se despacha | `Jobs/GenerateReportJob.php:5,40` | Va con ese job |
| `DateRange` | Sin uso confirmado | Solo su fichero | Ninguno |
| `Money` | **Solo tests** | `tests/Unit/ValueObjects/MoneyTest.php` | Eliminarlo exige eliminar ese test |
| Enums `CertificationType`, `PlantingRightType`, `TenureRegime` | Sin uso confirmado | Sin importaciones en ninguna parte | Ninguno; las migraciones no los referencian |
| Eventos `ActivityCreated`, `PlotLocked`, `PaymentCompleted`, `SubscriptionCreated` | Registrados y nunca disparados | Solo `EventServiceProvider` y sus listeners; sin `event()`/`dispatch`; sin `Event::fake` | Quitar las entradas de `$listen` a la vez |
| Listeners `CheckWithdrawalPeriodAlerts`, `LogPlotLocking`, `SendPaymentConfirmationEmail`, `LogSubscriptionCreation`, `ClearUserSubscriptionCache` | Muertos (sus eventos no se disparan) | `EventServiceProvider` | Idem |
| `OfficialReportGenerated` (evento) + `LogReportGeneration` | Solo desde un job sin despachar | `GenerateReportJob.php:72`. El `Mail\OfficialReportGenerated` es **otra clase en uso** | Con `GenerateReportJob` |
| Jobs `ExportDataJob`, `GenerateReportJob`, `SendBulkNotificationsJob`, `GenerateRemoteSensingDataJob`, `ProcessSatelliteImageJob` | Sin despacho en el repositorio | Solo un comentario en `config/queue.php:44` (el último) | **Comprobar las tablas `jobs` y `failed_jobs` de producción**: un trabajo serializado de esas clases fallaría al procesarse si la clase no existe |
| `app/Helpers/RouteHelpers.php` | **En uso** (no es candidato) | Cargado por `composer.json:46`; `content_route()` tiene ~87 llamadas en vistas. Solo `blog_route()` no tiene llamadas | No borrar el fichero |
| Alias `check.beta` | Solo en un fichero de rutas que no se carga | `routes/config.php:5`; `web.php:218` tiene el `require` comentado | Junto con su clase |
| Alias `api.check.beta`, `require.complete` | Sin uso (solo comentarios) | | Quitar alias y clase a la vez |
| `CheckBetaAccess`, `ApiBetaCheck` | Pasantes sin efecto | `return $next($request)` | `tests/Feature/Middleware/CheckBetaAccessTest.php` no tiene métodos con prefijo `test` ni atributo (PHPUnit no los ejecuta): se retira con la clase |
| `RequireCompleteAccess` | Sin uso | Solo el alias | Con el alias |
| `AppServiceProvider::$policies` | Array inerte | Solo lo lee `AuthServiceProvider`, que aquí no existe; las Policies resuelven por convención de nombres | Eliminarlo no cambia nada |
| `components/agro/upgrade-prompt` | Sin uso confirmado | Sin referencias en vistas ni PHP | Ninguno |
| `components/layouts/app` | **En uso** | Layout por defecto de Livewire (`config/livewire.php:41`); ~170 páginas sin atributo de layout caen en él | **No eliminar**. Su comentario «Unused» es incorrecto |
| `components/app-layout` | **En uso** | 8 `<x-app-layout` y 3 `#[Layout('components.app-layout')]` | Necesario |
| `components/page-header` (heredado) | **En uso** | 8 vistas | Hasta migrarlas |

### Otras clases sin referencias encontradas (confirmadas solo por nombre; no revisadas contra `docs/`)

`app/Exports/MovementsExport.php`, `Http/Controllers/PlotMapController.php` (sin ruta), `Http/Middleware/ApiRateLimiter.php`, `CustomCors.php` y `LogCriticalActions.php` (ninguno con alias), `Http/Resources/AgriculturalActivityResource.php`, `Models/WineProcessDetailContainer.php` (la tabla sí se usa por cadena: conservarla) y `blog_route()`. Confirmar con consumidores externos (clientes de API, Postman) antes de tocarlas.

## 2. Correcciones respecto a documentos anteriores

- **`components/layouts/app` no es código muerto** (docs 04, 05 y 07 corregidos). La primera redacción se apoyó en su propio comentario sin comprobar la configuración de Livewire.
- `<x-app-layout` tiene 8 usos reales, no 9.
- `RouteHelpers` no se puede eliminar: solo `blog_route()` está sin uso.
- `Money` tiene tests; `PlotRepository` está registrado en el contenedor (no solo «sin referencias»).

## 3. Hallazgo nuevo (a confirmar): posible doble registro de listeners

- **Lo que se ve (V):** `php artisan event:list` muestra dos entradas para varios listeners: por ejemplo `GrantBetaAccessOnVerification` y `GrantBetaAccessOnVerification@handle` bajo `Verified`; `EnsureViticulturistSelfRecord` y su `@handle` bajo `Login`; y `SendEmailVerificationNotification` dos veces bajo `Registered`.
- **Causa probable (I, leyendo `vendor`):** `Application::configure()` activa la detección automática de eventos del framework, que registra todo `app/Listeners/*::handle(TipoDeEvento)`, y además `app/Providers/EventServiceProvider.php` los declara en `$listen`. `shouldDiscoverEvents()=false` del provider de la app solo desactiva la detección en ese provider, no en el del framework.
- **Efecto posible (no verificado):** si el despachador ejecuta ambas entradas, `GrantBetaAccessOnVerification` (que notifica `WelcomeToAgro365` sin condición) se ejecutaría dos veces por verificación y el correo de bienvenida podría enviarse dos veces. **No lo he comprobado con un test ni en producción.**
- **Siguiente paso (propuesto, no aplicado):** un test que dispare `Verified` y cuente las notificaciones. Si se confirma, la corrección es una línea (`->withEvents(false)` o retirar las entradas de `$listen` de los listeners vivos) y va en su propio commit. Es corrección funcional, no de seguridad.

## 4. Procedimiento propuesto (cuando apruebes eliminar)

1. Un commit por familia: Actions; Repository (+ binding); DTOs y `DateRange`; Enums; Eventos + Listeners + entradas de `$listen`; Jobs; Middleware muerto (alias + clase + test); `$policies`; `upgrade-prompt`.
2. Antes de los Jobs: inspeccionar `jobs` y `failed_jobs` en producción (solo lectura) y vaciar la cola o dejar clases stub.
3. Tras cada commit: PHPStan (regenerar la línea base si desaparecen errores de baseline: ya ocurrió antes), Pint y la suite por bloques frente a `HEAD`.
4. `Money`: decidir si se conserva por su test o se retiran ambos.

## 5. Qué no se pudo verificar

- Contenido de `jobs` y `failed_jobs` en producción.
- Comportamiento en ejecución (no se ejecutó `route:list`, tests ni jobs).
- Consumidores externos (API móvil, Postman, scripts) de las clases listadas como «otras».
- Compilaciones en `storage/`.
