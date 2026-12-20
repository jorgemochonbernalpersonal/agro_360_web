# AGRO-BILLING-ARCHITECTURE-01 — Arquitectura objetivo de la facturación de Agro360

Rama `staging`, HEAD `bf531697`. Fecha 2026-12-18. Fase de **diseño y documentación**: no se ha modificado código, tests, migraciones ni configuración de Agro360 ni de Clinora, no se han ejecutado tests, no se ha consultado ninguna base de datos y no se ha hecho commit ni push. Nada de lo propuesto está aprobado: son recomendaciones [REC] a decidir por el propietario.

Documentos hermanos: `agro-billing-components-01.md` (catálogo de componentes de interfaz, **COMP**) y `agro-billing-migration-plan-01.md` (plan incremental, **MIG**). Entradas: `agro-billing-audit-01.md` (**AUDIT**), `agro-billing-gap-analysis-01.md` (**GAP**) y `clinora_web/docs/clinora-billing-reference-01.md` (**REF**, commit `e70e718660`).

Etiquetas: **[OBS]** observado en código · **[VER]** releído por el orquestador en esta fase · **[DED]** deducido · **[TEST]** existe un test con ese nombre, no ejecutado · **[DOC]** documentado · **[HIP]** hipótesis · **[NV]** no verificable sin ejecutar o sin datos · **[REC]** recomendación. Una deducción estática de concurrencia **no** es una garantía demostrada.

## 0. Estado de aprobación (actualización de AGRO-BILLING-U1, 2026-12-18)

El propietario aprobó **la dirección arquitectónica** con las directrices de la tabla. **No autorizó implementar nada**: la migración, cualquier cambio de `app/`, migraciones o servicios y cualquier commit requieren autorización expresa posterior. La aprobación de una directriz **cierra la dirección, no el detalle**; lo que sigue abierto se indica a la derecha.

| Directriz aprobada (texto del encargo U1 §3) | Efecto sobre este documento | Sigue abierto |
|---|---|---|
| Núcleo común de facturación | §4 y §15 pasan de [REC] a dirección aprobada | Organización exacta de clases (alternativa A recomendada, no formalizada) |
| Componentes visuales reutilizables | Ídem para COMP | Cuáles se crean y cuáles se amplían (revisión en `agro-billing-u1-report-01.md` §7) |
| Adaptadores específicos por rol | §14 | Reparto exacto de diferencias legítimas |
| Cálculos económicos autoritativos en el servidor | §6 | — |
| Aritmética de precisión fija sin float | **Descarta `float`** (alternativa b de D1) | **D1 sigue abierta** entre enteros con escala explícita (d), decimal exacto (c) o céntimos (a); el criterio de redondeo es D5 |
| Numeración transaccional | §8 | D7 (continuidad de series), D5 |
| Snapshots de documentos emitidos | §10 | D8 (históricos sin snapshot) |
| Historial individual de cobros | §9 | **D12** (métodos, reembolsos, anticipos, un cobro contra varios documentos) |
| Reutilización del libro de existencias | §11 | Contrato de la interfaz (U6) y [NV] de §11.4 |
| Evolución incremental de las tablas existentes | **Cierra la dirección de D14** (evolucionar `invoices`/`invoice_items`, tablas nuevas solo para series, cobros, eventos, ficheros e idempotencia) | El esquema concreto y las migraciones: requieren autorización y revisión de datos históricos |
| Preservación de la información histórica | Principio de §6.4, §10.4 y de la migración | **D8**: qué se hace con lo que no puede reconstruirse; nada se inventa |
| Sin paquete compartido con Clinora | Cierra esa cuestión | — |
| Sin conexión con VeriFactu ni envío automático a la AEAT | §13 | **D4** (qué hacer con `sif_*`) sigue abierta: no se elimina nada sin establecer su finalidad |
| Validación fiscal independiente antes de aprobar los requisitos definitivos | **D5 pasa a ser puerta**: ningún requisito fiscal se da por definitivo sin ella | La revisión misma, aún no realizada |

Decisiones que **siguen sin tomarse**, sin cambio de estado: D1 (modelo concreto), D2 (política de rectificación), D3 (presupuestos y albaranes), D4, D5, D6 (emisor en liquidación de uva), D7, D8, D9 (cifrado), D10 (Admin), D11 (API y cliente móvil), D12, D13 (saneamiento previo). Ninguna se presenta como aprobada.

## 1. Resumen ejecutivo

1. **Una sola arquitectura, varios adaptadores.** Un núcleo de facturación común (cálculo, series y numeración, estados, emisión, rectificación, cobros, snapshots, PDF, auditoría, autorización) y adaptadores finos por rol que aportan solo lo legítimamente distinto: qué líneas admite cada documento, qué tipo de retención aplica, qué serie usa y qué existencias mueve. [REC]
2. **El núcleo no conoce las existencias.** Habla con una interfaz de inventario con referencias opacas por línea. Su implementación reutiliza `UnifiedStockService`, `ContainerStockService` y `ProductStockService` sin reescribir el libro, dentro de la misma transacción y respetando el orden global de bloqueos. [REC]
3. **Cálculo único, en servidor, sin `float`.** Una clase pura con aritmética entera sobre cantidades y precios escalados, redondeo por línea explícito y desglose por tipo impositivo. Las decisiones D1 (modelo de dinero) y D5 (criterio fiscal de redondeo) la condicionan. [REC]
4. **Documentos emitidos inmutables.** Al emitir, en una sola transacción: se re-comprueba el estado bajo bloqueo, se recalculan los importes en servidor, se asigna número, se congela el snapshot de emisor, receptor y líneas, se mueve lo que corresponda del inventario y se registra el evento. El PDF se genera una vez desde el snapshot y se conserva con su hash. [REC]
5. **Cobros como libro de movimientos**, con saldo y mora **derivados**. Nada de `amount_paid` sobrescrito. [REC]
6. **Sin dependencia de VeriFactu.** La emisión ya no lo invoca hoy (AUDIT §15.3); la arquitectura objetivo no lo necesita para completar ninguna operación. Lo que sí necesita —integridad, conservación, trazabilidad— se diseña como capacidad local (hash de contenido, eventos append-only) **sujeta a revisión fiscal independiente**, no como cumplimiento. [REC]
7. **Contraste que cambia el diseño respecto a GAP** (§3): ya existe `App\ValueObjects\Money` pero es de `float` y rechaza negativos (inservible para rectificativas); `bcmath` no está declarado en `composer.json`; el módulo puede vivir bajo `app/Services/Billing/` siguiendo la convención real; y conviene **evolucionar la tabla `invoices` en lugar de abrir tablas paralelas**, porque el libro de existencias y otras tablas apuntan a `invoices`/`invoice_items` (nueva decisión D14).
8. **Migración incremental** en unidades independientes con interruptor por rol y tipo de documento, sin recalcular lo emitido (MIG). La primera unidad propuesta no cambia comportamiento: **pruebas de caracterización y banco de concurrencia de numeración**.

## 2. Principios y restricciones aplicadas

| Principio | Cómo se concreta aquí |
|---|---|
| KISS / sin capas por defecto | `CLAUDE.md` §2: Services como patrón, sin Actions, Repositories ni interfaces por defecto. **Una sola** interfaz está justificada: el inventario (§11), porque hay dos implementaciones reales de stock y un límite de dominio. El resto son clases concretas |
| DRY con una fuente de verdad | Un motor de cálculo; una tabla de transiciones; una Policy; un servicio de emisión |
| Autoridad del servidor | Los importes, el número, el estado y el snapshot los decide el servidor; el cliente solo envía intención y cantidades/precios de línea |
| Atomicidad e idempotencia | Emisión, cobro, rectificación y movimiento de stock son operaciones únicas con clave de idempotencia |
| Composición | Adaptadores por rol como objetos de configuración + políticas; no herencia ni clase base genérica nueva |
| Tamaño | ≤250 líneas por archivo y ≤30 por método en código nuevo (`CLAUDE.md` §3). Esto **limita el diseño**: el servicio de emisión debe orquestar, no calcular |
| Sin comentarios en código | Regla del propietario: la explicación vive en este documento, no en el código |
| Seguridad primero | Prioridad 1 de `CLAUDE.md` §1: aislamiento antes que reutilización |
| No unificar permisos diferenciados | `winery.ability:product_sales`, `grape_purchase_invoice`, `financial_stats` y los grupos de rol se conservan (AUDIT §3.1) |
| Sin paquete compartido con Clinora | Se reutilizan decisiones y casos de prueba, no código |

## 3. Contraste con el código: lo que cambia respecto a GAP [VER salvo indicación]

| Hallazgo | Evidencia | Consecuencia de diseño |
|---|---|---|
| `App\ValueObjects\Money` existe: `float $amount`, lanza `InvalidArgumentException` si el importe es negativo, 150 líneas, referenciado solo por `tests/Unit/ValueObjects/MoneyTest.php` | `app/ValueObjects/Money.php:7-14`; búsqueda de usos en `app` y `tests` | **No reutilizar tal cual**: float y sin negativos (las rectificativas son negativas). Opciones: sustituirlo por un valor entero con signo o crear un tipo nuevo en el módulo y dejar el existente intacto (nada lo usa en producción) |
| `composer.json` no declara `ext-bcmath`; el PHP local sí lo tiene | `composer.json:9` solo `php ^8.2`; `php -m` local lista `bcmath` | La producción es **[NV]**. Preferir aritmética entera nativa; no depender de bcmath sin declararlo |
| Convención de carpetas | `app/Services/` plano con subcarpetas (`Reports/`, `Validators/`, `Exporters/`, `InventoryAudit/`); `app/ValueObjects`, `Events`, `Listeners`, `Jobs` y `Actions` existen | El módulo cabe en `app/Services/Billing/` (§15). `Actions/` existe pero `CLAUDE.md` pide no ampliarla sin necesidad |
| `generateSequentialNumber` ya exige transacción y bloquea `users` | `InvoiceService.php:23-35` | Patrón a conservar para la numeración nueva: **exigir** transacción y fallar si no la hay |
| `withInvoiceLocked` toma factura → cosechas por id (y contenedores) | `ContainerStockService.php:366-401` | La fila de **serie** debe entrar en el orden global de bloqueos (§8.3) |
| Cálculo actual por línea: `round(qty×precio,2)`, `round(subtotal×dto/100,2)`, `round(base×tasa/100,2)` con `float` | `InvoiceService.php:240-264` | El contrato económico nuevo conserva el **redondeo por línea a céntimo** para que los documentos nuevos coincidan con la práctica vigente |
| Clinora: `emitNumber` en `app/Services/Billing/InvoiceNumbering.php:421`; no abre transacción (REF y contraste previo) | contraste de GAP §4.3 | Agro360 repite la lección: exigir transacción activa y probarlo |

## 4. Arquitectura objetivo

### 4.1 Visión por capas

```mermaid
flowchart TB
  subgraph UI[Interfaz: Livewire role-aware + API]
    L[Billing Livewire compartido]
    A[API controllers finos]
  end
  subgraph AD[Adaptadores por rol]
    P1[Perfil Viticultor]
    P2[Perfil Bodega]
    P3[Perfil Productor]
    P4[Perfil liquidación de uva]
  end
  subgraph CORE[Núcleo app/Services/Billing]
    ISS[Issuance: emisión transaccional]
    CAL[Pricing: cálculo puro]
    NUM[Numbering: series]
    ST[Lifecycle: matriz de estados]
    RECT[Rectification]
    PAY[Payments: libro]
    SNAP[Snapshots]
    PDF[Documents PDF]
    AUD[Events: auditoría append-only]
    AUTH[Policy + OwnedReference]
  end
  INV[[BillingInventory interfaz]]
  AGR[(Dominio agrícola: UnifiedStockService, ContainerStockService, ProductStockService)]
  L --> P1 & P2 & P3 & P4
  A --> P1 & P2 & P3
  P1 & P2 & P3 & P4 --> ISS
  ISS --> CAL & NUM & ST & SNAP & AUD & INV
  RECT --> ISS
  PAY --> ST
  ISS -. DocumentIssued tras commit .-> PDF
  AUTH -.-> L & A
  INV --> AGR
```

Lectura del diagrama: las flechas continuas son llamadas dentro de la transacción de emisión; la flecha discontinua es un evento posterior al commit. **No hay dependencias circulares**: el núcleo depende de la interfaz de inventario, nunca de las clases agrícolas; el dominio agrícola implementa la interfaz.

### 4.2 Qué responsabilidades comparten implementación y cuáles se separan

| Responsabilidad | Decisión | Razón |
|---|---|---|
| Cálculo, impuestos, descuentos, redondeo | **Una sola clase** pura (`Pricing`) | Misma fórmula en todos los roles; separar impuestos de cálculo duplicaría estado |
| Series y numeración | **Servicio propio** | Bloqueo y unicidad; es la pieza más probada bajo concurrencia |
| Estados | **Tabla de transiciones** en una clase pequeña, usada por emisión, rectificación y cobros | Una fuente de verdad; validar bajo bloqueo |
| Emisión | **Orquestador** | Compone numeración + estados + snapshot + inventario + eventos; no calcula |
| Rectificación | **Servicio propio** que reutiliza emisión | Reglas propias (tope de importe, causa, restitución) |
| Cobros | **Servicio propio y tabla propia** | Ciclo distinto del documental |
| Snapshots y PDF | Snapshot **dentro** de emisión; PDF **fuera** (después del commit) | El PDF puede fallar y reintentarse sin deshacer la emisión |
| Auditoría | Un registrador de eventos | Transversal; append-only |
| Autorización | Una Policy + reglas de pertenencia reutilizables | Una sola puerta |
| Adaptadores por rol | **Objetos de perfil** (configuración + políticas), no subclases | Evita componentes universales llenos de `if` |

No se crea un servicio por cada fila: Pricing, Numbering, Lifecycle (estados), Issuance, Rectification, Payments, Snapshots, Documents (PDF), Events e Inventory son **diez clases pequeñas**, cada una con contrato y pruebas propias. Si alguna resulta anémica durante la implementación (p. ej. Snapshots), se fusiona con su consumidor.

### 4.3 Dependencias entre componentes

| Componente | Depende de | No puede depender de |
|---|---|---|
| Pricing | nada (puro) | modelos, BD, config |
| Lifecycle | nada (puro) | modelos |
| Numbering | modelo de serie, BD | Pricing, inventario |
| Snapshots | modelos de emisor, cliente, línea | inventario, PDF |
| Inventory (interfaz) | nada | núcleo concreto |
| Issuance | Pricing, Lifecycle, Numbering, Snapshots, Events, Inventory | PDF (se dispara por evento), UI |
| Rectification | Issuance, Pricing, Inventory | UI |
| Payments | Lifecycle, Events | Numbering |
| PDF | Snapshots (lee), almacenamiento | Pricing (usa importes congelados) |
| UI | Perfil de rol, servicios | modelos de existencias |

### 4.4 Secuencia de emisión

```mermaid
sequenceDiagram
  participant U as UI/API
  participant P as Perfil de rol
  participant I as Issuance
  participant DB as Transacción
  U->>P: emitir(documento, fecha, clave idempotente)
  P->>I: issue(documento, contexto)
  I->>DB: BEGIN
  I->>DB: bloquear documento
  I->>DB: re-comprobar transición (draft -> issued)
  I->>DB: bloquear serie y asignar número
  I->>DB: recalcular importes (Pricing)
  I->>DB: congelar snapshot (emisor, receptor, líneas)
  I->>DB: inventario: confirmar lo que corresponda
  I->>DB: registrar evento con valores
  I->>DB: COMMIT
  I-->>U: documento emitido
  I--)I: DocumentIssued (tras commit) -> generar PDF
```

Si la clave idempotente ya emitió este documento, la repetición devuelve el mismo resultado sin consumir número. Si el documento ya está emitido con otra clave, se rechaza con conflicto. [REC]

## 5. Modelo de datos objetivo (resumen conceptual)

**No se escribe SQL ni migraciones.** Se describe qué debe persistirse.

### 5.1 Alternativas de almacenamiento (decisión D14, nueva)

| | A. Tablas paralelas `billing_*` | B. Evolucionar `invoices`/`invoice_items` (expand/contract) |
|---|---|---|
| Ventajas | Esquema limpio, sin los cinco tipos ni columnas `sif_*` | Mantiene los ids a los que ya apuntan `harvest_stocks.invoice_item_id`, `marketed_harvests.invoice_id`, `invoice_stock_movements`, `sif_records`, `invoice_audit_logs`, `corrected_invoice_id` (AUDIT §4.3); documentos nuevos y antiguos conviven en la misma tabla; reversión por interruptor |
| Inconvenientes | Hay que redirigir cada referencia del libro de existencias a una clave polimórfica o duplicar columnas; dos listados; los documentos antiguos viven aparte para siempre | Hereda `$fillable` amplio, flags paralelos y `invoice_type` sin enum; hay que blindar con casos de uso y marcar columnas legado |
| Riesgo sobre el libro de existencias | **Alto** (cambio de claves) | **Bajo** |
| Riesgo sobre el histórico | Bajo (no se toca) | Medio (aditivo; no se recalcula nada) |
| Recomendación | — | **B para facturas y rectificativas**; tablas nuevas solo para lo que no existe (series, cobros, eventos, ficheros) y, si D3 lo aprueba, presupuestos y albaranes |

Esta recomendación **refina GAP §7** (que hablaba de reimplementar con módulo interno): se reimplementa el **código**, no necesariamente la **tabla**. [REC, sin validar contra datos reales: AUDIT §19]

### 5.2 Elementos persistidos

| Elemento | Datos clave | Notas |
|---|---|---|
| Documento (`invoices` ampliada) | propietario (`user_id`), tipo de documento explícito, serie y número, fecha de documento, fecha de emisión, estado documental, vencimiento, referencia al documento corregido, causa de rectificación, `snapshot_status`, `content_hash`, importes persistidos | `sent`/`paid`/`corrective` de legado solo se **leen** normalizados |
| Líneas (`invoice_items`) | descriptor congelado, `quantity`, `unit`, `unit_price`, `discount_percentage`, tasa y nombre de impuesto, importes de línea, referencia opaca al dominio agrícola | Se mantienen las columnas actuales; se añaden las que falten |
| Snapshot | JSON versionado de emisor y de receptor; `snapshot_version` | Para documentos sin snapshot: `snapshot_status = legacy_unfrozen`; **no se inventa** |
| Serie | emisor, tipo de documento, prefijo, relleno, política de reinicio, siguiente número, activa | UNIQUE (serie, número) en el documento |
| Cobro | documento, importe, fecha, método, referencia, clave de idempotencia, estado válido/anulado, tipo cobro/reembolso, usuario | Append-only; saldo derivado |
| Evento | documento, tipo, actor (usuario o sistema), valores anterior y posterior, fecha | Append-only; RESTRICT |
| Fichero | documento, ruta, disco, SHA-256, versión del generador, fecha | El PDF emitido |
| Operación de inventario | (línea, operación) único | Idempotencia de la fachada (§11) |

Referencias existentes que se conservan sin tocar: `sif_records` (RESTRICT), `invoice_audit_logs` (RESTRICT), `invoices.sif_*`, `users.sif_cert_*` (§13).

## 6. Modelo económico

### 6.1 Alternativas

| Alternativa | Idea | Encaja con kg/litros y precios con 4 decimales | Riesgo |
|---|---|---|---|
| A. Céntimos enteros (modelo de Clinora) | Todo en `int` céntimos | **No directamente**: `cantidad × precio` no es múltiplo de céntimo; Clinora no define la política de redondeo de línea con precios sub-céntimo (REF §9; GAP §4.1 ya pide fijarla) | Perder precisión de precio o redondeos inconsistentes |
| B. Decimal de precisión fija en BD, aritmética `float` (actual) | `decimal(12,3)` + `round()` sobre float | Sí, pero `float` acumula error y los bordes `0,005` dependen de la representación binaria | Divergencias de ±0,01 (AUDIT §6.3) |
| C. `decimal` en BD + aritmética decimal exacta en PHP (strings + bcmath) | Exacta | Sí | Depende de `ext-bcmath` **no declarada** (§3) |
| D. **Aritmética entera sobre escalas explícitas** | `cantidad` en milésimas, `precio unitario` en diezmilésimas de euro, importes en céntimos; redondeo explícito solo al convertir línea → céntimos | **Sí** | Desbordamiento en valores extremos (mitigable) |

**Recomendación [REC]: D, para los documentos nuevos.** Es exacta, sin dependencia de extensiones y compatible con las columnas actuales: `quantity decimal(10,3)` y `unit_price decimal(10,4)` ya tienen exactamente esas escalas (AUDIT §4.2). La BD puede seguir en `decimal`; solo cambia cómo se calcula en PHP.

### 6.2 Contrato económico

Entradas de línea: `quantity` (3 decimales), `unit_price` (4 decimales), `discount_percentage` (2 decimales, 0–100), `tax_rate` (2 decimales, porcentaje) y, a nivel de documento, `retention_rate`.

Para cada línea, en este orden:

1. `bruto = redondeo_mitad_lejos_de_cero(cantidad × precio)` a céntimo. El producto de las escalas es 10⁷ por euro; se divide entre 10⁵ con redondeo explícito.
2. `descuento = redondeo(bruto × dto% / 100)` a céntimo.
3. `base = bruto − descuento`.
4. `cuota = redondeo(base × tasa% / 100)` a céntimo.
5. `total_linea = base + cuota`.

Documento: `base_total = Σ base`, `cuota_total = Σ cuota`, desglose por tipo (`tasa → base, cuota`), retención = `redondeo(base_total × ret% / 100)` en documentos con retención, **campo propio** (no se reutiliza `tax_amount` con significado doble, AUDIT §6.2), `total = base_total + cuota_total − retención`.

Reglas:

- **Redondeo mitad lejos de cero**, simétrico para negativos: rectificar y volver a rectificar no produce deriva. Es una elección de diseño **[REC, D5]**: la Agencia Tributaria o la asesoría podrían exigir otro criterio; hasta validarlo, el criterio actual por línea se conserva porque es el que ya se aplica.
- **El servidor decide.** Ninguna ruta acepta `subtotal`, `tax_amount`, `total_amount` ni `tax_rate` de cabecera del cliente (hoy `Api/Winery/InvoiceController::store:67-72` lo hace; AUDIT §6.3).
- **Rectificativa**: las líneas son la **negación de los importes persistidos** del original, no un recálculo; así el abono cuadra exactamente con el original.
- **Dominio y desbordamiento**: se fijan límites de validación (cantidad, precio) y se detecta el desbordamiento de entero antes de persistir. Un valor fuera de dominio se **rechaza**, no se trunca. En PHP el producto que excede `PHP_INT_MAX` pasa a `float`; el motor debe tratarlo como error. [REC]
- **Descuento global, recargos y propinas**: no se incluyen (no existen hoy).
- **Regalo (`gift`)**: importes a 0 con movimiento de stock, como hoy; se modela como línea de importe cero con una marca, no como excepción de cálculo.

### 6.3 Ejemplos ficticios

Todas las tasas son **ilustrativas** y no suponen criterio fiscal.

| # | Entrada | Pasos | Resultado |
|---|---|---|---|
| E1 | 33,330 kg × 1,1100 €/kg, sin dto, tasa 21 % | bruto = 36,9963 → 37,00; cuota = 7,77 | base 37,00; cuota 7,77; total **44,77** (coincide con el ejemplo ya citado en AUDIT §6.2) |
| E2 | 1 250,500 kg × 0,4325 €/kg, dto 5 %, tasa 10 % | bruto = 540,84125 → 540,84; dto = 27,042 → 27,04; base 513,80; cuota 51,38 | total **565,18** |
| E3 | 1,000 u × 0,0050 € | bruto = 0,005 → **0,01** (mitad lejos de cero) | línea 0,01. Con cantidad −1,000: **−0,01** |
| E4 | Dos líneas: base 100,00 al 21 % y base 50,00 al 10 % | cuotas 21,00 y 5,00 | desglose {21 %: base 100, cuota 21; 10 %: base 50, cuota 5}; total **176,00** |
| E5 | Liquidación de uva: 2 000,000 kg × 0,6500 €/kg; retención ilustrativa 2 % | bruto 1 300,00; retención 26,00 | total **1 274,00** |
| E6 | Rectificativa total de E2 | cada importe negado | total **−565,18**; la suma original + rectificativa es 0 |

Cada ejemplo debe convertirse en un caso de prueba del motor (§ MIG, unidad de motor). Los resultados se calcularon a mano y deben comprobarse al implementarlos.

### 6.4 Compatibilidad y datos históricos

- **No se recalcula ningún documento emitido.** Los importes persistidos pasan a ser la verdad histórica; el motor nuevo solo calcula documentos nuevos o borradores.
- Los documentos antiguos con 3 decimales almacenados y 2 calculados (AUDIT §6.4) se leen tal cual.
- Se registra la versión del motor en cada documento nuevo (para saber con qué regla se calculó).
- El motor de Clinora (céntimos enteros, `InvoiceService.php:1770-1862` según GAP) sirve de **referencia de casos de prueba** (REF §9), no de implementación. Se descarta como fuente única porque no resuelve precio sub-céntimo por unidad agrícola.

## 7. Documentos y ciclo de vida

### 7.1 Tipos

| Tipo | Estado de la decisión | Notas |
|---|---|---|
| Factura | Existe | Venta de producto/vino, venta de cosecha, liquidación de uva, mixta |
| Rectificativa | Existe (total) | Pasa a documento con causa estructurada; ver D2 |
| Albarán | No existe como entidad (columnas de la factura) | D3: ¿entidad propia? |
| Presupuesto | No existe | D3 |
| Otros existentes | `harvest_deliveries` (entrega a bodega con disputa) | **Se conserva y no se convierte en factura** (AUDIT §2.6) |

### 7.2 Tres ejes, tres responsabilidades

| Eje | Estados | Quién lo escribe |
|---|---|---|
| Documental | `draft`, `issued`, `discarded` | Emisión y descarte |
| Logístico (entrega) | `pending`, `in_transit`, `delivered`, `cancelled` | Entrega, vía fachada de inventario |
| Cobro | **derivado**: `unpaid`, `partial`, `paid`, `overdue`, `overpaid` | Nadie lo escribe; se calcula del libro y del vencimiento |

El estado de cobro deja de persistirse en documentos nuevos. Los documentos antiguos conservan `payment_status` como dato histórico.

### 7.3 Factura: estados documentales

```mermaid
stateDiagram-v2
  [*] --> draft
  draft --> issued: emitir (número + snapshot)
  draft --> discarded: descartar (libera reservas)
  issued --> issued: cobrar / entregar / adjuntar PDF
  discarded --> [*]
  note right of issued
    Inmutable. Se corrige con una rectificativa
    (documento nuevo), nunca editando.
  end note
```

`sent→draft` y `sent→cancelled` **no existen** en el modelo nuevo (hoy `sent→draft` está permitido por el observer, `InvoiceObserver.php:195-200`, AUDIT §5.2). Los documentos de legado siguen con sus reglas hasta su adopción. Las transiciones se validan **bajo bloqueo**, dentro de la transacción (en Clinora se validan fuera: `InvoiceService.php:658` frente a `:664`, GAP §4.1).

### 7.4 Eje logístico

```mermaid
stateDiagram-v2
  [*] --> pending
  pending --> in_transit
  pending --> delivered
  in_transit --> delivered
  pending --> cancelled
  in_transit --> cancelled
  delivered --> [*]
```

Una entrega entregada no se cancela (se mantiene la regla de `InvoiceObserver.php:70-75`); se corrige con rectificativa y, si procede, devolución.

### 7.5 Presupuesto y albarán (solo si D3 los aprueba)

```mermaid
stateDiagram-v2
  [*] --> quote_draft
  quote_draft --> quote_sent
  quote_sent --> quote_accepted
  quote_sent --> quote_rejected
  quote_sent --> quote_expired
  quote_accepted --> converted: crea albarán o factura (una sola vez)
```

El presupuesto **no tiene numeración fiscal ni mueve existencias**. La conversión es única y bajo bloqueo. El albarán es el documento que, de existir, referencia los movimientos de existencias (§11); la factura puede agrupar albaranes.

### 7.6 Matriz de operaciones por estado documental (factura)

| Operación | draft | issued | discarded |
|---|---|---|---|
| Editar cabecera y líneas | Sí | **No** | No |
| Emitir | Sí | No (idempotente si misma clave) | No |
| Descartar | Sí | **No** | — |
| Rectificar | No | Sí | No |
| Registrar cobro | No | Sí | No |
| Anular cobro | — | Sí (movimiento inverso, no borrado) | — |
| Entregar | Sí (según perfil) | Sí | No |
| Descargar PDF | borrador marcado | PDF emitido | No |
| Duplicar | Sí | Sí (genera borrador nuevo) | Sí |

### 7.7 Datos modificables y protegidos

| Tras emitir, protegidos | Modificables tras emitir |
|---|---|
| Número, serie, fechas, emisor y receptor (snapshot), líneas, cantidades, precios, impuestos, retención, totales, referencia al documento corregido, hash, PDF | Notas internas no fiscales, etiquetas, estado de entrega (con su regla), cobros (nuevos movimientos) |

Operaciones reversibles: descartar borrador; anular un cobro (con movimiento inverso). Irreversibles: emitir, entregar entregado (se corrige con rectificativa).

### 7.8 Efectos económicos y sobre existencias

| Evento | Económico | Existencias |
|---|---|---|
| Crear borrador | Importes provisionales | Reserva (como hoy) [OBS] |
| Emitir | Congela importes y número | **No mueve** (como hoy, `test_changing_draft_to_sent_keeps_stock_reserved`) [TEST]; D3 puede cambiarlo |
| Entregar | — | `reserved → sold` |
| Descartar borrador | — | Libera reserva |
| Rectificar | Documento en negativo, tope de importe | Restitución **solo** en líneas marcadas como devolución (D2); hoy solo se libera cosecha, no lote de vino (AUDIT §5.3) |
| Cobrar | Libro | Ninguno |

## 8. Numeración

### 8.1 Diseño

- **Serie** por emisor y tipo de documento: prefijo, relleno, política de reinicio por año, siguiente número.
- **El número se asigna al emitir**, dentro de la transacción de emisión, bajo `lockForUpdate` de la fila de la serie, con `UNIQUE(serie, número)`. Los borradores **no consumen número** (resuelve los huecos de `HS-`/`GP-` asignados en borrador, AUDIT §8.2).
- **El año de la numeración sale de la fecha de documento**, no de `now()` (hoy usa `now()`, AUDIT §8.2); validación de fechas no futuras y no anteriores a la última emitida en la serie, **si D7 lo aprueba**.
- **La numeración exige transacción activa** y lanza excepción si no la hay, como `generateSequentialNumber` (`InvoiceService.php:29-31`).
- **Emisor XOR**: una serie pertenece a un emisor. El emisor en liquidaciones de uva depende de D6.

### 8.2 Compatibilidad con las numeraciones existentes

| Existente | Estrategia propuesta [REC] |
|---|---|
| `FAC-AAAA-NNNN` (`InvoicingSetting`) | La serie nueva se siembra con el contador actual; mismo prefijo y formato. Nunca se reasigna un número |
| `HS-`/`GP-` (`users.*_seq`) | Series nuevas que continúan el contador; a partir de la adopción se numera al emitir. Los huecos históricos se **documentan, no se rellenan** |
| `R-AAAA-NNNN` (`COUNT+1`) | Serie de rectificativas por emisor que continúa tras el máximo existente; el `COUNT` queda retirado |
| Rectificativas de Bodega en la serie `FAC-` | Se conservan los números ya emitidos; las nuevas van a la serie de rectificativas (D7) |
| `ALB-` y `delivery_note_code` | Sin `UNIQUE` hoy (AUDIT §8.2); se decide en D3 si el albarán pasa a serie propia |

### 8.3 Orden global de bloqueos

El libro de stock ya impone `factura → cosechas por id → contenedores por id` (`ContainerStockService.php:392-401`, AUDIT §9). La serie se añade como **segundo** eslabón:

`documento → serie → cosechas (id) → contenedores (id) → lotes de producto (id)`

Regla: ninguna ruta puede bloquear una serie antes que el documento, ni un recurso de stock antes que la serie. Cualquier nueva ruta que rompa el orden es un interbloqueo potencial. Este contrato se **prueba** con dos procesos (§ MIG, concurrencia).

### 8.4 Pruebas necesarias bajo concurrencia real

Los tests secuenciales **no** son suficientes: los 24 de `InvoiceNumberingTest` son de un solo proceso (AUDIT §8.3). Se necesitan, siguiendo el patrón de `Concurrency/InventoryRaceTest` (dos procesos contra MariaDB desechable, suite aparte):

1. Dos emisiones simultáneas en la misma serie: dos números consecutivos, sin duplicado ni hueco.
2. Doble emisión del mismo documento (doble clic): un solo número; la segunda es idempotente.
3. Emisión simultánea de documentos de series distintas: sin bloqueo cruzado ni interbloqueo.
4. Emisión y entrega simultáneas del mismo documento: sin interbloqueo, orden respetado.
5. Doble rectificativa simultánea del mismo original: una sola (o ambas si D2 permite varias, con tope de importe respetado).
6. Fallo a mitad de emisión (excepción tras asignar número): el número **no** se consume (rollback) y la serie no avanza.
7. Alta por API fuera de la transacción de creación: no puede quedar un número huérfano (se elimina el patrón actual de `Api/Winery/InvoiceController::store:62-65`).

## 9. Cobros

### 9.1 Modelo

Libro append-only de movimientos de cobro (§5.2). Saldo = `total_documento + Σ rectificativas vinculadas (negativas) − Σ cobros válidos + Σ reembolsos válidos`. Estado de cobro **derivado**:

| Condición | Estado derivado |
|---|---|
| saldo = total y sin cobros | `unpaid` |
| 0 < cobrado < total | `partial` |
| saldo = 0 | `paid` |
| saldo < 0 | `overpaid` (exige decisión D12) |
| saldo > 0 y vencimiento pasado | `overdue` (se suma a unpaid/partial, no se escribe) |

### 9.2 Reglas

| Aspecto | Contrato |
|---|---|
| Pagos completos y parciales, varios cobros | Cada movimiento se conserva (frente al `amount_paid` sobrescrito de Clinora, `InvoiceService.php:690-699`) |
| Idempotencia | Clave obligatoria por movimiento; `UNIQUE(documento, clave)`. Reintento con la misma clave devuelve el mismo movimiento |
| Atomicidad | Alta del cobro bajo bloqueo del documento; recomprobar saldo bajo bloqueo |
| Anulación | Nunca borrado: movimiento inverso con referencia al original |
| Reembolso | Movimiento de tipo reembolso con tope (≤ cobrado) |
| Métodos | `cash`, `transfer`, `check`, `card`, `sepa`, `other` (ya existen en `clients.payment_method`, GAP §11) |
| Vencimientos | Fecha en el documento; condiciones de pago por cliente como valor por defecto |
| Datos persistidos | importe, fecha, método, referencia, usuario, clave, estado |
| Datos derivados | saldo, estado de cobro, mora |
| Documento sin emitir | No admite cobros (hoy `markPaid` lo permite, AUDIT §5.2) |

### 9.3 Compatibilidad histórica

- `paid` de legado → **un** movimiento sintético por el total en `payment_date`, marcado `migrated`. `partial` y `overdue` **no son migrables** (sin importe ni fecha, AUDIT §10): el documento queda con «cobro sin detalle» y no se inventa un saldo.
- `clients.balance` se deja intacto; no se usa como fuente.
- El API de Productor que filtra `status='paid'` (AUDIT §2.3) debe pasar a leer el estado derivado cuando se adopte; hasta entonces su KPI de cobrado se considera fiable solo para legado [DED].

## 10. Snapshots y documentos históricos

### 10.1 Qué se congela al emitir

Emisor (razón social, NIF, domicilio fiscal, identidad visible), receptor (nombre o razón social, NIF, dirección, forma de pago), líneas (descriptor, cantidades, precios, impuestos, descuentos), totales, número, serie, fecha, referencias a otros documentos. Un cambio posterior en cliente, producto u organización **no** altera lo emitido.

### 10.2 Estado actual frente a objetivo

| Dato | Hoy (AUDIT §4.5) | Objetivo |
|---|---|---|
| Receptor | Snapshot `billing_*` (sin NIF de forma de pago) | Snapshot completo e inmutable |
| Emisor | **Vivo**, NIF no impreso | **Snapshot con NIF** |
| Líneas | Copia de `name/sku/unit/precio/tax` | Se conserva |
| PDF | No persistido | Generado una vez, con hash |

### 10.3 Alternativas de conservación del PDF

| Alternativa | Ventaja | Inconveniente | Veredicto |
|---|---|---|---|
| A. Generar al vuelo desde datos congelados (sin guardar) | Sin almacenamiento | Una actualización de plantilla/librería cambia la presentación de un documento ya emitido | No recomendado como única opción |
| B. **Generar una vez al emitir y guardar** con SHA-256 | Reimpresión idéntica; verificable | Almacenamiento; política de retención (D8) | **Recomendada** |
| C. Guardar solo el snapshot y regenerar con plantilla versionada | Menos almacenamiento | Exige conservar todas las versiones de plantilla y de DomPDF | Complemento: guardar `generator_version` junto al fichero |
| D. Regenerar con datos vivos (Clinora, `GenerateInvoicePdf`) | — | **Defecto conocido** (GAP §4.2) | Descartada |

El PDF se genera **después del commit** (por evento), con reintento si falla; un fallo de PDF no revierte la emisión y deja el documento marcado «PDF pendiente». El borrador se descarga siempre con marca «BORRADOR»; el PDF almacenado es solo el emitido.

### 10.4 Documentos sin snapshot completo

Los documentos emitidos antes de la adopción **no tienen** snapshot de emisor y no pueden reconstruirse (los datos del emisor de aquella fecha no se conservaron). Se marcan `legacy_unfrozen`; su PDF se sirve con el renderizador actual y una indicación «emitido antes del registro de snapshot» **si D8 lo aprueba**. No se inventa ningún dato. [REC, D8]

## 11. Integración con existencias (prioritaria)

### 11.1 Frontera

El núcleo expone, y el dominio agrícola implementa, **una interfaz de inventario** (la única interfaz que se justifica en todo el diseño):

| Operación | Significado | Hoy lo hace |
|---|---|---|
| `reserve(líneas)` | Reservar al crear/editar borrador | `UnifiedStockService::reserveOrSell`, `InvoiceObserver::created` |
| `confirmDelivery(líneas)` | `reserved → sold` | `InvoiceObserver::handleDeliveryStatusChange` (cosecha) y `ProductStockService::moveForInvoice('deliver')` (lote) |
| `release(líneas)` | Liberar al descartar o cancelar | observer y `moveForInvoice('cancel')` |
| `restore(líneas)` | Restitución por devolución o rectificativa | **Hoy solo cosecha** (AUDIT §5.3, §11.5) |

Cada línea lleva una **referencia opaca** (`concept_type` + id: cosecha, lote de producto, servicio/otro). El núcleo no importa `HarvestStock`, `ContainerCurrentState` ni `ProductLot`.

### 11.2 Garantías transaccionales

1. **Misma transacción**: las llamadas a la fachada ocurren dentro de la transacción de emisión/entrega; la fachada **exige** transacción activa y **no** la abre (mismo patrón que `generateSequentialNumber`).
2. **Orden de bloqueos** según §8.3, reutilizando `ContainerStockService::withInvoiceLocked` (`:366-379`).
3. **Idempotencia por (línea, operación)**: tabla pequeña con `UNIQUE`; repetir `confirmDelivery` no mueve stock dos veces ni consume la reserva de otro documento. Cierra la hipótesis `confirmDeliveryStatus` repetible (AUDIT §9, §12.2) [HIP, sin reproducir]. La prueba existente `test_25_the_same_operation_sent_twice_moves_the_stock_once` [TEST] es la especificación.
4. **Fail-closed y rechazo**: referencia ajena → **rechazo** (no omisión), como exige `UnifiedStockService.php:23-45`. La omisión actual de `moveForInvoice` para lotes ajenos (`:43-52`) es deliberada para facturas históricas cruzadas y queda **fuera** del camino nuevo; la reparación de esas facturas es una unidad aparte.
5. **Una sola vía de movimiento**: los observers de stock se retiran del flujo de documentos nuevos (`InvoiceObserver.php:104-112` advierte del riesgo de duplicar).
6. **No se reimplementa el libro**: `ContainerStockService` (1435 líneas), `ProductStockService` y `UnifiedStockService` se reutilizan tal como están. Sus tests (`ContainerStockConcurrencyTest`, `HarvestStockFailClosedTest`, `HarvestContainerTransferSoldStockTest`, `HarvestWeightAdjustSoldStockTest`, `InvoiceStatusTransitionStockTest`, `InventoryRaceTest`) son **contratos de aceptación que no pueden empeorar**.

### 11.3 Responsabilidades del adaptador agrícola

Resolver cada referencia al modelo correcto, comprobar la pertenencia de la cosecha o el lote al propietario del documento, escoger el cubo (`available`/`reserved`/`sold`/`gifted`/`lost`), conservar la trazabilidad (`invoice_item_id` en el libro, `InvoiceStockMovement`), y traducir `StockConcurrencyException` en un error de dominio reintentable. **No** decide cuándo mover stock: lo decide el documento.

### 11.4 Incertidumbres [NV]

El momento que mueve stock (emisión, entrega o albarán) es decisión funcional D3. `harvest_deliveries` no se vincula a facturas hoy; su relación con la factura de uva es D6/D3.

## 12. Seguridad: contratos defensivos

Revisión por lectura; sin procedimientos de explotación.

| Contrato | Regla | Verificación mínima |
|---|---|---|
| Pertenencia de documentos | Toda lectura/escritura pasa por la Policy; no se confía en el menú | Test positivo y negativo por rol |
| Clientes y direcciones | `client_id` ∈ clientes del propietario; `client_address_id` ∈ direcciones **de ese cliente**; rechazo si no | Patrón ya cerrado en el Productor (`WithProducerInvoiceItems.php:~197-203`); extender a Viticultor y Bodega (AUDIT §12.2) |
| Serie | La serie pertenece al emisor y al tipo de documento; serie ajena/inactiva → rechazo | Test |
| Impuesto | `tax_id` ∈ impuestos disponibles al propietario; fuera de alcance → **rechazo**, no «línea sin IVA» (`ProducerInvoiceService.php:113`, `ProductSaleService.php:98`) | Test |
| Cosecha y lote | Pertenecen al propietario; ajena → rechazo | `ProducerInvoiceAuthorizationTest` (28) [TEST] como base |
| Acciones según estado | Ver matriz §7.6, validada en servidor y bajo bloqueo | Test por transición |
| Integridad de importes | El cliente no envía totales; el servidor recalcula | Test API y Livewire |
| Asignación masiva | Se retiran `status`, `payment_status`, `invoice_number`, `sif_*` de `$fillable` en el camino nuevo (hoy incluidos, `Invoice.php:32-92`) | Test |
| Propiedades Livewire | `#[Locked]` en identificadores y estados | Test de manipulación |
| Descarga de PDF | Policy `view` + sesión; enlace firmado de corta duración solo para correos | Test de PDF ajeno por rol |
| Datos personales | NIF, correo y teléfono hoy en claro (AUDIT §12.3); D9 decide el cifrado | — |
| Documentos históricos | Mismo control de acceso; el adaptador de solo lectura no escribe | Test |
| Operaciones administrativas | **Admin solo lectura** sobre documentos; la fusión de usuarios (`Duplicates.php:36`) se bloquea si hay documentos emitidos hasta definir política (D10) | Test |
| Auditoría | Eventos con valores anterior/posterior, actor incluido «sistema»; los fallos de auditoría **no se tragan** en operaciones fiscales | Test |

**Conservación de lo ya blindado:** el trabajo de PRODUCER-INVOICE-AUTH-01 (`bf531697`) y los demás cierres de seguridad no se rebajan; el código nuevo reutiliza sus reglas, no las reescribe. La implementación posterior debe coordinarse con las unidades de seguridad aún activas (MIG §2).

## 13. Funcionamiento sin conexión con VeriFactu

### 13.1 Qué se separa

| Capa | Diseño objetivo | Evidencia/riesgo |
|---|---|---|
| Gestión auxiliar | Cobros, justificantes, export a asesoría | Cubierto por el libro y el export |
| Emisión documental | Numeración, snapshot, PDF, rectificativa, auditoría — **sin llamar a VeriFactu** | La emisión actual ya no lo invoca (AUDIT §15.3) |
| Integridad de registros | `content_hash` por documento y eventos append-only | Capacidad local; **alcance normativo pendiente (D5)** |
| Trazabilidad | Eventos con valores y actor | ídem |
| Encadenamiento local | **No se incluye** salvo que la revisión fiscal lo requiera | D4/D5 |
| Conservación | PDF con hash; política de retención | D8 |
| Requisitos técnicos y fiscales | **Pendientes de validación independiente** | No se certifica cumplimiento |

### 13.2 Componentes relacionados con VeriFactu y su tratamiento [REC]

| Componente | Estado actual | Tratamiento propuesto |
|---|---|---|
| `VerifactuService` (875), `VerifactuCertificateService` (150), `SifRecord` | Código completo, inoperable (sin WSDL, `resources/wsdl` no existe [VER]) | Quedan **inertes y sin referencias desde el núcleo**; no se borran |
| `invoices.sif_*`, `users.sif_cert_*`, `sif_records` (RESTRICT) | Columnas e histórico | **Se conservan**; no se reutilizan en documentos nuevos |
| Dashboard y rutas (3 roles), ability `verifaktu`, API `VerifactuController` | Activos | Ocultables tras interruptor; **no se eliminan** hasta D4 |
| QR/CSV en el PDF | Solo si `is_verified_aet` | El PDF nuevo no depende de él |
| Bloqueo de edición por `sif_status==='aceptado'` (API) | Acopla escritura con VeriFactu | Sustituido por la inmutabilidad documental |
| Scheduler de certificados, `InvoiceVerifiedMail` | Activos | Se mantienen hasta D4 |
| Guarda anti-aceptación simulada (`VerifactuService.php:768-780` [VER]) | Protege de falsas aceptaciones | **Se conserva** mientras exista el código |
| Marketing y `lang/*.json` que prometen VeriFactu | ~15 vistas | Revisar tras D4 (riesgo de prometer algo no cumplido [NV]) |
| Huella SHA-256 con vectores oficiales (`VerifactuServiceTest`) | Probada contra vectores | **Reutilizable** como referencia si D5 exige encadenamiento |

### 13.3 Qué no se hace

No se eliminan campos, registros históricos ni mecanismos de integridad sin establecer su finalidad y las obligaciones aplicables. No se afirma que desacoplar cumpla la ley. **La revisión fiscal independiente (D5) es previa a retirar nada.**

## 14. Adaptaciones por rol

### 14.1 Principio

El núcleo es el mismo; el rol aporta un **perfil**: un objeto pequeño que declara (por configuración y política) qué cambia. Esto sustituye a los cinco flujos actuales, no los duplica.

### 14.2 Diferencias legítimas y cómo se resuelven

| Eje | Viticultor | Bodega | Productor | Admin | Mecanismo |
|---|---|---|---|---|---|
| Documentos | Venta de cosecha; liquidaciones recibidas (solo lectura) | Venta de producto/vino; liquidación de uva emitida | Mixta; reutiliza ambos | Solo lectura | **Configuración** del perfil |
| Líneas admitidas | Cosecha, servicio, otro | Producto/lote, servicio, otro | Cosecha + producto/lote | — | **Composición**: fuentes de línea por perfil |
| Fiscalidad | IRPF en venta de cosecha (según flujo actual) | IVA; IRPF en liquidación | Ambos | — | **Estrategia de impuestos** seleccionada por tipo de documento, validada fiscalmente (D5) |
| Series | Una por tipo | Una por tipo | Una por tipo | — | **Configuración** de series por emisor |
| Inventario | Cosecha | Lote + cosecha en liquidación | Ambos | — | **Adaptador** de inventario (misma interfaz) |
| Entregas | Cosecha vía `delivery_status` | Producto | Ambos | — | Eje logístico + adaptador |
| Permisos | `role:viticulturist,producer` | `role:winery,producer` + `winery.ability:product_sales` / `grape_purchase_invoice` | `role:producer` + `financial_stats` | Policy de solo lectura | **Política y middleware** (no se unifican) |
| Propietario vs emisor | Propio | Propio; en liquidación, emisor en nombre de un tercero (`viticulturist_id`) | Propio | — | `user_id` propietario + snapshot de emisor; **D6** |
| Configuración | `InvoicingSetting` por usuario | ídem | ídem | — | Se mantiene y alimenta las series |

### 14.3 Qué no se unifica

Los permisos y capacidades por rol, el flujo de disputa de `harvest_deliveries`, la distinción IRPF/IVA según sujeto (AUDIT §2.6) y la **autofactura de la bodega** por compra de uva. La unificación es del **mecanismo**, no del **permiso**.

## 15. Organización del código

### 15.1 Alternativas

| Criterio | A. `app/Services/Billing/` + `app/Livewire/Billing/` (convención existente) | B. Capa de dominio dedicada (`app/Domain/Billing/…`) |
|---|---|---|
| Compatibilidad | **Alta**: `app/Services/` ya agrupa por carpeta (`Reports/`, `Validators/`, `Exporters/`); `app/Livewire/Clients/*` ya es role-aware | **Baja**: `app/Domain` no existe; implica una arquitectura nueva |
| Simplicidad | Alta | Media |
| Cohesión | Media-alta (carpeta del módulo) | Alta |
| Capacidad de prueba | Alta (`tests/Unit/Billing`, `tests/Feature/Billing`) | Alta |
| Mantenimiento | Bajo coste | Coste de adopción |
| Riesgo con `CLAUDE.md` §2 | Bajo | Incumple «mantener la arquitectura existente» sin justificación fuerte |

**Recomendación [REC]: A.** B no se justifica hoy.

### 15.2 Estructura propuesta (conceptual)

```
app/Services/Billing/
  Pricing/        motor de cálculo puro y valor monetario entero
  Lifecycle/      tabla de transiciones
  Numbering/      series y asignación
  Issuance/       orquestador de emisión
  Rectification/  rectificativas
  Payments/       libro de cobros
  Snapshots/      emisor, receptor, líneas
  Documents/      PDF y almacenamiento
  Inventory/      interfaz y adaptador agrícola
  Profiles/       perfiles por rol
app/Livewire/Billing/        componentes role-aware (como Clients\*)
app/Policies/                BillingDocumentPolicy (junto a InvoicePolicy)
app/Rules/Billing/           reglas de pertenencia reutilizables (rechazo, no degradación)
app/Events/DocumentIssued.php   y su listener de PDF
app/Models/                  serie, cobro, evento, fichero
resources/views/components/agro/billing/    primitivas visuales
resources/views/livewire/billing/           vistas
tests/Unit/Billing/  tests/Feature/Billing/  tests/Concurrency/Billing/
docs/arquitectura/...        documento único de decisiones (CLAUDE.md §13)
```

Los nombres son **provisionales**. Cada archivo ≤250 líneas; si un subdirectorio tiene un solo archivo útil, se aplana. `Actions/` y `Repositories/` no se usan (`CLAUDE.md` §2).

## 16. Matriz de reutilización

Clasificación: **Conservar** (sin cambio) · **Adaptar** (cambio acotado) · **Consolidar** (varias copias → una) · **Sustituir** (reemplazo con retirada posterior) · **Solo referencia** (de Clinora: diseño y casos de prueba).

| Elemento actual | Proyecto de origen | Conservar | Adaptar | Consolidar | Sustituir | Justificación |
|---|---|---|---|---|---|---|
| `ContainerStockService`, `ProductStockService`, `UnifiedStockService` | Agro360 | ✔ | Detrás de la interfaz de inventario | | | Garantías con tests de dos procesos (AUDIT §11.4) |
| Orden de bloqueos y `StockConcurrencyException` | Agro360 | ✔ | Se añade la serie al orden | | | Contrato demostrado |
| `Concurrency/InventoryRaceTest` | Agro360 | ✔ | Patrón para numeración, cobros y rectificativas | | | Única técnica de concurrencia real del repositorio |
| Snapshot del receptor `billing_*` y `BillingSnapshotTest` | Agro360 | ✔ | Ampliar a NIF y forma de pago | | | Ventaja sobre Clinora |
| `InvoiceItem` copia de líneas | Agro360 | ✔ | Referencia opaca al dominio agrícola | | | Ya es snapshot de línea |
| `InvoiceStateCoherence` | Agro360 | | Subsumir en la tabla de transiciones | ✔ | | Reglas parciales dispersas |
| `InvoiceService` (305) | Agro360 | | | ✔ | Cálculo pasa a Pricing; numeración a Numbering | Dos responsabilidades en una clase |
| `calculateVat*`/`calculateIrpf*`, hook `InvoiceItem::saving`, cálculos en `Api/Winery/*` | Agro360 | | | ✔ | ✔ | Cinco puntos de cálculo (AUDIT §6.3) |
| `App\ValueObjects\Money` | Agro360 | | | | ✔ | Float y sin negativos; sin usos en producción |
| `InvoicingSetting` | Agro360 | ✔ | Siembra las series | | | Configuración por usuario ya existente |
| `generateSequentialNumber` | Agro360 | | Patrón «exige transacción» | | ✔ | Numera en borrador |
| `WithCorrectiveInvoice` y `WithCorrectiveModal` | Agro360 | | | ✔ | ✔ | Dos implementaciones, serie distinta |
| `WithInvoiceActions`, `WithInvoiceStatusManagement`, `WithProducerInvoiceStatuses`, `WithEmitirModal` | Agro360 | | | ✔ | ✔ | Cuatro rutas de emisión |
| `ProducerInvoiceService`, `ProductSaleService`, `GrapePurchaseService` | Agro360 | | Parte agrícola → adaptador | ✔ | | Mismo ciclo, distinta línea |
| `InvoiceObserver` (cosecha y snapshot) | Agro360 | | Snapshot a Issuance | | ✔ | Efectos ocultos; riesgo de duplicar stock |
| `InvoicePolicy` | Agro360 | | Base de `BillingDocumentPolicy` | ✔ | | Casi sin uso |
| `ownClientAddressRule` y reglas del Productor | Agro360 | ✔ | Generalizar a reglas de pertenencia | ✔ | | Cierre de PRODUCER-INVOICE-AUTH-01 |
| `WithOwnershipRules`, `WithListing`, `WithReadOnlyGuard` | Agro360 | ✔ | Reutilizar | | | Ya existen en `Concerns/` |
| `Clients\*` role-aware, `x-agro.*`, `roleRoute()` | Agro360 | ✔ | | | | Convención vigente |
| Dos `InvoicePdfController` | Agro360 | | | ✔ | | Casi idénticos |
| Plantilla `reports/invoice.blade.php` | Agro360 | | Leer del snapshot, imprimir NIF del emisor | | | Emisor vivo hoy |
| `InvoiceAuditLog` | Agro360 | | | | ✔ por eventos append-only | Solo `ProducerInvoiceService` escribe |
| `payment_status`, `payment_type`, `payment_details` | Agro360 | Legado de lectura | | | ✔ por libro | Un estado no es un libro |
| `Admin\Users\Duplicates` | Agro360 | | Bloquear con documentos emitidos | | | Reasigna sin auditoría |
| Código y tablas VeriFactu | Agro360 | ✔ inertes | | | | D4/D5 |
| Aritmética en céntimos enteros y casos `InvoiceServiceTest.php:140-249` | Clinora | | | | | **Solo referencia** |
| Serie con emisor XOR y `UNIQUE(serie, número)` | Clinora | | | | | **Solo referencia** |
| `STATUS_TRANSITIONS` | Clinora | | | | | **Solo referencia** (validar bajo bloqueo) |
| Rectificativa como documento negativo | Clinora | | | | | **Solo referencia** |
| Export a asesoría (token SHA-256, escape de fórmulas) | Clinora | | | | | **Solo referencia**; quitar el tope en memoria |
| Dos plantillas fiscal / no fiscal | Clinora | | | | | **Solo referencia** |
| URL firmada de 10 min para descarga | Clinora | | | | | **Solo referencia**; no como única autorización |
| `GenerateInvoicePdf` (regenera con datos vivos), `amount_paid` sobrescrito, `BILLING_MODE`, Stripe | Clinora | | | | | **Descartar** |

### 16.1 Duplicaciones que pueden eliminarse

Dos controladores de PDF, dos implementaciones de rectificativa, cuatro rutas de emisión, cinco puntos de cálculo, dos APIs de lectura con criterio de estado propio, tres vías de numeración de rectificativa, dos vías de movimiento de stock. Cada eliminación va **después** de la adopción del tipo correspondiente (MIG).

### 16.2 Pruebas que pasan a ser contratos

De **Agro360** (líneas base que no pueden empeorar): `ProducerInvoiceAuthorizationTest` (28), `ProducerInvoiceIntegrityTest` (10), `BillingSnapshotTest` (6), `InvoiceStatusTransitionStockTest` (9), `InvoiceStockLockTest` (4), `InventoryRaceTest` (27), `HarvestStockFailClosedTest` (15), `ContainerStockConcurrencyTest` (9), `InvoiceCalculationsTest` (13), `InvoiceServiceTest` (8), `InvoiceNumberingTest` (24, a ampliar con concurrencia). De **Clinora** (especificaciones, no copiar): `InvoiceServiceTest.php:140-249` (cálculo), `:265-301` y `:579-655` (numeración), `:696-793` (rectificativa), `PaidInvoiceCannotBePaidTwiceTest` (idempotencia de cobro), tests de recordatorio con claim (patrón de concurrencia). Cobertura detallada en GAP §15.

## 17. Decisiones pendientes

Ninguna está tomada. Las recomendaciones son argumentos, no aprobaciones. Evidencia: AUDIT/GAP/contraste de esta fase.

### D1 — Modelo de dinero

> **Estado tras U1:** aprobado «aritmética de precisión fija sin float»; la alternativa (b) queda descartada. La elección entre (a), (c) y (d) y el criterio de redondeo siguen abiertos (D5).
- **Pregunta:** ¿cómo se representa y calcula el dinero?
- **Alternativas:** (a) céntimos enteros (Clinora); (b) decimal + float (actual); (c) decimal exacto con bcmath; (d) aritmética entera sobre escalas explícitas (recomendada).
- **Ventajas (d):** exacta, sin extensión extra, compatible con las columnas `decimal(10,3)`/`(10,4)`. **Inconvenientes (d):** hay que controlar desbordamiento y cubrir el contrato con tests propios.
- **Riesgos:** (a) sin definir redondeo de línea sub-céntimo; (c) dependencia no declarada; (b) divergencias ±0,01.
- **Dependencias:** D5 (criterio de redondeo), D14.
- **Impacto histórico:** ninguno si no se recalcula lo emitido.
- **Recomendación:** (d), solo para documentos nuevos.
- **Evidencia:** `InvoiceService.php:240-264` [VER], `Money.php` [VER], `composer.json` [VER]; ejemplos §6.3 (cálculo manual).
- **Validación:** funcional (asesoría) para el criterio de redondeo.

### D2 — Política de documentos emitidos y rectificación
- **Pregunta:** ¿inmutabilidad total? ¿rectificar total, parcial, sustitutiva? ¿causa estructurada? ¿varias rectificativas por factura?
- **Alternativas:** (a) mantener «una, total»; (b) varias con tope de importe y causa estructurada; (c) sustitutiva además.
- **Ventajas (b):** cubre devoluciones parciales y ajustes de precio. **Inconvenientes:** más reglas, más pruebas; `createPartialCreditNote` de Clinora no tiene test (GAP §4.3).
- **Riesgos:** restitución de stock incorrecta si no se marca la devolución línea a línea.
- **Dependencias:** D3, D5, fachada de inventario.
- **Impacto histórico:** las rectificativas existentes (`R-`, `FAC-` de Bodega) se conservan; nuevas con serie propia.
- **Recomendación:** (b) con causa estructurada y restitución explícita por línea; (c) se pospone.
- **Validación fiscal:** sí (tipos y causas admisibles).

### D3 — Presupuestos y albaranes
- **Pregunta:** ¿entidades propias? ¿entrega parcial? ¿qué evento mueve stock?
- **Alternativas:** (a) no ahora; (b) albarán entidad, presupuesto después; (c) ambos.
- **Ventajas (b):** el albarán como hecho generador del movimiento limpia el ciclo; **inconvenientes:** cambia el flujo «albarán-primero» actual.
- **Riesgos:** alto sobre existencias si se cambia el momento del movimiento.
- **Dependencias:** D6, fachada.
- **Impacto histórico:** el borrador actual hace de albarán; migrar o convivir.
- **Recomendación:** (a) hasta cerrar emisión, rectificativa y cobros; (b) como unidad posterior. **No se decide aquí.**
- **Validación:** funcional (el propietario).

### D4 — Destino de `sif_*`, `sif_records`, certificados y UI de VeriFactu
- **Alternativas:** (a) dejar inerte; (b) ocultar UI; (c) retirar código y esquema.
- **Recomendación:** (a)+(b) y **no retirar** hasta D5. **Riesgo:** retirar sin criterio fiscal. **Impacto histórico:** registros existentes con RESTRICT deben conservarse.
- **Validación fiscal:** sí.

### D5 — Revisión fiscal independiente
- **Pregunta:** ¿qué obligaciones aplican a la modalidad sin conexión y a la facturación de uva/vino (REAGP o compensación, exenciones, contenido del documento, numeración correlativa, conservación, registro local, redondeo)?
- **Alternativas:** asesoría fiscal; abogado; ambos.
- **Recomendación:** hacerla **antes** de congelar el esquema de snapshot, integridad y retirada de `sif_*`. **Esta fase no determina ninguna obligación.**
- **Evidencia:** ninguna técnica puede sustituirla.

### D6 — Emisor y propietario en la liquidación de uva
- **Pregunta:** en `grape_purchase`, ¿quién es el emisor fiscal y quién el propietario del documento?
- **Alternativas:** (a) emisor = bodega, destinatario = viticultor (como hoy: `user_id` bodega, `viticulturist_id`); (b) separar `owner_user_id` y `issuer_party`.
- **Recomendación:** modelar emisor en el snapshot independiente del propietario, y fijar la regla con la asesoría.
- **Dependencias:** D5. **Impacto:** serie, snapshot, Policy.

### D7 — Continuidad de series y numeración
- **Alternativas:** continuar cada serie existente; abrir series nuevas; unificar.
- **Recomendación:** continuar formatos existentes, **nunca reasignar**, numerar siempre al emitir, reiniciar por año de la fecha de documento si D5 lo confirma.
- **Riesgo:** duplicidad o reutilización de números durante la convivencia.
- **Impacto histórico:** huecos documentados, no rellenados.

### D8 — Históricos sin snapshot de emisor
- **Alternativas:** (a) marcar `legacy_unfrozen` y servir PDF actual con indicación; (b) reconstruir (no es posible con los datos actuales); (c) congelar a partir de ahora y no tocar lo previo.
- **Recomendación:** (a)+(c). **No se inventan datos.**
- **Validación:** fiscal (qué debe constar al reimprimir).

### D9 — Cifrado de datos personales
- **Alternativas:** cifrado de aplicación (`EncryptedCast` como Clinora) para NIF, correo y teléfono; no cifrar.
- **Riesgos:** búsquedas y exportaciones sobre campos cifrados; migración de datos existentes.
- **Recomendación:** evaluar como unidad aparte; no condiciona el núcleo.
- **Validación:** RGPD/propietario.

### D10 — Admin
- **Alternativas:** solo lectura; lectura + corrección bajo auditoría.
- **Recomendación:** solo lectura sobre documentos y bloqueo de la fusión de usuarios con documentos emitidos hasta definir política.
- **Evidencia:** `Duplicates.php:36` [VER]; `InvoicePolicy.php:15-41`.

### D11 — Alcance de la API y compatibilidad móvil
- **Alternativas:** mantener contrato actual (alta en Bodega, lectura en Viticultor y Productor); API de solo lectura; API completa sobre los mismos casos de uso.
- **Riesgo:** **alto** si cambia el contrato público (el cliente móvil lo consume). La API de Bodega acepta hoy `invoice_number` y `status` del cliente (AUDIT §12.2).
- **Recomendación:** mantener la forma externa, reencaminar a los casos de uso y **rechazar** `invoice_number` y totales del cliente solo con una estrategia de compatibilidad acordada.
- **Validación:** funcional y de la app móvil.

### D12 — Cobros: métodos, reembolsos, anticipos, cobro contra varios documentos
- **Recomendación:** libro simple con reembolsos como movimientos; anticipos y cobros multi-documento después. **Riesgo:** `overpaid` sin política.
- **Impacto histórico:** `paid` → un movimiento sintético; `partial`/`overdue` sin migración.

### D13 — Saneamiento previo (fase 0)
- **Pregunta:** ¿se autoriza cerrar antes las brechas baratas del sistema actual (pertenencia en Viticultor y Bodega, numeración de emisión del Viticultor bajo bloqueo, API que acepta número y estado)?
- **Recomendación:** sí, como unidades independientes y **coordinadas con las unidades de seguridad activas**. Reducen el riesgo del núcleo nuevo.

### D14 (nueva) — Almacenamiento: evolucionar `invoices` o tablas paralelas

> **Estado tras U1:** la dirección «evolución incremental de las tablas existentes» está aprobada por el propietario; el esquema concreto y las migraciones siguen requiriendo autorización expresa.
- **Alternativas y comparación:** §5.1. **Recomendación:** B para facturas y rectificativas.
- **Evidencia:** referencias entrantes a `invoices`/`invoice_items` (AUDIT §4.3-§4.4); no verificadas contra producción [NV].
- **Dependencias:** D1, D3. **Impacto histórico:** aditivo, sin recalcular.

## 18. Riesgos de la arquitectura

| # | Riesgo | Nivel | Mitigación |
|---|---|---|---|
| 1 | Perder garantías de stock en la fachada | Alto | Reutilizar servicios y orden de bloqueos; tests de dos procesos como puerta de entrada |
| 2 | Interbloqueo por orden de bloqueos distinto al del libro | Alto | Orden único documento → serie → stock; prueba específica |
| 3 | Reinterpretar o recalcular importes emitidos | Alto | No recalcular; versión del motor por documento |
| 4 | Duplicar o reutilizar números en la convivencia | Alto | Series que continúan; UNIQUE; solo un escritor por tipo |
| 5 | Retirar VeriFactu sin criterio fiscal | Alto | D4/D5 previos; inerte, no eliminado |
| 6 | Copiar brechas de pertenencia al código nuevo por reutilizar traits | Medio-alto | Reglas de pertenencia centralizadas; tests por rol |
| 7 | Contrato de la API móvil | Medio-alto | D11; no cambiar la forma externa sin acuerdo |
| 8 | Dos sistemas escribiendo el mismo tipo | Medio | Interruptor por rol y tipo; un solo escritor |
| 9 | Tabla `invoices` heredando deuda | Medio | Casos de uso como única vía de escritura; `$fillable` restringido en el camino nuevo |
| 10 | Volumen de pruebas nuevas, en especial concurrencia | Medio | Priorizar el banco de concurrencia en la primera unidad |
| 11 | Documentación del propio repositorio obsoleta tratada como especificación | Medio | Contrastar con código (ya hecho para la declaración VeriFactu) |
| 12 | Servicios que crecen y rompen ≤250 líneas | Bajo-medio | Fusionar o dividir por responsabilidad real |

## 19. Verificación y limitaciones

- **Releído en esta fase [VER]:** `app/ValueObjects/Money.php` (float, rechaza negativos, solo usado en su test), `InvoiceService.php:20-45` y `:236-266`, `ContainerStockService.php:360-417`, `composer.json` (sin `ext-bcmath`), estructura de `app/` y de `app/Services`, `app/Livewire/Clients`, `Concerns`, componentes `x-agro.*`, y `app/Services/Billing/InvoiceNumbering.php:421` en Clinora.
- **Heredado de AUDIT y GAP:** el resto; sus etiquetas se mantienen.
- **No verificable:** distribución real de datos, FK de producción, `ext-bcmath` en producción, volumen por rol, comportamiento real de carreras (todas son deducciones).
- **Los ejemplos numéricos de §6.3 se calcularon a mano**; deben comprobarse con el motor al implementarlo.
- **No hubo revisión independiente automatizada:** el mecanismo disponible (revisión nativa por candidato de código con diff) no aplica a documentos sin diff; se recomienda un segundo lector, preferentemente fiscal para §6, §9, §10 y §13.
- **Alcance respetado:** sin cambios en código, tests, migraciones ni configuración; sin consultas a base de datos; sin commits ni push; sin tocar el worktree de Admin.

## 20. Qué debo aprender de este diseño

1. **Separar contratos no es crear servicios.** Diez piezas con una responsabilidad cada una y pruebas propias; si una queda anémica, se fusiona.
2. **Una interfaz solo donde hay una frontera real.** El inventario justifica una interfaz porque hay dos implementaciones de stock y un dominio distinto; el resto son clases concretas.
3. **El orden de bloqueos es parte de la arquitectura.** Añadir una serie a la transacción sin fijar su posición respecto a documento y stock crea un interbloqueo latente.
4. **El dinero no es un `float` ni necesariamente céntimos.** Con kilos y precios a 4 decimales, hay que decidir **dónde** se redondea y con qué regla; el redondeo es una decisión de negocio y fiscal.
5. **Lo emitido no se edita ni se recalcula.** Se corrige con un documento nuevo; lo derivado (saldo, mora) se calcula, no se guarda.
6. **Desacoplar no es cumplir.** Que la emisión no dependa de VeriFactu es una decisión técnica; qué debe conservarse y registrar es una decisión fiscal que hay que tomar con un especialista.
7. **Reimplementar el código no obliga a reimplementar la tabla.** Los ids de `invoices` ya sostienen el libro de existencias; cambiarlos es el mayor riesgo oculto de una migración «limpia».

## Nota de estado tras AGRO-BILLING-U4 (2026-12-18)

Consumidores ya conectados al adaptador común (con interruptor, apagado por defecto): factura estándar del Viticultor, venta de producto web, Productor (cálculo) y API móvil de venta de vino (documentos planos). Pendientes de migrar: compra de uva y venta de cosecha (D5/D6). Ver la matriz en `agro-billing-u4-report-01.md` §4.

## Nota de estado tras AGRO-BILLING-U5-B (2026-12-19)

La numeración documental tiene ahora un núcleo común: la tabla aditiva `document_series` (una fila por emisor, serie y año) y el servicio `DocumentNumberAllocator`, que asigna el siguiente número bajo bloqueo de esa única fila, al final del orden de bloqueos, y dentro de la transacción del consumidor. Solo la serie `R-` del Viticultor lo usa; `FAC-`, `HS-` y `GP-` siguen con sus contadores. `InvoiceEmissionGuard` bloquea y relee el estado persistido del documento antes de emitirlo o rectificarlo. Detalle en `agro-billing-u5b-report-01.md`.

## Actualización tras U5-C (2026-12-19)

El Productor se incorpora a la guardia común de emisión. Contrato de bloqueos observado: factura → `invoicing_settings` → (observer) cosechas → contenedores en la emisión; factura → cosechas → contenedores → serie en la rectificativa del viticultor. Pendientes: emisión común única, fin de los contadores antiguos, protección de persistencia del número definitivo y entrega repetida del Productor (unidad aparte).

## Actualización tras U6 (2026-12-19): servicio común de emisión

`App\Services\Billing\InvoiceEmissionService::emit(facturaId, emisorId, fecha, ?tipo): Invoice`.

| Aspecto | Contrato |
|---|---|
| Entradas | Identificador, propietario emisor, fecha ya validada por el consumidor, tipo opcional. |
| Resultado | La factura bloqueada, ya emitida (`sent`, número y fecha). |
| Errores | `RuntimeException` de la guardia (no es borrador, propietario o tipo ajenos). Los errores de base de datos se propagan. |
| Transacción | La abre el servicio; guardia, contador, guardado y observer quedan dentro. Sin reintentos. Admite una transacción exterior. |
| Numeración | Contador del emisor (`invoicing_settings`, `FAC-`), la política vigente de la emisión. No usa `DocumentNumberAllocator`. |
| No hace | Calcular importes, mover existencias, cobrar, entregar, autorizar por rol, generar PDF o congelar más datos que los del observer. |

La autorización de pantalla (Policy y alcance) sigue en el consumidor; la guardia impone además la propiedad.
Punto previsto para el congelado documental: dentro de la transacción, después de la guardia y junto al guardado.
El estado logístico tiene guardia propia (`InvoiceDeliveryGuard`), separada de la de emisión.

## Decisiones de coordinación con ADMIN (2026-12-19, propietario)

- La política de eliminación, desactivación, conservación y anonimización de cuentas es de ADMIN (`ADMIN-EVOLUTION-05-B`). BILLING no la duplica.
- Toda tabla o servicio de facturación nuevo debe prever la conservación de documentos, relaciones, series, contadores e identidad histórica.
- Una clave foránea a `users` no basta como garantía de conservación.
- Los snapshots deben separar la cuenta de acceso de la identidad económica que figura en los documentos históricos.
- Los mensajes de validación nuevos siguen la estructura de traducciones de ADMIN (`resources/lang/`), sin duplicar claves.
- Se avisa antes de modificar o recompilar `public/build`.
- Al integrar los cinco JSON de traducciones se conservan las claves de ambas ramas y se comprueban duplicados, traducciones incompatibles y validez.

## Actualización tras U6-B (2026-12-19): garantías entre consumidores

- Los efectos sobre existencias los determina el documento, no la pantalla: la entrega y la liberación de lotes pasan por `Billing\InvoiceDeliveryService`.
- Estados separados: el documental decide la emisión (`InvoiceEmissionGuard`), el logístico la transición (`InvoiceDeliveryGuard`), el de cobro solo se escribe si la pantalla lo cambió, y la rectificación impide mover la entrega del original (salvo en la pantalla de venta de cosecha, pendiente).
- Contrato documental: no se emite con la entrega cancelada ni una liquidación de uva con numeración `FAC-`.
- Detalle, fronteras transaccionales y contrato de U7 en `agro-billing-u6b-report-01.md`.
