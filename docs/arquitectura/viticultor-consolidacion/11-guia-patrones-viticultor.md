# 11 · Guía práctica: cómo construir una pantalla del viticultor

> Estado: guía derivada del código real (2026-11-19) · rama `staging` · HEAD `864d5dee` · la auditoría original no ejecutó código.
> **Estado actualizado el 20/11/2026:** la trampa 1 (BUG-24) está corregida y la vigila `Routing/LivewireRouteModelBindingTest` (`6d867b45`, `88f88e59`); el resto de la guía no cambia. **R** = reproducido con una prueba ejecutada (definiciones en [10](10-roadmap-consolidacion.md) §3).
> No sustituye a las normas: `CLAUDE.md` (reglas), `CONVENTIONS.md` («¿dónde va X?») y `docs/patron-vista-listado.md` (listados) siguen siendo la fuente de verdad. Esta guía las ordena en un recorrido paso a paso y señala las trampas que la auditoría ha encontrado.
> Componentes visuales aprobados: [09-componentes-reutilizables-objetivo.md](09-componentes-reutilizables-objetivo.md). Tokens y Design System: [../global/07-design-system-propuesto.md](../global/07-design-system-propuesto.md).

## 0. Dominio de referencia

**`Viticulturist\AgriInsurance\{Index,Create,Edit}`** (81 / 98 / 113 líneas). Es el ejemplo más limpio del patrón vigente:

- extiende las bases de rol (`Viticulturist\AbstractIndex/Create/Edit`);
- `indexRoute()` devuelve el **sufijo sin rol** (`'agri-insurance.index'`, `AgriInsurance/Create.php:67-70`), que es el contrato que la base sabe resolver para viticultor y productor;
- el borrado del listado usa `findOwned()` (`AgriInsurance/Index.php:30-34`);
- la vista usa `x-agro.page-header`, `filter-bar`, `card`, `status-badge`, `action-button` con `wire:confirm`, `empty-state` y `pagination` (`agri-insurance/index.blade.php`).

Tiene también los defectos típicos que esta guía enseña a evitar: reglas duplicadas entre Create y Edit, cuatro `count()` separados para las estadísticas (`Index.php:63-69`) y una ruta del productor con un parámetro de nombre distinto (§2, trampa 1).

> `CONVENTIONS.md:101` cita `Viticulturist\Certifications\*` como referencia canónica, pero `Certifications\Create::indexRoute()` devuelve el nombre completo `viticulturist.certifications.index` (`Certifications/Create.php:66-68`), que rompe la redirección del productor (F-2). Hasta cerrar la Fase 1 (contrato de `indexRoute()`), usar AgriInsurance como referencia.

## 1. Dónde va cada pieza

| Pieza | Ubicación | Regla |
|---|---|---|
| Componente Livewire | `app/Livewire/Viticulturist/<Dominio>/{Index,Create,Edit,Show}.php` | Por **dominio**, nunca por rol. El productor reutiliza la misma clase |
| Vista | `resources/views/livewire/viticulturist/<dominio-kebab>/{index,create,edit,show}.blade.php` | La base la deduce del nombre de clase (`resolveViewName()`); no se declara `render()` |
| Ruta del viticultor | `routes/viticulturist.php`, dentro del grupo `role:viticulturist,producer` y del bloque de plan que corresponda (`require.ability:financial_stats`, `require.winery`…) | Nombre `viticulturist.<dominio>.<acción>` |
| Ruta del productor | `routes/producer.php`, **misma clase**, mismo sufijo de nombre y **mismo nombre de parámetro** | Ver trampa 1 |
| Reglas compartidas Create/Edit | Trait `app/Livewire/Concerns/With<Dominio>FormRules.php` (11 existentes) | Solo si Create y Edit comparten reglas; no inventar uno para un único uso |
| Propiedad de claves foráneas | `WithOwnershipRules` (`campaignOwnershipRule`, `plotOwnershipRule`, `plotPlantingOwnershipRule`, `crewOwnershipRule`, `machineryOwnershipRule`) | Nunca `exists:tabla,id` a secas para un recurso que tiene dueño |
| Lógica de negocio con ≥2 entradas (web, API, observer) | Método de un Service existente del dominio (`app/Services`) | No crear Actions ni Repositories (`CLAUDE.md` §2) |
| Autorización por registro con estado o transiciones | Policy en `app/Policies` | Tablas simples sin estado: `authorizeOwnership()`/`findOwned()` |
| Menú | `app/Helpers/Navigation/ViticulturistMenu.php` (y el del productor si aplica) | El menú no es seguridad: la ruta y el componente deben autorizar igualmente |

## 2. Recorrido paso a paso

### Paso 1 — Rutas

```php
// routes/viticulturist.php
Route::prefix('agri-insurance')->name('agri-insurance.')->group(function () {
    Route::get('/', AgriInsurance\Index::class)->name('index');
    Route::get('/create', AgriInsurance\Create::class)->name('create');
    Route::get('/{insurance}/edit', AgriInsurance\Edit::class)->name('edit');
});
```

**Trampa 1 — el nombre del parámetro debe coincidir con el de `mount()`.** Livewire enlaza el modelo **por nombre** (`vendor/livewire/livewire/src/Drawer/ImplicitRouteBinding.php:52-54`). Si la ruta usa `{record}` y el componente declara `mount(AgriInsurance $insurance)`, no hay enlace implícito: el contenedor inyecta un modelo **vacío**, `authorizeOwnership()` compara `null` con el usuario y responde 403. Es lo que ocurría en `HarvestDeclarations\Edit` en ambos paneles (`{harvestDeclaration}` frente a `$declaration`), en `AgriInsurance\Edit` y `PlotCosts\Edit` solo en el productor (`{record}`) y en otras tres pantallas de bodega y productor: BUG-24, corregido en nueve rutas (`22164f1e`, `88f88e59`); ver [07 BUG-24](07-auditoria-bugs.md). Desde `6d867b45`, `Routing/LivewireRouteModelBindingTest` falla si una ruta nueva vuelve a introducirlo. Al registrar una ruta, el parámetro se llama exactamente como el argumento de `mount()`, y la del productor copia la URI del viticultor tal cual.

### Paso 2 — Listado (`Index`)

Extiende `App\Livewire\Viticulturist\AbstractIndex` y declara solo los ganchos (`Shared/AbstractIndex.php:41-81`):

| Gancho | Qué hace | Regla |
|---|---|---|
| `baseQuery()` | Consulta **acotada al usuario** | Sin `orderBy` aquí |
| `defaultOrderBy()` | `['columna', 'asc'\|'desc']` | |
| `applyFilters()` / `filterDefaults()` | Filtros y su reinicio (`clearFilters()`) | Añadir `updating<Filtro>() { $this->resetPage(); }` |
| `viewData($entries)` | Variables para la vista | Estadísticas en **una** consulta agregada, no un `count()` por tarjeta |
| `perPage()` | 20 por defecto; 0 = sin paginar | No devolver 0 en tablas que crecen |

Toda acción pública que recibe un id **vuelve a buscar el registro acotado**:

```php
public function delete(int $id): void
{
    $this->findOwned(AgriInsurance::class, $id)->delete();   // 404 si no es suyo
    $this->toastSuccess(__('Seguro eliminado.'));
}
```

**Trampa 2 — `mount()` no protege las acciones.** En Livewire 3 cualquier método público se puede invocar desde el navegador con cualquier argumento, y cualquier propiedad pública escalar o array se puede reescribir. Autorizar en `mount()` y confiar después en `$this->selectedId` fue la causa de S-1, S-2, S-3 y S-5/S-6. Regla: cada acción y cada hook `updated*` que lee o escribe un registro lo obtiene con `findOwned()`, con un scope (`forUser`) o con `$this->authorize()`.

**Trampa 3 — `findOwned()` está cableado a `viticulturist_id`** (`Viticulturist/AbstractIndex.php:28-31`). Los dominios cuya columna de propiedad es `user_id` (inventario, almacén, depósitos, fitosanitarios) no pueden usarlo todavía (propuesta A4: `ownerColumn()` en el Index).

### Paso 3 — Alta y edición (`Create` / `Edit`)

Extienden `Viticulturist\AbstractCreate` / `AbstractEdit`. La base ya hace `validate()` → `DB::transaction(perform…)` → toast → redirección (`Shared/AbstractCreate.php:17-28`). El componente declara:

| Gancho | Create | Edit |
|---|---|---|
| `rules()` | Reglas (si se comparten, trait `With*FormRules`) | Las mismas |
| `performCreate()` / `performUpdate()` | Persistir. Dueño con `$this->ownerId()`, nunca `Auth::id()` inline | `$this->model->update([...])` |
| `mount()` | Valores por defecto | **Autorizar primero**: `$this->authorize('update', $m)` si hay Policy, si no `$this->authorizeOwnership($m)`; después rellenar propiedades |
| `indexRoute()` | **Sufijo sin rol**: `'agri-insurance.index'` | Igual |
| `successMessage()`, `viewData()` | Texto y catálogos de la vista | Igual |

Reglas de seguridad del formulario:

1. El registro que se edita va en una **propiedad tipada con el modelo** (`public AgriInsurance $insurance;`): Livewire la serializa con suma de comprobación y el cliente no puede cambiar su id. Un id escalar (`public int $recordId`) o una ruta de fichero (`public string $current_image`) sí se pueden reescribir: llevan `#[Locked]` y, además, la acción lee el valor del modelo (corrección S-3, `Machinery/Edit.php`).
2. Cada clave foránea con dueño se valida con `WithOwnershipRules` (`'plot_id' => $this->plotOwnershipRule()`), no con `exists:`.
3. Un estado que el usuario elige se valida con `in:` sobre la **lista de estados que ese actor puede fijar** (patrón `PacDeclaration::VITICULTURIST_SETTABLE_STATUSES`, corrección S-4), y la transición se comprueba contra el estado actual en la acción, no solo en `mount()`.
4. Para abortar por una regla de negocio dentro de `perform…()` se lanza `ValidationException::withMessages([...])` (`CONVENTIONS.md:89-94`); un `return` no detiene el toast ni la redirección.

**Trampa 4 — contrato de `indexRoute()`.** `Viticulturist\AbstractCreate::resolveIndexRoute()` antepone `viticulturist.` o `producer.` al sufijo (`Viticulturist/AbstractCreate.php:30-37`). Si el componente devuelve el nombre completo (`'viticulturist.x.index'`), el candidato `producer.viticulturist.x.index` no existe y la base devuelve el nombre original: el productor acaba en `/viticulturist/...` (F-2). Devolver siempre el sufijo.

### Paso 4 — Detalle (`Show`)

No hay base `AbstractShow` y no se propone crearla. Patrón: `mount(Modelo $m)` con `$this->authorize('view', $m)` (o `authorizeOwnership`), relaciones con `->load([...])` una sola vez, sin acciones de escritura salvo que estén autorizadas de nuevo dentro de la acción (ver G-4: `Plots\Show::saveEnvironment`).

### Paso 5 — Vista

| Tipo | Estructura | Referencia |
|---|---|---|
| Listado | `page-header` (acción primaria) → estadísticas (`stats-section` + `stat-card`) → `filter-bar` → contenido (`card` o `data-table`) con `loading-grid` → `empty-state` → `pagination` | `certifications/index.blade.php` (patrón completo, doc 09); regla en `docs/patron-vista-listado.md`. **No copiar** el `status-badge :color` de `agri-insurance/index.blade.php:78`: el componente ignora `color` (UI-7) |
| Formulario | `<div>` raíz → `x-agro.form-card` (con `:back-url`) → `<form wire:submit.prevent="save">` → `x-agro.form-section` → `flux:field` + `flux:label` + control Flux + `flux:error` → `x-agro.form-actions :cancel-url :submit-label` | `agri-insurance/create.blade.php`, `advisory-memberships/create.blade.php` |
| Detalle | `page-header` con «Volver» en el slot `actions` → `stat-card`/`card` | `campaign/show.blade.php` |

Los componentes `x-agro.*` **solo aceptan sus props** y descartan el resto sin aviso (doc 09 §0): `:submit-label` (nunca `submit-:label`), `:cancel-url` en `form-actions` (no `back-url`), y `page-header` no admite `subtitle`, `icon` ni `back`.

Reglas de vista:

- Enlaces y `routeIs` siempre con `roleRoute('viticulturist.x.y', $param)` / `roleRouteIs(...)`. El guardarraíl `ProducerNavigationIntegrityTest` recorre las páginas del productor **sin parámetros** y falla si alguna enlaza a `/viticulturist/...`; no cubre rutas con parámetro (edición, detalle) ni enlaces que solo se pintan cuando hay datos, porque el productor del test no tiene registros (`tests/Feature/Producer/ProducerNavigationIntegrityTest.php:73-95`).
- Toda acción destructiva lleva `wire:confirm` (o modal de confirmación).
- Colores: escala `agro-*` y tokens del Design System; no hex, no `style="color"`, no `green-*` como color de marca.
- `wire:model.live` solo en filtros que deben refrescar al instante; en formularios, `wire:model` (sin `.live`) para no disparar una petición por tecla.

### Paso 6 — Lógica de negocio

Si la pantalla hace algo más que guardar campos (mover stock, calcular un plazo, cambiar un estado legal, crear registros relacionados), la regla vive en un **Service del dominio** y el componente lo llama. Si la API móvil hace lo mismo, llama al **mismo** método. Ejemplos de hogar existente: `NotebookActivityService`, `PacDeclarationService`, `InvoiceService`, `UnifiedStockService`. Estado actual y propuestas en [05-auditoria-logica-negocio.md](05-auditoria-logica-negocio.md).

### Paso 7 — Tests (mínimos suficientes, `CLAUDE.md` §9)

Un fichero por componente en `tests/Feature/Viticulturist/<Dominio>/` extendiendo `Tests\Feature\ViticulturistTestCase` (`makeViticulturist()`, `makeOtherViticulturist()`). Mínimo por dominio:

| Test | Asevera |
|---|---|
| Alta y edición legítimas | `assertRedirect(route('viticulturist.x.index'))` y `assertDatabaseHas` |
| Edición de registro ajeno | `assertStatus(403)` en `mount` (`AgriInsurance/EditTest.php:40-58`) |
| **Cada** acción pública con id sobre registro ajeno | 404/403 y la fila intacta (no solo `delete`) |
| Clave foránea ajena en el formulario | error de validación en el campo |
| Productor (si la clase está en `routes/producer.php`) | redirige a `producer.x.index` tras guardar y **abre la edición por la URL del productor** (cubre trampas 1 y 4) |
| Transición de estado (si hay) | estados no permitidos rechazados |

Ejecución focalizada: `docker start agro365_mariadb_test`, un solo proceso, sin `--parallel`, por directorio (`php artisan test tests/Feature/Viticulturist/<Dominio>`); después Pint sobre los ficheros tocados y PHPStan con `php -d memory_limit=2G vendor/bin/phpstan analyse --no-progress`.

## 3. Lista de comprobación antes de pedir revisión

- [ ] La clase está en `Viticulturist/<Dominio>/` y extiende su base de rol.
- [ ] `indexRoute()` devuelve el sufijo sin rol.
- [ ] La ruta del productor (si existe) usa la misma clase y el **mismo nombre de parámetro** que `mount()` (lo comprueba `Routing/LivewireRouteModelBindingTest`).
- [ ] `mount()` de Edit/Show autoriza antes de rellenar nada.
- [ ] Cada acción pública con id usa `findOwned()`/scope/Policy; cada hook `updated*` con `find()` también.
- [ ] Ningún id escalar ni ruta de fichero público sin `#[Locked]` o sin revalidar.
- [ ] Claves foráneas con `WithOwnershipRules`; estados con lista blanca por actor.
- [ ] Lógica de negocio en un Service compartido con la API.
- [ ] Vista con componentes de [09](09-componentes-reutilizables-objetivo.md), `roleRoute()` y `wire:confirm` en destructivas.
- [ ] Tests positivos, negativos y de productor; Pint y PHPStan sin errores nuevos.
- [ ] Ficheros nuevos o tocados ≤ 250 líneas o excepción documentada.

## 4. Límites de esta guía

- Describe el patrón vigente y sus trampas; no introduce bases ni abstracciones nuevas. Las mejoras de las bases (contrato único de `indexRoute()`, `ownerColumn()` en el Index) son propuestas del roadmap ([10](10-roadmap-consolidacion.md)) y esta guía se actualizará cuando se implementen.
- La trampa 1 se dedujo leyendo el código de enlace de Livewire y de Laravel y se reprodujo después con tests HTTP (BUG-24, **R**); la vigila `Routing/LivewireRouteModelBindingTest`.
