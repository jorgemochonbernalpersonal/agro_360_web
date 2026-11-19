# 06 · Fase 0 — Correcciones de seguridad (informe para revisión)

> Alcance: las cuatro vulnerabilidades aprobadas (Support, teledetección, maquinaria, PAC) más la ampliación aprobada después (S-7 parcelas ajenas en PAC y comentarios internos de Support).
> No se ha tocado HarvestDeclarations ni se ha hecho ninguna refactorización general.
> Estado: **sin commitear** (rama `staging`, base `a3aadd7c`). Las referencias `ruta:línea` corresponden a esta base.

## Resumen

| # | Vulnerabilidad | Reproducida | Causa raíz | Corrección | Tests nuevos |
|---|---|---|---|---|---|
| S-1 | Support: leer y comentar tickets ajenos | Sí (3 de 6 tests fallaban antes) | `selectTicket($id)` es acción pública y hacía `findOrFail` sin acotar al usuario | `->forUser(Auth::id())` en la consulta | 6 |
| S-2 | Teledetección: resumen NDVI, jobs y preferencias de parcelas ajenas | Sí (5 de 8 fallaban) | `$selectedPlotId` es propiedad pública y 4 acciones resolvían `Plot::find()` sin acotar | método privado `findOwnedPlot()` con `Plot::forUser()` | 8 |
| S-3 | Maquinaria: borrado de ficheros ajenos y ruta ajena persistida | Sí (2 de 5 fallaban) | `save()` tomaba la ruta de `$current_image` (propiedad pública) para `Storage::delete()` y para guardar | ruta leída de `$this->machinery->image` + `#[Locked]` en `current_image` | 6 |
| S-4 | PAC: autoaprobación/rechazo y reapertura | Sí (11 de 14 fallaban) | `save(string $status)` pública pasaba el valor del cliente al servicio sin whitelist ni comprobar el estado actual | whitelist `draft\|submitted` + exigir borrador en `Edit` | 14 |
| S-7 | PAC: parcelas ajenas dentro de una declaración propia | Sí (4 de 6 fallaban: el `save()` respondía 200 y persistía) | las claves de `items` (ids de parcela del cliente) no se comprobaban contra el usuario; `validatePacDeclaredAreas()` hacía `continue` con las ajenas | `abortUnlessPlotsOwned()` (403) antes de validar y persistir, en `Create` y `Edit` | 6 |
| S-1b | Support: comentarios internos visibles al solicitante | Sí (3 de 4 fallaban) | la vista pintaba `selectedTicket->comments` sin filtrar `is_internal` | los comentarios se cargan en `render()` con `->public()`, fuera de la propiedad pública | 4 |

**Resultado global:** 44 tests nuevos (34 de las cuatro iniciales + 6 de S-7 + 4 de S-1b). Antes de corregir fallaban los de "otro usuario" y pasaban los de "usuario legítimo"; tras corregir pasan todos. Resultados de suite completa, PHPStan y Pint: ver «Verificación».

Precaución del encargo cumplida: la ausencia de `#[Locked]` no se ha tratado como prueba. En cada caso el test demuestra el acceso o la modificación indebidos contra el código original antes de corregir.

---

## S-1 · Support — `Viticulturist\Support\Index`

- **Problema demostrado:** un viticultor llama `selectTicket($idAjeno)`: obtiene el ticket (título, descripción, comentarios, usuario) y `addComment()` escribe en él. Los tests `user cannot open another users ticket`, `foreign ticket never ends up selected nor rendered` y `user cannot comment on another users ticket` fallaban.
- **Causa raíz:** `app/Livewire/Viticulturist/Support/Index.php:32-37`. El listado y las estadísticas sí usaban `forUser()`, la acción de detalle no.
- **Corrección mínima:** `->forUser(Auth::id())` antes de `findOrFail` (scope que ya existía en `SupportTicket`). Un ticket ajeno responde 404 y no se confirma su existencia.
- **`addComment()` no se ha tocado:** opera sobre `$this->selectedTicket`, que Livewire rehidrata desde un snapshot firmado; el cliente no puede sustituirlo. Con `selectTicket` cerrado no hay camino hacia un ticket ajeno (el test de comentar lo verifica).
- **Legítimo preservado:** abrir y comentar el propio ticket (viticultor), y abrir el propio ticket como `producer` (la misma clase se enruta también en `routes/producer.php:713`).
- **Fichero de test:** `tests/Feature/Viticulturist/Support/SupportTicketOwnershipTest.php`.

### S-1b · Comentarios internos (ampliación)

- **Problema demostrado:** `is_internal` está documentado como «Solo visible para admins» (migración), pero el detalle del ticket del solicitante listaba todos los comentarios. Con un comentario interno de un admin, el solicitante lo veía en el HTML devuelto por Livewire.
- **Causa adyacente descubierta por el test:** `selectedTicket` es una propiedad pública con relaciones cargadas; Livewire la rehidrata en cada petición recargando solo los **nombres** de relación, sin filtros ni anidados. Filtrar al seleccionar el ticket no habría bastado (la siguiente petición volvía a cargar todos los comentarios). Además, esa rehidratación hacía que, tras `addComment()` o cualquier re-render con comentarios, la vista lanzase `LazyLoadingViolationException` en `comments.user` (bug previo, no visible en el test original porque no había comentarios).
- **Corrección mínima:** `selectTicket()` ya no carga `comments`; `render()` calcula `$comments = $ticket->comments()->public()->with('user')->get()` y la vista itera `$comments`. Política restrictiva: el solicitante solo ve los públicos hasta que se confirmen otros roles autorizados. `Admin\Support\Index` (vista de admin) no se ha tocado y sigue viendo los internos.
- **API:** `SupportTicketController`/`SupportTicketResource` no exponen comentarios (solo listado y alta); un test lo fija para que no se introduzcan sin filtrar.
- **Legítimo preservado:** comentarios públicos visibles, el comentario del propio usuario se guarda como `is_internal = false`.
- **Fichero de test:** `tests/Feature/Viticulturist/Support/SupportInternalCommentsVisibilityTest.php`.

## S-2 · Teledetección — `Viticulturist\RemoteSensing\ExecutiveDashboard`

- **Problema demostrado:** con `selectedPlotId` apuntando a una parcela ajena, `loadSummary()` cargaba la parcela (nombre, área) y su resumen NDVI/agua/temperatura/cosecha/nutrición; además servía el resumen **cacheado por el dueño** (la clave `executive_dashboard_summary_{plotId}` no incluye usuario), encolaba `UpdatePlotSentinel2Job` sobre ella, creaba un `PlotAlertPreference` y podía invalidar su caché.
- **Causa raíz:** `ExecutiveDashboard.php` líneas 107, 169 y 90-97 del original. `loadSigpacs()` acotaba con `Plot::forUser()`, pero las acciones que usan `$selectedPlotId` resolvían la parcela con `Plot::find()`. Aislamiento por listado, no por acción.
- **Corrección mínima:** un único método privado `findOwnedPlot()` (`Plot::forUser(auth()->user())->…->find($id)`) usado por `loadSummary`, `generateData`, `saveAlertSettings` y `refreshData`. Es el mismo criterio que ya aplica `Dashboard::loadComparisonData()` (`Dashboard.php:206`) y el propio `loadSigpacs()`. Una parcela ajena equivale a no existir (`selectedPlot = null`, `summary = []`).
- **Legítimo preservado:** ver el resumen de la propia parcela, generar datos (encola el job) y guardar alertas.
- **Fichero de test:** `tests/Feature/Viticulturist/RemoteSensing/ExecutiveDashboardOwnershipTest.php`.
- **Nota:** `Plot::forUser` filtra por `viticulturist_id = usuario`, igual que el resto del componente. No se ha ampliado ni reducido el alcance de datos.

## S-3 · Maquinaria — `Viticulturist\Machinery\Edit`

- **Problema demostrado:** el atacante fija `current_image = 'machinery/de-la-victima.jpg'`, sube una imagen nueva y llama `save()`: el fichero de la víctima se borra del disco `public`. Sin subir imagen, su propia fila de `machinery` queda apuntando a la ruta de la víctima (y un borrado posterior la arrastraría).
- **Causa raíz:** `Edit.php:95-100` del original. La ruta que se usa para operar sobre el disco y que se persiste procedía de una propiedad pública escribible.
- **Corrección mínima (dos líneas efectivas):** `$imagePath = $this->machinery->image;` (el modelo viaja con checksum) y `#[Locked]` sobre `$current_image`, que solo se usa para pintar la vista (`edit.blade.php:189-205`).
- **Comprobación de que cada capa vale por sí sola:** quitando temporalmente `#[Locked]`, los 5 tests de seguridad siguen pasando (la corrección del modelo basta); con `#[Locked]` la escritura desde el cliente lanza `CannotUpdateLockedPropertyException` (test dedicado). Se restauró el atributo y se verificó.
- **Legítimo preservado:** reemplazar imagen (borra la anterior propia y guarda la nueva), guardar sin imagen nueva (conserva la actual), y el 403 al abrir la edición de maquinaria ajena (ya cubierto por `MachineryPolicy`).
- **Fichero de test:** `tests/Feature/Viticulturist/Machinery/EditImageSecurityTest.php`.

## S-4 · PAC — `Viticulturist\Pac\Declarations\{Create,Edit}`

- **Problema demostrado (peor de lo previsto):**
  1. `save('approved')` y `save('rejected')` **se persistían tal cual**: el viticultor se autoaprueba o autorrechaza.
  2. Un valor arbitrario revienta contra el `enum` de la columna con `QueryException` (500).
  3. Una declaración que sale de borrador (presentada o validada) puede volver a `draft` llamando `save('draft')` desde una pestaña ya abierta, porque el check `isDraft()` solo existía en `mount()`.
  4. `Create` tiene la misma firma y el mismo defecto (se pueden crear declaraciones ya `approved`). Es la misma causa en el mismo método, por lo que se corrigió en ambos componentes.
- **Causa raíz:** `Edit.php:45` y `Create.php:51` del original: `save(string $status)` → `PacDeclarationService::{create,update}` sin validar el valor ni el estado actual (`PacDeclarationService.php:23,53`).
- **Corrección mínima:**
  - `PacDeclaration::VITICULTURIST_SETTABLE_STATUSES = [draft, submitted]` (constante nueva en el modelo).
  - `abort_unless(in_array($status, …, true), 422)` al inicio de `save()` en `Create` y `Edit`.
  - `abort_unless($this->declaration->isDraft(), 403)` en `Edit::save()`.
  - La whitelist vive en los componentes (regla del actor "viticultor"), **no** en `PacDeclarationService`, para no condicionar un futuro flujo de validación.
- **Política restrictiva, sin transiciones nuevas:** no existe hoy ningún código que ponga `approved`/`rejected` (solo lo leen los contadores de `Pac/Dashboard.php:45` e `Index.php:61`). No se ha inventado quién valida; queda como decisión funcional pendiente.
- **Legítimo preservado:** crear como borrador, crear presentando (`submitted` + `submitted_at`), editar borrador y presentar.
- **Fichero de test:** `tests/Feature/Viticulturist/Pac/Declarations/DeclarationStatusSecurityTest.php`.

### S-7 · PAC — parcelas ajenas en `items` (ampliación)

- **Problema demostrado:** un cliente añade a `items` el id de una parcela de otro viticultor (con áreas válidas) y `save()` persiste el `PacDeclarationItem`; la declaración propia pasa a incluir y exponer una parcela ajena. Los tests de Create (ajena, mezcla y id inexistente) y Edit respondían 200 en lugar de 403.
- **Causa raíz:** las claves de `items` son datos del cliente y `validatePacDeclaredAreas()` (`WithViticulturistValidation.php`) ignoraba (`continue`) las parcelas no propias en lugar de rechazarlas.
- **Corrección mínima:** `abortUnlessPlotsOwned(array $plotIds)` en el trait compartido (cuenta las parcelas del usuario con `Plot::forUser()` y exige que coincidan con las seleccionadas; 403 si no). Se llama en `Create::save()` y `Edit::save()` antes de validar y de tocar BD, de modo que una mezcla propia+ajena no persiste nada. Mismo criterio de alcance que `loadPlots()` (`viticulturist_id`); no se amplía ni reduce el aislamiento.
- **Legítimo preservado:** crear y editar con parcelas propias (también añadir una propia a una declaración existente).
- **Fichero de test:** `tests/Feature/Viticulturist/Pac/Declarations/DeclarationForeignPlotSecurityTest.php`.

---

## Archivos modificados

| Fichero | Cambio |
|---|---|
| `app/Livewire/Viticulturist/Support/Index.php` | scope `forUser` (S-1) y comentarios públicos en `render()` (S-1b) |
| `app/Livewire/Viticulturist/RemoteSensing/ExecutiveDashboard.php` | +26 / −9: `findOwnedPlot()` y 4 usos |
| `app/Livewire/Viticulturist/Machinery/Edit.php` | +5 / −1: ruta desde el modelo, `#[Locked]` e import |
| `app/Livewire/Viticulturist/Pac/Declarations/Create.php` | +5: whitelist y comprobación de parcelas propias |
| `app/Livewire/Viticulturist/Pac/Declarations/Edit.php` | +9: whitelist, exigir borrador y parcelas propias |
| `app/Livewire/Concerns/WithViticulturistValidation.php` | +13: `abortUnlessPlotsOwned()` (S-7) |
| `resources/views/livewire/viticulturist/support/index.blade.php` | 2 líneas: itera `$comments` (S-1b) |
| `app/Models/PacDeclaration.php` | +7: constante `VITICULTURIST_SETTABLE_STATUSES` |

Tests nuevos: seis ficheros (44 tests). Ningún fichero de test existente se modificó.

## Verificación

- **Reproducción previa:** en las seis correcciones los tests de «otro usuario» fallaban contra el código original y los de «usuario legítimo» pasaban (la corrección no es un falso verde).
- **Tests de la fase:** 44 nuevos, todos en verde (S-1…S-4, S-7 y S-1b).
- **Suite completa:** **3978 passed, 61 failed**. Una ejecución única (`php artisan test`) **no es posible hoy**: muere por agotamiento de memoria (`Allowed memory size of 805306368 bytes exhausted`) tras ~2200 tests, porque código de la aplicación fija `ini_set('memory_limit', ...)` (`ImportPhytoRegistryCommand`, `GenerateOfficialReportJob`, `PhytosanitaryReportGenerator`) y pisa el `-1` de `phpunit.xml`. Se ejecutó por bloques (`tests/Unit` y cada carpeta o fichero de `tests/Feature`, incluida `Api`), sin caídas.
- **Fallos preexistentes vs. nuevos:** los 61 fallos se reejecutaron contra `HEAD` apartando temporalmente los cambios (`git stash` de `app/` y `resources/`, restaurado después): **61 fallos idénticos, 0 nuevos**. Ninguno está en un fichero tocado. Clases afectadas (20): `Admin\ToolLeadsTest`, `Api\AuthApiTest`, `Api\Winery\GrapePurchaseInvoiceApiTest`, `Api\Winery\ViticulturistApiTest`, `Auth\ClaimAccountTest`, `PlotPolicyTest`, `Plots\EditTest`, `Plots\Plantings\{Create,Edit}Test`, `Policies\PlantingPolicyTest`, `Producer\Invoices\MixedInvoiceEditTest`, `Supervisor\Oversight\GrowersShowTest`, `Supervisor\Oversight\Wineries\ToggleAccessTest`, `Tools\DiseaseAlertsTest`, `Viticulturist\DigitalNotebook\Harvest\{Create,Edit,HarvestCalculations,WithdrawalPeriods}Test`, `Winery\Verifactu\VerifactuServiceTest`, `Winery\ViticulturistsTest`. Sin diagnosticar (fuera de alcance).
- **PHPStan** (configuración del proyecto, baseline sin tocar): 10 errores, los mismos que en `HEAD`; ninguno en código de esta fase (el aviso `ignore.unmatched` de `ExecutiveDashboard.php` corresponde a una entrada de baseline previa).
- **Pint** (`--test`): PASS en los 13 ficheros PHP modificados o nuevos.

## Lo que NO se ha hecho / limitaciones

- Los tests usan `Livewire::test()`, que no atraviesa el stack HTTP ni los middleware; la protección real está en el componente, que es donde estaba el defecto. No se probó contra un navegador.
- Los estados HTTP 422/403 se aseveran con el harness de Livewire (convierte `abort()` en status).
- **Entorno:** el contenedor `agro365_mariadb_test` no arrancaba (su red Docker `agro_360_web_agro365_network` había desaparecido). Lo recreé con `docker compose up -d --no-deps --force-recreate mariadb_test`; el volumen `agro_360_web_mariadb_test_data` se conserva y la BD de desarrollo no se tocó. Conviene recordarlo por si vuelve a ocurrir.
- La suite solo se puede ejecutar por bloques (ver «Verificación»); el agotamiento de memoria en una ejecución única es previo y conviene corregirlo aparte (análisis en doc 07 §1).

## Riesgos restantes y hallazgos adyacentes (NO corregidos, fuera de las cuatro)

Verificados con probes desechables (ya eliminados) salvo donde se indica.

1. ~~S-7 y comentarios internos de Support~~ — corregidos en la ampliación (ver arriba).
3. **Teledetección · `Dashboard::$allSigpacs` pública — [HIPÓTESIS, sin test].** `HasPlotLoader::deriveSelectedPlot()` resuelve `Plot::find($sigpac['plot_id'])` a partir de `allSigpacs`, que es una propiedad pública (`Dashboard.php:40`). Si el cliente puede reescribirla, el patrón se repite en el componente hermano. Hay que demostrarlo con un test antes de afirmarlo.
4. **Resto de S-5…S-14 del documento 01** siguen abiertos (`Inventory\Movements::stockId`, `WithSupplyPurchase::purchaseSupplyId`, etc.). No pertenecen a esta fase aprobada.
5. **Clave de caché compartida:** `executive_dashboard_summary_{plotId}` no incluye usuario. Hoy es seguro porque solo el dueño llega a esa clave; si se amplía el alcance de `Plot::forUser`, habría que revisarlo.
6. ~~Decisión funcional abierta: quién valida `approved`/`rejected`~~ — resuelta de forma provisional (ver siguiente sección).

## Decisiones funcionales provisionales

Aprobadas por el propietario al cerrar la fase. Son **provisionales**: se revisarán cuando se definan responsables y Policies.

1. **PAC y HarvestDeclarations — `approved`/`rejected`:** ningún rol puede realizar transiciones a esos estados hasta definir explícitamente quién es responsable y qué Policies lo autorizan. En PAC lo impone `PacDeclaration::VITICULTURIST_SETTABLE_STATUSES` (solo `draft` y `submitted`). `HarvestDeclarations` queda pendiente: se aplicará la misma restricción al abordarlo.
2. **Support — comentarios internos:** restringidos a administradores. El filtrado es **de servidor**: `Viticulturist\Support\Index::render()` consulta `comments()->public()` y no expone la relación completa en una propiedad pública (Livewire la recargaría sin filtros); la API (`SupportTicketResource`) no devuelve comentarios. Cubierto por `SupportInternalCommentsVisibilityTest`. La vista de administración no se ha tocado.

## Deuda técnica registrada (no corregida, sin modificar baseline ni tests)

| Deuda | Estado | Referencia |
|---|---|---|
| 61 tests fallando en 20 clases, idénticos en `HEAD` | Sin diagnosticar | sección «Verificación» |
| 10 errores de PHPStan (baseline intacto) | Preexistentes | sección «Verificación» |
| `php artisan test` no completa en una sola ejecución (`memory_limit` pisado por `ini_set`) | Investigado, sin cambios de código | doc 07 §1 |
| S-5…S-15 del doc 01, `Dashboard::$allSigpacs` (hipótesis), clave de caché sin usuario | Abiertos | arriba |

## Siguiente paso propuesto (a decidir por ti)

- Confirmar la identidad Git (en el historial hay dos autores, ver doc 07 §3) y ejecutar los commits aprobados; sin push.
- Revisión de `CLAUDE.md` frente al repositorio (doc 07 §2) antes de la auditoría maestra global.
- Después, Fase 1 (contrato `indexRoute()`) y HarvestDeclarations.
