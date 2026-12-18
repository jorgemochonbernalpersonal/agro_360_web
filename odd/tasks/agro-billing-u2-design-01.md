# AGRO-BILLING-U2 — Diseño mínimo del motor económico común

Estado: DISEÑO. Nada implementado. Fecha: 2026-12-18. HEAD de partida `359b3249`, rama `staging`.
Etiquetas: [EJEC] ejecutado, [LEC] leído, [DED] deducido, [NV] no verificable, [REC] recomendación, [ABIERTO] decisión pendiente.
Decididos por el propietario: D1 (aritmética exacta sin `float`), límite de línea 9 999 999,99 € (provisional), mantener el comportamiento actual de las rectificativas, resolver la rectificación concurrente dentro del núcleo común.
No repite lo ya documentado: ejemplos y evidencia numérica están en `agro-billing-economic-contract-01.md` §9; pruebas en `agro-billing-u2-acceptance-01.md`; preguntas fiscales en `agro-billing-fiscal-brief-01.md`.

## 1. Representación monetaria definitiva propuesta

Todo es `int` de PHP. No hay `float` en ninguna operación.

| Magnitud | Escala | Rango de entrada | Ejemplo |
|---|---|---|---|
| Cantidad | milésimas | `|x| ≤ 9 999 999,999` (columna `decimal(10,3)`) | 33,330 → 33 330 |
| Precio unitario | diezmilésimas | `|x| ≤ 999 999,9999` (columna `decimal(10,4)`) | 1,1100 → 11 100 |
| Porcentaje | centésimas de % | descuento y tasas `0 … 100,00` | 21 % → 2 100 |
| Importe | céntimos | ver §3 | 37,00 € → 3 700 |

Decisiones y razón:
- Porcentajes en centésimas: coincide con `decimal(5,2)` de `discount_percentage` y `tax_rate` [LEC]. El tope 100,00 es más estricto que la columna (999,99). No hay ningún tipo fiscal conocido por encima de 100 % [DED]; si la revisión fiscal lo contradijera, solo cambia una constante.
- Cantidad con signo: el motor es simétrico y admite cantidad o precio negativos. Los formularios actuales los prohíben (`quantity min:0.001`, `unit_price min:0`) [LEC] y siguen prohibiéndolos en la capa de validación; si un documento ordinario admite líneas negativas es [ABIERTO producto/fiscal].
- Importes en céntimos aunque las columnas tengan 3 decimales: el tercer decimal es siempre 0 en lo que escribe el código [LEC]. Si el histórico real tiene tercer decimal ≠ 0 es [NV] (no se consultaron datos reales).
- Persistencia sin migración: cadena con dos decimales (`"37.00"`), MariaDB la guarda como `37.000`.

## 2. Estrategia de prevención de desbordamientos

El riesgo real es una sola operación: `cantidad × precio`. Con los máximos de columna es 10¹⁰ × 10¹⁰ ≈ 10²⁰, unas 10,8 veces `PHP_INT_MAX` (9,22×10¹⁸) [EJEC]. En PHP un `int` desbordado pasa a `float` en silencio, así que el resultado sería un `float` aparentemente válido.

Defensa en tres capas:
1. **Entrada**: la conversión cadena→entero limita dígitos enteros (cantidad ≤ 7, precio ≤ 6, porcentaje ≤ 3) y decimales. Un operando nunca supera 10¹⁰ − 1. Ninguna conversión usa `float`.
2. **Antes de multiplicar**: con `a = |Q|`, `b = |P|` y `G = 99 999 999 999 999` (cota técnica del bruto), si `a ≠ 0 y b > intdiv(G, a)` se rechaza. La división entera es exacta: `b ≤ ⌊G/a⌋ ⇔ a·b ≤ G`. Después de pasar, `a·b ≤ 10¹⁴`, 92 000 veces por debajo de `PHP_INT_MAX` [EJEC: 9,22×10¹⁸ / 10¹⁴].
3. **Después de cada paso**: se comprueban los límites de negocio (§3). Como cinturón adicional, `is_int()` sobre cada resultado; si fuera `float`, se lanza el error de desbordamiento (no debería ocurrir; es defensa en profundidad).

Magnitud máxima de cualquier valor intermedio con los límites del §3: bruto < 10¹⁴; `subtotal × pct` ≤ 10⁹ × 10⁴ = 10¹³; `base × tasa` ≤ 10¹³; suma de líneas ≤ 500 × 10⁹ = 5×10¹¹ [DED]. Todo con margen > 10⁴ sobre el entero de 64 bits.

No se usa `bcmath` ni `GMP`: con estas cotas basta el entero nativo. Esto evita añadir `ext-bcmath` (que ni `composer.json` ni la CI declaran [LEC]; producción [NV]).

Validado con un prototipo entero en Python (solo para comprobar el diseño; no es código de U2): 150 629 casos dentro de límite frente al oráculo `Decimal`, 0 discrepancias [EJEC; contrato §9.2].

## 3. Los cuatro límites, por separado

| Capa | Qué es | Valor | Dónde se aplica |
|---|---|---|---|
| Representación técnica | lo que `int` soporta sin error | `PHP_INT_MAX` 9,22×10¹⁸; bruto ≤ 10¹⁴ − 1 | motor, §2 |
| Persistencia | lo que caben las columnas | línea: `decimal(10,3)` ≤ 999 999 999 cts; cabecera: `decimal(12,3)` ≤ 99 999 999 999 cts | motor valida antes de que llegue a la base |
| Operaciones intermedias | máximo de cada paso | ≤ 10¹⁴ | motor, §2 |
| Negocio (funcional) | lo que se acepta como documento | línea 9 999 999,99 € (APROBADO provisional); cabecera 99 999 999,99 € [REC]; líneas por documento 500 [REC] | motor lanza el error, la UI lo muestra |

Reglas:
- «Por línea» se aplica a TODO importe persistido de la línea: subtotal, descuento, base, cada cuota y total, en valor absoluto. Con 21 % solo se llega a un subtotal de 8 264 462,80 € (contrato §9.3, casos 11-12). Si el propietario prefiere admitir 9 999 999,99 € de subtotal con cualquier impuesto, hay que ampliar `invoice_items` (migración, fuera de U2) [ABIERTO].
- Cabecera 99 999 999,99 € (10 líneas al máximo): es una propuesta con un margen 10× bajo la columna (999 999 999,99 €). Alternativa: igualarla a la columna. Sin datos reales no hay evidencia de documentos mayores [NV] [ABIERTO].
- 500 líneas es una cota de salvaguarda sin evidencia empírica [ABIERTO]. Las líneas de importe cero no ayudan a limitar la cabecera, por eso el tope de líneas existe aparte. Hoy los formularios solo exigen `min:1` líneas [LEC].
- Los topes son constantes de una única clase (`BillingLimits`). Cambiarlos no toca la lógica.

Comportamiento ante exceso: nunca se trunca, se limita o se convierte a `float`. Se lanza `BillingArithmeticException` con código estable y contexto (campo, valor, límite). No hay resultado parcial.

Códigos (conjunto cerrado): `INVALID_NUMBER`, `FLOAT_NOT_ALLOWED`, `PRECISION_EXCEEDED`, `OUT_OF_RANGE`, `GROSS_OVERFLOW`, `LINE_LIMIT_EXCEEDED`, `DOCUMENT_LIMIT_EXCEEDED`, `TOO_MANY_LINES`, `INTEGER_OVERFLOW`.

## 4. Contrato matemático (resumen operativo; ejemplos en el contrato §4 y §9.3)

### 4.1 Conversión de entradas
- Acepta cadena `^-?\d+(\.\d+)?$`: sin espacios, sin `+`, sin exponente, sin separador de miles, sin coma. La normalización de coma decimal es de la capa de adaptación.
- Ceros finales por encima de la escala se aceptan (`"1.12000"` con escala 4); un decimal no nulo por encima de la escala es `PRECISION_EXCEEDED`. Nunca se redondea una entrada.
- `-0`, `-0.00` → 0 (no existe cero negativo en `int`).
- Un `float` como operando es `FLOAT_NOT_ALLOWED`. Única excepción, en la frontera de adaptación (JSON de la API decodifica `1.11` como `float`): `fromJsonNumber(float, escala)` formatea con `sprintf('%.{escala}F')` y verifica que la cadena vuelva al mismo `float`; si no vuelve, `PRECISION_EXCEEDED`. No hay aritmética con ese `float`. Debe tener tests propios porque `(string)$float` usa la directiva `precision` y no sirve [DED].
- Entradas vacías o `null` en campos obligatorios: `INVALID_NUMBER`. El motor no «convierte a 0» (hoy `(float) ($item['quantity'] ?? 0)` sí lo hace [LEC]); un ítem sin precio es un error de validación, no una línea gratuita.

### 4.2 Operaciones por línea (misma cadena que el cálculo vigente, para conservar resultados)
1. `bruto = Q × P` (escala 10⁷ €).
2. `subtotal = redondear(bruto / 10⁵)` céntimos.
3. `descuento = redondear(subtotal × d / 10⁴)`.
4. `base = subtotal − descuento`.
5. Por cada concepto `i`, en el orden declarado: `cuota_i = redondear(base × tasa_i / 10⁴)`, siempre sobre `base` (sin cascada).
6. `total = base + Σ cuotas con efecto Sumar − Σ cuotas con efecto Restar`.

`redondear(n / d) = signo(n) × ((|n| + ⌊d/2⌋) div d)`: mitad hacia fuera de cero, simétrico. Única función de redondeo del módulo [ABIERTO D5: si cambia, cambia ahí y en el oráculo].

Equivalencias con lo vigente [DED]: un concepto con efecto Sumar y tasa del impuesto reproduce `calculateVatLine`; un concepto Restar sin descuento reproduce `calculateIrpfLine`. Divergencia conocida solo en empates (contrato §9.2).

### 4.3 Conceptos tributarios explícitos
El motor trabaja con `TaxConcept`: tipo (`TaxKind`: `Vat`, `Withholding`, `AgriculturalCompensation`, `Other`), tasa, efecto (`TaxEffect`: `Add`/`Subtract`) y código opaco opcional. El motor NO decide qué concepto aplica a una operación, ni su signo; lo recibe ya resuelto. Para el cálculo, el tipo y el código solo sirven de clave de agrupación del desglose.
- Operación sin impuesto: lista vacía de conceptos.
- Exenta: concepto `Vat` con tasa 0,00 y el código de exención que decida la capa fiscal. Así la base exenta aparece en el desglose.
- Retención y compensación: conceptos propios. Ninguna columna de «impuesto» cambia de significado (esto resuelve estructuralmente el doble uso de `tax_rate` descrito en `agro-billing-fiscal-questions-01.md`).
- Qué conceptos y con qué signo corresponden a «compra de uva» es D6 [ABIERTO]. Hasta que se decida, el único mapeo permitido es el de compatibilidad: los tipos `grape_purchase` y `harvest_sale` se traducen a un concepto `Withholding/Subtract`, reproduciendo el comportamiento actual SIN aprobarlo.

### 4.4 Cabecera
Suma exacta de los enteros de las líneas (subtotal, descuento, base, cada cuota, total). Desglose por clave (tipo, código, tasa): suma de cuotas de línea, sin volver a redondear. Invariante: `total = base + Σ Sumar − Σ Restar`, comprobado por el propio motor. El cliente nunca aporta importes calculados: solo cantidad, precio, descuento y la lista de conceptos ya resuelta.

### 4.5 Rectificación económica
`LineResult::negate()` y `DocumentTotals::negate()` niegan cada entero. Las rectificativas de documentos históricos niegan la cadena decimal persistida (signo, sin recalcular y sin pasar por céntimos), de modo que un tercer decimal ≠ 0 histórico no se pierde. Qué es rectificar (diferencias o sustitución) es D6/fiscal [ABIERTO].

## 5. Estados documentales: cuatro dimensiones

Hoy se solapan [LEC]. La rectificativa creada tiene `status='sent'`, `payment_status='unpaid'` y `delivery_status='cancelled'`; el código usa `delivery_status` para decidir restaurar stock y para identificar anulaciones (`WithCorrectiveInvoice` líneas 112-114, 162, 168).

| Dimensión | Pregunta | Hoy (columnas) | Responsabilidad futura [REC] |
|---|---|---|---|
| Documento | ¿qué es y qué ciclo de vida tiene el documento? | `status` (`draft`, `sent`, `cancelled`) | borrador / emitido / anulado. Lo escribe el servicio de emisión; inmutable tras emitir salvo la anulación |
| Cobro | ¿se ha cobrado? | `payment_status` (`unpaid`, `paid`, `overdue`) | solo dinero. Lo escribe `PaymentService`. No altera importes |
| Logístico | ¿se ha movido la mercancía? | `delivery_status` (`delivered`, `cancelled`, …) | solo existencias y albarán. Lo usa el libro de existencias |
| Rectificación | ¿rectifica o ha sido rectificado? | relación `corrective` y numeración `R-` | enlace original↔rectificativa, tipo y motivo [ABIERTO fiscal]. Dimensión propia, no un valor de otra |

Reglas:
- `delivery_status` no representa el estado fiscal ni el documental. En U2 no se lee ni se escribe.
- Los documentos históricos no se reescriben. Se mantiene el comportamiento actual de las rectificativas (decisión del propietario) mediante un mapeo de compatibilidad; los estados nuevos, si se crean columnas, nacen con valores derivados del histórico en una unidad posterior con migración aprobada.
- Nada de esto lo necesita el motor matemático: es trabajo de U3/U4 (emisión y rectificación).

## 6. Arquitectura mínima del motor

Namespace `App\Services\Billing\Economics` (pura aritmética, sin base de datos). `App\Services\Billing` queda reservado para numeración y emisión (unidades posteriores). La convención existente es `app/Services` plano con subcarpetas por tema (`Exporters/`, `Reports/`, `InventoryAudit/`) [LEC]; las enumeraciones están en `app/Enums` [LEC] y se usará esa carpeta solo si otro módulo las necesita; si no, viven junto al motor.

| Archivo | Responsabilidad | Tamaño estimado |
|---|---|---|
| `FixedPoint` | `parse`, `fromJsonNumber`, `format`, `roundedDiv`, comprobación de enteros. Todo `static`, sin estado | ~120 líneas |
| `BillingLimits` | constantes de §3 | ~30 |
| `BillingArithmeticException` | código estable + contexto | ~40 |
| `TaxConcept` (+ enums `TaxKind`, `TaxEffect`) | valor inmutable | ~60 |
| `LineInput` | cantidad, precio, descuento, conceptos; constructores `fromStrings` y `fromScaled` | ~70 |
| `LineResult`, `DocumentTotals` | resultados inmutables, `negate()`, `toDecimalStrings()` | ~100 |
| `EconomicEngine` | `calculateLine()`, `totals()` | ~140 |

Nueve archivos pequeños, ninguno de más de 250 líneas ni métodos de más de 30. No hay una clase por operación (no hay `Multiplier`, `Rounder`, `Discounter`). `EconomicEngine` no tiene constructor ni dependencias: se puede instanciar con `new` o usar sin contenedor.

Independencia: sin `Illuminate`, sin Eloquent, sin Livewire, sin Blade, sin roles. Solo `declare(strict_types=1)`, enteros y cadenas. Se prueba con `PHPUnit\Framework\TestCase` sin base de datos.

## 7. Interfaces conceptuales (firmas, no código final)

```
LineInput::fromStrings(string $quantity, string $unitPrice, string $discountPct, list<TaxConcept> $concepts): LineInput
TaxConcept::__construct(TaxKind $kind, string $rate, TaxEffect $effect, ?string $code = null)
EconomicEngine::calculateLine(LineInput $line): LineResult
EconomicEngine::totals(list<LineResult> $lines): DocumentTotals
LineResult: subtotalCents, discountCents, baseCents, list<{kind, code, rate, amountCents, effect}>, totalCents; negate(); toDecimalStrings(): array<string,string>
DocumentTotals: subtotalCents, discountCents, baseCents, breakdown, totalCents; negate()
FixedPoint::parse(string $value, int $scale, int $maxIntDigits): int ; FixedPoint::format(int $cents): string
```
Entradas y salidas son valores, no arreglos asociativos con claves libres. El adaptador de cada flujo (Livewire, API) construye `LineInput` y persiste `toDecimalStrings()`.

## 8. Reutilización de lo existente

| Existente [LEC] | Uso en U2 |
|---|---|
| `InvoiceService::calculateVatLine`, `calculateIrpfLine`, `calculateIrpfTotals` | Referencia de comportamiento y fuente de equivalencia. No se tocan en U2. Se sustituyen tras U2 por una llamada al motor (unidad de adaptación) |
| `InvoiceItem::booted` (cálculo en el modelo, líneas 132-158) | Segunda copia de la misma fórmula. Candidato a eliminar al migrar; hoy es duplicación que puede divergir [DED] |
| `GrapePurchaseInvoiceController::recalculateInvoiceTotals` | Tercera copia de las fórmulas de cabecera. Mismo tratamiento |
| `App\ValueObjects\Money` | NO se reutiliza (usa `float`) |
| `format_money(float …)` (`helpers.php`) | Solo visualización. El futuro formateador de presentación debe partir de céntimos; no es parte del motor |
| `app/Enums` | Convención para enums de dominio |
| `tests/Unit/Services/InvoiceEconomicContractTest` (14), `tests/Feature/Billing/*` (13), `tests/Concurrency/NumberingRaceTest` | Reutilizables como contrato (ver acceptance §6) |
| Componentes `x-agro.*`: `status-badge`, `kpi-tile`, `stat-card`, `table`, `data-table`, `form-section`, `form-actions`, `modal`, `empty-state`, `alert-banner` | Cubren la presentación de totales, estados y formularios sin crear nuevos. U2 no toca vistas |
| Traits `With*FormRules` (6) | Siguen validando forma; ganan un máximo coherente con `BillingLimits` cuando se adapten (unidad posterior) |

Duplicaciones eliminables: las tres copias de la fórmula que calculan por su cuenta (`InvoiceService`, `InvoiceItem::booted`, cabecera del controlador de compra de uva) terminan en un único motor. `ProducerInvoiceService`, `ProductSaleService`, `GrapePurchaseService` y los formularios Livewire de venta y factura llaman hoy a `InvoiceService`, así que se adaptan al cambiar este [LEC por `grep` de `calculate*Line`; no se leyó cada flujo entero]. No se crean cuatro motores ni cuatro numeraciones. El catálogo de 30 componentes sigue siendo conceptual; U2 aporta 9 archivos de lógica y 0 componentes visuales.

## 9. Decisiones fiscales pendientes que afectan al software
Detalle en `agro-billing-fiscal-brief-01.md`. Resumen: D6 (tratamiento de la compra de uva: qué conceptos, qué signo, sobre qué base), D5 (redondeo por línea o por tipo), tipos y fechas de validez, calificación del documento, rectificación por diferencias o sustitución, series y numeración, conservación.

## 10. Lo que bloquea de verdad y lo que no

Bloquea el INICIO de U2: nada técnico. Quedan tres confirmaciones del propietario que no impiden empezar pero deben cerrarse antes del primer uso en un flujo real:
1. Límite de cabecera y de líneas (§3), con valores propuestos como constantes modificables.
2. Si el límite de línea se aplica a todos los importes (recomendado) o se amplían columnas.
3. Lectura de «cantidad/precio negativos» en documentos ordinarios.

Bloquea la ADAPTACIÓN de «compra de uva» y «venta de cosecha» (no el motor): D6.
Bloquea cualquier cambio de redondeo por tipo o por documento: D5. El motor se entrega con el contrato vigente (por línea) y una sola función de redondeo.

## 11. ¿Puede empezar la implementación sin esperar a D5/D6?

**Sí.** Pueden implementarse ya, sin ninguna decisión fiscal: `FixedPoint`, `BillingLimits`, `BillingArithmeticException`, `TaxConcept` y enums, `LineInput`, `LineResult`, `DocumentTotals`, `EconomicEngine` con el redondeo vigente (mitad hacia fuera de cero por línea), la negación exacta, el desglose por concepto y todas las pruebas de la matriz marcadas «matemática» (acceptance §1-§5). El motor es agnóstico a la regla fiscal porque recibe conceptos ya resueltos y no conoce tipos de documento.

Queda fuera hasta su decisión: el resolvedor de tratamiento por tipo de operación (el que traduce «compra de uva» a conceptos), la adaptación de los flujos `grape_purchase` y `harvest_sale`, y la política de redondeo si D5 la cambia. Para los demás flujos (venta de producto, factura estándar) la adaptación puede seguir con el mapeo de compatibilidad sin aprobar ninguna regla.

## 12. Riesgos

| Riesgo | Gravedad | Mitigación |
|---|---|---|
| Divergencia de 1 céntimo en empates frente a los importes `float` actuales | Media. Medida: 0,16 % sobre una muestra deliberadamente sesgada a empates [EJEC] | Solo documentos nuevos; no recalcular emitidos; prueba de equivalencia que lista divergencias |
| Límite mal interpretado (solo subtotal) que permite totales fuera de columna | Alta si se ignora | Comprobar todos los importes de línea; test 11-12 del contrato §9.3 |
| `float` reintroducido por un adaptador (JSON, Livewire) | Media | Rechazo de `float` en el motor; test de `fromJsonNumber`; guardarraíl estático sin `float`/`round()` en el módulo |
| Límites sin respaldo de datos reales | Media | Constantes en una clase; consulta de datos reales solo con autorización |
| `sql_mode` no estricto en producción recorta valores | Alta [NV] | El motor valida antes; confirmar `sql_mode` con el propietario |
| D6 mal resuelto tras adaptar la compra de uva | Alta | Adaptar solo después de la revisión fiscal; hasta entonces mapeo de compatibilidad explícito |
| Las tres copias de la fórmula divergen durante la migración | Media | Orden: motor → adaptador en `InvoiceService` → eliminar copias |
| Rectificación concurrente persiste hasta la nueva numeración | Alta (ya documentado) | `AGRO-BILLING-RECTIFICATION-INTEGRITY-01`; prueba de aceptación `Incomplete` conservada |
| Datos reales con tercer decimal ≠ 0 | Desconocida [NV] | La rectificación niega la cadena persistida; consulta de datos reales con autorización |

Bloqueo independiente (corrupción o pérdida de integridad que no pueda esperar): **ninguno nuevo**. El defecto de rectificación concurrente ya conocido sigue documentado y no provoca duplicados de número ni líneas a medias (la prueba de diagnóstico lo comprueba); sí provoca que una de dos rectificaciones simultáneas se pierda con un mensaje de error engañoso.

## 13. Qué debo aprender de este diseño

1. **Multiplicar dos números que caben no garantiza que quepa el producto.** Se comprueba antes con una división entera, que es exacta, en lugar de multiplicar y mirar el resultado: en PHP el desbordamiento no da error, da un `float`.
2. **Un límite «por línea» tiene que decir sobre qué importe.** El subtotal cabe, pero subtotal más IVA puede no caber en la columna del total. Una regla de negocio se comprueba sobre todo lo que se guarda.
3. **Separar el cálculo de la norma.** El motor suma o resta conceptos que ya vienen decididos; qué concepto toca a cada operación es otra capa. Así se puede construir el motor hoy y esperar al asesor fiscal solo para lo que depende de él.
4. **Un único campo con dos significados es una deuda.** Cuatro dimensiones de estado (documento, cobro, logística, rectificación) y conceptos tributarios explícitos evitan repetir ese error.
5. **Medir antes de afirmar.** El 0,16 % de divergencia con el `float` actual no es una tasa de producción, es una muestra sesgada; sirve para saber que el efecto existe y es de un céntimo, no para estimar el impacto.
