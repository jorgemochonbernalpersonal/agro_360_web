# AGRO-BILLING — Contrato económico propuesto (D1) — borrador para decisión

Estado: PROPUESTA. No implementada. No es una regla fiscal. Fecha: 2026-12-18.
Aprobado como dirección (por el propietario): aritmética exacta de precisión fija, sin `float`.
Sin decidir: representación concreta (D1 a/c/d), regla de redondeo definitiva (D5), límites de negocio.
Etiquetas: [EJEC] ejecutado, [LEC] leído, [DED] deducido, [REC] recomendación, [ABIERTO] decisión pendiente.

## 1. Separación de planos

| Plano | Contenido | Quién decide |
|---|---|---|
| Matemático | Escalas, enteros, orden de operaciones, redondeo, signo, límites | Ingeniería, validable con ejemplos |
| Fiscal | Qué impuesto/retención aplica, sobre qué base, quién es sujeto, qué redondeo exige la norma | Revisión fiscal independiente (ver `agro-billing-fiscal-questions-01.md`) |

Este documento solo fija el plano matemático. Cuando el plano fiscal condiciona un valor, se marca [ABIERTO].

## 2. Estado actual [LEC][EJEC]

- Cálculo en `InvoiceService::calculateVatLine` / `calculateIrpfLine` con `float` y `round(x, 2)` (PHP, half away from zero con pre-redondeo interno de PHP).
- Cadena por línea: `subtotal = round(q*p,2)` → `descuento = round(subtotal*pct/100,2)` → `base = round(subtotal-descuento,2)` → `impuesto = round(base*tasa/100,2)` → `total = round(base+impuesto,2)`. Retención: `total = subtotal − retención`.
- Cabecera = suma de líneas ya redondeadas (no suma de crudos). Fijado por `InvoiceEconomicContractTest` (0,333×3 → 0,99 y no 1,00).
- Columnas [LEC] (migraciones `2025_12_19_232345` y `2025_12_19_232353`; no se encontró ninguna migración posterior que las cambie, comprobado por nombre de tabla, no exhaustivo):

| Campo | Tipo actual | Máximo almacenable | Unidad real usada |
|---|---|---|---|
| `invoice_items.quantity` | decimal(10,3) | 9 999 999,999 | milésimas (kg, l) |
| `invoice_items.unit_price` | decimal(10,4) | 999 999,9999 | diezmilésimas de € |
| `invoice_items.discount_percentage`, `tax_rate` | decimal(5,2) | 999,99 | centésimas de % |
| `invoice_items.subtotal/tax_base/tax_amount/total` | decimal(10,3) | 9 999 999,999 | céntimos (3.er decimal siempre 0) |
| `invoices.subtotal/tax_base/tax_amount/total_amount` | decimal(12,3) | 999 999 999,999 | céntimos (3.er decimal siempre 0) |

- bcmath: presente en el PHP local [EJEC] (`php -m`), pero `composer.json` no declara `ext-bcmath` y el workflow de CI (`.github/workflows/tests.yml`) no lo lista en `extensions` [LEC]. El entorno de producción no se ha inspeccionado [NV]. Por tanto, bcmath NO debe ser dependencia obligatoria hasta comprobarlo.
- `App\ValueObjects\Money` usa `float` [LEC]: no se usa.

## 3. Contrato matemático propuesto [REC]

Unidades enteras (todo `int` de PHP, 64 bits, sin float en ningún paso):

| Magnitud | Escala entera | Ejemplo |
|---|---|---|
| Cantidad | milésimas (×10³) | 33,330 → 33330 |
| Precio unitario | diezmilésimas (×10⁴) | 1,1100 → 11100 |
| Porcentaje (descuento, impuesto, retención) | centésimas de % (×10²) | 21 % → 2100 |
| Importe monetario final | céntimos (×10²) | 37,00 € → 3700 |

Orden de operaciones por línea (igual al vigente, para conservar resultados históricos):

1. `bruto = cantidad × precio` → escala 10⁷ de euro. `subtotal_cent = redondear(bruto / 10⁵)`.
2. `desc_cent = redondear(subtotal_cent × pct_desc / 10⁴)`.
3. `base_cent = subtotal_cent − desc_cent`.
4. `imp_cent = redondear(base_cent × tasa / 10⁴)`.
5. `total_cent = base_cent + imp_cent` (IVA) o `base_cent − imp_cent` (retención).
6. Cabecera: suma de enteros de las líneas. Sin redondeo adicional.

Redondeo `redondear(n / d)`: mitad hacia fuera de cero (half away from zero), simétrico para negativos: `sign(n) × ((|n| + d/2) intdiv d)`. Equivale al half-up decimal sobre el valor absoluto. [ABIERTO D5]: la norma o el criterio contable pueden exigir otro (p. ej. redondear solo en cabecera). El contrato actual, que se conserva por compatibilidad, es por línea.

Negativos y rectificativas: cada importe de la rectificativa es el negado exacto del entero del original (`−x`), nunca recalculado ni con `abs()`. El signo no altera el redondeo (simétrico).

Persistencia: columnas actuales sin cambio de tipo; se escribe `céntimos/100` como cadena decimal con 2 decimales (el 3.er decimal queda 0). No requiere migración para el contrato, solo para ampliar límites si se decide.

## 4. Ejemplos calculados de forma independiente [EJEC]

Calculados con `decimal.Decimal` de Python, `ROUND_HALF_UP`, ajeno al código PHP. Orden: subtotal / descuento / base / impuesto / total.

| # | Cantidad | Precio | Desc. % | IVA % | Resultado |
|---|---|---|---|---|---|
| 1 | 33,330 | 1,1100 | 0 | 21 | 37,00 / 0,00 / 37,00 / 7,77 / 44,77 (bruto 36,9963) |
| 2 | 1250,500 | 0,4325 | 5 | 10 | 540,84 / 27,04 / 513,80 / 51,38 / 565,18 (bruto 540,84125) |
| 3 | 0,500 | 0,0100 | 0 | 0 | 0,01 / 0,00 / 0,01 / 0,00 / 0,01 (bruto 0,005 → empate) |
| 4 | 0,333 | 1,0000 | 0 | 21 | 0,33 / 0,00 / 0,33 / 0,07 / 0,40 |
| 5 | 7,500 | 0,3350 | 12,5 | 21 | 2,51 / 0,31 / 2,20 / 0,46 / 2,66 |
| 6 | −0,005 (importe) | — | — | — | −0,01 (simétrico) |
| 7 | 3 líneas del caso 4 sin IVA (0,333×1) | | | | cabecera 0,99 (suma de líneas), frente a 1,00 si se redondeara la suma de crudos |
| 8 | Retención: 3,35 × 19 % | | | | 0,6365 → 0,64 (empate decimal exacto con 3,35 en céntimos) |

Los ejemplos 1, 2, 4(parte), 6, 7 y 8 ya están fijados en `InvoiceEconomicContractTest` con la implementación `float` vigente [EJEC, 14 tests, OK]. Los demás son para usar como oráculo cuando exista el motor.

Aviso de revisión independiente: el caso 8 sale hoy bien en `float` por la representación binaria (3,35×0,19 = 0,63650000000000006…, por encima del empate), no por una regla. Con enteros es exacto. Por eso la propuesta usa aritmética entera y no depende de pre-redondeos.

## 5. Límites y desbordamiento [DED sobre columnas, EJEC sobre ejemplos]

- Producto `cantidad × precio` en enteros: máximo con columnas actuales = 10¹⁰ × 10¹⁰ = 10²⁰ > `PHP_INT_MAX` (9,22×10¹⁸). Desborda. Ejemplo 999999,999 kg × 999999,9999 €/kg = 999 999 998 900 € que además no cabe en `subtotal` (máx. 9 999 999,999).
- Conclusión: las columnas permiten combinaciones que ninguna operación real necesita y que ni siquiera caben en el subtotal almacenado. Se necesita un límite de negocio explícito [ABIERTO]. Propuesta de partida [REC], a confirmar: validar `subtotal_cent ≤ 999 999 999` (9 999 999,99 €, el máximo del campo de línea) antes de operar; así `cantidad × precio ≤ 10¹⁷`, sin desbordar `int`.
- Cabecera: suma de líneas ≤ 999 999 999,99 € (límite de `invoices`). Con muchas líneas puede superarse: validar y rechazar con error, no truncar.
- Detectar desbordamiento con comprobación previa por magnitud, no por resultado (en PHP un `int` desbordado pasa a `float` en silencio).
- `float` actual: exacto en céntimos hasta ≈9×10¹⁵ céntimos; el defecto no es magnitud sino el redondeo de empates y la acumulación de errores de representación.

## 6. Compatibilidad con columnas e histórico

- Los importes históricos son `decimal(…,3)` con 3.er decimal 0: se pueden leer como céntimos sin pérdida. Una comprobación de datos reales (¿hay filas con 3.er decimal ≠ 0?) no se ha hecho [NV]: requiere consultar datos reales, no autorizado.
- No se debe recalcular ningún documento emitido: la instantánea (D14) conserva lo emitido. El motor nuevo solo aplica a documentos nuevos.
- Posible divergencia entre el valor histórico (float) y el recalculado (entero) en empates: aceptable solo si no se recalculan históricos [REC].

## 7. Qué NO decide este documento

- Tipo de IVA, retención aplicable, base de cálculo, sujeto obligado, redondeo exigible: ver `agro-billing-fiscal-questions-01.md`.
- Alternativa final de D1: (a) enteros PHP + columnas actuales (la que aquí se describe), (c) bcmath, (d) otra. Recomendación [REC]: (a), por no depender de extensiones; revalidar si D5 exige más escala.
- Nada de esto autoriza implementar U2.

## 8. Pruebas que exigiría U2 [REC]

1. Los ejemplos de §4 como tabla de datos, esperados fijados a mano.
2. Equivalencia con el cálculo vigente para un conjunto grande sembrado, reportando cada divergencia como hallazgo, no como fallo silencioso.
3. Propiedad: la cabecera es la suma exacta de las líneas, para cualquier conjunto.
4. Negación exacta en rectificativas.
5. Límites: rechazo explícito por encima del máximo; ninguna conversión silenciosa a `float`.
6. Guardarraíl: ningún `float` ni `round()` en el módulo del motor (análisis estático).

## 9. Revisión U2-PREP (2026-12-18)

Estado: D1 APROBADO por el propietario (aritmética exacta de precisión fija, sin `float`). Límite de línea 9 999 999,99 € aprobado PROVISIONALMENTE. Lo demás sigue siendo propuesta. Diseño en `agro-billing-u2-design-01.md`; matriz de pruebas en `agro-billing-u2-acceptance-01.md`.

### 9.1 Correcciones a lo escrito arriba

1. §5 decía «validar `subtotal_cent ≤ 999 999 999` antes de operar, así `cantidad × precio ≤ 10¹⁷`». Es impreciso: el subtotal solo existe después de multiplicar. La comprobación previa se hace sobre el bruto con una división entera (design §2). Cota técnica real del bruto: 10¹⁴ − 1, no 10¹⁷.
2. Hallazgo nuevo [EJEC por cálculo]: el límite de línea NO puede aplicarse solo al subtotal. `invoice_items.total` y `tax_amount` son `decimal(10,3)` (máx. 9 999 999,999). Subtotal 8 264 462,81 € + IVA 21 % = 10 000 000,00 € desborda el total de línea aunque el subtotal esté bajo el límite. El límite aprobado debe leerse como «todo importe persistido de la línea ≤ 9 999 999,99 €» (subtotal, descuento, base, cada cuota y total), comprobado después de calcular.
3. Con `sql_mode` no estricto MariaDB recorta valores fuera de rango sin error [NV: no se ha inspeccionado el `sql_mode` de producción]. Por eso el motor rechaza antes de persistir; no se confía en la base de datos como barrera.
4. Los formularios actuales validan `quantity min:0.001` y `unit_price min:0` pero NO tienen máximo [LEC: `WithInvoiceFormRules`, `WithGrapePurchaseFormRules`, `WithProductSaleFormRules`, `WithHarvestSaleFormRules`, `WithInvoiceEditRules`]. Hoy es posible enviar valores que desbordan columnas. El motor es la primera barrera real.

### 9.2 Evidencia experimental de la divergencia con el cálculo `float` vigente [EJEC]

Scratch fuera del repositorio (200 000 casos pseudoaleatorios con semilla fija 20261218; cantidades hasta 9 999 999,999 y precios hasta 999 999,9999). Oráculo: `decimal.Decimal` con `ROUND_HALF_UP` y 60 dígitos. Comparación con la cadena `round()` de `calculateVatLine`/`calculateIrpfLine` reproducida línea a línea en PHP 8.4.

| Comparación | Resultado |
|---|---|
| Prototipo entero (Python, solo para validar el diseño) frente al oráculo, 150 629 casos dentro del límite | 0 discrepancias |
| Casos rechazados por el límite de bruto (la muestra incluye magnitudes irreales a propósito) | 49 371 |
| Cadena `float` vigente frente al oráculo, IVA | 311 discrepancias de 1 céntimo sobre 200 000 (0,16 %) |
| Cadena `float` vigente frente al oráculo, retención | 254 sobre 200 000 (0,13 %) |

Lectura: la divergencia existe, es de 1 céntimo y se produce en empates o casi empates. La muestra no es representativa de datos reales (que no se han consultado), así que el 0,16 % no es una tasa de producción. Ejemplo: 61,291 × 8889,1465, descuento 0,01 %, tasa 7,5 %: oráculo cuota 40 857,77; `float` 40 857,76. Consecuencia: la prueba de equivalencia con el cálculo vigente (§8.2) debe contar y listar divergencias, no exigir cero.

### 9.3 Ejemplos adicionales calculados con el oráculo [EJEC]

Subtotal / descuento / base / cuota / total, en euros. Redondeo half away from zero.

| # | Cantidad | Precio | Desc. % | Tasa % | Resultado |
|---|---|---|---|---|---|
| 9 | 3333333,330 | 3,0000 | 0 | 0 | 9 999 999,99 / 0 / 9 999 999,99 / 0 / 9 999 999,99 (en el límite, válido) |
| 10 | 3333333,333 | 3,0000 | 0 | 0 | subtotal 10 000 000,00 (bruto 9 999 999,999): rechazado, supera el límite |
| 11 | 826446,280 | 10,0000 | 0 | 21 | 8 264 462,80 / 0 / 8 264 462,80 / 1 735 537,19 / 9 999 999,99 (total en el límite, válido) |
| 12 | 826446,281 | 10,0000 | 0 | 21 | 8 264 462,81 / 0 / 8 264 462,81 / 1 735 537,19 / 10 000 000,00: rechazado por el total aunque el subtotal esté bajo el límite |
| 13 | 9999999,999 | 999999,9999 | 0 | 0 | bruto ≈ 9,999999998×10¹² €: rechazado por el bruto antes de multiplicar |
| 14 | −33,330 | 1,1100 | 0 | 21 | −37,00 / 0 / −37,00 / −7,77 / −44,77 (negación exacta del caso 1) |
| 15 | −0,500 | 0,0100 | 0 | 0 | −0,01 (empate, simétrico con el caso 3) |
| 16 | 1,000 | 0,5000 | 0 | 1 | 0,50 / 0 / 0,50 / 0,01 / 0,51 (cuota 0,005 → 0,01) |
| 17 | 1,000 | 0,3000 | 50 | 0 | 0,30 / 0,15 / 0,15 / 0 / 0,15 |
| 18 | 3,35 (base) | — | — | retención 19 | cuota 0,64 (0,6365), a pagar 2,71 (restando) |
| 19 | 1000,000 | 999,9999 | 0 | 0 | 999 999,90 (precio con cuatro decimales; 999 999,9 exactos) |
| 20 | 3 líneas del caso 4 (0,333 × 1, IVA 21 %) | | | | cabecera: subtotal 0,99 / cuota 0,21 / total 1,20 |

Los casos 9-13 son los que exige §9.4 para el rechazo explícito.

### 9.4 Reglas añadidas

- Las entradas son cadenas decimales o enteros ya escalados; un `float` como operando se rechaza (el único contacto con `float` es la conversión de entrada JSON en la frontera, design §4.1).
- Más decimales de los permitidos con valor distinto de cero se rechazan; nunca se redondean en silencio.
- Una línea puede llevar varios conceptos de impuesto/retención/compensación calculados cada uno sobre la misma base de línea (sin cascada). Que la base de algún concepto deba incluir otro concepto es una pregunta fiscal [ABIERTO].
- Cabecera: suma exacta de líneas, también para el desglose por concepto y tasa. Si la norma exigiera redondear por tipo sobre la suma de bases, es D5 [ABIERTO]; el redondeo está aislado en una sola función para poder cambiarlo.
- Rectificación económica: negar los importes ya calculados o ya persistidos (a nivel de cadena decimal de la columna), sin recalcular.

## Nota de AGRO-BILLING-U4 (2026-12-18)

- Documentos planos (subtotal y tipo, sin líneas): se modelan como una línea de cantidad `subtotal × 10` (escala 3) y precio 1,0000; el subtotal admite hasta 2 decimales exactos y llega hasta el límite de línea.
- Referencia tributaria inexistente: error de validación. Tipo del 0 % explícito: legítimo. Ausencia de `tax_id`: sin fila de impuesto; no equivale a exención, cuyo tratamiento queda pendiente de la revisión fiscal.
- Las cifras con motor encendido van a céntimos; el cálculo antiguo de la API guardaba 3 decimales (diferencia máxima 0,005).
