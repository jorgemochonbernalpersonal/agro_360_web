# AGRO-BILLING-COMPONENTS-01 — Catálogo conceptual de componentes reutilizables de facturación

Rama `staging`, HEAD `bf531697`. Fecha 2026-12-18. Diseño conceptual: **no se ha escrito ni modificado código**. Los nombres son **provisionales**. Documentos hermanos: `agro-billing-architecture-01.md` (**ARQ**, de donde proceden las reglas) y `agro-billing-migration-plan-01.md` (**MIG**). Entradas: `agro-billing-audit-01.md` (**AUDIT**), `agro-billing-gap-analysis-01.md` (**GAP**) y la referencia de Clinora (**REF**, solo como referencia de experiencia de usuario).

Etiquetas: **[OBS]** observado en código · **[VER]** releído en esta fase · **[DED]** deducido · **[NV]** no verificable sin ejecutar · **[REC]** recomendación.

## 1. Resumen

1. El catálogo define **24 piezas principales y 6 de apoyo** en tres niveles: primitivas Blade sin estado (`x-agro.billing.*`), componentes Livewire con estado y pantallas de composición. Ninguna pantalla se duplica por rol: el rol aporta un **perfil** (ARQ §14) y rutas vía `roleRoute()`/`roleRouteIs()`.
2. Se **reutiliza** lo que ya existe (`x-agro.*`, `WithListing`, `WithOwnershipRules`, `WithReadOnlyGuard`, `Clients\*`, `WithToastNotifications`, `WithRoleAwareRedirect`) y se crea solo lo que falta (editor de líneas con totales del servidor, selector de serie, registro de cobros, vista de documento).
3. Un componente **no decide reglas económicas ni de autorización**: pide importes al servicio de cálculo, ejecuta casos de uso y recibe errores de dominio. La seguridad nunca descansa en ocultar un botón (`CLAUDE.md` §6).
4. **Sin rediseño visual**: se conserva el aspecto actual (`CLAUDE.md` §7 y la primera etapa del Design System). Los patrones de Clinora se toman como referencia de experiencia, no de estilo.

## 2. Convenciones del catálogo

### 2.1 Contrato general de un componente Livewire de facturación

| Regla | Detalle |
|---|---|
| Entradas | Identificadores y valores de formulario son **no confiables**; los identificadores y estados llevan `#[Locked]` (`CLAUDE.md` §5) |
| Salidas | Eventos Livewire (`document-issued`, `payment-registered`, …) y mensajes de dominio mostrados tal cual solo si son `RuntimeException` de dominio conocida (hoy el resto se sustituye por un mensaje genérico, AUDIT §14) |
| Estado que administra | Solo estado de **interfaz** (valores del formulario, modal abierto, filtros). El estado de negocio se lee del servidor en cada render |
| Autorización | Cada acción llama a la Policy y a la regla de pertenencia **en el servidor**, aunque el botón ya esté oculto |
| Cálculo | Totales en vivo por propiedad computada que invoca el motor de cálculo del servidor (hoy ya ocurre, AUDIT §6.3); **nada en Alpine/JS** |
| Tamaño | ≤250 líneas por clase y ≤30 por método |
| Reutilización | Se extiende `AbstractIndex/Create/Edit` solo donde el contrato de la base lo permite (**[NV]**: verificar al implementar; `CLAUDE.md` §2) |

### 2.2 Cobertura de pruebas: tipos

**U** unidad · **L** Livewire (`Livewire::test`) · **A** autorización positiva y negativa por rol · **R** regresión visual/estructural (`ScansBladeComponents`, `ReadsFormActions`, `ReadsPageHeader`, `ReadsStatusBadges` ya existen en `tests/`, **[OBS]**) · **C** concurrencia (suite aparte) · **E** Cypress E2E.

## 3. Mapa de componentes

```mermaid
flowchart TB
  subgraph Pantallas
    LST[DocumentList]
    FRM[DocumentForm]
    SHW[DocumentView]
    PAY[PaymentPanel]
  end
  subgraph Livewire
    FLT[DocumentFilters]
    SRCH[DocumentSearch]
    LED[LineEditor]
    CSEL[ClientSelector]
    ASEL[AddressSelector]
    SSEL[SeriesSelector]
    TSEL[TaxSelector]
    LREG[PaymentRegistration]
    PREV[PdfPreview]
    CONF[ConfirmationModal]
    ACT[DocumentActions]
  end
  subgraph Blade
    SUM[TotalsSummary]
    BADGE[DocumentStatusBadge]
    PHIST[PaymentHistory]
    EMP[BillingEmptyState]
    MSG[ValidationSummary]
    LROW[LineRow]
    TBL[BreakdownTable]
    HDR[DocumentHeaderBlock]
  end
  LST --> FLT & SRCH & BADGE & EMP & ACT
  FRM --> CSEL & ASEL & SSEL & LED & SUM & MSG & ACT
  LED --> LROW & TSEL
  SHW --> HDR & TBL & SUM & PHIST & PREV & ACT & BADGE
  PAY --> PHIST & LREG
  ACT --> CONF
```

## 4. Primitivas Blade sin estado (`x-agro.billing.*`)

### 4.1 `x-agro.billing.status-badge` — Estado documental
- **Responsabilidad:** mostrar el estado documental, el logístico y el de cobro derivado con los colores del sistema.
- **Entradas:** `document-status`, `delivery-status`, `payment-state`, opciones de tamaño.
- **Salidas:** marcado HTML; sin eventos.
- **Estado:** ninguno.
- **Consumidores:** `DocumentList`, `DocumentView`, `DocumentActions`.
- **Dependencias:** `x-agro.status-badge` (existe, **[OBS]** en `resources/views/components/agro/status-badge.blade.php`).
- **Variaciones por rol:** ninguna.
- **Reutilizable existente:** `x-agro.status-badge`, `ReadsStatusBadges` (test).
- **Pruebas:** R (mapa de estados → clase; el mapa de colores duplicado es una deuda registrada del Design System, sin tocarla aquí).
- **Notas:** traduce `sent` de legado a «emitida» solo para lectura; los estados nuevos usan `issued`.

### 4.2 `x-agro.billing.totals-summary` — Resumen económico
- **Responsabilidad:** mostrar base, descuentos, desglose por tipo, retención y total del **resultado del servidor**.
- **Entradas:** objeto de totales ya calculado (o documento emitido), moneda, modo (`draft`/`issued`).
- **Salidas:** ninguna.
- **Estado:** ninguno; no calcula.
- **Consumidores:** `DocumentForm`, `DocumentView`, `PdfPreview`.
- **Dependencias:** valores formateados por el módulo de formato (formateo, no cálculo).
- **Variaciones por rol:** etiqueta «Retención» frente a «IVA» según el tipo de documento (resuelta por el perfil, no por el componente).
- **Reutilizable existente:** `x-agro.stat-card`, `x-agro.metric-cell`.
- **Pruebas:** U (formato de importes negativos de rectificativas) y R.
- **Notas:** muestra el desglose **por tipo impositivo** (hoy no persiste, AUDIT §4.1).

### 4.3 `x-agro.billing.line-row` — Fila de línea de solo lectura
- **Responsabilidad:** mostrar una línea (descriptor congelado, cantidad con unidad, precio, descuento, tasa, importe).
- **Entradas:** datos de línea; marca de «regalo».
- **Salidas:** ninguna. **Estado:** ninguno.
- **Consumidores:** `DocumentView`, `BreakdownTable`, `PdfPreview`.
- **Dependencias:** ninguna.
- **Variaciones por rol:** columnas opcionales (lote, cosecha) según el perfil, como datos adicionales.
- **Reutilizable existente:** `x-agro.table-row`, `x-agro.table-cell`.
- **Pruebas:** R.

### 4.4 `x-agro.billing.breakdown-table` — Desglose por impuesto
- **Responsabilidad:** tabla de base y cuota por tipo impositivo y retención.
- **Entradas:** colección `tasa → base, cuota`; retención.
- **Salidas / Estado:** ninguno.
- **Consumidores:** `DocumentView`, `TotalsSummary`, plantilla PDF.
- **Dependencias:** `x-agro.table`.
- **Variaciones:** ninguna.
- **Pruebas:** R; U del formato.
- **Notas:** hoy la cabecera guarda una tasa efectiva sin desglose (AUDIT §6.2).

### 4.5 `x-agro.billing.document-header` — Bloque de identidad del documento
- **Responsabilidad:** número, serie, fecha, tipo, emisor y receptor **desde el snapshot** (o desde datos vivos en un borrador).
- **Entradas:** documento y `snapshot_status`.
- **Salidas / Estado:** ninguno.
- **Consumidores:** `DocumentView`, `PdfPreview`.
- **Dependencias:** snapshots.
- **Variaciones por rol:** emisor y propietario separados en la liquidación de uva (D6).
- **Pruebas:** U (emisor desde snapshot, no desde `users`), R.
- **Notas:** en documentos `legacy_unfrozen` muestra un aviso sin inventar datos (ARQ §10.4).

### 4.6 `x-agro.billing.empty-state` — Estado vacío
- **Responsabilidad:** mensaje y acción principal cuando no hay documentos (o ningún resultado de filtro).
- **Entradas:** motivo (`none`, `filtered`), texto, acción.
- **Reutilizable existente:** `x-agro.empty-state`.
- **Pruebas:** R. **Notas:** es un envoltorio fino; si no añade nada, se usa `x-agro.empty-state` directamente (no crear el componente).

### 4.7 `x-agro.billing.validation-summary` — Mensajes de validación
- **Responsabilidad:** resumen de errores del formulario con enlace al campo.
- **Entradas:** bolsa de errores; errores de dominio.
- **Reutilizable existente:** `x-agro.alert-banner`, `x-agro.field-label`, `x-agro.help-tip`.
- **Pruebas:** R. **Notas:** no se muestran las claves crudas de traducción (`validation.*` visibles en la app es un defecto conocido, registrado aparte en memoria del proyecto).

## 5. Componentes Livewire de composición

### 5.1 `DocumentList` — Listado de documentos
- **Responsabilidad:** paginar, filtrar y ordenar documentos del propietario.
- **Entradas:** perfil de rol (tipos de documento visibles), usuario autenticado, parámetros de consulta.
- **Salidas:** eventos de navegación; llamadas a `DocumentActions`.
- **Estado:** filtros, búsqueda, página.
- **Consumidores:** rutas de los cuatro roles (Admin en solo lectura).
- **Dependencias:** `DocumentFilters`, `DocumentSearch`, `DocumentStatusBadge`, `DocumentActions`.
- **Variaciones por rol:** qué tipos de documento lista y qué acciones muestra; el listado del Admin es de solo lectura.
- **Reutilizable existente:** `WithListing`, `AbstractIndex` (Winery/Viticulturist), `x-agro.card`, `x-agro.pagination`, `x-agro.loading-grid`, `x-agro.skeleton-card`.
- **Pruebas:** L, A (documento ajeno no aparece), R.
- **Notas:** hoy hay **un Index por rol** (AUDIT §14); la consulta sigue acotada a `user_id` y a tipos del perfil. Resuelve que las facturas creadas por la API de Bodega con `invoice_type=standard` no aparezcan (AUDIT §2.6).

### 5.2 `DocumentFilters` — Filtros
- **Responsabilidad:** filtros por estado documental, cobro derivado, entrega, serie, rango de fechas y cliente.
- **Entradas:** valores actuales. **Salidas:** evento `filters-changed` con el conjunto validado.
- **Estado:** valores del formulario del modal.
- **Consumidores:** `DocumentList`.
- **Dependencias:** `ClientSelector` (modo filtro, solo clientes del propietario).
- **Reutilizable existente:** `x-agro.filter-modal`, `filter-chip`, `filter-select`, `filter-input`, `filter-button`, `filter-bar` (patrón de chips quitables ya consolidado, **[OBS]**).
- **Pruebas:** L, R. **Notas:** el filtro «vencidas» se evalúa sobre el estado de cobro **derivado**.

### 5.3 `DocumentSearch` — Buscador
- **Responsabilidad:** búsqueda por número, cliente o referencia con debounce.
- **Entradas/Salidas:** cadena de búsqueda; evento `search-changed`.
- **Reutilizable existente:** `x-agro.search-input` (debounce 300 ms ya en uso, AUDIT §14).
- **Pruebas:** L (escape de comodines y de caracteres especiales).
- **Notas:** se funde con `DocumentFilters` si no justifica un componente propio.

### 5.4 `DocumentForm` — Formulario de facturación
- **Responsabilidad:** crear y editar **borradores**; guardar, guardar y emitir.
- **Entradas:** perfil de rol, documento (en edición), cliente por defecto.
- **Salidas:** casos de uso del servidor (`crear/actualizar borrador`, `emitir`); evento `document-saved`.
- **Estado:** campos del formulario y totales provisionales.
- **Consumidores:** rutas de creación y edición de los roles.
- **Dependencias:** `ClientSelector`, `AddressSelector`, `SeriesSelector`, `LineEditor`, `TotalsSummary`, `ValidationSummary`, `DocumentActions`.
- **Variaciones por rol:** campos extra declarados por el perfil (vinculación a viticultor en liquidaciones, cosecha/lote en líneas); **no** hay `if ($role)` en la vista.
- **Reutilizable existente:** `AbstractCreate/AbstractEdit`, `x-agro.form-card`, `form-section`, `form-actions`, `page-header`, `WithClientFormRules`.
- **Pruebas:** L, A (cliente/dirección/serie/impuesto/cosecha/lote ajenos rechazados), C (doble clic en «emitir»), E.
- **Notas:** unifica las cuatro familias de formularios actuales (AUDIT §3.1). **El guardado y la emisión son dos acciones distintas**; solo emitir pide confirmación (patrón de Clinora, GAP §13).

### 5.5 `LineEditor` — Editor de líneas
- **Responsabilidad:** añadir, quitar y editar líneas; pedir al servidor los importes de cada línea y de totales.
- **Entradas:** fuentes de línea del perfil (cosecha, lote, servicio, otro), líneas actuales.
- **Salidas:** `lines-updated`; líneas validadas.
- **Estado:** colección de líneas del formulario; **no calcula**.
- **Consumidores:** `DocumentForm`.
- **Dependencias:** `LineRow` (modo edición), `TaxSelector`, `LineSourcePicker` (§5.6), motor de cálculo.
- **Variaciones por rol:** qué fuentes de línea admite (cosecha: Viticultor y Productor; lote: Bodega y Productor; ambas: Productor mixto).
- **Reutilizable existente:** `WithInvoiceHarvestItems`, `WithProducerInvoiceItems`, `WithProductSaleFormRules` (**[OBS]**, hoy específicos de rol: se fusionan en el editor común sin traer sus lagunas de pertenencia).
- **Pruebas:** L, A (referencias ajenas → rechazo, no degradación), U (paridad con el motor), E.
- **Notas:** la coherencia de línea (`harvest_id` ⇒ `concept_type='harvest'`, etc., ARQ §11) se valida en servidor.

### 5.6 `LineSourcePicker` — Selector de origen de línea
- **Responsabilidad:** elegir cosecha disponible o lote disponible, con disponibilidad en vivo, y dejar la línea con una **referencia opaca**.
- **Entradas:** propietario, fuentes permitidas.
- **Salidas:** referencia (`concept_type`, id) y descriptor.
- **Estado:** búsqueda.
- **Dependencias:** adaptador de inventario (solo consulta de disponibilidad).
- **Variaciones por rol:** ver `LineEditor`.
- **Pruebas:** A (cosecha o lote ajeno no listado y rechazado al guardar), L.
- **Notas:** el catálogo agrícola **no** se importa en el núcleo; el selector consume la interfaz de inventario.

### 5.7 `ClientSelector` — Selector de clientes
- **Responsabilidad:** elegir un cliente propio; permitir el alta en línea si el perfil lo permite.
- **Entradas:** propietario, valor actual, modo (`form`/`filter`).
- **Salidas:** `client-selected` con id validado.
- **Estado:** búsqueda y opciones.
- **Consumidores:** `DocumentForm`, `DocumentFilters`.
- **Dependencias:** `Clients\*` (existente), regla de pertenencia.
- **Variaciones por rol:** ninguna funcional.
- **Reutilizable existente:** componentes `App\Livewire\Clients\*`, `x-agro.*`, `ClientPolicy`.
- **Pruebas:** A (cliente ajeno → rechazo; hoy abierto en Viticultor y Bodega rápida, AUDIT §12.2), L.
- **Notas:** hoy es un `flux:select` nativo sin búsqueda (AUDIT §14); la búsqueda es una mejora, no un requisito de seguridad.

### 5.8 `AddressSelector` — Selector de direcciones
- **Responsabilidad:** elegir la dirección **de ese cliente**; por defecto, la predeterminada.
- **Entradas:** cliente seleccionado.
- **Salidas:** `address-selected`.
- **Estado:** opciones.
- **Dependencias:** `ClientSelector`, regla `AddressBelongsToClient`.
- **Pruebas:** A (dirección de otro cliente → rechazo), L.
- **Notas:** replica el patrón cerrado del Productor (`WithProducerInvoiceItems.php:~197-203`) para todos los roles.

### 5.9 `SeriesSelector` — Selector de series
- **Responsabilidad:** elegir una serie activa del emisor para el tipo de documento.
- **Entradas:** emisor, tipo de documento.
- **Salidas:** `series-selected`.
- **Estado:** opciones.
- **Dependencias:** modelo de serie, regla de pertenencia.
- **Variaciones por rol:** el perfil fija la serie por defecto; el usuario solo elige si hay varias.
- **Pruebas:** A (serie ajena o inactiva → rechazo), L.
- **Notas:** **no existe hoy** (AUDIT §8). El selector no consume número: el número se asigna al emitir. Puede ser un `<select>` simple dentro de `DocumentForm` si hay una sola serie.

### 5.10 `TaxSelector` — Selector de impuestos
- **Responsabilidad:** elegir el tipo impositivo disponible para el propietario y el tipo de documento; mostrar la causa de exención cuando proceda (D5).
- **Entradas:** propietario, tipo de documento.
- **Salidas:** impuesto validado.
- **Dependencias:** `taxes`, `user_taxes` (existentes), regla de pertenencia.
- **Pruebas:** A (impuesto fuera de alcance → rechazo; hoy produce línea sin IVA, AUDIT §7), L.
- **Reutilizable existente:** `WithSettingsTaxes` (configuración), `Tax`/`UserTax`.

### 5.11 `PaymentRegistration` — Registro de cobros
- **Responsabilidad:** registrar un cobro o un reembolso con importe, fecha, método, referencia y **clave de idempotencia generada en el cliente por montaje del formulario**.
- **Entradas:** documento emitido, saldo actual (solo informativo).
- **Salidas:** evento `payment-registered`.
- **Estado:** campos del formulario.
- **Dependencias:** servicio de cobros, Policy `registerPayment`.
- **Variaciones por rol:** ninguna; Admin no registra.
- **Reutilizable existente:** `x-agro.modal`, `x-agro.form-actions`.
- **Pruebas:** L, A, C (doble envío = un solo movimiento), U (tope de reembolso).
- **Notas:** no sustituye a los modales actuales de «marcar pagado»; los reemplaza al adoptarse el tipo.

### 5.12 `PaymentHistory` (Blade) — Historial de cobros
- **Responsabilidad:** lista de movimientos con importe, fecha, método, usuario y estado (válido/anulado), más saldo derivado.
- **Entradas:** movimientos y saldo calculado por el servicio.
- **Reutilizable existente:** `x-agro.list-row`, `x-agro.table`.
- **Pruebas:** R, L. **Notas:** no suma nada: recibe el saldo.

### 5.13 `PaymentPanel` — Panel de cobros
- **Responsabilidad:** componer `PaymentHistory` y `PaymentRegistration` en la vista del documento.
- **Estado:** modal abierto.
- **Pruebas:** L, A.

### 5.14 `DocumentActions` — Acciones disponibles
- **Responsabilidad:** mostrar **solo** las acciones que la Policy y la matriz de estados permiten, y despachar los casos de uso.
- **Entradas:** documento, usuario.
- **Salidas:** eventos hacia los componentes de confirmación.
- **Estado:** modal activo.
- **Dependencias:** Policy, matriz de transiciones, `ConfirmationModal`.
- **Variaciones por rol:** acciones disponibles según rol y estado (emitir, descartar, rectificar, duplicar, descargar, entregar, exportar).
- **Reutilizable existente:** `WithInvoiceActions` (parcial), `x-agro.action-button`.
- **Pruebas:** L, A (acción denegada aunque se invoque el método directamente), C.
- **Notas:** la visibilidad **no es** autorización; cada método autoriza y re-comprueba el estado bajo bloqueo.

### 5.15 `ConfirmationModal` — Confirmaciones
- **Responsabilidad:** confirmar operaciones **irreversibles** (emitir, rectificar, entregar); los reversibles no piden confirmación.
- **Entradas:** tipo de operación, texto, parámetros (fecha de emisión, causa de rectificación, líneas a restituir).
- **Salidas:** `confirmed` con parámetros validados.
- **Estado:** campos del modal.
- **Reutilizable existente:** `x-agro.modal`, `WithEmitirModal`, `WithCorrectiveModal`, `WithExportModal` (hoy tres variantes).
- **Pruebas:** L, R, E.
- **Notas:** sustituye a los modales dispersos por rol. En la rectificativa muestra qué líneas restituyen existencias.

### 5.16 `DocumentView` — Vista de documento
- **Responsabilidad:** componer cabecera, líneas, desglose, cobros, estados, acciones y PDF.
- **Entradas:** id del documento (`#[Locked]`).
- **Salidas:** ninguna propia.
- **Estado:** pestaña activa.
- **Dependencias:** `DocumentHeader`, `LineRow`, `BreakdownTable`, `TotalsSummary`, `PaymentPanel`, `PdfPreview`, `DocumentActions`, `StatusBadge`.
- **Variaciones por rol:** el Admin ve la misma vista sin acciones de escritura; el Viticultor receptor de una liquidación de uva la ve en solo lectura.
- **Reutilizable existente:** `Viticulturist\Invoices\Show`, `x-agro.card`, `x-agro.tabs`.
- **Pruebas:** L, A (documento ajeno → 404/403), R.
- **Notas:** la carga usa `where('user_id', …)` + Policy `view`.

### 5.17 `PdfPreview` — Previsualización PDF
- **Responsabilidad:** mostrar el PDF emitido almacenado, o un borrador marcado.
- **Entradas:** documento.
- **Salidas:** enlace de descarga autorizado (sesión + Policy; enlace firmado solo para correo).
- **Estado:** carga diferida.
- **Dependencias:** servicio de documentos, almacenamiento.
- **Variaciones por rol:** ninguna.
- **Reutilizable existente:** los dos `InvoicePdfController` (se consolidan en uno).
- **Pruebas:** A (PDF ajeno), U (mismo fichero al reimprimir), L.
- **Notas:** si el PDF aún no existe tras emitir, muestra «PDF pendiente» con reintento; no regenera con datos vivos.

## 6. Piezas de apoyo menores

| Pieza | Responsabilidad | Reutilizable existente | Decisión |
|---|---|---|---|
| `DocumentActions` menú de fila | Acciones compactas en tarjeta del listado | `x-agro.action-button` | Parte de `DocumentList` |
| `DueDateField` | Fecha de vencimiento y condición de pago | `flux:input` | Campo del formulario; no componente aparte |
| `RectificationForm` | Causa, líneas a rectificar, restitución | `ConfirmationModal` | Modo del modal, no pantalla |
| `ExportModal` | Exportación a asesoría (todos los tipos, sin tope en memoria) | `WithExportModal` | Consolidar el existente |
| `QuickInvoice` | Factura rápida de Bodega | `WithQuickInvoiceModal` | Mantener como **atajo** sobre `DocumentForm` si el propietario lo conserva (**[NV]**: confirmar uso real) |
| `DeliveryPanel` | Cambiar estado logístico | observer + traits actuales | Acción de `DocumentActions` con idempotencia |

## 7. Variaciones por rol: cómo se expresan

| Variación | Mecanismo | Dónde vive |
|---|---|---|
| Qué tipos de documento ve cada rol | **Perfil** (configuración) | `Profiles/` |
| Qué fuentes de línea admite | Perfil | `Profiles/` |
| Qué acciones están disponibles | Matriz de estados + **Policy** | `Lifecycle/`, `BillingDocumentPolicy` |
| Qué rutas usa | `roleRoute()` y `roleRouteIs()` | helpers existentes |
| Qué serie por defecto | Perfil + configuración de usuario | `InvoicingSetting` |
| Etiquetas «Retención» o «IVA» | Estrategia fiscal del tipo | `Pricing` |
| Admin solo lectura | Policy; `WithReadOnlyGuard` | existente |

Regla: **ninguna vista contiene `@if(role)`**. Si una variación no cabe en el perfil, es una señal para separar un componente, no para añadir condiciones.

## 8. Cobertura de pruebas consolidada

| Grupo | Casos mínimos |
|---|---|
| Autorización (A) | Para cada componente que recibe un id: propietario correcto, otro usuario de otro rol, Admin (solo lectura), invitado; cliente, dirección, serie, impuesto, cosecha y lote ajenos **rechazados** |
| Estado (L) | Acción válida e inválida por estado; método invocado directamente sin botón |
| Concurrencia (C) | Doble clic en emitir, doble registro de cobro, doble rectificativa (suite aparte, dos procesos) |
| Visual y estructura (R) | Guardarraíles existentes (`ScansBladeComponents`, `ReadsFormActions`, `ReadsPageHeader`, `ReadsStatusBadges`) |
| E2E | Cypress existentes (`producer/mixed-invoices`, `viticulturist/invoices`, `winery/invoices-products`, `invoices-grape-purchase`, `flows/harvest-to-invoice`) como línea base de flujos |

## 9. Deuda de interfaz registrada (no se resuelve aquí)

Accesibilidad nula en facturación (cero `aria-*`, modales propios sin `role="dialog"`, AUDIT §14); selector de cliente sin búsqueda; mapa de colores de estado duplicado (Design System); `public/build` versionado y desactualizado respecto a clases Tailwind nuevas (una clase nueva no se ve hasta recompilar, según memoria del proyecto). Los componentes nuevos deben usar solo clases presentes en el CSS versionado.

## 10. Verificación y limitaciones

- **Releído [VER]:** existencia de `x-agro.*` (`filter-*`, `modal`, `status-badge`, `empty-state`, `table*`, `form-*`, `page-header`, `pagination`, `tabs`, …) y de los traits `WithListing`, `WithOwnershipRules`, `WithReadOnlyGuard`, `WithRoleAwareRedirect`, `WithToastNotifications`, `WithSettings*`, y los dos de factura rápida y rectificativa por lectura de listados de directorio.
- **No releído:** el contenido de `AbstractIndex/Create/Edit`, de las vistas actuales ni de los componentes `x-agro.*` en profundidad; si sus contratos admiten las variaciones propuestas es **[NV]** y debe comprobarse antes de implementar.
- **Alcance:** diseño conceptual; sin código, sin tests, sin mock-ups. No se han cambiado nombres de rutas ni de vistas.

## 11. Qué debo aprender de este catálogo

1. **Componer pequeño frente a un componente universal.** Un `DocumentForm` con diez `if ($role)` es peor que cuatro formularios; la solución es un perfil que decide y piezas pequeñas que no saben de roles.
2. **La interfaz no es una frontera de seguridad.** Ocultar un botón no protege: cada acción debe autorizar y recomprobar el estado en servidor.
3. **Quien muestra no calcula.** Los totales en pantalla vienen del servicio que luego persiste; así no hay dos fuentes de verdad.
4. **Reutilizar lo existente con cuidado.** Los traits actuales (`WithInvoiceHarvestItems`, `WithProducerInvoiceItems`) contienen tanto reglas útiles como lagunas de pertenencia: se fusiona la lógica, no se copian los defectos.
5. **Solo se confirma lo irreversible.** Emitir, rectificar y entregar piden confirmación; guardar un borrador y anular un cobro no.

## Revisión tras AGRO-BILLING-U1 (2026-12-18)

Este catálogo se contrastó con el código en `agro-billing-u1-report-01.md` §7. Resumen de lo que cambia: (1) los formularios de alta y edición de facturas **no extienden** `AbstractCreate`/`AbstractEdit`: son `Component` con `With*FormRules`, de modo que esas bases son ampliables pero no reutilizables tal cual para el documento; (2) solo cuatro listados de facturación extienden `AbstractIndex`; (3) no todas las 24 piezas son clases nuevas: varias son composición de traits y primitivas Blade ya existentes. Léase el informe antes de implementar cualquiera.

## Revisión tras el cierre de U1 (2026-12-18)

Los 24 componentes principales y los 6 de apoyo son una taxonomía conceptual, no 30 clases por implementar. Regla de decisión por pieza: primero un `x-agro.*` o Flux existente; después composición (trait/servicio) de lo que ya hay; solo en último lugar una clase nueva con dos consumidores reales.

| Pieza | Decisión | Motivo |
|---|---|---|
| Formularios de documento (crear/editar) | Componer con los traits `With*FormRules` y un servicio; NO heredar de `AbstractCreate`/`AbstractEdit` | Billing no los usa; `AbstractCreate::save()` (validar → transacción → aviso → redirección) no encaja con emisión, numeración ni snapshot |
| Listados de documentos | Reutilizar `AbstractIndex` donde ya se usa (4 listados); los dos listados con tres ejes de estado (`Invoices\Index` de Viticultor y Productor) se mantienen como `Component` + `WithPagination` hasta que haya un tercer consumidor | Evita forzar una base a un caso distinto |
| Modal de confirmación | No crear `ConfirmationModal`; usar `x-agro.modal` | Ya existe |
| Insignia de estado, estado vacío, `form-actions`, `page-header` | No crear equivalentes de facturación; reutilizar los `x-agro.*` | Ya existen |
| Buscador de documentos | No crear `DocumentSearch`; usar el filtro de listado existente | Duplicaría el patrón de listados |
| Cálculo y totales | Servicio de dominio (motor económico), nunca en componentes visuales | Regla de CLAUDE.md §2 |
| Numeración, rectificación | Servicio transaccional (ver `agro-billing-rectification-integrity-01.md`) | Defecto reproducido en U1 |
| Diferencias por rol | Se conservan como adaptadores y permisos, no como componentes duplicados | Diferencias legítimas |

Pendiente de verificación: `AbstractEdit` no se leyó completo; los PDF y el cliente móvil no se han auditado.

## Anexo: clases reales creadas en AGRO-BILLING-U2 (2026-12-18)

El catálogo de este documento sigue siendo conceptual para la parte visual. U2 aporta únicamente lógica de cálculo (sin componentes Blade ni Livewire), en `app/Services/Billing/Economics/`:

| Clase | Responsabilidad |
|---|---|
| `FixedPoint` | Conversión exacta cadena→entero escalado, formato, negación de cadena decimal y aritmética entera con comprobación previa de desbordamiento |
| `JsonNumber` | Único contacto con `float`: convierte un número decodificado de JSON a entero escalado solo si es exacto |
| `Rounding` | Única política de redondeo (mitad hacia fuera de cero, simétrica) |
| `BillingLimits` | Todas las constantes: escalas, límites técnicos, de persistencia y de negocio |
| `BillingArithmeticException` | Error con código estable (`errorCode`) y campo |
| `TaxKind`, `TaxEffect`, `TaxConcept` | Concepto económico explícito (IVA, retención, compensación agraria, otro; sumar o restar; tasa; código opaco) |
| `TaxAmount` | Importe de un concepto sobre su base (en línea y en el desglose de cabecera) |
| `LineInput`, `LineResult` | Entrada y resultado inmutables de una línea; `LineResult::negate()` y `toDecimalStrings()` |
| `DocumentTotals` | Cabecera inmutable: suma exacta de líneas y desglose; `negate()` y `toDecimalStrings()` |
| `EconomicEngine` | `calculateLine()` y `totals()`; sin constructor ni estado |

Los componentes `LineEditor`, `TaxSelector`, `x-agro.billing.totals-summary` y `x-agro.billing.breakdown-table` de este catálogo deben consumir `LineResult`/`DocumentTotals` a través de un adaptador cuando se construyan; ninguno existe todavía.

## Anexo: clases reales creadas en AGRO-BILLING-U3 (2026-12-18)

Capa Laravel en `app/Services/Billing/`, separada de `Economics/` (que sigue sin dependencias del framework). Siguen sin existir componentes Blade ni Livewire nuevos.

| Clase | Responsabilidad |
|---|---|
| `InvoiceEconomicsAdapter` | Único adaptador para los documentos con IVA: convierte cadenas, enteros y números JSON exactos a las escalas del motor, aplica el concepto IVA explícito, rechaza negativos y devuelve las mismas claves que `InvoiceService::calculateVatLine/Totals` con cadenas decimales. No contiene fórmulas |
| `BillingEngineSelector` | Interruptor temporal de servidor; lista fija de flujos autorizados (`standard_invoice`, `product_sale`); vacío por defecto |
| `EconomicInputException` | Error de validación visible con código estable y campo; distinto de los errores técnicos, que no se traducen |
| `config/billing.php` | `engine_flows`, tomado de `BILLING_ENGINE_FLOWS` |

Cambios en clases existentes: `InvoiceService` (parámetro opcional `$flow`, `persistLine`, `calculateVatTotalsForDisplay`, `engineSelected`) e `InvoiceItem` (marcador `economicsPrecomputed`). Un solo adaptador sirve a todos los roles; las diferencias fiscales y de convención de subtotal se resuelven en el consumidor, no duplicando el adaptador.

## Anexo: clases creadas en AGRO-BILLING-U4 (2026-12-18)

| Clase | Responsabilidad |
|---|---|
| `Rules\Billing\EconomicDecimal` | Regla de validación de cantidad, precio, descuento y tipo con las escalas del motor; delega en el adaptador |
| `EconomicItemRules` | Devuelve las reglas de líneas de un flujo: las antiguas con el motor apagado, las del motor con él seleccionado |
| `EconomicInputMessages` | Mensajes de entrada en español, extraídos del adaptador |
| `WineSaleApiTotals` | Orquestación de la API móvil plana: ¿motor?, campos obligatorios, coherencia de líneas; traduce errores a 422 |

El adaptador ganó `flat()` (documento plano) y `fieldError()`; rechaza referencias tributarias inexistentes. `BillingEngineSelector` autoriza además `producer_sale`. `InvoiceItem` recalcula en `saving` solo líneas nuevas o con una entrada económica modificada.

## Estado de componentes hasta U4 y reutilización futura (2026-12-18)

| Pieza | Ubicación | Reutilizable por |
|---|---|---|
| Motor económico de precisión fija | `app/Services/Billing/Economics/` | cálculo en emisión; presupuestos y albaranes valorados |
| Adaptador | `InvoiceEconomicsAdapter` | todos los flujos autorizados; duplicado y rectificación solo leen |
| Validaciones compartidas | `EconomicDecimal`, `EconomicItemRules`, `EconomicInputMessages` | formularios web y API; futuros presupuestos |
| Protección de importes | guardia en `InvoiceItem::booted`, reinicio en `InvoiceService::persistLine` | persistencia durante la emisión |
| Selector temporal | `BillingEngineSelector`, `config/billing.php` | ninguna: se retira junto con las fórmulas antiguas |
| Reglas de API | `WineSaleApiTotals` | única API plana; no extender a nuevas APIs |
| Pendientes de diseño | `DocumentNumberAllocator`, `InvoiceSnapshotBuilder`, adaptador de lectura de convención | ver `agro-billing-numbering-design-01.md` §6-7 y `agro-billing-historical-compatibility-01.md` §6 |

No se crearon componentes en esta intervención.

## Anexo: clases creadas en AGRO-BILLING-U5-B (2026-12-19)

- `App\Models\DocumentSeries` y tabla `document_series` (`user_id`, `series`, `year`, `last_number`, `UNIQUE(user_id, series, year)`).
- `App\Services\DocumentNumberAllocator`: `next(userId, series, year)` exige transacción abierta, inicializa con el mayor sufijo numérico histórico, bloquea solo su fila y rechaza (sin avanzar) un número ya ocupado. No calcula importes, no emite, no mueve existencias, no autoriza.
- `App\Services\InvoiceEmissionGuard`: `lockDraftForEmission`, `lockForRectification` y `assertRectifiable`; política única de «borrador emitible» y «factura rectificable» (emitida, no rectificativa, sin rectificativa asociada).
- `App\Exceptions\DocumentNumberException`: errores de numeración con mensaje propio, distinto del de existencias.
- `InvoiceObserver::updating` impide cambiar el número de una factura que ya no es borrador.

## Consumidores reales tras U5-C (2026-12-19)

- `DocumentNumberAllocator`: solo `WithCorrectiveInvoice` (serie `R-` del viticultor). No es un servicio general de facturación.
- `InvoiceEmissionGuard`: `Viticulturist\Invoices\Index::confirmEmitir`, `Viticulturist\Invoices\Edit::markAsSent`, `WithEmitirModal` (Bodega), `WithProducerInvoiceStatuses::markAsSent` (Productor, U5-C), `WithCorrectiveModal` (Bodega, `lockForRectification`) y `WithCorrectiveInvoice` (`assertRectifiable`).
- Duplicaciones restantes: el bloqueo y relectura del estado ya no está duplicado en los flujos A, B, C y D; sigue duplicado el uso de `generateAndIncrementInvoiceCode` en seis lugares y la numeración del observer. Mecanismos antiguos pendientes de retirada: fallback numérico del observer, `wine_sale_seq`, contadores `harvest_sale_seq`/`grape_purchase_seq`.
- Reutilización futura: la emisión común puede componer guardia + allocator + libro de existencias; el allocator necesita un adaptador de política por serie si los contadores del emisor han de migrar.

## Anexo: clases creadas en AGRO-BILLING-U6 (2026-12-19)

| Pieza | Responsabilidad | Consumidores actuales | Futuros | Duplicación eliminada | Limitaciones |
|---|---|---|---|---|---|
| `Services/Billing/InvoiceEmissionService` | Transacción de emisión de un borrador | `Viticulturist/Invoices` `Index` y `Edit` | Productor, venta de vino | Dos copias del bloque guardia + contador + guardado | Solo política `FAC-` |
| `Services/InvoiceDeliveryGuard` | Transiciones de entrega sobre el estado persistido | Edición de Productor y de Viticultor | Venta de vino | Ninguna previa: faltaba la comprobación | No la usan los listados ni la API |
| `Livewire/Concerns/PersistsInvoiceStatuses` | Guardar estados de entrega y cobro bajo bloqueo | `WithProducerInvoiceStatuses`, `WithInvoiceStatusManagement` | Venta de vino | `persistStatuses` y `persistPaymentStatus` duplicados | El cobro desde una pantalla obsoleta puede sobrescribir |

## Anexo: AGRO-BILLING-U6-B (2026-12-19)

El catálogo vigente de emisión y entrega, con consumidores, duplicaciones eliminadas y limitaciones, está en `agro-billing-u6b-report-01.md` §4. Reutilizables directamente en U7: `InvoiceEmissionService` (punto de congelación), `InvoiceEmissionGuard` y `GeneralInvoiceContext`.
