# AGRO-BILLING-HISTORICAL-COMPATIBILITY-01 — Documentos históricos, convenciones de `subtotal` y comprobaciones previas

Rama `staging`, HEAD `41dcce82`. Fecha 2026-12-18. **Investigación y diseño. No se consultó ninguna base de datos, no se ejecutó ningún script sobre datos y no se modificó código.** Todo lo que sigue sale de leer modelos, migraciones y servicios.

Etiquetas: **[LEC]** leído · **[DED]** deducido · **[NV]** no verificable sin datos · **[REC]** recomendación · **[ABIERTO]** decisión del propietario. **Posible** significa que el código lo permite; **demostrado** significa que se observó en datos reales. **Nada de lo que sigue está demostrado**: no hay acceso a datos.

## 1. Resumen

1. **Dirección aprobada: preservar los documentos históricos.** Ningún importe antiguo se recalcula de forma automática.
2. **El motor solo debe actuar cuando cambia una entrada económica de un borrador.** Emitir, cobrar, entregar, cancelar, descargar el PDF, enviar un correo, borrar un borrador o rectificar **no necesitan** calcular importes (§3).
3. **Estrategia recomendada: A + B + C, con D para lo emitido y E solo como marca aditiva, nunca como recálculo masivo** (§7).
4. **Defecto concreto de U4 que esta estrategia resuelve:** con el motor encendido, una petición que no cambia ningún importe pero pasa por `recalculateTotals` fracasa si el documento antiguo tiene tercer decimal o líneas con céntimos discordantes. Un 422 genérico no es una estrategia de compatibilidad.
5. **Convenciones de `subtotal`:** hay tres y el PDF asume «bruto». Se propone un contrato semántico con conceptos explícitos que se **lee** con un adaptador; las columnas no se tocan ahora (§8).
6. **Antes de activar hay una lista de comprobaciones agregadas sobre datos reales** (§9). No se ejecuta ninguna.

## 2. Estado actual de los documentos [LEC]

Esquema (`database/migrations/2025_12_19_232345_create_invoices_table.php:48-53`, `…232353_create_invoice_items_table.php:29-42`):

| Tabla | Columna | Tipo |
|---|---|---|
| `invoices` | `subtotal`, `discount_amount`, `tax_base`, `tax_amount`, `total_amount` | `decimal(12,3)` |
| `invoices` | `tax_rate` | `decimal(5,2)` |
| `invoice_items` | `quantity` | `decimal(10,3)` |
| `invoice_items` | `unit_price` | `decimal(10,4)` |
| `invoice_items` | `discount_amount`, `tax_base`, `tax_amount`, `subtotal`, `total` | `decimal(10,3)` |
| `invoice_items` | `discount_percentage`, `tax_rate` | `decimal(5,2)` |

- No hay columnas de retención: el IRPF se guarda reutilizando `tax_rate` y `tax_amount` en `grape_purchase` y `harvest_sale` (el signo del significado cambia con `invoice_type`).
- Casts `decimal:3` en `Invoice.php:101-106` y `InvoiceItem.php:51-53`.
- **Snapshots:** la línea guarda `tax_id`, `tax_name`, `tax_rate`, `discount_percentage` y `unit_price`; la cabecera guarda la dirección de facturación. **No existe snapshot de importes, de la convención ni de la versión de cálculo.** `invoice_audit_logs.changes` guarda diffs parciales (solo `total_amount`).
- Estados: `status` ∈ `draft, sent, paid, cancelled` (`StoreWineSaleInvoiceRequest.php:16`); `payment_status` ∈ `unpaid, partial, paid, overdue`; `delivery_status` (`delivered`, `cancelled`, otros); `sif_status` (`aceptado`).
- `verifactu_records` fue eliminada (`2026_07_24_000001_drop_verifactu_records_table`). Las columnas `sif_*` siguen en `invoices`.

## 3. Operaciones legítimas por categoría

Regla de edición actual: web, `isLocked` = estado distinto de `draft`, o entrega `delivered`/`cancelled` (`Viticulturist/Invoices/Edit.php:81-90`). API móvil: solo `draft` y `sif_status` distinto de `aceptado` (`InvoiceController.php:99-103`). Borrado: solo borradores. Política: `InvoicePolicy::update` por propietario o admin.

| Categoría | Cómo se reconoce | Operaciones aún posibles | ¿Necesitan cálculo económico? |
|---|---|---|---|
| Borrador | `status = draft` | editar líneas, tipo, cliente, fecha, estado de pago; emitir; borrar | **Sí**, solo si cambia cantidad, precio, descuento, tipo o línea |
| Emitida (`sent`) | `status = sent` | cobrar (`payment_status`), entregar, cancelar, rectificar, PDF, correo | **No** |
| Pagada | `payment_status = paid` | PDF, rectificar | **No** |
| Cancelada | `status = cancelled` | consultar, PDF | **No** |
| Entregada | `delivery_status = delivered` | consultar, rectificar | **No** |
| Rectificada / rectificativa | `corrected_invoice_id` | consultar, PDF | **No**; la rectificativa nueva copia con signo negado (`WithCorrectiveInvoice.php:115-155`) |
| Aceptada por la AEAT | `sif_status = aceptado` | consultar; el servidor impide editarla | **No** |
| Albarán | `delivery_note_code` | consultar; el valorado lee `quantity×unit_price` | **No** |
| Vinculada con existencias | tiene `invoice_stock_movements` | las del libro; no recalcula importes | **No** |

Conclusión [DED]: **el cálculo económico solo es necesario al crear un documento o al editar una entrada económica de un borrador.** Cualquier otra operación debería poder realizarse sin invocar el motor.

## 4. Escenarios técnicamente posibles

Ninguno está demostrado; cada uno se confirma con las comprobaciones del §9.

| # | Escenario | Evidencia de que es posible | Efecto con el motor encendido |
|---|---|---|---|
| H1 | Importes con 3 decimales | columnas `decimal(12,3)`; `Api\Winery\InvoiceController` redondeaba a 3 (`:73`); `ProductSaleService` redondea a 3 | edición con recálculo → 422 `PRECISION_EXCEEDED` |
| H2 | Líneas con redondeos antiguos (float, 2 o 3 decimales) | mezcla de redondeo en `InvoiceService`, `InvoiceItem` y `ProductSaleService` | `assertMatchesStoredLines` rechaza si el total de línea difiere de la cuenta entera |
| H3 | Cabecera discordante con la suma de líneas | la cabecera se escribía con `round(sum())` en flotantes | el motor recalcula la cabecera y la cambia |
| H4 | Importes fuera de los límites | `decimal(10,3)` admite 9.999.999,999 por línea, `decimal(12,3)` hasta 999.999.999,999 | coherente con 9.999.999,99 por línea; la cabecera admite más que el límite de documento de 99.999.999,99 |
| H5 | Líneas negativas | las rectificativas niegan las líneas copiadas (`WithCorrectiveInvoice`); el contrato ordinario las rechaza | rectificativas no pasan por el motor ordinario |
| H6 | Datos tributarios incompletos | `tax_id` nulo en líneas antiguas es posible (la línea guarda `tax_rate` y `tax_name`) | `tax_id` nulo = «sin cuota»; un id inexistente se rechaza |
| H7 | Significados distintos de `subtotal` | tres convenciones (§6) | un mismo recálculo daría otra base si se aplicara la convención equivocada |
| H8 | Ausencia de snapshots de importes | no existen | no se puede demostrar desde el documento qué convención usó |
| H9 | `tax_amount` con significado doble | IVA en `wine_sale`/`producer_sale`, IRPF en uva/cosecha | cada lector depende de `invoice_type` |
| H10 | `wine_sale_seq` huérfana, número consumido por borradores de API | `rg wine_sale_seq app` sin resultados | afecta a numeración, no a importes |

## 5. Causa de fricción con el motor: el recálculo incondicional

`InvoiceController::update` llama a `recalculateTotals` siempre que se guarda un borrador (`InvoiceController.php:117-125`). Con el motor encendido, `WineSaleApiTotals::forInvoice` recomputa desde las líneas o desde `subtotal` y `tax_rate` almacenados y **rechaza** si no son representables. Un cambio de estado de pago, de cliente o de fecha sobre un borrador antiguo puede devolver 422 sin tocar un solo importe [LEC/DED]. Esto es lo que la revisión independiente de U4 llamó «requisito de activación».

## 6. Convenciones de `subtotal` y consumidores

| Flujo | Cabecera `subtotal` | Línea `subtotal` | `tax_base` |
|---|---|---|---|
| Productor (`ProducerInvoiceService.php:46-51, 87-92, 129-131`) | bruto | bruto | neto aparte |
| Factura estándar (`Create.php:188-193, 229`; `Edit.php:316, 327`) | neto (`tax_base`) | neto | igual al subtotal |
| Venta de producto (`ProductSaleService.php:47-51, 89-93, 126-128`) | bruto | bruto | neto |
| API vino sin líneas (`InvoiceController.php:174-187`) | suma de líneas, o `subtotal` del cliente | — | **no se actualiza** |
| Uva / cosecha (`InvoiceService.php:56-77`) | suma de líneas; total = subtotal − IRPF | — | = subtotal |
| `InvoiceItem::booted` (`:145-168`) | — | bruto − descuento (neto) | = subtotal |

Lectores principales [LEC, informe de consumidores]:

| Consumidor | Columna | Significado asumido | Riesgo si cambia |
|---|---|---|---|
| PDF `reports/invoice.blade.php:500-520` | `subtotal`, `discount_amount`, `tax_base` | subtotal = **bruto**, descuento aparte, base = neto | **alto**: con base neta el PDF mostraría Subtotal = Base y un descuento sin restar |
| PDF `:487-495`, `:340-341, 437-439` | `tax_base`, `tax_amount`, `total_amount` | liquidaciones IRPF | alto |
| Correo y notificaciones (`emails/invoice.blade.php:57-68`, `GrapePurchaseInvoiceIssuedNotification`) | `subtotal`, `tax_amount` | «Base imponible» = `subtotal` | medio |
| Exportación `ProductSaleInvoiceExport.php:74-76` | `tax_base`, `tax_amount`, `total_amount` | base neta | medio |
| API `InvoiceResource`, `InvoiceItemResource` | `subtotal`, `tax_amount`, `total_amount` | se devuelve tal cual | **alto** (cliente móvil) |
| Rectificativas (`WithCorrectiveInvoice`, `WithCorrectiveModal`) | todas | copia columna a columna | alto: hereda la convención del original |
| VeriFactu (`VerifactuService.php:212-237, 331-349, 463`) | `tax_base`, `tax_amount`, `total_amount`, líneas | base y cuota por tipo | alto |
| Estadísticas, listados, panel, SILICIE | **solo** `total_amount` o `invoice_items.total` | total con impuestos | medio-bajo |

Hallazgos [LEC]: ningún informe suma `tax_base` ni `subtotal`; no hay libro de IVA, ni SII, ni Facturae en `app/`. Lo único que lee `tax_base`/`tax_amount` por tipo es VeriFactu y el PDF. Esto reduce el riesgo de aclarar la convención.

### Contrato semántico propuesto [REC]

| Concepto | Significado | Hoy |
|---|---|---|
| `gross_amount` | cantidad × precio, antes de descuento | `subtotal` del Productor y de venta de producto |
| `discount_amount` | descuento total | `discount_amount` (existe) |
| `tax_base` | `gross_amount − discount_amount` | `tax_base` (existe) |
| `tax_amount` | cuota de impuesto | `tax_amount` (existe) |
| `withholding_amount` | retención aplicable | **no existe**; se esconde en `tax_amount` y `tax_rate` |
| `total_amount` | importe del documento | existe |

`subtotal` dejaría de ser un campo con tres significados: se conservaría solo como columna histórica y se leería a través de un adaptador de lectura que, por `invoice_type` y marca de versión, entrega los conceptos explícitos. **No se modifican columnas ni consumidores en esta unidad.** Las columnas nuevas (`gross_amount`, `withholding_amount`, marca de convención) son una unidad de esquema aditivo posterior, con autorización.

## 7. Estrategias históricas

| Opción | Qué hace | Ventaja | Riesgo | Veredicto |
|---|---|---|---|---|
| **A. Solo lectura** | conserva importes y permite ver, descargar PDF y exportar sin recalcular | cero riesgo de alteración | no permite editar | **adoptar para todo documento no borrador** |
| **B. Operaciones no económicas** | permite cambiar estado de pago, cliente, fecha, observaciones, emitir y cancelar **sin invocar el motor** | resuelve el defecto del §5 con poco código | hay que decidir bien cuándo «no cambia nada económico» | **adoptar** |
| **C. Conversión explícita de borradores** | un borrador con datos no representables se corrige mediante una operación visible: se muestran los importes antiguos, los que produciría el motor y la diferencia, y el usuario confirma | convierte el 422 en una decisión informada | hace falta interfaz y registro de auditoría | **adoptar para borradores** |
| **D. Rectificación documental** | un documento emitido que necesita cambiar se corrige con rectificativa | respeta la inmovilidad fiscal | depende de D2 y del criterio fiscal | **adoptar para emitidos, pendiente de validación fiscal [ABIERTO]** |
| **E. Migración de datos** | reescribir importes | uniformidad | **destruye la fidelidad histórica** | **no como solución predeterminada**; ver abajo |

**E, sin diseñar migración masiva.** Solo se concibe un cambio aditivo: una marca nula = «histórico, convención no declarada» en documentos antiguos, y la convención explícita en los nuevos. No inventa información: la marca expresa que se desconoce. No hay supuesto actual que justifique reescribir importes. **No aceptar un 422 genérico como única estrategia.**

### Regla de B [REC]

Una petición sobre un borrador **solo recalcula si algún campo económico llega con valor distinto del almacenado** (`subtotal`, `tax_rate` o líneas). Si no, se conserva lo guardado. El motor encendido nunca altera importes que el usuario no tocó.

## 8. Rectificativas

Las rectificativas copian por columna con importes negados y heredan la convención del original (`WithCorrectiveInvoice.php:115-155`). No usan el motor ordinario y deben conservar su contrato propio (`agro-billing-rectification-integrity-01.md`). Cualquier unificación de convención debe hacerse **al leer**, no migrando.

## 9. Comprobaciones previas a la activación (no ejecutadas)

Todas son consultas agregadas y de solo lectura que requerirán **autorización independiente** y, a ser posible, una copia de los datos. Ninguna necesita extraer datos personales: solo recuentos, máximos y distribuciones.

| # | Comprobación | Objetivo | Prioridad |
|---|---|---|---|
| P1 | `sql_mode` y versión de MariaDB de producción | confirmar modo estricto (U4 solo lo probó en una instancia aislada) | alta |
| P2 | Escala real de importes: borradores y emitidos con tercer decimal distinto de cero en cabecera y línea | dimensionar H1 | alta |
| P3 | Líneas cuyo total no coincide con la cuenta entera del motor | dimensionar H2 | alta |
| P4 | Cabeceras que difieren de la suma de líneas | dimensionar H3 | alta |
| P5 | Máximo por línea y por documento; documentos > 500 líneas | confirmar los límites 9.999.999,99 / 99.999.999,99 / 500 | media |
| P6 | Borradores incompatibles con el contrato (P2 ∪ P3 ∪ P4 sobre `status = draft`) | cuántos requieren conversión C | alta |
| P7 | Líneas con cantidad, precio o descuento negativos fuera de rectificativas | dimensionar H5 | media |
| P8 | Líneas con `tax_id` nulo o inexistente | dimensionar H6 | media |
| P9 | Distribución de documentos por `invoice_type` y estado | validar el §3 | media |
| P10 | Documentos con `subtotal` coherente con bruto frente a neto, por `invoice_type` | confirmar la convención real del §6 | alta |
| P11 | Distribución de líneas por documento | dimensionar el límite de 500 | baja |
| P12 | Versiones del cliente móvil activas (`X-App-Version` no se registra hoy) | decidir el soporte mínimo | media |
| P13 | Huecos de numeración y duplicados `delivery_note_code` | alimentar la unidad de numeración | media |

Información necesaria para **confirmar los límites**: máximo real y percentil 99,9 por línea y por documento, número de líneas máximo, y si existen operaciones de bodega de gran volumen que superen 99.999.999,99 €. Sin esos datos los límites siguen siendo provisionales.

## 10. Fiscalidad

D5 y D6 siguen abiertas. Compra de uva, venta de cosecha y liquidaciones agrícolas no se adaptan. Se distinguen tres conceptos que el código aún no separa: **exención**, **tipo cero** y **no sujeción**. No se resuelve su tratamiento legal; el documento `agro-billing-fiscal-brief-01.md` sigue siendo la base para la revisión fiscal independiente. No se tocan registros fiscales ni se conecta VeriFactu.

## 11. Requisitos de aceptación para la unidad que lo implemente

1. Cambiar el estado de pago, el cliente o la fecha de un borrador antiguo con tercer decimal **no** da 422 ni altera importes (regla B).
2. Un borrador no representable se puede convertir con una operación visible que registre antes y después (C).
3. Ninguna prueba recalcula un documento emitido.
4. El PDF de documentos antiguos sale igual que antes (comparación byte a byte del importe mostrado).
5. Una rectificativa no pasa por el motor ordinario.

## 12. Decisiones pendientes

| Id | Pregunta | Quién |
|---|---|---|
| H-A | ¿Se aprueba la regla B (recalcular solo si cambia una entrada económica)? | propietario |
| H-B | ¿Se aprueba la conversión explícita de borradores (C) con registro de auditoría? | propietario |
| H-C | ¿Qué mecanismo documental se usa para corregir un emitido (D) y qué dice la revisión fiscal? | propietario + asesor |
| H-D | ¿Se autoriza una marca aditiva de convención en una unidad de esquema posterior? | propietario |
| H-E | Autorización de acceso a copia de datos para P1–P13 | propietario |

## 13. Qué debes aprender

1. **Preservar no es congelar todo.** Un borrador puede cambiar de estado de pago sin recalcular. Separar «qué se toca» de «qué se calcula» evita el 422 innecesario.
2. **Posible no es demostrado.** Cada escenario de datos antiguos aquí es una hipótesis del código; los datos la confirman o no.
3. **Un campo con tres significados es una deuda.** Mientras `subtotal` signifique cosas distintas, cada lector (PDF, correo, API) depende de saber de qué flujo viene el documento.
4. **No se migra lo que se puede leer.** Un adaptador de lectura da conceptos claros sin reescribir el pasado.
5. **Un rechazo genérico no es una estrategia.** El usuario necesita una vía visible para llegar al contrato nuevo.
