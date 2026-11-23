# 10 · Roadmap de consolidación del rol viticultor

> Estado: **PROPUESTA para revisión** (2026-11-19) · rama `staging` · HEAD `864d5dee` · la auditoría original no ejecutó código, tests ni consultas. Estado actualizado el 20/11/2026 sobre `bc08eeda` con lo ejecutado desde entonces (ver el aviso de abajo y §3).
> Este documento es la **entrada** a la carpeta `viticultor-consolidacion/`: resume, prioriza y ordena lo que los documentos 01–09 demuestran. No repite su evidencia: cada fila cita el ID y el documento donde está.
> Relación con lo existente: **sustituye** el plan del doc [05 del viticultor](../05-plan-incremental.md) y **se integra** en los carriles S/C/V del [roadmap global](../global/08-roadmap-consolidacion.md). Las decisiones ya tomadas ([global/09 §0](../global/09-decisiones-pendientes-y-limites.md)) se respetan.
> **Estado actualizado el 20/11/2026 (sin push):**
> - **Corregido:** S-11, S-9, SEG-1 y SEG-3 (`81780a1d`, `145cb812`, `dc468338`, `21e2304b`), BUG-24 con las nueve rutas afectadas (`22164f1e`, `88f88e59`) y el guardarraíl de enlace de modelos `Routing/LivewireRouteModelBindingTest`, activo y sin excepciones (`6d867b45`). Ya no queda abierta ninguna de las tres Altas citadas en §1.
> - **Pendiente:** S-9b, S-11b, S-11c, SEG-5 y TST-6 (la suite `Api` fuera de CI), en §3.1.1. La propuesta de `#[Locked]` sobre `$plots` queda descartada (§5, I-2).
> - **Vinculaciones:** F1-2 completada, con C1 apagado y con bloqueantes de activación (resumen en §7; la lista y su estado, en [global/13](../global/13-diseno-tecnico-vinculaciones.md) §13.4).
> - **Nivel de evidencia:** **L** (leído, sin reproducción), **H** (hipótesis pendiente) y **R** (reproducido con una prueba ejecutada); definiciones en §3. BUG-24 es **R** en sus nueve rutas (evidencia por ruta en [07](07-auditoria-bugs.md) §3.1). El resto del documento conserva la foto del 2026-11-19, con notas de estado donde ha cambiado.

## 0. Mapa de documentos

| Doc | Contenido | IDs |
|---|---|---|
| [01 Inventario funcional](01-inventario-funcional.md) | Dominios, pantallas, rutas, estado y uso por el productor | — |
| [02 Auditoría de componentes](02-auditoria-componentes.md) | Componentes Livewire, bases, tamaños, Create/Edit, clasificación | CMP-n |
| [03 Auditoría UI/UX](03-auditoria-ui-ux.md) | Navegación, contratos de componentes Blade, modales, accesibilidad, color | UI-n |
| [04 Auditoría de seguridad](04-auditoria-seguridad.md) | Estado de S-n/H-n/G-n y vulnerabilidades nuevas | SEG-n |
| [05 Lógica de negocio](05-auditoria-logica-negocio.md) | Servicios, duplicación web/API, transacciones | NEG-n |
| [06 Eloquent y rendimiento](06-auditoria-eloquent-rendimiento.md) | Consultas, cachés, jobs, observers, esquema | RND-n |
| [07 Bugs](07-auditoria-bugs.md) | F-1…F-9 re-verificados y bugs nuevos | BUG-n |
| [08 Compatibilidad de roles](08-compatibilidad-roles.md) | Producer, bodega, supervisor, admin; tests y CI | ROL-n, TST-n |
| [09 Componentes reutilizables](09-componentes-reutilizables-objetivo.md) | Catálogo de piezas aprobadas y pantallas de referencia | — |
| **10 Roadmap** (este) | Matriz priorizada, incrementos, primeros candidatos, decisiones | — |
| [11 Guía de patrones](11-guia-patrones-viticultor.md) | Cómo construir una pantalla nueva del viticultor | — |

## 1. Resumen ejecutivo

1. **La arquitectura existe y es la correcta; lo que falla son contratos implícitos.** El viticultor ya está organizado por dominio, el productor reutiliza 163 de sus clases sin copiarlas y el 92 % de los listados y el 91 % de los formularios usan las piezas del Design System. No hace falta reorganizar nada. Los defectos se concentran en **cinco contratos** que nadie comprueba:
   - el **parámetro de ruta ↔ `mount()`** (BUG-24): tres pantallas de edición respondían 403 incluso a su dueño (**corregido**, junto con otras tres de bodega y productor: nueve rutas en total, ahora vigiladas por un guardarraíl);
   - el **sufijo de `indexRoute()`** (F-2): el productor sale de su panel tras guardar en 17 dominios;
   - el **alcance de lectura usado para escribir** (`Plot::forUser()` incluye compañeros de bodega: SEG-2 y SEG-5 abiertos; SEG-3 **corregido**);
   - las **propiedades públicas de Livewire** (S-5, S-6 y SEG-4 abiertos; SEG-1 **corregido**);
   - los **props de los componentes `x-agro.*`**, que descartan sin aviso lo que no es prop (UI-5…UI-9: estados vencidos pintados como activos, botones Volver/Cancelar perdidos).
2. **Seguridad:** la auditoría encontró **3 vulnerabilidades de severidad Alta** (S-9 toma de cuenta de subviticultor, S-11 sobrescritura de fenología ajena por API, SEG-1 lectura de cualquier parcela en teledetección) y 9 Medias. Las tres Altas están **corregidas** (2026-11-20) y quedan 8 Medias abiertas. La corrección S-7 de la Fase 0 era **incompleta** (SEG-3): se apoyó en `forUser`, que no es un alcance de propiedad; SEG-3 la completó. Las correcciones dejan pendientes propios (§3.1.1).
3. **Integridad de datos:** el stock fitosanitario se descuenta dos veces al subir una dosis (F-4/RND-30), la campaña elegida se revierte al navegar (BUG-3/RND-18), una campaña cerrada sigue admitiendo actividades (BUG-4), borrar una campaña arrastra 13 tablas regulatorias en cascada (RND-36) y los documentos de campaña no se pueden subir (SEG-11: disco `private` inexistente).
4. **Verificación con huecos estructurales:** la suite `tests/Feature/Api` (349 tests) no corre en CI; 52 de 206 clases del viticultor no aparecen en ningún test (42 de 195 si se descuenta la capa muerta, doc 02 §3.6); el productor no tiene ningún test de escritura sobre componentes del viticultor; había al menos un **falso verde** (`HarvestDeclarations/EditTest.php:58-67`), que tras BUG-24 pasa ya por la causa correcta, y un test de `Api` falla hoy en `HEAD` por obsoleto (§3.1.1, TST-6).

## 2. Criterios de éxito de la misión: estado actual

No se declara ninguno cumplido sin evidencia.

| # | Criterio | Estado | Evidencia |
|---|---|---|---|
| 1 | Flujos funcionales correctos | **No** | F-1, BUG-1…4, SEG-11 (doc 07, 04); BUG-24 corregido |
| 2 | Sin vulnerabilidades críticas conocidas sin tratar | **Parcial**: ninguna crítica ni Alta abierta; 8 Medias y los pendientes de §3.1.1 (sin severidad asignada) | doc 04 §1 |
| 3 | Permisos coherentes | **No** | Alcance de lectura usado para escribir (SEG-2, SEG-5; SEG-3 corregido); web ≠ API (G-8, ROL-8, ROL-13) |
| 4 | Componentes compartidos con contratos claros | **No** | F-2, BUG-24, UI-5…UI-9 |
| 5 | Lógica reutilizable fuera de las pantallas | **Parcial** | Servicios PAC, cosecha, factura sí; stock fito, cuaderno API, acceso al cuaderno no (NEG-1, 3, 13) |
| 6 | Formularios consistentes | **Mayoritario** (91 %) | doc 03 §0 |
| 7 | Tablas con componentes aprobados | **Parcial** (7 crudas, 0 `<th scope>`) | UI-13 |
| 8 | Mismo Design System | **Mayoritario**, con deuda en Teledetección | UI-27, UI-28 |
| 9 | Rutas correctas para viticultor y productor | **No** | F-2, BUG-5, ROL-7 (BUG-24 corregido) |
| 10 | Web y API comparten reglas | **No** | NEG-3, F-7, S-15, S-11b (S-11 corregido solo en fenología) |
| 11 | Tests cubren regresiones conocidas | **Parcial** | Fase 0 y las correcciones del 2026-11-20 sí; guardarraíl de enlace de modelos activo; API fuera de CI (TST-6) |
| 12 | Cambios documentados | **Sí** para la auditoría | Esta carpeta |
| 13 | Sin abstracciones innecesarias | **Sí** (no se proponen capas nuevas) | doc 05 §6 |
| 14 | Funcionalidad nueva con patrones documentados | **Sí, desde esta auditoría** | doc 11 |
| 15 | Decisiones aplicables a otros roles | **Sí** | BUG-24 y F-2 afectan también a bodega/productor; catálogo 09 |

## 3. Matriz final de priorización

**Prioridad:** P0 = siguiente incremento, independiente · P1 = primeras olas · P2 = cuando el patrón esté probado · P3 = oportunista. **Esfuerzo:** S ≤ 1 día · M 2–5 días · L > 1 semana (estimación, no medición). **Tipo:** S seguridad · B bug · A arquitectura · C componentes · V visual · P rendimiento · T tests. **Acción:** CONSERVAR · CORREGIR · REUTILIZAR · EXTRAER · CONSOLIDAR · DIVIDIR · ELIMINAR (solo con 0 consumidores demostrados) · INVESTIGAR. **Dec.** = requiere decisión tuya (§6). **Evidencia:** **L** = confirmado leyendo el código con el camino completo, sin reproducción · **H** = hipótesis pendiente · **R** = reproducido mediante una prueba ejecutada: rojo antes de corregir y verde después (desde el 2026-11-20); los hallazgos corregidos llevan su nivel en la columna Acción.

### 3.1 Seguridad

| ID | Dominio | Archivo | Problema | Impacto | Esf. | Riesgo | Reutilización | Prio. | Acción |
|---|---|---|---|---|---|---|---|---|---|
| SEG-1 | Teledetección | `RemoteSensing/Dashboard.php:40`; `Traits/HasPlotLoader.php:102` | Array público reescribible → `Plot::find` de cualquier parcela, exportación y jobs | Alto | S | Bajo | Patrón `#[Locked]` + alcance | — | **CORREGIDO** `dc468338` · **R** |
| S-11 | API fenología (+17 controllers) | `Api/Viticulturist/PhenologyObservationController.php:53-54,71-78` | `updateOrCreate` con plantación/campaña ajenas reescribe el registro de otro | Alto | S (+M los 17) | Bajo | Regla de campaña propia para la API | — | **CORREGIDO** en fenología `81780a1d` · **R**; los 17 → S-11b (§3.1.1) |
| S-9 | Subviticultores | `Viticulturists/Edit.php:39-49` | El padre cambia el email de una cuenta ya reclamada → toma de cuenta | Alto | S | Bajo | — | — | **CORREGIDO** `145cb812` (identidad, DV-3) · **R**; parcelas → S-9b (§3.1.1) |
| SEG-2 / ROL-15 | Parcelas (5 roles) | `Plots/Plantings/Index.php:45-50`; `Plots/Index.php:284` | Escrituras sin `can('update')` (pares, bodega, admin de solo lectura) | Medio | S | Bajo | 5 roles | P1 | CORREGIR |
| SEG-3 | PAC | `Concerns/WithViticulturistValidation.php:76` | Fix de S-7 incompleto: admite parcelas de pares | Medio | S | Bajo | — | — | **CORREGIDO** `21e2304b` (pares y subviticultores excluidos) · **R** |
| SEG-4 | Informes oficiales | `OfficialReports/Traits/WithPreviewReportModal.php:16-22` | Vista previa ajena → código de verificación → NIF e IP | Medio | S | Bajo | — | P1 | CORREGIR |
| S-5 · S-6 | Inventario · insumos | `Inventory/Movements.php:15,50`; `Concerns/WithSupplyPurchase.php:57-73` | Propiedades públicas sin revalidar (V y P) | Medio | S | Bajo | V+P | P1 | CORREGIR |
| H-6 | Facturas (V y P) | `Concerns/WithInvoiceClientAddress.php:14-18`; `WithProducerInvoiceItems.php:104` | Direcciones de clientes ajenos legibles e imprimibles | Medio | S | Bajo | V+P | P1 | CORREGIR |
| RND-19 | Parcelas (5 roles) | `Concerns/WithGeoFiltering.php:21,39,58` | Caché 24 h sin usuario: fuga entre inquilinos y filtros erróneos | Medio | S | Bajo | 5 roles | P1 | CORREGIR |
| S-15 | Declaraciones de cosecha | `HarvestDeclarations/Edit.php:90`; `Index.php:69`; API | El viticultor fija `accepted/rejected` (contra la decisión provisional) | Medio | S | Bajo | Patrón de PAC | P1 · Dec. D-7 | CORREGIR |
| S-14 · S-8 · S-10/H-9 · SEG-5…SEG-10 · RND-21 | Varios | doc 04 §2-§3 | `exists:` global, QuickEntry, informes sin `validate()`, lecturas IDOR menores, caché con modelos `User` completos | Bajo–Medio | S c/u | Bajo | `WithOwnershipRules` | P2 | CORREGIR |
| S-12 · G-5 · ROL-1 | API y paneles | `routes/api.php:597-823`; `routes/viticulturist.php:41` | Sin puerta de plan en API; rol/plan no persisten en Livewire; productor con segundo panel por URL | Medio | M | Medio | Toda la API | P2 · Dec. | INVESTIGAR |

### 3.1.1 Pendientes que dejan las correcciones del 2026-11-20

Registrados por decisión del propietario. **Ninguno está implementado**; cada uno es un incremento propio. Referencias `ruta:línea` comprobadas sobre `bc08eeda`. **Evidencia:** S-9b **L** (leído; es una decisión de diseño, no un fallo reproducido) · S-11b **H** · SEG-5 **L** · S-11c **L** · TST-6: la exclusión consta en `phpunit.xml` y el fallo del test de `Api` se observó ejecutándolo. Ningún pendiente es una vulnerabilidad reproducida (**R**).

| ID | Qué queda | Dónde | Por qué no se hizo ahora | Requiere |
|---|---|---|---|---|
| S-9b | El creador de una cuenta ya reclamada conserva la escritura sobre sus parcelas | `Models/Traits/HasHierarchy.php:221` (`canEditViticulturist`), usado por `Policies/PlotPolicy.php:148,165`. El vínculo V-V de F1 rellena `parent_viticulturist_id` (`Services/LinkRecordStore.php:84`) y hereda ese permiso | Debe depender de una autorización explícita coordinada con las vinculaciones F1; S-9 no podía tocar `PlotPolicy` ni las reglas de vínculo | Decisión de diseño con F1 |
| S-11b | Propiedad de la campaña en el resto de la API | 17 controladores de `Api/Viticulturist/`, `Requests/Api/Viticulturist/StoreContainerReturnRequest.php` y `Api/Winery/YieldForecastController.php` validan `exists:campaigns` global | Fuera del alcance de S-11. `exists:` por sí solo no prueba la vulnerabilidad: hay que leer cada `store`/`update` | Revisión uno a uno, con test por controlador |
| SEG-5 | Alcance de lectura usado para escribir sobre parcelas compartidas | doc 04 SEG-5: entregas (`Harvests/CreateDelivery.php:194`, `EditDelivery.php:249`) y `ExecutiveDashboard::generateData/refreshData` | SEG-1 solo cerró la lectura; lo que un par de bodega puede escribir es otra regla | Decidir qué puede hacer un par sobre una parcela ajena |
| TST-6 | `tests/Feature/Api` no corre en CI | `phpunit.xml:21` (`<exclude>` de `Api` en la suite `Feature`) y `.github/workflows/tests.yml:83,93` (CI solo ejecuta `Unit` y `Feature`); afecta también a `PhenologyObservationOwnershipTest` (S-11) y a los 26 tests de la API de vinculaciones de F1-2 (`Api/Winery/ViticulturistLinkCharacterizationTest`, que fija el contrato 201 con el interruptor apagado, y `ViticulturistLinkRequestTest`). Prueba de que importa: `Api/Winery/ViticulturistApiTest::test_update_modifies_own_viticulturist` falla en `HEAD`, también antes de F1-2 (ejecutado); la causa, un test obsoleto frente a la regla de `ca948dd9`, es lectura (**L**) | Incremento independiente acordado; corregir ese test es otra tarea y debe comprobar antes el contrato vigente | Medir la duración y el estado de la suite `Api` |
| S-11c | Oráculo 422/404: el código de respuesta revela si un id existe | `PhenologyObservationController.php:54-55` (`exists:` → 422) frente al `findOrFail` de propiedad (→ 404). Patrón sin oráculo: `EstimatedYieldController.php:22-24` (`integer\|min:1`) | Pasar de 422 a 404 cambia el contrato de la API | Aprobación del contrato |

**DOC-1, resuelto en esta actualización documental:** el doc 04 ya no propone `#[Locked]` sobre `$plots`; el razonamiento está en [04](04-auditoria-seguridad.md) (SEG-1). Nivel **L**: se leyó el sintetizador de colecciones de Livewire 3.7.3 (`vendor/livewire/livewire/src/Features/SupportModels/EloquentCollectionSynth.php:48-79,85-87`, con `legacy_model_binding` en `false`, `config/livewire.php:104`). El repositorio no tiene un test que lo demuestre. Un borrador no versionado, que reescribía `plots` y llamaba a `loadStats`, pasó en verde sobre `HEAD` antes de corregir SEG-1 y se retiró al leer el sintetizador; no es una reproducción, porque el ataque no funcionó.

### 3.2 Bugs e integridad de datos

| ID | Dominio | Archivo | Problema | Impacto | Esf. | Riesgo | Reutilización | Prio. | Acción |
|---|---|---|---|---|---|---|---|---|---|
| BUG-24 | Rutas (V, P) | `routes/viticulturist.php:378`; `routes/producer.php:547,679,707` | Parámetro ≠ `mount()` → modelo vacío → 403 al dueño | Alto | S | Bajo | Guardarraíl para toda la plataforma | **P0** | **CORREGIDO** `22164f1e` (4 rutas) y `88f88e59` (otras 5 de bodega y productor) · **R** en las nueve ([07](07-auditoria-bugs.md) §3.1); guardarraíl `6d867b45` |
| SEG-11 | Documentos de campaña | `CampaignDocuments/Index.php:80-83,108`; `CampaignDocumentController.php:17-21` | Disco `private` inexistente → subir/descargar/borrar lanza excepción | Alto | S | Bajo (no usar `public`) | — | P1 · Dec. | CORREGIR |
| F-1 · BUG-1 | Facturas | `Invoices/Index.php:222,224`; `Edit.php:196-221` | KPI «Emitidas» siempre 0; `markAsSent` reemite/renumera facturas no borrador | Alto | S | Bajo | Emisión única en `InvoiceService` | P1 | CORREGIR |
| BUG-2 | Cuaderno · cosecha | `DigitalNotebook/EditHarvest.php:66` | Guardar sin cambios reasigna el trabajador | Alto | S | Bajo | — | P1 | CORREGIR |
| F-4 · RND-30 · NEG-1 | Stock fitosanitario | `Observers/PhytosanitaryTreatmentObserver.php:101-103`; 6 escritores | Doble descuento al subir dosis; sin transacción ni bloqueo | Alto | S (parche) / L (servicio) | Medio | `PhytosanitaryStockService` | P1 | CORREGIR → EXTRAER |
| RND-20 | Vínculos y caché | `Models/WineryViticulturist.php:263`; `UserRegistrationService.php:118` | Caché de bodegas no invalidada: subviticultor vinculado a bodega ya desvinculada | Alto | S | Bajo | — | P1 | CORREGIR |
| RND-36 | Campañas | `Campaign/Index.php:64-88` + FKs `cascade` | Borrar campaña arrastra 13+ tablas regulatorias | Alto | S (guarda) | Bajo | — | P1 | CORREGIR |
| BUG-3 · BUG-4 · RND-18 · NEG-12 | Campañas | `Models/Campaign.php:132-187` (39 llamadas) | Reactivación al navegar; cierre que no bloquea el cuaderno; escrituras en GET | Alto | M | Medio | 39 sitios | P1 · Dec. | CONSOLIDAR (`activeFor()` de solo lectura) |
| RND-29 (G-34) | Eventos | `bootstrap/app.php`; `Providers/EventServiceProvider.php:29-65` | Listener doble → correo de bienvenida duplicado | Medio | S | Bajo | Global | P1 | CORREGIR |
| BUG-11 | Fenología | `Phenology/Edit.php:63-82` | `unique` sin validar → 500 | Medio | S | Bajo | — | P2 | CORREGIR |
| BUG-6 · BUG-7 · BUG-8 | Cuaderno API/QuickEntry | `NotebookController.php:174-189,304`; `QuickEntry.php:47` | Cosechas huérfanas o sin detalle; `poda` ≠ `pruning` | Medio | M | Medio | Con NEG-3 | P2 | CORREGIR |
| BUG-9 · BUG-10 · NEG-7 | Entregas | `Harvests/EditDelivery.php:148-152`; `HarvestObserver.php:217` | Aviso de desvinculación nunca enviado; regla de enlace ×3 | Medio | M | Medio | `HarvestDeliveryLinker` | P2 | EXTRAER |
| BUG-12 · BUG-13 | Stock e insumos | `Inventory/CreateStock.php:70-89`; `WithSupplyPurchase.php:57-73` | Alta sobre lote archivado; unidades sin convertir | Medio | S | Bajo | Con NEG-1 | P2 | CORREGIR |
| BUG-14 · NEG-5 | Plazo de seguridad | `Models/Plot.php:402-423` (+7 cálculos) | Comparación con `now()` y no con la fecha de cosecha | Medio | M | Medio | `WithdrawalPeriodValidator` | P2 | CONSOLIDAR |
| BUG-16 · BUG-17 · SEG-12 · BUG-22 | Varios | doc 07 §3; `routes/remote-sensing.php:56-58` | Borrado de albarán facturado; API con columnas inexistentes; ruta a método inexistente; fichero huérfano | Medio | S c/u | Bajo | — | P2 | CORREGIR |
| F-5 · NEG-8 | Venta de uva | `Billing/HarvestSale/Index.php:76-84` | Dos implementaciones del stock vendido | Medio | M | Medio | `ContainerStockService` | P2 | CONSOLIDAR |
| F-6 · F-7 · BUG-15 · BUG-18…21 · BUG-23 | Varios | doc 07 §1, §3 | Enlace de poda, KPI web≠API, límites, revocación, job, cachés | Bajo–Medio | S–M | Bajo | — | P3 | CORREGIR |
| CMP-2 | Teledetección (ficha de parcela) | `plot-irrigation-card.blade.php:6` | `wire:click="loadData"`; el método es `reloadData` (`PlotIrrigationCard.php:27`): el botón «Actualizar» lanza excepción | Bajo | S | Muy bajo | — | P1 | CORREGIR |
| CMP-1 | Bodega | `routes/winery.php:65` → `Viticulturist\PlotEnvironments\Index` | Componente del viticultor servido a la bodega sin adaptar (consulta por id de bodega, campaña creada en `mount`, `roleRoute` sin destino) | Medio (H) | S | Bajo | — | P2 | INVESTIGAR (test de humo) |
| F-8 · F-9 | CUE · bloqueo | `CueExports/Index.php:12-35`; `routes/console.php` | Exportación sin generador; bloqueo automático no programado | Medio | — | — | — | Dec. | INVESTIGAR |

### 3.3 Arquitectura, componentes y lógica compartida

| ID | Dominio | Archivo | Problema | Impacto | Esf. | Riesgo | Reutilización | Prio. | Acción |
|---|---|---|---|---|---|---|---|---|---|
| F-2 · ROL-2 · BUG-5 (C-1) | Bases de rol | `Viticulturist/AbstractCreate.php:30-37`, `AbstractEdit.php:30-37`; `Pac/Declarations/{Create,Edit}.php` | 34 `indexRoute()` con nombre completo + 5 redirecciones PAC fijas | Alto | S | Bajo–Medio | 49 formularios, V+P | **P0** | CORREGIR (contrato) |
| NEG-3 · NEG-4 · RND-31 | Cuaderno | `NotebookActivityService.php`; `Api/Viticulturist/NotebookController.php:106-353`; `QuickEntry.php` | Tres entradas con reglas distintas; API sin transacción | Alto | L | Medio (cambia reglas móviles) | Web + API + QuickEntry | P2 | EXTRAER (método del servicio) |
| NEG-9 · NEG-11 · NEG-13 · NEG-14 | Facturas, PAC, acceso al cuaderno, informes | doc 05 §5 | Emisión, presentación, revocación y solicitud duplicadas | Medio | M c/u | Bajo | Web + API | P2 | EXTRAER (métodos de servicios existentes; `NotebookAccessService` nuevo) |
| A4 (doc 04 previo) | `AbstractIndex` | `Viticulturist/AbstractIndex.php:28-31` | `findOwned` cableado a `viticulturist_id` | Medio | S | Bajo | Inventory, Warehouse, Containers, Fitosanitarios | P2 | CONSOLIDAR |
| CMP-6 (R-6) | Create/Edit (vistas) | doc 02 §3.4 | 47 parejas; en 21 las vistas difieren en ≤ 12 líneas (≈2 500 líneas de Blade duplicadas) | Medio | M (por oleadas) | Bajo (no toca PHP ni permisos) | 21 dominios | P2 (empezar en el piloto) | EXTRAER (parcial `_form`) |
| CMP-6 (R-7) | Create/Edit (reglas) | doc 02 §3.4, §4 | `rules()` idéntico en 29 de 44 parejas | Medio | M | Medio | 29 dominios | P2 (mecanismo único elegido en el piloto) | CONSOLIDAR (`With*FormRules`) |
| CMP-7 (R-8) | Bases | doc 02 §3.3 | 59 Index/Create/Edit sin base; 25 sin motivo legítimo | Medio | M | Medio | — | P2 (tras A4) | CONSOLIDAR |
| CMP-8 (R-13) | PAC | `Concerns/WithViticulturistValidation.php:9,74` | Trait `@deprecated` con 13 consumidores que sigue creciendo | Bajo | S | Bajo | — | P2 (al tocar PAC) | DETENER deuda / mover a servicio |
| CMP-9 · CMP-14 | Teledetección, Calendario, Campañas | doc 02 §2, §3.1, §3.6 | `Dashboard` 1 171 líneas con 5 traits de un solo consumidor; `CampaignSign` (firma y bloqueo) sin test | Medio | M | Medio | — | P2 | DIVIDIR (cálculo a servicio) / tests |
| ROL-forks | Producer | `Producer/Meteorology/Index.php`; `Producer/Settings.php` | Fork 0,95 de `Winery\Meteorology`; `Settings` con deriva | Bajo | S | Bajo | — | P3 | ELIMINAR (reenrutar) / CONSOLIDAR |
| CMP-5 (R-5) | Capa muerta del rol | doc 02 §7 (lista completa) | 11 clases (3 101 líneas PHP + Blade), 6 vistas sin componente, 1 trait; dos con IDOR latente (SEG-8) | Bajo | S | Bajo (regenerar baseline PHPStan) | — | P3 · **D-9: auditar, no borrar todavía** | ELIMINAR (tras tu aprobación) |
| Núcleo sano | — | `Shared/Abstract*`, `WithOwnershipRules`, `With*FormRules`, `x-agro.form-*`, `InvoiceService`, `PacDeclarationService`, `HarvestNotebookService`, `roleRoute()` | — | — | — | — | — | — | **CONSERVAR** |

### 3.4 Visual y accesibilidad

| ID | Dominio | Archivo | Problema | Impacto | Esf. | Riesgo | Prio. | Acción |
|---|---|---|---|---|---|---|---|---|
| UI-7 | Estados (10 usos V, 32 total) | `components/agro/status-badge.blade.php:1` | Ignora `color`/slot: vencido o rechazado se pinta como activo | Alto (información errónea) | S | Bajo · **RA** | P1 | CORREGIR |
| UI-5 · UI-8 · UI-9 · UI-10 | Cabeceras y formularios | `page-header`, `form-actions`, `data-table` | `subtitle`, `back`, `submit-:label`, `back-url`, `empty-:message` descartados | Medio | S | Bajo · **RA** | P1 | CORREGIR |
| UI-19 | Teledetección, Meteorología | `RemoteSensing/Dashboard.php:271-308` (+31) | `dispatch('notify')` sin oyente: mensajes perdidos | Medio | S | Bajo · **RA** | P1 | CORREGIR |
| UI-1 | Layout móvil | `resources/js/sidebar.js:7` | Hamburguesa posiblemente rota en primera carga (H) | Alto si se confirma | S | Bajo | P1 | INVESTIGAR (ver en móvil) |
| UI-17 · UI-25 (lote L0) | Componentes | `x-agro.modal`, `action-button`, `filter-chip`, `pagination`, `toast`, `data-table` | Sin `role="dialog"`, foco ni `aria-label` | Medio | S | Bajo · SCP | P1 | CORREGIR |
| UI-23 | Listados | 14 `archive`/`toggleActive` | Sin `wire:confirm` (incoherente con `advisory-memberships`) | Medio | S | Bajo · **RA** | P2 | CORREGIR |
| UI-2 · UI-4 · UI-22 · UI-24 · UI-26 | Navegación, carga, responsive | doc 03 §2 | Candados incoherentes, migas vacías (54 %), 23 listados sin carga, `stats-section` no responsive, `:title="__()"` en HTML | Medio | S–M | Bajo · RA | P2 | CORREGIR |
| UI-11 · UI-12 · UI-15 · UI-29 · UI-31 (L1–L2) | Limpieza | doc 03 §4 | Atributos muertos, duplicados exactos de componentes, `dark:` sin efecto, Chart.js sin versión | Bajo | S | Bajo · SCP | P2 | CONSOLIDAR |
| UI-27 · UI-28 · UI-30 | Teledetección y tokens | doc 03 §2.6 | Emoji, SVG, hex, `green-*`; peso 700 no cargado | Bajo | M | Medio · RA | P3 · D-10/D-6 | CONSOLIDAR |

### 3.5 Rendimiento

| ID | Dominio | Archivo | Problema | Impacto | Esf. | Riesgo | Prio. | Acción |
|---|---|---|---|---|---|---|---|---|
| RND-13 · RND-14 | Ficha de parcela (5 roles) | `PlotWeatherCard.php:30-90`; `PlotNdviCard.php:29-50` | 4 HTTP síncronos en `mount`; escritura de NDVI (estimado) y alertas en GET | Alto | S (`#[Lazy]`) / M | Bajo / Medio | P1 | CORREGIR / DIVIDIR lectura y obtención |
| RND-5 | Ficha de parcela | `Plots/Show.php:189` | `getOrCreateActiveForYear` en cada `render()` + ~15 cargas perezosas | Alto en pantalla | S | Bajo | P2 | CORREGIR |
| RND-6 · RND-7 · RND-8 | Calendario, tratamiento, PAC | doc 06 §2 | ~30 consultas por cambio de mes; `wire:model.live` en numéricos; carga ilimitada | Medio | S c/u | Bajo | P2 | CORREGIR |
| RND-26 | Jobs de teledetección | `ExecutiveDashboard.php:176-185` | Doble clic → 2·N jobs y cupo Copernicus | Medio | S | Bajo | P2 | CORREGIR (`ShouldBeUnique`) |
| RND-1 · RND-33 · RND-34 · RND-35 | Esquema | `PlotQueryBuilder.php:71-115`; migraciones | `OR`+`IN` en 53 usos; índices duplicados; sin `UNIQUE` en campañas | Medio (H) | M | Medio | P3 | INVESTIGAR (`EXPLAIN`, `SHOW INDEX`) |

### 3.6 Tests y guardarraíles

| ID | Qué | Riesgo que cubre | Esf. | Prio. |
|---|---|---|---|---|
| TST-11 | Parámetros de ruta ↔ `mount()` (estático) | BUG-24 en V, P y W | S | **HECHO** `6d867b45`, `88f88e59`: `Routing/LivewireRouteModelBindingTest`, `KNOWN_PENDING` vacío |
| TST-1 | Contrato de redirección tras guardar por rol | F-2/ROL-2 | S | **P0** (con C-1) |
| TST-6 | Suite `Api` en CI | 349 tests invisibles; ya hay un fallo preexistente (§3.1.1) | S (medir antes) | P1 · pendiente |
| TST-3 | Guardarraíl de propiedades públicas `*Id` sin `#[Locked]` (lista que solo decrece) | Clase SEG-1/S-5/S-6 | S | P1 |
| TST-2 · TST-5 | Matriz rol × rutas `viticulturist.*`; middlewares de plan | ROL-14, S-12 | S–M | P1 |
| TST-7 · TST-8 · TST-9 | Escrituras del productor; paridad de Policies; barrido de navegación con redirecciones | ROL-2/3/7 | M | P2 |
| Falso verde | `HarvestDeclarations/EditTest.php:58-67` | Resuelto con BUG-24: el test no se reescribió y sigue en verde; su 403 procede ya de la propiedad, porque por la misma URL el dueño entra (200) y otro viticultor recibe 403 (`EditRouteModelBindingTest`, ejecutado; **R**) | S | **HECHO** |

## 4. Roadmap por incrementos

Reglas (iguales al roadmap global §1): un incremento = un tema = commits atómicos; test que falla antes y pasa después; nada de mezclar S, A y V; suite focalizada (CLAUDE.md §9); explicación pedagógica al cerrar; ningún commit sin tu autorización.

```
Ahora       I-1 BUG-24 (+TST-11) ✔  →  I-2 SEG-1 ✔  →  I-3 C-1 indexRoute (+TST-1, BUG-5)   ← siguiente
Carril S    S-11 ✔ → S-9 ✔ → SEG-2/ROL-15 → SEG-3 ✔ → S-5/S-6 → SEG-4 → H-6 → RND-19   (pendientes derivados: §3.1.1)
Carril B    F-1+BUG-1 → BUG-2 → SEG-11 (tras decisión de disco) → RND-20 → RND-29 → RND-36 → F-4/RND-30 (parche)
Carril T    TST-6 (medir suite Api) → TST-3 → TST-2/TST-5
Carril V    L0 a11y (SCP) → UI-7/UI-5/8/9 (RA) → UI-19 (RA) → UI-1 (verificar en móvil)
Después     Piloto HarvestDeclarations (requiere I-1, I-3, D-7) → olas Create/Edit (doc 02)
            Campañas (BUG-3/4, RND-18) → stock fito (NEG-1) → cuaderno web/API (NEG-3) → entregas (NEG-7)
Al final    Rendimiento P2/P3, índices tras EXPLAIN, tokens de color (D-10/D-6), Teledetección visual
```

✔ = corregido y commiteado el 2026-11-20 (sin push). Los carriles S, B, T y V son independientes entre sí; dentro de cada carril el orden es el de la tabla. El piloto `HarvestDeclarations` **no se inicia** sin tu orden (decisión vigente).

## 5. Primeros tres candidatos (alto impacto, bajo riesgo)

Cada uno es un incremento independiente, de una sola categoría, revisable en un PR pequeño. **No se implementa nada hasta tu aprobación.**

### I-1 · Bug — parámetros de ruta que vacían el modelo (BUG-24 / ROL-17 + TST-11)

> **Estado actualizado el 20/11/2026: CORREGIDO** (`22164f1e`, `6d867b45`, `88f88e59`). **R en las nueve rutas:** antes de corregir, el test HTTP del propietario recibía 403 en vez de 200 en ocho de ellas y 404 en `harvest.promote` (detalle por ruta en [07](07-auditoria-bugs.md) §3.1). Diferencias con este plan: (1) se corrigieron también las otras cinco rutas de bodega y productor (`label-batches`, `external-grape`, `harvest.promote`), en un commit aparte como recomendaba DV-2; (2) el guardarraíl comprueba el sentido que provoca el defecto (cada modelo tipado de `mount()` tiene un parámetro de ruta homónimo) y su lista de excepciones quedó vacía; (3) el falso verde no se reescribió: ya pasa por la causa correcta (§3.6). Lo que sigue es el plan original.

| Paso | Contenido |
|---|---|
| Problema | Tres pantallas de edición responden 403 incluso a su dueño por la URL real: `HarvestDeclarations\Edit` (viticultor y productor), `AgriInsurance\Edit` y `PlotCosts\Edit` (productor) |
| Evidencia | Nombre del parámetro ≠ argumento de `mount()` (`routes/viticulturist.php:378`, `routes/producer.php:547,679,707`); Livewire enlaza por nombre (`vendor/livewire/livewire/src/Drawer/ImplicitRouteBinding.php:52-54`) y, sin coincidencia, el contenedor inyecta un modelo vacío → `authorizeOwnership()` → 403. Detalle en doc 07 §3.1. **Deducido leyendo el framework: el primer paso es reproducirlo** |
| Comportamiento actual | Dueño → 403. Otro usuario → 403 (por la razón equivocada). Los tests actuales no lo ven: usan `Livewire::test(…, ['declaration' => …])` o esperan 403 |
| Esperado | Dueño → 200 con el formulario relleno; otro usuario → 403 por propiedad |
| Consumidores | Las vistas generan la URL con argumento posicional (`roleRoute('…edit', $entry)`): no cambian. Nombres de ruta y URL pública idénticos. `grep` sin usos con parámetro con nombre (`['record' => …]`) |
| Cambio mínimo | Renombrar 4 parámetros de URI (`{harvestDeclaration}`→`{declaration}` ×2, `{record}`→`{insurance}`, `{record}`→`{cost}`) |
| Tests | (1) HTTP del dueño `assertOk()` + `assertSee` de un campo, para las 3 rutas del productor y la del viticultor: **deben fallar antes**; (2) HTTP de otro usuario `assertForbidden()`; (3) `TST-11` estático sobre `Route::getRoutes()`; (4) reescribir el falso verde de `HarvestDeclarations/EditTest.php:58-67` para que el 403 provenga de la propiedad (crear el registro, entrar como otro). Ejecutar: los 3 directorios de dominio + `tests/Feature/Producer` afectados |
| Riesgos | Bajo. Toca la ruta del dominio del piloto (`HarvestDeclarations`), no su código: **necesita tu visto bueno explícito**. Fuera de alcance: los 3 casos de bodega/productor (`LabelBatches`, `ExternalGrape`, `PromoteToReception`); el guardarraíl los listaría como excepciones conocidas o se corrigen en un commit aparte si lo autorizas |

### I-2 · Seguridad — selección de parcela manipulable en teledetección (SEG-1)

> **Estado actualizado el 20/11/2026: CORREGIDO** (`dc468338`). **R:** antes de corregir, un test que reescribía la lista `allSigpacs` conseguía seleccionar o pintar una parcela ajena. Diferencias con este plan: `#[Locked]` solo en `$allSigpacs`; **la propuesta de `$plots` se descartó** (**L**, ver DOC-1 en §3.1.1: el cliente no puede reescribir esa colección), y se añadió un test de lista obsoleta (una parcela que sale del alcance no se resuelve desde la lista ya cargada). Lo que sigue es el plan original.

| Paso | Contenido |
|---|---|
| Problema | Un usuario con teledetección (viticultor Pro, productor, bodega) abre, exporta y encola jobs sobre **cualquier parcela del sistema** |
| Evidencia | `RemoteSensing/Dashboard.php:40` (`public array $allSigpacs`); el control anti-IDOR (`:160-161`) compara contra el mismo array que manda el cliente; `Traits/HasPlotLoader.php:102` hace `Plot::find()` sin alcance. Releído en código (doc 04 SEG-1) |
| Actual | `set('allSigpacs.0.plot_id', $ajena)` + `selectedSigpacId` → la vista pinta nombre, municipio, NDVI y clima de la parcela ajena |
| Esperado | Imposible reescribir la lista; aunque se reescribiera, la parcela se resuelve dentro del alcance del usuario |
| Consumidores | Solo `Dashboard` usa `HasPlotLoader`; la vista **solo lee** `$allSigpacs` (`dashboard.blade.php:24-25,176`), sin `wire:model` (comprobado). Rutas `remote-sensing.*` para V, P y W |
| Cambio mínimo | `#[Locked]` en `$allSigpacs` (en `$plots` no: descartado, ver el estado); `Plot::forUser(Auth::user())->find(...)` en `deriveSelectedPlot()`. Mismo alcance que ya usa el listado: no se amplía ni se reduce la visibilidad |
| Tests | `DashboardSigpacTamperingTest`: reescritura → `CannotUpdateLockedPropertyException`; variante sin Locked (resolución acotada) → `selectedPlot` nulo y `assertDontSee($ajena->name)`; selección de parcela propia sigue funcionando; bodega con parcela vinculada sigue funcionando. Ejecutar `tests/Feature/Viticulturist/RemoteSensing` |
| Riesgos | Bajo: 3 líneas. Alternativa considerada: solo `#[Locked]` (descartada: la segunda capa evita depender de una única defensa, criterio aplicado en S-3) |

### I-3 · Arquitectura — contrato único de `indexRoute()` (C-1: F-2 + BUG-5 + TST-1)

> **Estado actualizado el 20/11/2026: PENDIENTE**, siguiente en la cola, sin cambios respecto a este plan.

| Paso | Contenido |
|---|---|
| Problema | Tras guardar en 17 dominios (34 formularios) y en PAC, el productor aterriza en `/viticulturist/...` (otra URL, otro menú activo; en `MarketedHarvests` puede rebotar al dashboard del viticultor) |
| Evidencia | `Viticulturist/AbstractCreate.php:30-37` y `AbstractEdit.php:30-37` componen `"{rol}.{indexRoute()}"` y, si no existe, devuelven `indexRoute()` literal; 34 componentes devuelven `'viticulturist.x.index'` (doc 07 §2, doc 08 ROL-2); PAC usa `redirectRoute('viticulturist.pac.declarations.*')` en 5 sitios |
| Actual | Productor → `viticulturist.x.index` |
| Esperado | Productor → `producer.x.index`; viticultor sin cambios |
| Consumidores | 49 subclases de las dos bases; 82 `assertRedirect` existentes del viticultor (deben seguir verdes sin tocarlos) |
| Cambio mínimo | En las dos bases, quitar `^(viticulturist\|producer)\.` del valor de `indexRoute()` antes de componer (el mismo criterio que ya aplica `roleRoute()`, `helpers.php:341`). Sin tocar los 34 componentes. En PAC, sustituir las 5 redirecciones por `viticulturistRoleRedirect()` (trait existente) en un commit aparte |
| Tests | `TST-1` por reflexión sobre las 49 subclases (viticultor y productor: el nombre resuelto empieza por su prefijo y existe); 2 tests de comportamiento como productor (un dominio de base y PAC). Ejecutar los directorios de los 17 dominios + `tests/Feature/Producer` |
| Riesgos | Bajo–medio: toca dos clases base usadas por 49 formularios, por eso va con el test de reflexión antes de nada. Ya aprobado en orden en el roadmap global (C-1); es requisito previo del piloto y de cualquier decisión sobre ROL-1 |

**Siguientes en cola** (mismo formato al proponerlos): RND-19 (caché geográfica), SEG-2/ROL-15 (escrituras de plantaciones), F-1+BUG-1 (facturas), BUG-2 (trabajador de cosecha), RND-20 (caché de bodegas) y SEG-11 (tras decisión). S-11 y S-9 ya están hechos; lo que dejan pendiente está en §3.1.1.

## 6. Decisiones que necesito de ti

La columna **Recomendación** conserva lo propuesto el 19/11/2026. La columna **Estado** separa lo que el propietario ha decidido de forma expresa («**Decidido 2026-11-20**», resumiendo su instrucción) de lo que sigue pendiente, y anota el estado actualizado sin presentarlo como decisión.

| ID | Pregunta | Bloquea | Recomendación | Estado |
|---|---|---|---|---|
| DV-1 | ¿Autorizas tocar la **ruta** de `HarvestDeclarations\Edit` en I-1 aunque el piloto no esté iniciado? | I-1 | Sí: es una línea de ruta, no el refactor | **Decidido 2026-11-20:** autoriza corregir los parámetros de ruta de HarvestDeclarations, AgriInsurance y PlotCosts cuando se reproduzca BUG-24; no autoriza todavía el piloto completo de HarvestDeclarations. Estado actualizado el 20/11/2026: aplicado en `22164f1e`; el piloto no se ha iniciado |
| DV-2 | Los 3 casos de bodega/productor de BUG-24 (`LabelBatches`, `ExternalGrape`, `PromoteToReception`): ¿commit aparte en I-1 o excepción documentada? | TST-11 | Commit aparte: misma causa, misma corrección | **Decidido 2026-11-20:** corregir las cinco rutas adicionales con tests HTTP, renombrando solo el parámetro de ruta y conservando nombres de ruta y URLs. Estado actualizado el 20/11/2026: aplicado en `88f88e59` |
| DV-3 | **S-9:** ¿qué conserva el padre sobre un subviticultor que ya reclamó su cuenta (email, parcelas)? | S-9 | Bloquear email y nombre si `can_login`; revisar edición de parcelas aparte | **Decidido 2026-11-20:** una vez que un subviticultor reclama su cuenta, quien la creó no puede modificar su correo, credenciales ni datos de identidad protegidos; los permisos operativos restantes deben depender de autorizaciones explícitas, no exclusivamente de haber creado la cuenta. Estado actualizado el 20/11/2026: identidad corregida en `145cb812` (S-9); permisos sobre parcelas pendientes (S-9b, §3.1.1) |
| DV-4 | **SEG-11:** documentos de campaña en disco `local` con descarga autorizada (nunca `public`). ¿Hay ficheros en producción que conservar? | SEG-11 | `local`; comprobar antes `storage/` de producción (solo lectura) | **Decidido 2026-11-20:** no modificar todavía el almacenamiento de documentos; auditar discos, configuraciones y compatibilidad de los archivos existentes antes de decidir. Estado actualizado el 20/11/2026: SEG-11 sin tocar y auditoría previa pendiente |
| DV-5 | **Campaña cerrada (BUG-4, H-11, F-9):** ¿bloquea altas/ediciones del cuaderno? ¿Se programa `activities:lock-old` y con cuántos días? | BUG-3/4 | Sí bloquea; programar tras confirmar los 7 días | **Pendiente** |
| DV-6 | **Alcance de escritura:** confirmar que escribir exige **propiedad** (`viticulturist_id`) aunque la lectura incluya pares de bodega (SEG-2, SEG-3, SEG-5) | Carril S | Sí (mínimo privilegio, D-3) | **Pendiente de confirmación formal.** Estado actualizado el 20/11/2026: SEG-3 ya exige propiedad en PAC (`21e2304b`), por instrucción expresa del propietario sobre ese hallazgo; SEG-2 y SEG-5 siguen abiertos |
| DV-7 | **Cambios visibles (RA):** `status-badge` con su color real, botones Volver/Cancelar y textos recuperados, mensajes de teledetección | Carril V | Aprobar UI-7 y UI-5/8/9 juntos | **Decidido 2026-11-20:** aprueba corregir los colores de estado funcionalmente incorrectos y recuperar los botones de navegación ausentes, reutilizando Flux UI y `x-agro.*`, sin rediseño general. Estado actualizado el 20/11/2026: sin implementar (carril V) |
| DV-8 | **F-8 CUE:** la pantalla promete una exportación que no existe. ¿Se implementa, se oculta o se rotula como registro manual? | F-8 | Rotular como registro manual hasta implementar | **Pendiente** |
| DV-9 | **ROL-1:** ¿el productor debe poder entrar en `/viticulturist/*`? | Tras I-3 | Decidir después de I-3 | **Pendiente** |
| DV-10 | **Firma y cierre de campaña de campo (SEG-CAMPAÑAS-3c, H-11, BUG-4, NEG-12):** ¿`locked_at` equivale a campaña firmada? ¿Se pueden completar las firmas tras un cierre por API? | 3c | Distinguir cierre operativo y firma; unificarlos después | **Decidido 2026-11-23:** contrato transitorio **B**, con **C** como arquitectura definitiva futura (sin implementar todavía un servicio global de cierre). (1) `locked_at` es la fecha del primer cierre confirmado y ni las firmas ni otra llamada de cierre la sobrescriben. (2) **El cierre operativo (API) y la firma pueden ocurrir en momentos distintos:** una campaña cerrada por API puede tener pendientes la firma intermedia y la final, y es legítimo completarlas después con las autorizaciones correspondientes. (3) Una firma existente no se repite ni se sobrescribe y la final sigue exigiendo la intermedia. (4) Firmar no permite editar nombre, año, fechas operativas, descripción ni otros datos protegidos. (5) El cierre por API sigue respondiendo 422 si la campaña ya está bloqueada. (6) No cambian la semántica de `active` («bloqueada» no implica «inactiva»), la política de actividades y recepciones tras el cierre (DV-5, que sigue **Pendiente**) ni las reglas de suscripción de las campañas de vendimia. Estado actualizado el 23/11/2026: aplicado y verificado (SEG-CAMPAÑAS-3c-SEC) en `409487bc`. La pantalla de firma exige `financial_stats` (plan Completo, comentario de `routes/producer.php:427`) y el cierre por API no exige plan: un usuario sin plan puede cerrar desde el móvil pero no completar las firmas en la web. Es coherente con B, pero es una duda comercial abierta que **no se ha cambiado** |
| — | Vigentes de global/09: D-5 (`dark:`), D-6 (escala agro), D-7 (quién valida declaraciones), D-8, D-9 (borrar capas muertas) | — | — | — |

## 7. Qué no está en este roadmap

- Reorganizar carpetas por rol, nuevas capas (Repositories, Actions, interfaces) o un componente Create/Edit genérico configurable.
- Rediseño visual: todo cambio perceptible queda marcado RA y espera aprobación.
- Las vinculaciones con consentimiento (G-1): tarea aparte, con el [doc global 13](../global/13-diseno-tecnico-vinculaciones.md) como fuente de verdad de su diseño y de su activación; esta auditoría no las modifica. **F0, F1-0, F1-1 y F1-2 están completadas y commiteadas** (F0 `e8e80b8d`; F1-0 `b52328ea`; F1-1 `2381feeb`; F1-2 `2cb6bd04`, `270f16c3` y `894695e1`; el riesgo de concurrencia, `bc08eeda`; sin push), con **C1 apagado**: ningún interruptor está activo por defecto y solo se encienden dentro de los tests. C1 no se activa mientras haya **bloqueantes de activación**: son nueve y ninguno está resuelto. Abarcan la carrera al aceptar a la vez solicitudes de bodegas distintas (riesgo deducido del código, no reproducido), la compatibilidad con la app móvil, la respuesta del viticultor (pantalla, endpoints, notificaciones y caducidad), el tratamiento de las filas antiguas y de la herencia de beta, la solicitud explícita del consentimiento del cuaderno, la revocación coherente con el historial y el 500 heredado de `POST /link`. La lista numerada y el estado de cada uno se mantienen solo en el doc 13 (§13.4). S-9b depende de esta tarea.
- `memory_limit` y los 61 fallos preexistentes de la suite: tareas independientes (doc 07 del viticultor).
- Índices nuevos sin `EXPLAIN` con datos reales.

## 8. Límites

- La auditoría original fue estática: ningún hallazgo se reprodujo ejecutando. Los marcados **L** tienen el camino completo leído, sin reproducción; el primer paso de cada incremento es un test que debe **fallar antes** (si no falla, el hallazgo se descarta y se documenta). Desde el 2026-11-20 se reprodujeron así (**R**) S-9, S-11 (fenología), SEG-1, SEG-3 y BUG-24 (sus nueve rutas); el resto, incluidos los pendientes de §3.1.1, sigue en **L** o **H**.
- Verificados personalmente por quien redacta este documento, releyendo el código: BUG-24 (incluido el código de enlace de Livewire y Laravel), SEG-1, S-9, SEG-11, F-1, BUG-1, BUG-2, RND-19, UI-7, CMP-2. El resto procede de las seis auditorías paralelas, con `ruta:línea` en cada documento.
- Esfuerzo y prioridad son estimaciones del redactor, no mediciones. Las referencias de línea corresponden a `864d5dee`, salvo las de §3.1.1, comprobadas sobre `bc08eeda`; reconfirmarlas antes de cada incremento.
