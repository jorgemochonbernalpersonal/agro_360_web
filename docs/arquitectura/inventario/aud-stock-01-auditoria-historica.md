# AUD-STOCK-01 · Auditoría histórica de existencias de ventas de cosecha

Estado: herramienta de **solo lectura**, autorizada únicamente sobre datos sintéticos de pruebas. No hay reparación,
ni opción para activarla. La ejecución sobre datos reales exige una autorización independiente y un cambio de código revisado aparte.

## 1. El defecto que se busca

Hasta el commit `909952c0` (N2), marcar como entregada una factura de venta de cosecha (pantalla
`Viticulturist\Billing\HarvestSale\Index::markDelivered`) hacía dos cosas seguidas:

1. `sellHarvestStock` (pantalla): escribía una fila `sale` **solo de ledger**.
2. Al guardar `delivery_status = delivered`, el `InvoiceObserver` llamaba a `ContainerStockService::confirmSale`.

`confirmSale` no escribía nada si `reserved_qty` no alcanzaba la línea (solo un `Log::warning`).
Por eso el efecto dependía de si la cosecha tenía **otras reservas**:

| Caso | Qué dejaba en los datos | Peso en contenedor |
| --- | --- | --- |
| Sin otras reservas (`LEDGER_SALE_PHYSICAL_NOT_REMOVED`) | una fila de pantalla; el observer no escribe | las uvas siguen en el contenedor aunque figuran vendidas |
| Con otras reservas (`DOUBLE_LEDGER_SALE`) | fila de pantalla **y** fila del observer: `sold_qty` se cuenta dos veces y se consume la reserva de otra factura | sale una sola vez |

Importante: la premisa «dos efectos físicos» **no se confirma**. El doble efecto es de *ledger*; el efecto físico es una
salida correcta (con otras reservas) o ninguna (sin ellas). Una consecuencia secundaria: la reserva ajena consumida
hace que la entrega posterior de esa otra factura no descuente físicamente (`confirmSale` la omite).

### Cómo leer el defecto (no es una pérdida física generalizada)

| | Qué es | Dónde se ve | Qué NO significa |
| --- | --- | --- | --- |
| A | Duplicidad contable en el ledger | `DOUBLE_LEDGER_SALE`: `sold_qty` contado dos veces | que salieran dos veces uvas del contenedor |
| B | Consumo de la reserva de **otra** factura | `RESERVATION_DEFICIT`: reservas esperadas de las facturas pendientes − reservado registrado | que se sepa qué factura perdió su reserva |
| C | Venta registrada sin descuento físico | `LEDGER_SALE_PHYSICAL_NOT_REMOVED`: las uvas siguen en el contenedor (`exceso_fisico_en_contenedor`) | una pérdida, ni que haya que sumar existencias |
| D | Efecto posterior sobre otras entregas | la factura con reserva consumida se entrega después sin salida física (se ve como C) | una causa demostrada: solo «compatible con» |
| E | Discrepancias sin causa reconstruible | `STOCK_INCONSISTENCY`, `MANUAL_REVIEW`, `DUPLICATE_PROBABLE` | atribuibles al defecto |

Reglas de prudencia: el historial físico (`container_histories`) no enlaza con facturas, así que la corroboración usa
cantidades. La identidad por cosecha (vendido en ledger = salidas físicas + filas de pantalla) **no basta**: además cada
salida física debe emparejar una a una, por cantidad, con una venta del ledger; si solo coinciden los totales
(p. ej. 300 + 100 frente a 400) el hallazgo queda `DUPLICATE_PROBABLE`. El déficit de reservas es siempre agregado por
cosecha: no se nombra ninguna factura perjudicada, tampoco con tres facturas pendientes. Ninguna cifra de este informe
justifica sumar existencias a un contenedor.

### Huella exacta (capturada ejecutando el código de `6cd6d5a1` en una copia aislada)

Ejemplo: cosecha de 1000 kg, factura A de 400 kg, factura B de 400 kg, se entrega A.

```
L#1 initial   disp=1000 res=0   vend=0   cont=1    item=-   ref=-        "Registro inicial de cosecha"
L#2 reserve   disp=600  res=400 vend=0   cont=1    item=2   ref=-        "Stock reservado - Item #2 en Factura 2"
L#3 reserve   disp=200  res=800 vend=0   cont=1    item=3   ref=-        "Stock reservado - Item #3 en Factura 3"
L#4 sale      disp=200  res=400 vend=400 cont=NULL item=NULL ref=2       "Entregado en factura #2"        <- pantalla
L#5 sale      disp=200  res=0   vend=800 cont=1    item=2   ref=FAC-…    "Venta confirmada - Factura #FAC-… aprobada"  <- observer
H#2 sale -400.00 (container_histories)      estado: current_quantity 600, used_capacity 600
```

Con el código actual, el mismo escenario deja una única fila `sale` vinculada a la línea.

### Cómo distinguir lo legítimo de lo duplicado

* Fila de pantalla: `movement_type = sale`, `invoice_item_id IS NULL`, `container_id IS NULL`, `reference_number` = id de la
  factura y nota exacta `Entregado en factura #<id>`.
* Fila del observer: vinculada a la línea (`invoice_item_id`), con `container_id` y nota `Venta confirmada - Factura #…`.
* Salida física: una fila `container_histories` de tipo `sale` por cada fila del observer; la fila de pantalla **no** tiene.
* **Identidad de cosecha** que corrobora la huella: `sold_qty` (último movimiento) = Σ ventas físicas del historial +
  Σ filas de pantalla. Si no se cumple exactamente, el caso no pasa de *probable*.

Falsos positivos posibles: filas de pantalla editadas a mano que casualmente cumplen la firma; historiales de contenedor
purgados que hagan fallar la identidad (degradan a *probable*, no a confirmado). Falsos negativos: filas de pantalla con la
referencia o la nota alteradas, facturas borradas definitivamente, líneas sin `harvest_id`.

## 2. Modelo de datos usado

| Tabla | Campos | Fiabilidad |
| --- | --- | --- |
| `harvest_stocks` (ledger acumulativo) | `harvest_id`, `container_id` (nullable), `invoice_item_id` (nullable, `SET NULL`), `movement_type`, `quantity_after`, `available/reserved/sold/gifted/lost_qty`, `notes`, `reference_number` | Alta para su propia secuencia; la vinculación a líneas se pierde si se borra la línea |
| `container_histories` | `container_id`, `harvest_id`, `operation_type`, `quantity` (− salida) | Corroboración física; sin enlace a factura |
| `container_current_states` | `(container_id, harvest_id)`, `current_quantity` (2 decimales) | Stock físico atribuible a la cosecha |
| `containers` | `used_capacity` | Agregado; otros flujos también lo modifican |
| `invoices` / `invoice_items` | `user_id` (titular), `status`, `delivery_status`, `harvest_id`, `quantity` | Alcance y estado de la entrega |
| `harvests` | `winery_id`, `container_id`, `total_weight` | Peso histórico, **no** stock |

Índices existentes que usa la herramienta: `invoice_items.harvest_id`, `harvest_stocks.harvest_id`, `container_histories.harvest_id`,
`container_current_states.harvest_id`. No se ha creado ningún índice; no hace falta uno nuevo para el volumen sintético probado.
Limitaciones de rendimiento: solo se probó un volumen reducido (hasta 7 cosechas, lotes de 2 y 500); no se analizaron planes de consulta con volúmenes representativos ni datos reales. Eso pertenece a AUD-STOCK-02.

## 3. Clasificación

| Categoría | Significado | Códigos |
| --- | --- | --- |
| `DUPLICATE_CONFIRMED` | La huella exacta del defecto y la identidad de cosecha se cumplen y no hay reversiones | `DOUBLE_LEDGER_SALE`, `LEDGER_SALE_PHYSICAL_NOT_REMOVED` |
| `DUPLICATE_PROBABLE` | Patrón compatible pero la identidad no se cumple, hay devoluciones o falta contenedor | los mismos |
| `STOCK_INCONSISTENCY` | ledger, estados, reservas y contenedor no cuadran; **no** se atribuye al defecto (el déficit de reservas es `probable` si la cosecha tiene una fila de pantalla antigua, si no `unverifiable`) | `LEDGER_ARITHMETIC`, `PHYSICAL_STATE_MISMATCH`, `CONTAINER_OCCUPANCY_MISMATCH`, `RESERVATION_DEFICIT` |
| `INCOMPLETE_HISTORY` | faltan datos; no se inventan movimientos | `NO_LEDGER`, `NO_RESERVATION_RECORD`, `DELIVERED_WITHOUT_LEDGER_SALE`, `MISSING_CONTAINER_STATE` |
| `LEGITIMATE_OPERATION` | operación independiente y coherente | `SALE_CONFIRMED_ONCE`, `RESERVATION_ONLY`, `CANCELLED_WITH_NET_ZERO_SOLD` |
| `MANUAL_REVIEW` | cancelaciones, reversiones, traslados o cantidades que impiden concluir | `SCREEN_ROW_WITH_REVERSAL`, `SCREEN_ROW_QUANTITY_MISMATCH`, `CANCELLED_WITH_SOLD_RESIDUE`, `CONFIRMED_QUANTITY_MISMATCH` y duplicidad con ajustes/traslados posteriores |

Cada hallazgo incluye categoría, código, certeza, identificadores, diferencia de ledger y física, evidencia, motivo,
limitaciones y recomendación. Las cantidades se acumulan **por separado** para confirmadas y estimadas, una vez por hallazgo
(clave categoría+código+factura+cosecha+contenedor). Si tras la duplicidad hay ventas posteriores, la categoría se mantiene
pero `reconstruction_unambiguous = false`; si hay ajustes, devoluciones o traslados posteriores, pasa a `MANUAL_REVIEW`.

### Cantidades y hallazgos solapados

El resumen separa: número de hallazgos por categoría, cosechas afectadas, facturas afectadas (`invoices_with_findings`),
cantidad confirmada y estimada de ledger/físico (solo filas de duplicidad por factura, una vez cada una) y
`reservation_deficit_kg` (una vez por cosecha). Esas cifras **no se suman entre sí** (`non_additive_quantities`): un
`CONTAINER_OCCUPANCY_MISMATCH`, un `PHYSICAL_STATE_MISMATCH` y un `RESERVATION_DEFICIT` pueden describir los mismos
kilos. Los hallazgos de `STOCK_INCONSISTENCY` y el déficit nunca entran en los totales confirmado/estimado. La cantidad
`physical` de una duplicidad es siempre un exceso físico registrado (`physical_quantity_meaning`), nunca una pérdida.

### Qué significan `--from` y `--to`

Son fechas de creación de la **factura**: seleccionan qué facturas se informan. No recortan los movimientos: la
reconstrucción de cada cosecha usa todo su ledger, historial, estados y las reservas de todas sus facturas pendientes,
anteriores o posteriores. Por tanto una reserva anterior a `--from`, una reversión posterior a `--to` o una venta fuera
del intervalo se tienen en cuenta. El resultado refleja el **estado actual** de los datos, no una fotografía histórica a
`--to` (la fecha se muestra en `meta.scope.date_filter_meaning`).

## 4. La herramienta

```
php artisan inventory:audit-historical-stock --seller=ID|--winery=ID|--harvest=ID|--invoice=ID
    [--from=AAAA-MM-DD] [--to=AAAA-MM-DD] [--category=…]* [--format=console|json|csv]
    [--output=ruta] [--chunk=1..500] [--fail-on-findings]
```

* Exige al menos un filtro de identidad (evita exploraciones masivas accidentales).
* Códigos de salida: `0` auditoría completada (con o sin hallazgos), `1` error técnico, `2` argumentos inválidos,
  `3` entorno no autorizado, `10` hallazgos (solo con `--fail-on-findings`).
* Protección de entorno (`AuditEnvironmentGuard`): solo `APP_ENV=testing` y base `agro365_test`. No hay opción ni variable
  de entorno que la amplíe; los mensajes no incluyen host, usuario ni contraseña.
* Lectura: solo `SELECT` con el query builder (sin modelos Eloquent ni eventos). Si no hay transacción previa abre
  `START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY` (REPEATABLE READ: no bloquea escrituras ni usa `FOR UPDATE`).
  Procesa por lotes de cosechas paginando por identificador; carga en bloque ledger, historial, estados y líneas por lote.
* Archivos: ruta explícita, directorio existente, extensión coherente, fuera de `public/`, creación exclusiva (`x`): no
  sobrescribe. CSV neutraliza celdas que empiezan por `= + - @ tab CR`. El informe no incluye NIF, correos ni contactos.

Consistencia de lectura: dentro de una ejecución el snapshot es único; entre ejecuciones sobre datos activos los
resultados pueden diferir. Para una auditoría real, usar una réplica/volcado congelado con fecha de corte.

## 5. Procedimiento futuro sobre datos reales (NO ejecutado; ejemplos no ejecutables hoy)

Requisitos: autorización independiente y por escrito; un volcado o réplica de solo lectura con fecha de corte; cuenta con
`SELECT` únicamente; persona que revise los casos dudosos; recuento físico de los depósitos afectados; cambio de código
revisado que amplíe `AuditEnvironmentGuard` a esa base concreta.

1. Alcance mínimo: un titular y un año (`--seller=…`, `--from`, `--to`), formato `json` a un directorio privado.
2. Revisar primero `DUPLICATE_CONFIRMED`; después `DUPLICATE_PROBABLE` y `MANUAL_REVIEW` con inventario físico.
3. Ampliar por titular, nunca de golpe; vigilar tiempo y memoria; parar si aparece carga anómala en la réplica o si la
   proporción de `MANUAL_REVIEW` indica que la firma no encaja con los datos reales.
4. Conservar los informes cifrados y fuera de logs ordinarios; borrarlos tras la decisión.

Ejemplos futuros (no ejecutados): `php artisan inventory:audit-historical-stock --seller=<ID> --from=2025-01-01 --to=2025-12-31 --format=json --output=<ruta-privada>/informe.json`.
No se recomienda una auditoría masiva en producción como primer paso.

## 6. Reparación futura (solo diseño; unidad independiente con autorización expresa)

* Evidencia por caso: solo `DUPLICATE_CONFIRMED` con `reconstruction_unambiguous = true`; el resto, decisión humana.
* El ledger es acumulativo: **no se borra ni edita historia**; se añaden movimientos compensatorios que referencien el caso.
* Conciliar por cosecha **y** por contenedor; el destino físico depende del recuento real, no de sumar la diferencia.
* Antes: copia de seguridad, simulación (informe de qué cambiaría), aprobación humana por lote, idempotencia por caso,
  bloqueo con el orden canónico factura → cosechas → contenedores → ledger → estados, y plan de reversión.
* Después: volver a ejecutar esta auditoría y comprobar que el caso pasa a legítimo sin nuevos hallazgos.
* Para `LEDGER_SALE_PHYSICAL_NOT_REMOVED` hay que decidir si las uvas se retiraron en la realidad: es una decisión de
  negocio, no deducible de los datos.
