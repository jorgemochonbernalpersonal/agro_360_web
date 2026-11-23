# 04 — Auditoría de seguridad y autorización del rol viticultor

> Estado: auditoría de solo lectura (2026-11-19) · rama staging · HEAD 864d5dee · la auditoría original no ejecutó código ni tests.
> **Estado actualizado el 20/11/2026:** S-9, S-11, SEG-1 y SEG-3 están corregidos (`145cb812`, `81780a1d`, `dc468338`, `21e2304b`) y cada uno se reprodujo con tests (**R**); la propuesta de `#[Locked]` sobre `$plots` queda descartada. El estado consolidado y los pendientes derivados (S-9b, S-11b, S-11c, SEG-5) están en [10](10-roadmap-consolidacion.md) §3.1.1; aquí solo se anota el estado de cada hallazgo y se conserva el análisis original.

Relacionados: [01 radiografía (S-n, Parte II)](../01-radiografia-viticultor.md) · [02 mapa de dependencias (H-n, §6)](../02-mapa-dependencias.md) · [06 Fase 0](../06-fase0-seguridad.md) · [global/02 roles y autorización](../global/02-roles-rutas-y-autorizacion.md) · [global/05 problemas (G-n)](../global/05-problemas-encontrados.md) · [global/13 vinculaciones](../global/13-diseno-tecnico-vinculaciones.md) (G-1, en curso en otra tarea: fuera de alcance).

**Niveles.** **L** = camino completo leído en el código actual (entrada del cliente → acción → consulta → efecto), sin reproducción. **H** = hipótesis pendiente (lectura parcial o depende de ejecución). **R** = reproducido mediante una prueba ejecutada: rojo antes de corregir y verde después (desde el 2026-11-20). Premisa de Livewire 3 usada: escalares y arrays públicos sin `#[Locked]` son reescribibles por el cliente (también claves anidadas de un array); los modelos Eloquent públicos viajan con checksum; toda acción pública admite parámetros arbitrarios. Todo lo que afecta a `App\Livewire\Viticulturist\*` afecta igual al **producer** (163 clases reutilizadas en `routes/producer.php`), salvo que se indique.

## 1. Resumen

- **Corregido y verificado en código:** S-1, S-1b, S-2, S-3, S-4, S-7 (parcial), G-2, G-3 (parcial), G-4 (parcial). Ver §2. **Corregidos el 2026-11-20 y reproducidos (R):** S-9 (identidad), S-11 (solo fenología), SEG-1 y SEG-3, que completa S-7 en las declaraciones.
- **Lo más grave detectado el 2026-11-19, ya corregido:** toma de cuenta de un subviticultor ya activado (S-9, Alta), secuestro de observaciones fenológicas ajenas por API (S-11, Alta) y una vulnerabilidad nueva que confirma la hipótesis del doc 06: `RemoteSensing\Dashboard::$allSigpacs` permite abrir **cualquier parcela del sistema** (SEG-1, Alta). Hoy no queda ninguna Alta abierta.
- **Causa raíz nueva y transversal:** `Plot::forUser()` es un **alcance de lectura** que, para viticultor/productor, incluye parcelas de **pares de la misma bodega**, de subviticultores y de pares del mismo supervisor (`app/Models/Builders/PlotQueryBuilder.php:17-27,71-117`). Se estaba usando como **alcance de escritura** en el arreglo de S-7 (SEG-3, corregido) y se sigue usando en el alta/edición de entregas (SEG-5) y en el índice de plantaciones (SEG-2). El doc 06 (S-2, nota final) afirmaba que `forUser` filtra por `viticulturist_id = usuario`: **es incorrecto**.
- **Barrido:** 126 acciones públicas con parámetro id; 117 aplicables al viticultor/productor; 113 acotan bien la propiedad y 4 no (SEG-4, SEG-2 y dos en componentes huérfanos). Los demás fallos no están en el id de la acción sino en propiedades públicas, reglas `exists:` o transiciones (§4). 96 hooks `updated*`; 11 cargan datos ajenos con `find()` sin acotar (lecturas de bajo impacto). `#[Locked]`: 1 uso en `app/Livewire/Viticulturist` (`Machinery/Edit.php:49`), 8 en todo el repo; desde SEG-1 son 2 (con `RemoteSensing/Dashboard.php:41`) y 9.
- **Ficheros:** sin descargas sin control de propiedad; el disco `private` que usan los documentos de campaña **no existe** en `config/filesystems.php` (SEG-11, funcional); capturas de soporte en disco público (SEG-10).

| Sev. | Abiertos (previos + nuevos) |
|---|---|
| Alta | — (S-9, S-11 y SEG-1 corregidas el 2026-11-20) |
| Media | S-5, S-6, S-12 (negocio), S-14, S-15, H-6, SEG-2, SEG-4 (SEG-3 corregida) |
| Baja | S-8, S-10, H-9, H-11, H-12, H-14, H-15, H-16, G-4 residual, G-5, SEG-5…SEG-9, SEG-10 (H) |
| Funcional | SEG-11, SEG-12, SEG-13 |

## 2. Estado de hallazgos previos

| ID | Estado | Sev. | Nivel | Evidencia actual | Nota |
|---|---|---|---|---|---|
| S-1, S-1b | CORREGIDO | — | L | `Support/Index.php:36-37` (`forUser`), `:104-105` (`public()`) | 61f33669, 4385dcc9 |
| S-2 (H-1) | CORREGIDO | — | L | `RemoteSensing/ExecutiveDashboard.php:213-222` | ce173107. Alcance real = `forUser` (incluye pares), ver SEG-5 |
| S-3 (H-7) | CORREGIDO | — | L | `Machinery/Edit.php:49,98` | 721032db |
| S-4 | CORREGIDO | — | L | `Pac/Declarations/Create.php:54`, `Edit.php:48-52` | f0141d25 |
| S-5 (H-3) | ABIERTO | Media | L | `Inventory/Movements.php:15` público sin tipo; `:27-32` dueño solo en `mount`; `:39,50` `render()` hace `findOrFail($this->stockId)` y lista movimientos sin `user_id` | Cambiando `stockId` se leen lote, almacén y movimientos (tratamientos, parcelas, usuario) ajenos |
| S-6 | ABIERTO | Media | L | `Concerns/WithSupplyPurchase.php:11,29,57-73,80-90`; `Models/SupplyPurchase.php:55-57` | `savePurchase()` usa `purchaseSupplyId` sin revalidar → el `created` incrementa `current_stock` del insumo **ajeno**, cantidad libre. Nuevo: `p_campaign_id` no tiene regla alguna (campaña ajena persistida) |
| S-7 | CAMBIADO (parcial) | Media | L | `WithViticulturistValidation.php:74-79` | Cerraba parcelas de terceros no relacionados, no de pares: los pares y subviticultores los cerró **SEG-3** (`21e2304b`, corregido). Parte de pagos: `Pac/Payments/Index.php:156` sigue `exists:` global (Baja) |
| S-8 (H-10) | ABIERTO | Baja | L | `OfficialReports/Create.php:136-191` (sin `validate()`; `Campaign::find` en `:149,160`); `WithOfficialReportBatch.php:11,21,25`; `Jobs/GenerateOfficialReportJob.php:189-190` | Nombre/fechas de campaña ajena en el informe firmado propio; `batchPeriods` público → nº ilimitado de informes y jobs; `reportType` sin validar en esa ruta. Las actividades sí se acotan al usuario (`Job:193`) |
| S-9 | CORREGIDO (identidad); parcelas: S-9b abierto | — | **R** | `Viticulturists/Edit.php:39-49,57-62` (antes de `145cb812`) | Ver §3.0 |
| S-10 | ABIERTO | Baja | L | `DigitalNotebook/AbstractActivityForm.php:233-234,247-257,65-75`; `CreateHarvest.php:144-145`; `EditHarvest.php:211`; `Concerns/WithHarvestControlPanel.php:66,142` | `crew_member_id` = cualquier usuario → `CrewMember::firstOrCreate` lo añade a «mis trabajadores» y su nombre aparece en `individualWorkers` (`:95-104`). Ampliado en SEG-6 |
| S-11 (H-4) | CORREGIDO (fenología); el resto: S-11b y S-11c abiertos | — | **R** (fenología) · H (los otros 17) | `Api/Viticulturist/PhenologyObservationController.php:53-54,71-78` (antes de `81780a1d`) + 17 controllers con `campaign_id` `exists:` global (lista igual a doc 02 §6 H-4; p. ej. `PlotCostController.php:62`) | Ver §3.0 |
| S-12 (H-5) | ABIERTO | Media (negocio) | L | `routes/api.php:597-823`; ability solo en `:649,650,779,798` | Plan free usa por API PAC, ROPO, costes, clientes… que la web cierra (`routes/viticulturist.php:128`) |
| S-13 (H-8) | CAMBIADO | Baja | L | `Plots/Show.php:79-117` | Ya no sobrescribe la fila del dueño (campaña y `viticulturist_id` del servidor, `:93-101`). Sigue sin `can('update')`: un par crea **su** fila sobre una parcela que solo puede ver; fijado como legítimo por `tests/Feature/Plots/ShowEnvironmentSecurityTest.php:76`. Visibilidad entre pares = decisión G-7 N |
| S-14 (H-13) | ABIERTO | Media | L | `QuickEntry.php:46-50,54-65` | `activityType` `required\|string` (cualquier tipo, sin detalle fito/cosecha), `notes` sin `max`, campaña puede ser `null`, plan free |
| S-15 | ABIERTO | Media | L | `HarvestDeclarations/Edit.php:90,118` (sin `isDraft`); `Index.php:69-73` `markAccepted`; API `HarvestDeclarationController.php:57,67` (`string\|max:50`) | Contradice la decisión provisional del doc 06 (nadie pone `accepted/rejected`). Por API un valor fuera de catálogo rompe `HarvestDeclaration.php:70` (500 en el listado propio). Mismo patrón API en `FertilizationPlanController.php:55` y `PlannedWorkController.php:78` |
| H-6 | ABIERTO | Media | L | `Concerns/WithInvoiceClientAddress.php:11-30`; reglas `WithInvoiceFormRules.php:22`, `WithInvoiceEditRules.php:37`; vista `invoices/create.blade.php:35`; PDF `InvoicePdfController.php:71-72` | Lee direcciones de cualquier cliente y permite imprimirlas en factura propia. Gemelo en `WithProducerInvoiceItems.php:104-111` (productor) |
| H-9 | ABIERTO | Baja | L | `exists:` global en `CreatePhytosanitaryTreatment.php:187,197`, `Edit…:226,235`, `CreatePostHarvest.php:109`, `EditPostHarvest.php:121`, `Inventory/CreateStock.php:54,60`, `EditStock.php:51`, `Supplies/Create.php:91`, `Edit.php:102`, `EnergyUsages/Create.php:86`, `Edit.php:99`, `ContainerReturns/Create.php:63`, `Edit.php:66`; `Exploitations/Index.php:93-99` (`dgc_plot_planting_id` sin regla) | Sin efecto sobre stock ajeno: `PhytosanitaryTreatmentObserver.php:54` consume por `user_id` |
| H-11 | ABIERTO | Baja | L | `locked_at` solo se escribe (`CampaignSign/Index.php:116`, API `CampaignController.php:113-116`); ningún formulario lo lee; `activities:lock-old` sin programar (0 refs en `routes/`, `bootstrap/`) | API `lock` salta mid/final: decidido como legítimo (cierre operativo ≠ firma, DV-10). Estado actualizado el 23/11/2026: la firma ya no sobrescribe `locked_at`, ni la firma ni el cierre API se pisan entre sí (ambos releen bajo `lockForUpdate`) y la acción de firma repite rol, plan y propietario (aplicado en `409487bc`; las líneas citadas son las del estado anterior, hoy `CampaignSign/Index.php:94-95` y `CampaignController.php:110-123`) |
| H-12 | ABIERTO | Baja | L | `routes/api.php:143` sin `password.changed` | |
| H-14 | ABIERTO (inalcanzable) | Baja | L | `Personal/Workers/Index.php:175,206-222` | Sin ruta ni embed. Ver SEG-8 |
| H-15 | ABIERTO | Baja | L | `Containers/Edit.php:63,99,124-125`; `Create.php:61` | Rutas arbitrarias en `photos`/`thumbnail_img`; ningún código borra esas rutas (sin borrado arbitrario) |
| H-16 | ABIERTO | Baja | L | `Settings/Invoicing.php:81,84,93,97`; `Settings/Taxes.php:30,73` | Contador de facturas reiniciable (Verifactu) |
| H-17 | ABIERTO (fragilidad) | — | L | `Shared/AbstractEdit.php:72-77` | No es vulnerabilidad; falla cerrado |
| H-18 | DESCARTADO | — | L | `Clients/Insights.php:74-97` acotado por `user_id`; `routes/remote-sensing.php:56-58` llama a un método inexistente | Ver SEG-12 |
| H-19 | ABIERTO (decisión) | — | L | API `PlotController.php:250` vs `PlotPolicy.php:139-152` | Divergencia, no fuga |
| H-20 | CAMBIADO | — | L | — | Patrón, no vulnerabilidad: cada caso se evalúa en §4 |
| Hipótesis `Dashboard::$allSigpacs` | CONFIRMADA por lectura y reproducida; CORREGIDA (`dc468338`) | — | **R** | — | **SEG-1** |
| Clave `executive_dashboard_summary_{plotId}` | DESCARTADO | — | L | `ExecutiveDashboard.php:108-122` | Se autoriza (`findOwnedPlot`) antes de leer la caché y el contenido solo depende de la parcela |
| G-3 | CAMBIADO (parcial) | Media | L | `PlotPolicy.php:29,44`, `ClientPolicy`, `PlotPlantingPolicy.php:40` | Residual: SEG-2 (toggle de plantaciones sin Policy) y SEG-9 |
| G-4 | CAMBIADO | Baja | L | = S-13 | |
| G-5 | ABIERTO | Baja | L | sin `addPersistentMiddleware` en `app/`, `bootstrap/`, `config/` | Una bajada de plan a mitad de sesión no corta acciones Livewire ya montadas |
| G-7 N / G-8 | ABIERTO (decisión) | Info | L | `PlotQueryBuilder.php:104-115`; API `PlotController.php:168-170` | Web ve pares; API solo propias. Ver §6 |

### 3.0 Detalle de S-9 y S-11 (Alta; análisis del 2026-11-19, corregidos el 2026-11-20)

- **S-9 · toma de cuenta.** `Viticulturists\Edit::mount` solo exige vínculo padre (`:27-31`); `save()` actualiza `email` (`:43-46`) sin mirar `can_login`. El trait de invitación sí lo exige (`Traits/WithViticulturistInvitation.php:26,51`). Camino: el padre cambia el email de un subviticultor que ya reclamó su cuenta → «olvidé mi contraseña» al nuevo correo → acceso a la cuenta. Además `HasHierarchy::canEditViticulturist` (`Models/Traits/HasHierarchy.php:221-231`) ignora `can_login`: el padre conserva edición de parcelas tras la reclamación (decisión de negocio). Quién: viticultor Pro con subviticultores (no productor: esta clase no está en `routes/producer.php`). **Corregido (`145cb812`, R):** `mount` y `save` hacen `abort_if` si la cuenta tiene `can_login` (decisión DV-3); tests `EditClaimedAccountSecurityTest` (2, rojos antes). **Pendiente, S-9b (L):** `canEditViticulturist` sigue ignorando `can_login`; es una decisión de diseño que depende de las vinculaciones F1, cuyo vínculo V-V rellena `parent_viticulturist_id` (`LinkRecordStore.php:84`): [10](10-roadmap-consolidacion.md) §3.1.1.
- **S-11 · secuestro de observaciones fenológicas.** `PhenologyObservationController::store` valida `plot_planting_id` y `campaign_id` solo con `exists:` (`:53-54`) y hace `updateOrCreate([planting, campaign, event], [... 'viticulturist_id' => $user->id])` (`:71-77`). Con la plantación y campaña de la víctima, **reescribe su fila y se la asigna**; la respuesta carga parcela, variedad y campaña (`:78`). La web lo impide (`Phenology/Create.php:123-124`). Quién: cualquier viticultor/productor con token, cualquier plan. **Corregido en fenología (`81780a1d`, R):** el controlador exige plantación propia y campaña propia (404 si no); tests `PhenologyObservationOwnershipTest` (3 rojos antes y 2 verdes legítimos). **Pendiente (H):** S-11b, los otros 17 controllers con `exists:` global (que por sí solo no prueba la vulnerabilidad: hay que leer cada `store`/`update`), y S-11c, el oráculo 422/404 (cambiarlo altera el contrato de la API): [10](10-roadmap-consolidacion.md) §3.1.1.

## 3. Vulnerabilidades nuevas

### SEG-1 · Teledetección avanzada: `allSigpacs` reescribible abre cualquier parcela — Alta · **R** · **corregido** (`dc468338`)
- **Camino:** `RemoteSensing/Dashboard.php:40` `public array $allSigpacs` → el cliente envía `allSigpacs.0.plot_id = <id ajeno>` y `selectedSigpacId = allSigpacs.0.id` → `updatedSelectedSigpacId()` (`:158-163`) solo comprueba que el id esté en ese mismo array manipulado → `HasPlotLoader::deriveSelectedPlot()` (`Traits/HasPlotLoader.php:101-102`) hace `Plot::find()` **sin alcance** → `loadPlotData()` (`:224-259`) carga historial NDVI de la parcela ajena sin filtro de recinto (`Traits/HasHistoricalAnalysis.php:173-178`), clima/suelo/previsión de su ubicación; la vista pinta nombre y municipio (`dashboard.blade.php:170-171`); `exportCSV/exportPDF` (`HasHistoricalAnalysis.php:48,67`) la exportan; `requestInitialData()` (`:293-312`) encola `UpdatePlotNdviJob` y `requestDataForDate()` (`:268-291`) llama a Copernicus y guarda datos sobre la parcela ajena.
- **Causa:** el check anti-IDOR (`:160`) valida contra estado del cliente; la resolución final no usa `forUser`.
- **Quién:** viticultor Pro, productor y bodega (`routes/remote-sensing.php:21`, ability `remote_sensing`). **Impacto:** lectura de ubicación y datos agronómicos de cualquier parcela (ids secuenciales), coste de APIs externas y escritura de datos derivados ajenos.
- **Corrección mínima (propuesta original):** `#[Locked]` en `$allSigpacs` y `$plots`; en `deriveSelectedPlot()` usar `Plot::forUser(Auth::user())->find(...)`. **Aplicada (`dc468338`):** `#[Locked]` solo en `$allSigpacs` y `forUser()->find` en `deriveSelectedPlot()`. **`$plots` descartada (L):** con `legacy_model_binding` en `false` (`config/livewire.php:104`), Livewire guarda en el snapshot firmado solo las claves de la colección y la reconstruye con una consulta por ids (`vendor/livewire/livewire/src/Features/SupportModels/EloquentCollectionSynth.php:48-79`); cualquier escritura del cliente sobre sus elementos lanza una excepción (`:85-87`), así que `#[Locked]` no añade protección. Nivel de evidencia y borrador ejecutado: [10](10-roadmap-consolidacion.md) §3.1.1 (DOC-1).
- **Test:** `DashboardSigpacTamperingTest::test_tampered_sigpac_list_cannot_select_a_foreign_plot` → `set('allSigpacs.0.plot_id', $ajena->id)` lanza `CannotUpdateLockedPropertyException`; variante sin Locked: `assertSet('selectedPlot', null)` y `assertDontSee($ajena->name)`. **Tests aplicados:** `DashboardSigpacTamperingTest::test_tampered_sigpac_list_never_selects_nor_renders_a_foreign_plot` (rojo antes) y `test_plot_that_left_the_read_scope_is_not_resolved_from_the_loaded_list` (segunda capa: una parcela que sale del alcance no se resuelve desde la lista ya cargada), más tres casos de no regresión.

### SEG-2 · Índice de plantaciones: activar/desactivar sin Policy — Media · L
- **Camino:** `Plots/Plantings/Index.php:45-50` `toggleActive($plantingId)` busca en `Plot::forUser()` (lectura) y actualiza `active` **sin** `can('update')`. La ruta no tiene `can:` (`routes/plots.php:22`); la edición sí (`:24-25`). `Plots/Index.php:45-52` sí comprueba `update`.
- **Quién/impacto:** un viticultor desactiva plantaciones de pares de su bodega; una bodega, las de cualquier viticultor vinculado (incluidas cuentas reales vinculadas por G-1); el **admin de solo lectura**, todas (residual de G-3; `tests/Feature/Admin/ReadOnlyAdminSharedWritesTest.php:51-60` solo prueba la Policy).
- **Corrección:** tras el `findOrFail`, `if (! $user->can('update', $planting)) abort(403);` (mismo patrón que `Plots/Index.php:50`).
- **Test:** `PlantingToggleAuthorizationTest::test_peer_and_read_only_admin_cannot_toggle_a_planting` → `assertForbidden()` y `active` sin cambios; el dueño sí puede.

### SEG-3 · PAC: parcelas de pares en la declaración propia (residual de S-7) — Media · **R** · **corregido** (`21e2304b`)
- **Camino:** `Pac/Declarations/Create.php:64` y `Edit.php:62` llaman a `abortUnlessPlotsOwned()`, que cuenta con `Plot::forUser()` (`WithViticulturistValidation.php:76`); el listado del formulario usa `viticulturist_id` (`Create.php:152-157`) y `validatePacDeclaredAreas()` hace `continue` con lo no propio (`WithViticulturistValidation.php:86-97`). Una parcela de un par de la bodega pasa el control, se salta la validación de superficie y se persiste como ítem.
- **Quién:** viticultor Pro/productor vinculado a bodega. **Impacto:** declaración PAC (y su PDF, `PacDeclarationPdfController.php:18`) con parcelas de otro agricultor. El test de S-7 solo usa un tercero sin vínculo (`DeclarationForeignPlotSecurityTest.php:53-95`).
- **Corrección:** `Plot::where('viticulturist_id', Auth::id())` en `abortUnlessPlotsOwned()` (mismo criterio que la lista).
- **Test:** `DeclarationForeignPlotSecurityTest::test_create_rejects_a_peer_plot_from_the_same_winery` → `assertForbidden()`, 0 `PacDeclarationItem`. **Tests aplicados (`21e2304b`, rojos antes):** `test_create_rejects_a_plot_of_a_winery_peer`, `test_edit_rejects_a_plot_of_a_winery_peer_and_keeps_existing_items` y `test_create_rejects_a_plot_of_a_sub_viticulturist_created_by_the_user`: la declaración exige parcelas propias (`viticulturist_id`), sin pares ni subviticultores.

### SEG-4 · Informes oficiales: vista previa de informe ajeno → código de verificación → NIF e IP — Media · L
- **Camino:** `OfficialReports/Traits/WithPreviewReportModal.php:16` asigna `OfficialReport::findOrFail($id)` a la propiedad pública **antes** de comprobar el dueño (`:18-22`, solo `addError`). El cliente fija `showPreviewModal = true` (`:10`, público) → `partials/_preview-modal.blade.php:2,22` pinta tipo, periodo y `verification_code` ajenos → la ruta pública `/verify-report/{code}` (`routes/web.php:174`) muestra nombre, NIF, municipio, IP de firma y metadatos (`reports/verification-result.blade.php:79-92,115-123`).
- **Causa:** se corrigió en compartir e invalidar (`WithShareReportModal.php:19-31`, `WithInvalidateReportModal.php:19-28`) pero no en vista previa. **Quién:** viticultor Pro/productor.
- **Corrección:** `OfficialReport::where('user_id', auth()->id())->find($reportId)` antes de asignar.
- **Test:** `OfficialReportPreviewOwnershipTest::test_foreign_report_is_never_assigned_nor_rendered` → `call('openPreviewModal', $ajeno->id)->assertSet('reportToPreview', null)->set('showPreviewModal', true)->assertDontSee($ajeno->verification_code)`.

### SEG-5 · Alcance de lectura usado para escribir (entregas y teledetección) — Baja · L · **abierto** (no reproducido; pendiente de la decisión DV-6, [10](10-roadmap-consolidacion.md) §6)
- `Harvests/CreateDelivery.php:187-195` y `EditDelivery.php:245-251` validan `plot_planting_id` contra `Plot::forUser()`; la UI ofrece esas plantaciones (`CreateDelivery.php:167`). Se pueden declarar entregas sobre plantaciones de pares. El enlace con recepciones sí está acotado por lote (`CreateDelivery.php:227`, `Observers/HarvestObserver.php:217`). La fila aparece en el listado propio y su detalle (`Harvests/Show.php:28`, `viewHarvestSummary` = dueño de la parcela) da 403.
- `ExecutiveDashboard::generateData/refreshData` (`:155-201`) encola Sentinel-2 e invalida caché de parcelas de pares (visibles por `forUser`).
- **Corrección:** para escritura, `Plot::where('viticulturist_id', Auth::id())` (más subviticultores si negocio lo decide). **Test:** `CreateDeliveryOwnershipTest::test_rejects_a_peer_planting` → `assertHasErrors('plot_planting_id')`.

### SEG-6 · Lecturas IDOR de bajo impacto no inventariadas — Baja · L
| Sitio | Entrada | Fuga |
|---|---|---|
| `Calendar.php:22,144`; `Concerns/WithCalendarEvents.php:164` | `selectedCampaign` público (`wire:model`) | nombre, año e hitos de cualquier campaña (`calendar.blade.php:17`) |
| `DigitalNotebook.php:17,52,70` | `selectedCampaign`: `mount` valida, el hook no | nombre de campaña ajena |
| `Phenology/Index.php:18,22,73` | `?filter_planting_id=` en la URL (GET) | parcela y variedad de cualquier plantación (`phenology/index.blade.php:25-26`) |
| `WithHarvestControlPanel.php:66-90,142`; disparado por `WithHarvestFormFields.php:92,117` | `plot_id`, `plot_planting_id` | productos y fechas de tratamientos fitosanitarios de parcela ajena (`create-harvest.blade.php:28`), datos de plantación |
| `AbstractActivityForm.php:65-75,110-112` | `plot_id`, `campaign_id` | plantaciones y campaña ajenas |
| `CreatePhytosanitaryTreatment.php:78-80,117`; `EditPhytosanitaryTreatment.php:156` | `field_applicator_id`, `product_id` | nº ROPO del aplicador ajeno; producto ajeno |
| `ContainerReturns/Create.php:48-51`; `Inventory/EditStock.php:140`; `WithEstimatedYieldForm.php:105,119` | ids de producto/plantación | nombre y nº de registro; superficie |
- **Corrección:** acotar cada `find()` (`forViticulturist`, `whereHas('plot', viticulturist_id)`, `user_id`). **Test tipo:** `CalendarCampaignOwnershipTest::test_foreign_campaign_name_is_not_rendered`.

### SEG-7 · Firma digital: cambio de contraseña de firma sin reautenticación — Baja · L
`Concerns/WithSettingsSignature.php:28-71` sustituye la contraseña de firma existente sin pedir la actual ni la de acceso; el flujo de «olvido» sí exige la de acceso (`:93`). Una sesión ajena abierta puede firmar informes oficiales. **Corrección:** si `hasDigitalSignature`, exigir `Hash::check` de la contraseña de acceso. **Test:** `SignaturePasswordChangeTest::test_existing_signature_requires_login_password`.

### SEG-8 · Componentes huérfanos con IDOR latente — Baja · L (inalcanzable hoy)
`Viticulturists/Index.php:47-80` `assignToCrew()` mueve **cualquier** `CrewMember` a una cuadrilla propia (sin `editableBy`, a diferencia de `Concerns/WithCrewManagement.php:26-28`). La clase no tiene ruta (`routes/viticulturist.php:286-288` redirige) ni embed. Igual que H-14. **Corrección:** eliminar ambos huérfanos (decisión de limpieza).

### SEG-9 · Policies con admin = true sin solo lectura — Baja · L (latente)
`InvoicePolicy.php:15-35`, `HarvestPolicy.php` (`update`), `HarvestDeliveryPolicy.php:10-31` devuelven `true` para todo admin. Hoy ninguna ruta de escritura de esos modelos admite admin, por eso es latente. **Corrección:** `! $user->isReadOnlyAdmin()` en `update/delete`. **Test:** unitario de Policy por modelo.

### SEG-10 · Capturas de soporte en disco público — Baja · H
`Support/CreateTicket.php:41` guarda en `public` (`support-tickets/`); cualquiera con la URL las descarga sin sesión. Nombres aleatorios (no adivinables) → H: depende de que la URL no se filtre. Decisión: disco `local` + descarga autorizada.

### SEG-11…13 · Hallazgos funcionales encontrados durante la auditoría (no seguridad)
- **SEG-11 (L):** `Storage::disk('private')` (`CampaignDocuments/Index.php:80-83,108`, `CampaignDocumentController.php:17-21`) no está definido en `config/filesystems.php:31-62` → `InvalidArgumentException` al subir, descargar o borrar. Sin tests que lo cubran. Riesgo: un «arreglo» a `public` expondría los documentos. Corrección: usar `local`.
- **SEG-12 (L):** `/remote-sensing/report/global` llama a `generateGlobalReport()`, que no existe en `RemoteSensingReportService` → 500.
- **SEG-13 (L):** `EditDelivery.php:138-152` pone `harvest_id = null` y después busca `harvest()->first()` → la bodega nunca recibe el aviso de desvinculación.

## 4. Barrido de acciones, propiedades y hooks

Método: grep de `public function x(...$…id…)` (126), lectura de 8 líneas de cuerpo y revisión manual de lo no reconocido; grep de `find(…$this->…)` y de los 96 hooks `updated*`. Excluidos: 7 de traits solo de supervisor (`WithGrower*`, `WithViticulturistAssignment`, `WithWineryNotes`) y 2 de catálogo (`getMunicipalities`).

**Protegidos (resumen por mecanismo):**

| Mecanismo | Dominios |
|---|---|
| `findOwned` (`Viticulturist/AbstractIndex.php:28-31`) | AdvisoryMemberships, AgriInsurance, BiodiversityRecords, Certifications, CommercialAuthorizations, ContainerReturns, CueExports (+estado), EnergyUsages, FertilizationPlans, FieldApplicators, FieldEquipment, HarvestByproducts, HarvestDeclarations (Index), MarketedHarvests, PhytosanitaryAlerts, PlannedWorks, PlotCosts, PlotEnvironments, ResidueAnalyses/Managements, SoilAnalyses, Subcontracting, WaterConcessions |
| Scope + Policy | Campaign (`forViticulturist` + `can`), Machinery, actividades del cuaderno (`AbstractActivityIndex.php:82-92`), Personal (`Personal/Index.php:20-25`, `Show.php:31-35`, `WithCrewManagement` con `editableBy`), Plots `toggleActive`/`generateMap`, `GeneratesCatastroGeometry.php:31-33` |
| `user_id`/`viticulturist_id` inline | Containers, Warehouse/ProductStock/Supply, PhytosanitaryProducts, CampaignDocuments, Clients, Invoices (`findInvoice` + estado), HarvestSale (`toggleHarvest` acotado; `save` valida con `validateViticulturistHarvestOwnership`), Pac Declarations/Payments, Exploitations DGC, Harvests disputa (`Show.php:56-59`), OfficialReports compartir/invalidar/descargar, Support (S-1), WineryAccess (`viticulturist_id` + `pending`), invitaciones de subviticultores, notificaciones (`Auth::user()->notifications()`) |
| Resolución acotada de propiedades | `ExecutiveDashboard::findOwnedPlot`, `Dashboard::loadComparisonData` (`:206`), `Plots/Index::auditPlotId` (`:164`), `CampaignSign` (`:33-48`), `WithInvoiceHarvestItems.php:59-62` |

**No protegidos (detalle):**

| Sitio | Tipo | Protección | ID |
|---|---|---|---|
| `Inventory/Movements.php:15,50` | propiedad escalar | solo `mount` | S-5 |
| `WithSupplyPurchase.php:11,29,57` | propiedades escalares | ninguna en `savePurchase` | S-6 |
| `WithPreviewReportModal.php:14-25` | acción con id | asigna antes de comprobar | SEG-4 |
| `OfficialReports/Create.php:31,136`; `WithOfficialReportBatch.php:11` | escalar + array | sin `validate()` | S-8 |
| `RemoteSensing/Dashboard.php:40,158` + `HasPlotLoader.php:102` | array | valida contra el propio array | SEG-1 |
| `Plots/Plantings/Index.php:45` | acción con id | alcance de lectura, sin Policy | SEG-2 |
| `Pac/Declarations/{Create,Edit}::save` (claves de `items`) | array | alcance de lectura | SEG-3 |
| `Harvests/{Create,Edit}Delivery` `plot_planting_id` | escalar | alcance de lectura | SEG-5 |
| `Viticulturists/Edit.php:39` | acción | sin `can_login` | S-9 |
| `AbstractActivityForm.php:233-234,247` | escalares | `exists:` global | S-10 |
| `WithInvoiceClientAddress.php:11`; `client_address_id` | hook + escalar | ninguna / `exists:` global | H-6 |
| `HarvestDeclarations/Edit.php:90`, `Index.php:69` | escalar + acción | sin whitelist ni estado | S-15 |
| `QuickEntry.php:20,46` | escalar | `string` libre | S-14 |
| `Containers/{Create,Edit}::$existingPhotos` | array | ninguna | H-15 |
| `Pac/Payments/Index.php:34,156`; `Exploitations/Index.php:27` | escalares | `exists:` global / ninguna | S-7b, H-9 |
| hooks y computed de SEG-6 | hooks | ninguna (solo lectura) | SEG-6 |
| `Viticulturists/Index.php:47`; `Personal/Workers/Index.php:175,206` | acciones | ninguna (huérfanos) | SEG-8, H-14 |

## 5. Matriz de Policies y transiciones

| Modelo | Policy | Web | API |
|---|---|---|---|
| Plot | `PlotPolicy` (view = `forViticulturist`, con pares; update = propias + subviticultores) | `can:` en rutas + `can()` en Livewire | `where viticulturist_id` (solo propias) |
| PlotPlanting | `PlotPlantingPolicy` (derivada) | edición con `can:`; `toggleActive` sin Policy (SEG-2) | solo lectura propias |
| Campaign | `CampaignPolicy` (`!locked_at`; sin `lock`) | Policy | `forViticulturist` + `lock` inline |
| AgriculturalActivity | Policy (`!is_locked`) | `mountEditGuards` (`AbstractActivityForm.php:138-163`), solo en `mount` (H-11) | `forViticulturist` + `is_locked` inline |
| Crew, Machinery | Policy | Policy | `forViticulturist` |
| Client | `ClientPolicy` (G-3 corregido) | `can:` + `user_id` | `user_id` |
| Invoice, Harvest, HarvestDelivery | Policy (admin = true, SEG-9) | `findInvoice` / `authorize` | lectura acotada |
| ~37 modelos sin Policy (lista en [02 §4.3](../02-mapa-dependencias.md)) | — | `authorizeOwnership` (`Shared/AbstractEdit.php:72-77`) / `findOwned` / inline | inline; FKs con `exists:` global (S-11) |

| Transición | Guardia actual | Estado |
|---|---|---|
| PAC `draft→submitted` | whitelist + `isDraft` (`Create.php:54`, `Edit.php:48-52`, `Index.php:16-19`) | OK; `approved/rejected`: nadie (decisión provisional) |
| HarvestDeclaration → `accepted/rejected` | ninguna (web y API) | ABIERTO S-15 |
| HarvestDelivery `pending→matched/disputed` | servidor (enlace por lote); disputa acotada por estado | OK; SEG-13 funcional |
| Invoice `draft→sent/cancelled/borrado` | `findInvoice` + `status === draft` (`Invoices/Index.php:62-170`) | OK; contador editable (H-16) |
| Firma de campaña mid→final→`locked_at` | dueño + orden (`CampaignSign/Index.php:55-120`) | OK web; API `lock` salta pasos y el bloqueo no se aplica (H-11) |
| OfficialReport `valid→invalid` | dueño + contraseña de acceso + ventana | OK; vista previa SEG-4 |
| NotebookAccessRequest aprobar/rechazar/revocar | `viticulturist_id` + `pending` (`WineryAccess/Index.php:20-130`) | OK |
| CueExport `draft→generated→sent` | `findOwned` + estado | OK; `Edit` comprueba borrador solo en `mount` (`CueExports/Edit.php:30`) |

**Admin de solo lectura:** no entra en rutas del viticultor; en recursos compartidos queda SEG-2. **Productor híbrido:** `PlotPolicy` lo trata como viticultor y `HarvestPolicy` como ambos; los modelos por `user_id` (Container, ProductStock, PhytosanitaryProduct, Warehouse) son los mismos registros en sus pantallas de bodega y de viticultor. No se ha encontrado escalada específica del productor.

## 6. Coherencia de alcance

| Caso | Listado / formulario | Acción o detalle | Efecto |
|---|---|---|---|
| Parcelas en formularios del cuaderno | `AbstractActivityForm::plots()` usa `forUser` (`:82`) | `plotOwnershipRule` exige propia (`WithOwnershipRules.php:51-62`) | se ofrecen parcelas de pares que luego dan error de validación |
| PAC | lista solo propias (`Create.php:154`) | acepta pares (SEG-3) | el servidor acepta más de lo que muestra |
| Entregas | ofrece y acepta plantaciones de pares | `Harvests/Show` 403 (`viewHarvestSummary`) | fila visible → 403 al abrir (SEG-5) |
| Plantaciones | lista pares (`Plantings/Index.php:79`) | `toggleActive` permitido, `edit` 403 | escritura sin Policy (SEG-2) |
| Teledetección | lista y opera sobre pares (`forUser`) | coherente con `PlotPolicy::view` | depende de decisión G-7 N |
| Web vs API parcelas | pares visibles | API solo propias | G-8 |
| Web vs API fenología / FKs | reglas de propiedad | `exists:` global | S-11 |
| Web vs API estado de declaración | `in:` con 4 estados | `string` libre | S-15 |
| Web vs API plan | `require.ability:financial_stats` | 4 rutas | S-12 |

## 7. Ficheros

| Flujo | Disco | Validación | Descarga | Borrado | Riesgo |
|---|---|---|---|---|---|
| Documentos de campaña | `private` **no definido** | `file\|max:20480\|mimes:pdf,jpg,jpeg,png,doc,docx,xls,xlsx` (`CampaignDocuments/Index.php:153`) | `CampaignDocumentController.php:13` (dueño) | dueño (`:104-110`); no borra el anterior al reemplazar | SEG-11 |
| Informes oficiales | `local` | generado | `OfficialReportController.php:13,25` (dueño) | — | página pública de verificación expone NIF e IP por diseño; agravado por SEG-4 |
| Imagen de maquinaria | `public` | `image\|max:2048` | URL pública con nombre aleatorio | ruta desde el modelo (S-3) | OK |
| Fotos de contenedores | `public` | `photos.*` `image\|max:2048` | URL pública | — | H-15 (rutas del cliente persistidas, sin borrado) |
| Capturas de soporte | `public` | `images.*` `image\|max:5120`, máx. 5 | URL pública | — | SEG-10 |
| Certificado Verifactu | `local`, cifrado (`VerifactuCertificateService.php:21,43`) | `extensions:p12,pfx\|max:5120` | — | por usuario | OK |
| PDF al vuelo (PAC, factura, albarán, cosechas, inventario) | — | — | dueño o Policy (`PacDeclarationPdfController.php:14`, `InvoicePdfController.php:63-76`, `HarvestDeliveryAlbaranController.php:17`) | — | OK |
| `document_file`, `certificate_file` | texto libre (`string\|max:500`) | — | nunca se usan como ruta | — | OK |

No se ha encontrado ninguna ruta de fichero recibida del navegador que llegue a `Storage::delete` o a una descarga (S-3 era el único caso).

## 8. Correcciones mínimas propuestas y tests

Orden por severidad y riesgo de la corrección. Ninguna introduce capas nuevas.

| # | ID | Corrección mínima | Test de regresión (aserción) |
|---|---|---|---|
| 1 | S-9 | En `save()`, rechazar el cambio de email si `can_login` (o quitar el campo) | `test_parent_cannot_change_email_of_claimed_account` → 403, email intacto |
| 2 | SEG-1 | `#[Locked]` en `$allSigpacs` (`$plots` descartado, ver SEG-1) + `forUser()->find` en `deriveSelectedPlot` | ver SEG-1 |
| 3 | S-11 | En `PhenologyObservationController::store`, comprobar plantación (`whereHas('plot', viticulturist_id)`) y campaña (`forViticulturist`), como `EstimatedYieldController.php:85-93`; regla compartida `ownedCampaign` para los 17 restantes | `test_store_rejects_foreign_planting_and_keeps_victim_record` → 404/422, `viticulturist_id` de la víctima intacto |
| 4 | SEG-2 | `can('update', $planting)` en `toggleActive` | ver SEG-2 |
| 5 | S-6 | `Supply::where('viticulturist_id', Auth::id())->findOrFail($this->purchaseSupplyId)` en `savePurchase` + `campaignOwnershipRule(false)` para `p_campaign_id` + `#[Locked]` | `test_cannot_purchase_into_foreign_supply` → 404 y `current_stock` ajeno sin cambios |
| 6 | S-5 | `#[Locked] public int $stockId` + `where('user_id', Auth::id())` en `render()` | `test_stock_id_cannot_be_rewritten` → `CannotUpdateLockedPropertyException` |
| 7 | SEG-4 | comprobar dueño antes de asignar (patrón de `WithShareReportModal`) | ver SEG-4 |
| 8 | SEG-3 | `abortUnlessPlotsOwned` con `viticulturist_id` | ver SEG-3 |
| 9 | H-6 | `Client::where('user_id', Auth::id())` en ambos `updatedClientId` + `Rule::exists('client_addresses','id')->where('client_id', $this->client_id)` | `test_foreign_client_addresses_are_never_loaded_nor_saved` |
| 10 | S-15 | whitelist `draft\|submitted` en `Edit` (web) y API; decidir `markAccepted` (decisión provisional del doc 06) | `test_viticulturist_cannot_set_accepted_or_rejected` (web, acción e API) |
| 11 | S-14 | `in:` con los tipos sin detalle obligatorio + campaña obligatoria | `test_quick_entry_rejects_unknown_or_detail_required_types` |
| 12 | S-8 | `$this->validate()` al inicio de `confirmAndGenerateReport` y `generateBatchReports`; periodos recalculados en servidor | `test_confirm_rejects_foreign_campaign` → errores y `Queue::assertNothingPushed()` |
| 13 | S-10, H-9 | `crewOwnershipRule()` en `commonRules`; `crew_member_id` limitado a `individualWorkers`/`editableBy`; reglas «owned» para producto, aplicador, almacén, maquinaria | `test_cannot_assign_foreign_crew_or_arbitrary_user` → errores, 0 `CrewMember` nuevos |
| 14 | SEG-5…SEG-9 | según cada ficha | según cada ficha |
| 15 | S-12, G-5, H-11, H-12 | requieren decisión (gating API, middleware persistente, bloqueo por campaña, `password.changed` en API) | — |

Estado actualizado el 20/11/2026: aplicadas las filas 1 (S-9), 2 (SEG-1), 3 (S-11, solo fenología) y 8 (SEG-3). La fila 2 se aplicó sin `$plots` (descartado) y la fila 3 deja pendiente la regla compartida para los otros 17 controllers (S-11b). Ver [10](10-roadmap-consolidacion.md) §3.1.

## 9. Límites de esta auditoría

- **La auditoría original no ejecutó nada** (ni tests, ni la aplicación, ni consultas). Los niveles L se basan en la lectura del camino completo y en el comportamiento documentado de Livewire 3 sobre propiedades públicas; cada test propuesto debe reproducir el fallo contra el código actual antes de corregir. Desde el 2026-11-20 S-9, S-11 (fenología), SEG-1 y SEG-3 se reprodujeron así (**R**); los demás hallazgos siguen en **L** o **H**.
- **No auditado:** el detalle de las vinculaciones con consentimiento (G-1: tarea aparte, [global/13](../global/13-diseno-tecnico-vinculaciones.md); estado en [10](10-roadmap-consolidacion.md) §7), servicios de terceros (Copernicus, NASA), jobs internos más allá de lo citado, `routes/producer.php` ruta a ruta (se verificó que las clases afectadas están enrutadas), JavaScript y CSP.
- **Barrido:** basado en patrones de nombre (`…Id`, `…_id`, `find(…$this->…)`, `updated*`); una acción con parámetro de otro nombre o una consulta en un servicio invocado podría escaparse. La API se revisó por FKs, `find` y `status`, no endpoint a endpoint.
- **Decisiones de negocio que condicionan severidades:** visibilidad entre pares de bodega (G-7 N), alcance del padre sobre subviticultores reclamados (S-9: identidad decidida el 2026-11-20; parcelas, S-9b), qué puede hacer un plan free por API (S-12), quién valida declaraciones (S-15).
