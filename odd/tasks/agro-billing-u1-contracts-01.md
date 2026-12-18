# AGRO-BILLING-U1 — Inventario de contratos de facturación

Rama `staging`, HEAD `bf531697`, 2026-12-18. Documento hermano de `agro-billing-u1-report-01.md` (informe de la intervención). Referencias: **AUDIT** `agro-billing-audit-01.md`, **GAP** `agro-billing-gap-analysis-01.md`, **ARQ** `agro-billing-architecture-01.md`, **COMP** `agro-billing-components-01.md`, **PLAN** `agro-billing-migration-plan-01.md`.

## 0. Cómo leer este inventario

Cada contrato lleva una de estas marcas. Son la distinción que pide el encargo entre *lo que el sistema hace hoy* y *lo que la arquitectura futura exigiría*:

| Marca | Significado |
|---|---|
| **[VIGENTE]** | Comportamiento actual, **legítimo**, que la migración debe preservar. Lleva su prueba (nueva de U1 o preexistente) |
| **[VIGENTE-LIMITE]** | Comportamiento actual que se observa pero **no se fija como contrato**: es una limitación o un posible defecto. No tiene prueba que lo congele; se documenta aquí |
| **[PROPUESTO]** | Requisito de la arquitectura objetivo (ARQ). No existe hoy. **No es una regla funcional aprobada**; depende de las decisiones D1–D14 |
| **[ABIERTO]** | Requiere validación fiscal, confirmación funcional, auditoría del cliente móvil o investigación de datos históricos antes de poder fijarse |

Evidencia: **[EJEC]** ejecutado en esta intervención (con el resultado del informe), **[LEC]** leído en código, **[DED]** deducido, **[NV]** no verificable.

Principio aplicado: **no se ha fijado como contrato ningún comportamiento incorrecto**. Lo que es dudoso aparece como VIGENTE-LIMITE y sin test que lo bloquee, para que corregirlo en el futuro no obligue a reescribir pruebas.

## 1. Cálculos económicos

| # | Contrato | Marca | Evidencia / prueba |
|---|---|---|---|
| C1 | La línea se calcula en el servidor (`InvoiceService::calculateVatLine` / `calculateIrpfLine`); es la fuente de las columnas de línea | VIGENTE | [LEC] `InvoiceService.php:87,240` |
| C2 | Cadena de la línea con IVA: `subtotal = round(cant×precio, 2)` → `descuento = round(subtotal×%dto/100, 2)` → `base = round(subtotal−descuento, 2)` → `cuota = round(base×tipo/100, 2)` → `total = round(base+cuota, 2)` | VIGENTE | [EJEC] `InvoiceEconomicContractTest` (14) |
| C3 | Cadena de la línea con retención (IRPF): `subtotal = round(cant×precio, 2)`, `retención = round(subtotal×tipo/100, 2)`, `total = round(subtotal−retención, 2)` | VIGENTE | [EJEC] ídem |
| C4 | Precisión de entrada agrícola: cantidades en milésimas (kg/l) y precios con cuatro decimales se admiten y el redondeo ocurre **por línea** | VIGENTE | [EJEC] ejemplos E1, E2, 18 500 kg, 12 400,500 kg |
| C5 | La cabecera es la **suma de las líneas ya redondeadas**, no el redondeo de la suma de valores brutos | VIGENTE | [EJEC] tres líneas de 0,333 → 0,99 / 0,21 / 1,20 y 50 conjuntos pseudoaleatorios deterministas |
| C6 | Cada importe se expresa en céntimos enteros; `total = base + cuota` en cada línea y en la cabecera | VIGENTE | [EJEC] |
| C7 | Medio céntimo se redondea **alejándose de cero** en ambos signos (+0,005→+0,01; −0,005→−0,01) | VIGENTE | [EJEC] |
| C8 | Una línea negativa es la imagen exacta de la positiva importe a importe | VIGENTE | [EJEC] ejemplo con descuento y 21 % → −13,72 |
| C9 | Cantidad o precio cero producen importes cero | VIGENTE | [EJEC] |
| C10 | Sin impuesto, el tipo es 0 | VIGENTE | preexistente `InvoiceServiceTest` |
| C11 | Las columnas son `decimal(12,3)` pero los valores calculados llevan 2 decimales; el cálculo usa `float` de PHP | VIGENTE-LIMITE | [LEC] AUDIT §6.1. La representación `float` no se congela: el motor propuesto la sustituye |
| C12 | Hay **cinco** puntos que calculan importes (servicio, hooks de componentes, API, rectificativa, etc.); su coherencia solo está probada por pruebas de cada flujo | VIGENTE-LIMITE | AUDIT §6.3. La unificación es U2 |
| C13 | Aritmética de enteros con escalas explícitas, detección de desbordamiento, retención como campo propio, rectificativa que niega importes persistidos | PROPUESTO | ARQ §6; depende de D1 y D5 |
| C14 | Criterio de redondeo definitivo (por línea o por total, medio hacia dónde) | ABIERTO | Validación fiscal (D5) |

Los valores esperados de las pruebas se calcularon **de forma independiente con aritmética decimal exacta** (no con el propio PHP) antes de escribirlas, y coinciden con los ejemplos E1 (44,77) y E2 (565,18) de ARQ §6.3. Tres de los seis ejemplos de ARQ quedan así comprobados contra el código actual; E4–E6 corresponden al motor futuro.

## 2. Numeración y series

| # | Contrato | Marca | Evidencia / prueba |
|---|---|---|---|
| N1 | Dos procesos reales que toman número del contador de `invoicing_settings` obtienen códigos **distintos y consecutivos**; el contador avanza exactamente en 2 | VIGENTE | [EJEC] `NumberingRaceTest` |
| N2 | Dos procesos reales que toman número de la secuencia por usuario (`users.harvest_sale_seq`) obtienen números distintos y consecutivos | VIGENTE | [EJEC] ídem |
| N3 | La base de datos rechaza el mismo `invoice_number` para el mismo usuario (`UNIQUE(user_id, invoice_number)`), aunque dos procesos lo inserten a la vez | VIGENTE | [EJEC] ídem. `2026_03_09_000001_fix_invoice_number_unique_per_user` |
| N4 | Los borradores tienen `invoice_number` nulo y los nulos no colisionan | VIGENTE | [LEC] migración citada |
| N5 | El número tiene la forma `FAC-AAAA-NNNN`; el albarán `ALB-…`; las rectificativas `R-AAAA-NNNN`, con contador propio que no consume el de facturas | VIGENTE | [EJEC] `IssuanceRectificationPaymentContractTest`; preexistente `InvoiceNumberingTest` (24) |
| N6 | Emitir dos veces la misma factura consume **un solo** número | VIGENTE | [EJEC] |
| N7 | Una emisión rechazada (fecha ausente) no consume número ni cambia el borrador | VIGENTE | [EJEC] |
| N8 | La previsualización del código no incrementa el contador; el reinicio anual es opcional | VIGENTE | preexistente `InvoiceNumberingTest` |
| N9 | Rectificativas de **facturas distintas** del mismo usuario lanzadas a la vez: ningún número duplicado y ningún documento a medias (el invariante que se fija). **No** se fija que ambas prosperen | VIGENTE | [EJEC] `NumberingRaceTest`. Resultado observado: **1 de 2** creada; la otra fue rechazada (ver N11) |
| N10 | Dos rectificativas simultáneas de la **misma** factura crean exactamente una | VIGENTE | [EJEC] ídem |
| N11 | El número de rectificativa se calcula contando las del año con `lockForUpdate` sobre filas existentes. Dos rectificativas simultáneas de facturas distintas del mismo usuario: **una se pierde** y el usuario ve «las existencias cambiaban a la vez» (un interbloqueo traducido a la excepción de stock, aunque la factura no tiene líneas con existencias). No hay corrupción y reintentar funciona | VIGENTE-LIMITE | [EJEC] `NumberingRaceTest` (mensaje registrado por el worker); causa del interbloqueo [DED] (bloqueos de rango del conteo). `WithCorrectiveInvoice.php:~200` |
| N12 | Número asignado al emitir con serie configurable, `UNIQUE(serie, número)`, transacción obligatoria, año de la fecha del documento | PROPUESTO | ARQ §8; D7 |
| N13 | Continuidad de numeraciones existentes, reinicios, huecos admisibles, correlación legal | ABIERTO | Validación fiscal (D5, D7) |

## 3. Emisión y estados

| # | Contrato | Marca | Evidencia / prueba |
|---|---|---|---|
| E1 | Solo un borrador puede emitirse; emitir fija estado `sent`, número y fecha elegida, y conserva los importes | VIGENTE | [EJEC] |
| E2 | La fecha de emisión es obligatoria (validación del servidor) | VIGENTE | [EJEC] |
| E3 | Un usuario no puede emitir la factura de otro | VIGENTE | [EJEC] viticultor; el resto de roles, preexistente `ProducerInvoiceAuthorizationTest` |
| E4 | Emitir no cambia el eje logístico (`delivery_status`) | VIGENTE | [EJEC] |
| E5 | `draft→sent` no mueve el stock, que sigue reservado | VIGENTE | preexistente `InvoiceStatusTransitionStockTest` |
| E6 | Una factura emitida no puede cancelarse (exige rectificativa); un borrador sí | VIGENTE | preexistente `InvoiceNumberingTest` |
| E7 | Una entrega ya hecha no puede pasar a cancelada | VIGENTE | preexistente |
| E8 | `sent→draft` está permitido por el observer y el número no se limpia | VIGENTE-LIMITE | AUDIT §5.2. Un documento emitido que vuelve a borrador es contrario al diseño; no se congela |
| E9 | Documentos emitidos inmutables; estados `draft/issued/discarded` y pago derivado | PROPUESTO | ARQ §7; D2 |
| E10 | Albarán y presupuesto como documentos propios | ABIERTO | D3, confirmación funcional |

## 4. Rectificativas

| # | Contrato | Marca | Evidencia / prueba |
|---|---|---|---|
| R1 | Solo se rectifica una factura emitida; no un borrador ni una rectificativa | VIGENTE | [EJEC] |
| R2 | La rectificativa nace emitida, con importes negados, impagada, entrega cancelada y vínculo `corrected_invoice_id` al original | VIGENTE | [EJEC] |
| R3 | El original no cambia (estado, número, importes, cobro) | VIGENTE | [EJEC] |
| R4 | Las líneas de la rectificativa niegan cantidad y importes y conservan el precio unitario | VIGENTE | [EJEC] |
| R5 | Una factura se rectifica una sola vez, también con envío repetido y con dos procesos | VIGENTE | [EJEC] |
| R6 | La rectificativa no consume el contador de facturas | VIGENTE | [EJEC] |
| R7 | Un usuario no puede rectificar la factura de otro | VIGENTE | [EJEC] viticultor |
| R8 | Siempre total, sin causa estructurada, no restituye lotes de vino, la comprobación de unicidad en Bodega queda fuera de la transacción | VIGENTE-LIMITE | AUDIT §5.3. No se fija |
| R9 | Rectificativa parcial/sustitutiva, causa, restitución de lotes, compensación de cobros | PROPUESTO / ABIERTO | ARQ §7; D2; validación fiscal |

## 5. Cobros

| # | Contrato | Marca | Evidencia / prueba |
|---|---|---|---|
| P1 | Marcar como pagada una factura emitida deja `payment_status='paid'` y registra `payment_date` | VIGENTE | [EJEC] |
| P2 | Una factura cancelada no puede marcarse como pagada | VIGENTE | [EJEC] |
| P3 | Un usuario no puede cobrar la factura de otro | VIGENTE | [EJEC] viticultor |
| P4 | `payment_status` es un campo libre y un borrador puede marcarse pagado; `amount_paid` se sobrescribe; no hay historial de cobros | VIGENTE-LIMITE | AUDIT §10. No se fija |
| P5 | Libro de cobros inmutable con clave de idempotencia, saldo y mora derivados | PROPUESTO | ARQ §9; D12 |

## 6. Autorización y aislamiento

| # | Contrato | Marca | Evidencia / prueba |
|---|---|---|---|
| A1 | El Productor aísla facturas, lotes y direcciones ajenos | VIGENTE | preexistente `ProducerInvoiceAuthorizationTest` (28) y `ProducerInvoiceIntegrityTest` (10), commit `bf531697` |
| A2 | El listado y las acciones del Viticultor solo alcanzan facturas propias | VIGENTE | preexistente `InvoiceOwnershipTest`; [EJEC] pruebas nuevas |
| A3 | Bodega valida la pertenencia de cosecha y lote | VIGENTE | preexistente `OwnershipValidationTest` |
| A4 | Cliente y dirección ajenos en el Viticultor; factura rápida de Bodega; API de Bodega con `invoice_number`/`status`; `Admin\Duplicates` | VIGENTE-LIMITE | AUDIT §12.2, PLAN S1–S6. Son hipótesis por lectura sin test que las ejecute; el banco de U1 **no las congela** |
| A5 | `InvoicePolicy` única con alcance por rol | PROPUESTO | ARQ §12; U3 |

## 7. Integridad documental y snapshots

| # | Contrato | Marca | Evidencia / prueba |
|---|---|---|---|
| S1 | Al emitir se copia un snapshot de facturación del receptor | VIGENTE | preexistente `BillingSnapshotTest` (6) |
| S2 | El PDF se genera con datos vivos en cada petición | VIGENTE-LIMITE | AUDIT §13. No se fija |
| S3 | Snapshot del emisor (con NIF) y del receptor, PDF generado una vez y guardado con hash | PROPUESTO | ARQ §10; D8 |
| S4 | Qué hacer con documentos históricos sin snapshot completo | ABIERTO | Investigación de datos históricos; nada se inventa |

## 8. Integridad de existencias, transacciones e idempotencia

| # | Contrato | Marca | Evidencia / prueba |
|---|---|---|---|
| X1 | Orden de bloqueo: factura → cosechas por id → depósitos por id | VIGENTE | [LEC] `ContainerStockService.php:366-401`; suite `InventoryRaceTest` |
| X2 | `draft` reserva, entrega vende, cancelar o borrar libera, sin duplicar movimientos | VIGENTE | preexistente `InvoiceStatusTransitionStockTest`, `InvoiceItemStockManagementTest`, `HarvestSaleDeliveryStockTest` |
| X3 | 27 escenarios de dos procesos reales sobre el libro de existencias | VIGENTE | [EJEC] suite de concurrencia, resultado en el informe |
| X4 | La numeración exige una transacción activa (`generateSequentialNumber` lanza si no la hay) | VIGENTE | [LEC] `InvoiceService.php:29` |
| X5 | Entrega repetida, `pendingDeliveryStatus` manipulable, lote ajeno en `moveForInvoice` | VIGENTE-LIMITE | AUDIT §16 huecos 8–9. No se congelan |
| X6 | Interfaz única de inventario con referencias opacas, tabla de idempotencia y orden de bloqueo ampliado (documento → serie → cosechas → depósitos → lotes) | PROPUESTO | ARQ §11; U6 |

## 9. Lo que U1 deliberadamente **no** cubre

- Las brechas de seguridad de §6 (A4) y las limitaciones VIGENTE-LIMITE: documentadas, sin test que las fije. Un test que pasara hoy "porque falta una validación" sería un contrato falso.
- El PDF, la API de Productor y las rutas históricas: sin cobertura nueva; se citan como huecos en el informe.
- La API móvil y el cliente móvil: no leídos.

## 10. Pruebas preexistentes que fallan en `HEAD` (línea base, no introducidas por U1)

Reproducidas **dos veces** de forma idéntica sobre la base desechable. U1 solo añade archivos de test nuevos, de modo que estos fallos son anteriores. No se han modificado ni investigado más allá de clasificarlos.

| Prueba | Resultado | Lectura |
|---|---|---|
| `MixedInvoiceEditTest::test_update_mixed_invoice_reverses_and_rereserves_both_stock_types` | 300 en vez de 400 | Ya registrado en la memoria del proyecto. Afecta a la edición de facturas mixtas del Productor y a existencias: **vigilar antes de U6/U7** |
| `GrapePurchaseInvoiceApiTest::test_store_computes_totals_from_items` | 671,5 en vez de 1028,5 | La prueba espera **IVA sumado** (850 + 178,5) y el código **deduce** (850 − 178,5): es el modelo de retención de `calculateIrpfLine`. La prueba o el código reflejan una regla distinta; es exactamente la cuestión de D6 (liquidación de uva) y requiere confirmación funcional |
| `GrapePurchaseInvoiceApiTest::test_destroy_paid_invoice_returns_422` | 200 en vez de 422 | La API de Bodega permite borrar una factura de compra marcada pagada. Posible guarda ausente; no se fija |
| `VerifactuServiceTest::test_generate_xml_produces_huella_matching_documented_formula` | huella distinta | La huella generada no coincide con la fórmula documentada de la prueba. **Relevante para D4/D5**: no se concluye si falla la prueba o el código |
| `VerifactuServiceTest::test_chaining_changes_resulting_huella` | huella distinta | Ídem |
| `VerifactuServiceTest::test_grape_purchase_falls_back_to_viticulturist_nif` | `Undefined array key "xml"` | La estructura devuelta por el servicio no es la que espera la prueba |

Estos seis resultados no se cuentan como cobertura fiable de sus áreas hasta que se aclare si el código o la prueba están desfasados.
