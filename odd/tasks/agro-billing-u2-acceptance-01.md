# AGRO-BILLING-U2 — Matriz de aceptación del motor económico

Estado: PLAN DE PRUEBAS. No se ha escrito ni ejecutado ninguna prueba del motor. Fecha: 2026-12-18.
Diseño: `agro-billing-u2-design-01.md`. Ejemplos y evidencia: `agro-billing-economic-contract-01.md` §4 y §9.
Clase de prueba: **M** = puramente matemática (se implementa y se acepta sin decisión fiscal). **F** = depende de una decisión fiscal (D5/D6 u otra): no se escribe como contrato hasta que se resuelva. **A** = frontera de adaptación (no es del motor).

## 1. Reglas del conjunto

1. Los valores esperados de cada caso se calculan con un mecanismo ajeno al motor: `decimal.Decimal` de Python con `ROUND_HALF_UP` sobre el valor absoluto y signo restaurado, 60 dígitos. El script generador queda junto a la prueba como fuente de la tabla de datos; los esperados se fijan a mano en el test (no se recalculan con el código bajo prueba).
2. Cada caso numérico usa un proveedor de datos con nombre; el fallo debe mostrar entrada y esperado.
3. Toda excepción se comprueba por su código estable (`BillingArithmeticException::code`), no por el texto.
4. Ninguna prueba ejecuta base de datos. Las de motor viven en `tests/Unit/Services/Billing/` y heredan de `PHPUnit\Framework\TestCase`.
5. Guardarraíl estático: ningún `float`, `round()`, `floor()`, `ceil()`, `number_format()` ni `bc*` en `app/Services/Billing/Economics/` (test que recorre los archivos).
6. Una prueba omitida o incompleta no cuenta como aprobada. Se informa por separado.

## 2. Matriz matemática (M)

| ID | Categoría | Entrada | Esperado | Origen del esperado |
|---|---|---|---|---|
| M01 | Cantidad entera | 10 × 2,5000, 0 %, sin concepto | 25,00 | oráculo |
| M02 | Cantidad fraccionaria | 33,330 × 1,1100, IVA 21 % | 37,00 / 0 / 37,00 / 7,77 / 44,77 | contrato caso 1 |
| M03 | Precio de 4 decimales | 1000,000 × 999,9999 | 999 999,90 | contrato caso 19 |
| M04 | Descuento + impuesto | 1250,500 × 0,4325, 5 %, IVA 10 % | 540,84 / 27,04 / 513,80 / 51,38 / 565,18 | caso 2 |
| M05 | Descuento con decimales | 7,500 × 0,3350, 12,5 %, IVA 21 % | 2,51 / 0,31 / 2,20 / 0,46 / 2,66 | caso 5 |
| M06 | Descuento 50 % | 1,000 × 0,3000, 50 % | 0,30 / 0,15 / 0,15 / 0 / 0,15 | caso 17 |
| M07 | Medio céntimo (bruto) | 0,500 × 0,0100 | 0,01 | caso 3 |
| M08 | Medio céntimo (cuota) | 1,000 × 0,5000, IVA 1 % | 0,50 / 0,01 / 0,51 | caso 16 |
| M09 | Medio céntimo (retención) | base 3,35, retención 19 % Restar | cuota 0,64; total 2,71 | caso 18 |
| M10 | Medio céntimo negativo | −0,500 × 0,0100 | −0,01 | caso 15 |
| M11 | Importes negativos | −33,330 × 1,1100, IVA 21 % | −37,00 / 0 / −37,00 / −7,77 / −44,77 | caso 14 |
| M12 | Cero | cantidad 0 o precio 0 | todos 0; sin error | U1 |
| M13 | Valor mínimo | 0,001 × 0,0001 | 0,00 (bruto 0,0000001) | oráculo |
| M14 | Concepto con tasa 0 | cualquier línea, IVA 0,00 | cuota 0; el desglose conserva la base | diseño §4.3 |
| M15 | Varios conceptos | base 100,00; IVA 21 % Sumar + retención 15 % Restar | cuotas 21,00 y 15,00; total 106,00 | oráculo |
| M16 | Varios conceptos con empates | base 0,50; 1 % Sumar + 1 % Restar | cuotas 0,01 y 0,01; total 0,50 | oráculo |
| M17 | Orden de conceptos | los de M15 en orden inverso | mismo total y desglose | propiedad |
| M18 | Suma de líneas | 3 × (0,333 × 1, IVA 21 %) | cabecera 0,99 / cuota 0,21 / total 1,20 | caso 20 |
| M19 | Cabecera = suma de líneas | 1 000 líneas con semilla fija | cada importe de cabecera = suma exacta | propiedad |
| M20 | Invariante de total | cualquier conjunto | `total = base + ΣSumar − ΣRestar` | propiedad |
| M21 | Desglose | líneas con IVA 10/21 y exenta (0,00 con código) | una fila por (tipo, código, tasa); suma de filas = cuota de cabecera | oráculo |
| M22 | Simetría de signo | 5 000 casos con semilla fija | `calcular(−x) = −calcular(x)` en cada importe | propiedad |
| M23 | Negación exacta | línea y cabecera de M02 | `negate()` devuelve cada entero con signo contrario | U1 + oráculo |
| M24 | Doble negación | `negate(negate(x))` | igual a `x` | propiedad |
| M25 | Equivalencia con el oráculo | 150 000 casos dentro de límite, semilla 20261218 | 0 discrepancias | contrato §9.2 |
| M26 | Orden de redondeo | tabla de empates de subtotal, descuento y cuota (tres posiciones) | cada empate se redondea hacia fuera de cero | oráculo |
| M27 | Porcentaje límite | 100,00 % descuento | base 0; cuota 0 | oráculo |
| M28 | Resultado inmutable | dos llamadas con la misma entrada | resultados iguales; la entrada no cambia | propiedad |

## 3. Límites y desbordamiento (M)

| ID | Entrada | Esperado |
|---|---|---|
| L01 | 3333333,330 × 3,0000 | válido: 9 999 999,99 (caso 9) |
| L02 | 3333333,333 × 3,0000 | `LINE_LIMIT_EXCEEDED` (caso 10) |
| L03 | 826446,280 × 10,0000, IVA 21 % | válido, total 9 999 999,99 (caso 11) |
| L04 | 826446,281 × 10,0000, IVA 21 % | `LINE_LIMIT_EXCEEDED` por el total (caso 12) |
| L05 | 9999999,999 × 999999,9999 | `GROSS_OVERFLOW` antes de multiplicar (caso 13) |
| L06 | cantidad 9999999,999 × precio 0,0001 | 1 000,00 (válido: no hay falsos rechazos) |
| L07 | cantidad 9 999 999 999 milésimas con precio `⌊G/cantidad⌋` diezmilésimas (último valor que no desborda el bruto) | aceptado a nivel de bruto; después comprobado contra el límite de línea |
| L08 | la misma cantidad con precio `⌊G/cantidad⌋ + 1` | `GROSS_OVERFLOW` |
| L09 | descuento 100,01 % | `OUT_OF_RANGE` |
| L10 | tasa 100,01 % | `OUT_OF_RANGE` |
| L11 | tasa o descuento negativos | `OUT_OF_RANGE` |
| L12 | cabecera: 11 líneas de 9 999 999,99 | `DOCUMENT_LIMIT_EXCEEDED` (si el límite de cabecera es 99 999 999,99) |
| L13 | cabecera exactamente en el límite | válido |
| L14 | 501 líneas de 0,01 | `TOO_MANY_LINES` (si el tope es 500) |
| L15 | cantidad con 8 dígitos enteros | `OUT_OF_RANGE` |
| L16 | cualquier excepción | no devuelve resultado parcial; el estado de entrada no cambia |
| L17 | guarda `is_int` | sustituir un valor por `float` en un paso intermedio lo detecta como `INTEGER_OVERFLOW` (por prueba con doble o reflexión; no se fuerza un desbordamiento real) |

Los valores L12-L14 dependen de las constantes aún por confirmar por el propietario (diseño §3). Si cambian, solo cambia la constante y el dato del test.

## 4. Entradas inválidas y conversión (M)

| ID | Entrada | Esperado |
|---|---|---|
| E01 | `"1,5"` (coma) | `INVALID_NUMBER` |
| E02 | `" 1.5"`, `"1.5 "` | `INVALID_NUMBER` |
| E03 | `"+1.5"`, `"1e3"`, `"0x10"`, `".5"`, `"5."`, `""` | `INVALID_NUMBER` |
| E04 | `"1.2345"` como cantidad (3 decimales) | `PRECISION_EXCEEDED` |
| E05 | `"1.12000"` como precio (ceros sobrantes) | aceptado: 1,1200 |
| E06 | `"-0"`, `"-0.000"` | 0 |
| E07 | `null` o campo ausente | `INVALID_NUMBER` (no se convierte en 0) |
| E08 | `float` como operando | `FLOAT_NOT_ALLOWED` |
| E09 | `fromJsonNumber(1.11, 4)` | 1,1100 |
| E10 | `fromJsonNumber(0.1 + 0.2, 4)` | `PRECISION_EXCEEDED` |
| E11 | `fromJsonNumber(1.0E+25, 4)` | `OUT_OF_RANGE` |
| E12 | `NAN`, `INF` | `INVALID_NUMBER` |
| E13 | cadena con ceros a la izquierda `"007.500"` | aceptado: 7,500 |
| E14 | cadena muy larga (1 000 dígitos) | `OUT_OF_RANGE` sin consumo anómalo |
| E15 | `format()` de −5, 5, 0, 100, 123456 céntimos | `"-0.05"`, `"0.05"`, `"0.00"`, `"1.00"`, `"1234.56"` |
| E16 | `parse(format(x)) = x` para 10 000 enteros | igual |

## 5. Pruebas que dependen de decisiones fiscales (F) — NO se escriben como contrato todavía

| ID | Depende de | Qué se probaría | Mientras tanto |
|---|---|---|---|
| F01 | D6 | liquidación de uva: total a pagar para 850 € de base con el porcentaje 21 % | se mantiene la prueba preexistente `GrapePurchaseInvoiceApiTest::test_store_computes_totals_from_items` sin tocar (falla hoy) y la caracterización «mapeo de compatibilidad» documentada, no una afirmación fiscal |
| F02 | D6 | qué concepto y signo reciben `grape_purchase` y `harvest_sale` | mapeo de compatibilidad (Restar) en el adaptador, etiquetado como no aprobado |
| F03 | D5 | redondeo por línea frente a por tipo sobre la suma de bases | el motor se entrega por línea; test de compatibilidad con el vigente |
| F04 | D5 | desempate de medio céntimo | cubierto como M26 (mitad hacia fuera); si D5 cambia, se cambian oráculo y constante |
| F05 | fiscal | base de un concepto sobre otro (cascada) | no implementado; si se confirma se añade un nuevo `BaseRef` |
| F06 | fiscal | rectificación por diferencias frente a sustitución | solo negación exacta (M23) |
| F07 | fiscal | tasas y fechas de vigencia admisibles | solo el rango 0–100 % |
| F08 | producto/fiscal | líneas negativas en documentos ordinarios | el motor las admite; la validación de formularios sigue exigiendo cantidad > 0 |
| F09 | producto | borrador «pagado» borrable (`test_destroy_paid_invoice_returns_422`) | sin tocar |

## 6. Reutilización de pruebas de U1

| Prueba U1 | Aplicación a U2 |
|---|---|
| `InvoiceEconomicContractTest` (14) | Se reutiliza como **oráculo de equivalencia**: cada caso se vuelve a expresar contra el motor y se compara. Divergencias en empates se listan como hallazgo, no se ocultan. No se modifica |
| `…half_cent_rounds_away_from_zero_in_both_signs`, `…irpf_line_half_cent_edge` | Directamente M07/M09/M10 |
| `…header_equals_sum_of_lines_for_a_deterministic_pseudo_random_set` | M19 (misma propiedad) |
| `…negated_line_mirrors_the_positive_one…` | M22/M23 |
| `…every_amount_is_expressed_in_whole_cents` | invariante M20 y E15 |
| `…zero_quantity_or_zero_price_yield_zero_amounts` | M12 |
| `…test_large_harvest_quantity_keeps_cent_exactness` | M03/L06 |
| `IssuanceRectificationPaymentContractTest` (13) | NO es del motor: contratos de emisión, rectificación y cobro. Sirven de red de seguridad cuando se adapte el servicio; deben seguir en verde con el adaptador. `…rectified_lines_negate_quantity_and_amounts…` fija que la rectificación niega la cantidad y conserva el precio (comportamiento actual); con negación exacta de importes el resultado es el mismo por la simetría del redondeo (M22) |
| `NumberingRaceTest` | No es del motor. La prueba de diagnóstico se conserva; la de aceptación `Incomplete` pasa a exigible cuando exista el núcleo común de numeración |

Las 6 pruebas preexistentes que fallan en `HEAD` (`MixedInvoiceEditTest`, 2 de `GrapePurchaseInvoiceApiTest`, 3 de `VerifactuServiceTest`) no forman parte del criterio de aceptación de U2 y no se tocan.

## 7. Aceptación de adaptadores (A) — para la unidad posterior, no para el motor

- Con un flujo adaptado, los importes persistidos son los del motor para cualquier carga del cliente: un payload con `subtotal`/`total` manipulados no los altera.
- Un valor fuera de límite produce error de validación visible, no 500 ni recorte de columna.
- `float` de JSON: el flujo API usa `fromJsonNumber`.
- Un documento histórico no se recalcula al abrirse ni al reimprimirse.
- Autorización positiva y negativa por rol en cada flujo adaptado.

## 8. Criterios de cierre de la implementación de U2

1. Todas las M, L y E pasan sin base de datos; 0 omitidas.
2. Guardarraíl estático verde.
3. Prueba de equivalencia con el cálculo vigente: informe de divergencias (cantidad y lista), sin exigir cero.
4. Pint y PHPStan sin errores nuevos en `app/Services/Billing/Economics/`.
5. Ningún archivo de más de 250 líneas ni método de más de 30.
6. `git diff` de `app/` limitado a la carpeta nueva (el motor aún no se conecta a ningún flujo).
7. Informe con qué se ejecutó y qué no; sin afirmar ausencia de regresiones en la aplicación completa.
