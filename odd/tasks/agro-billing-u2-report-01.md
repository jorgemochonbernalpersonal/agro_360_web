# AGRO-BILLING-U2 — Informe de implementación del motor económico

Fecha: 2026-12-18. Rama `staging`. HEAD de partida `359b3249`. Etiquetas: [EJEC] ejecutado, [LEC] leído, [DED] deducido, [NV] no verificable, [ABIERTO] decisión pendiente.

## 1. Resumen ejecutivo
Existe un motor económico reutilizable de aritmética entera de precisión fija en `app/Services/Billing/Economics/` (13 archivos, 648 líneas, sin dependencias de Laravel). No usa `float` ni `bcmath`, convierte las entradas de forma exacta, previene los desbordamientos antes de multiplicar y rechaza con error explícito lo que excede los límites. No está conectado a ningún flujo. 153 tests propios (56 247 aserciones) en verde sin base de datos; 0 discrepancias frente a un oráculo `Decimal` independiente en 150 000 líneas y 3 000 documentos; revisión independiente sin bloqueantes (un defecto latente corregido). Los 14 + 13 tests de U1 siguen en verde. D5 y D6 siguen pendientes y no bloquean el motor.

## 2. Arquitectura implementada
Namespace `App\Services\Billing\Economics`. Clases `final`, inmutables, sin estado ni constructor en el motor; `declare(strict_types=1)`. Los enteros son escalas fijas: cantidad en milésimas, precio en diezmilésimas, porcentaje en centésimas, importes en céntimos. El motor no conoce tipos de documento, roles, Eloquent, Livewire ni fiscalidad. Cada archivo ≤ 250 líneas y cada método ≤ 30 (lo comprueba un test).

## 3–4. Archivos y responsabilidades
| Archivo | Responsabilidad |
|---|---|
| `FixedPoint` | `parse`, `format`, `negateDecimalString`, `add/subtract/negate/multiply` con comprobación previa, `assertInt` |
| `JsonNumber` | único contacto con `float` (frontera JSON); ida y vuelta con `sprintf('%.nF')` |
| `Rounding` | única política de redondeo: mitad hacia fuera de cero, simétrica |
| `BillingLimits` | todas las constantes (técnicas, de persistencia, de negocio) |
| `BillingArithmeticException` | `errorCode` estable (`$code` de PHP es entero), `field`, `context` |
| `TaxKind`, `TaxEffect`, `TaxConcept`, `TaxAmount` | concepto explícito (IVA, retención, compensación agraria, otro; sumar/restar; tasa; código opaco) y su importe sobre una base |
| `LineInput`, `LineResult`, `DocumentTotals` | valores inmutables; `negate()`, `toDecimalStrings()`; invariantes en el constructor |
| `EconomicEngine` | `calculateLine()` y `totals()` |

Desviaciones respecto al diseño: se añadieron `Rounding` (aislar la política de D5), `JsonNumber` (aislar el único `float` para que el guardarraíl sea estricto en el resto) y `TaxAmount`; los constructores reciben enteros escalados y hay constructores con cadenas (`fromStrings`, `fromString`); el código de error `INVARIANT_VIOLATED` es nuevo; `fromJsonNumber` vive en `JsonNumber`, no en `FixedPoint`.

## 5. Contrato económico implementado
bruto = Q×P → subtotal = redondeo(bruto/10⁵) → descuento = redondeo(subtotal×d/10⁴) → base = subtotal − descuento → cuota_i = redondeo(base×tasa_i/10⁴) (misma base, sin cascada) → total = base + ΣSumar − ΣRestar. Cabecera = suma exacta de líneas más desglose por (tipo, código, tasa, efecto), ordenado de forma determinista. Exención = IVA 0,00 con código; sin impuesto = lista vacía. El motor no decide qué concepto aplica ni su signo. Un documento sin líneas devuelve ceros (la exigencia de ≥ 1 línea es validación de formulario).

## 6. Límites y desbordamientos [EJEC]
| Capa | Valor |
|---|---|
| Técnico | bruto ≤ 10¹⁴ − 1 (`GROSS_OVERFLOW`, comprobado antes de multiplicar con `intdiv`; exacto: aceptado 10 000 001 × 9 999 999, rechazado 10 000 000 × 10 000 000); operandos < 10¹⁰; cadenas ≤ 64 caracteres y ≤ 18 dígitos significativos |
| Persistencia | línea `decimal(10,3)` → 999 999 999 cts; cabecera `decimal(12,3)` → 99 999 999 999 cts [LEC migración] |
| Negocio (provisional) | línea 9 999 999,99 € aplicada a subtotal, descuento, base, cada cuota, sumas añadida/restada y total; documento 99 999 999,99 € (todos los importes y filas del desglose); 500 líneas |
Discrepancia documentada: el límite de línea de negocio coincide con la columna (sin discrepancia); el de cabecera de negocio es 10× más estricto que la columna y prevalece (`min()`). Con IVA 21 % el subtotal máximo es 8 264 462,80 €. Plataforma: se exige entero de 64 bits (`PHP_INT_SIZE` 8, comprobado en un test); el entorno local es PHP 8.4.22 de 64 bits. Los límites no se activan en ningún flujo.

## 7. Política de redondeo
Una sola función (`Rounding::divide`), mitad hacia fuera de cero, simétrica; protegida frente a `PHP_INT_MIN` y suma desbordante. No se presenta como decisión fiscal: si D5 la cambia, se cambia ahí y en el oráculo [ABIERTO D5].

## 8. Ejemplos (esperados calculados por `Decimal`, no por el motor)
33,330 × 1,1100, IVA 21 % → 37,00 / 0 / 37,00 / 7,77 / 44,77. 1250,500 × 0,4325, 5 %, IVA 10 % → 540,84 / 27,04 / 513,80 / 51,38 / 565,18. Base 3,35 con retención 19 % → cuota 0,64, total 2,71. 3 × (0,333 × 1, IVA 21 %) → 0,99 / 0,21 / 1,20. 826446,280 × 10 con IVA 21 % → total 9 999 999,99 (válido); 826446,281 → `LINE_LIMIT_EXCEEDED`. 9999999,999 × 999999,9999 → `GROSS_OVERFLOW`.

## 9. Evidencias RED/GREEN [EJEC]
| Grupo | RED (antes de implementar) | GREEN |
|---|---|---|
| A. Conversión, formato, aritmética segura, `JsonNumber` | 48 tests, 48 errores (clases inexistentes) | 48 OK |
| B. Cálculo de línea y límites | 105 tests, 56 errores | 105 OK |
| C. Cabecera, propiedades, oráculo, guardarraíl, equivalencia U1 | 141 tests, 20 errores | 141 OK |
| Correcciones de la revisión | 153 tests, 1 fallo (guardarraíl de tamaño detectó `parse` > 30 líneas) | 153 OK |
Mutaciones propias (7, sobre el código real, restauradas): redondeo, frontera de bruto, base de la cuota, comprobación de documento, de línea, constante `GROSS_MAX` y signo del redondeo; las 7 detectadas (la de `GROSS_MAX` solo tras añadir un test de frontera exacta, que antes no existía).

## 10. Pruebas generativas [EJEC]
Semilla 20261218. Generador `tests/Unit/Services/Billing/Fixtures/generate_oracle_cases.py` (Python `Decimal`, redondeo mitad hacia arriba sobre el valor absoluto). Mezcla deliberada: 40 % ordinarios, 25 % empates, 10 % negativos, 15 % cerca de los límites, 10 % enormes. **Sesgada hacia casos límite: no estima la frecuencia de errores en producción.** Se versionan 2 500 líneas y 250 documentos (≈ 570 KB); la ejecución grande fuera del repositorio fue de 150 000 líneas y 3 000 documentos: 0 discrepancias (121 811 válidas, 28 189 rechazadas con el código esperado; 2 908 documentos válidos y 92 rechazados por límite). Memoria máxima 10 MB. Además la revisión independiente ejecutó 60 000 casos propios con otro generador y `Fraction`: 0 discrepancias. El prototipo de Python de U2-PREP no sustituye esto: se ejecutó el PHP real.

## 11–12. Comparación con el cálculo anterior y divergencias [EJEC]
Comparado con `InvoiceService::calculateVatLine` (51 237 casos de 0 o 1 concepto de suma) y `calculateIrpfLine` (9 614), sin modificarlos:
| Clase | VAT | Retención |
|---|---|---|
| Idénticos | 49 488 | 9 356 |
| Divergentes (1 a 2 céntimos) | 1 749 (3,4 % de una muestra con 25 % de empates) | 258 |
| Error del nuevo motor | 0 | 0 |
| Diferencia por aritmética exacta (el `float` redondea mal un empate; el nuevo motor coincide con el oráculo) | 1 749 | 258 |
| Diferencia por política de redondeo | 0 (ambos mitad hacia fuera de cero) | 0 |
| Comportamiento ambiguo / decisión fiscal | 0 | 0 |
| Sin explicar | 0 (en cada divergencia hay un empate exacto en algún paso) | 0 |
El máximo de 2 céntimos es el arrastre de 1 céntimo del subtotal a base, cuota y total [DED]. El porcentaje no es una tasa de producción. Los 14 contratos económicos de U1 se re-expresaron contra el motor (`U1ContractEquivalenceTest`, 11 tests) y coinciden; los originales siguen verdes sin modificar.

## 13. Regresiones [EJEC]
Contenedor propio `agro_billing_u1_db` (puerto 3392; lo arranqué yo y lo detendré), no el de otras sesiones.
| Suite | Resultado |
|---|---|
| `tests/Unit/Services/Billing` (U2), configuración sin BD | 153 OK |
| `tests/Unit/Services/Billing`, `phpunit.xml` del proyecto (BD 3392) | 153 OK |
| `InvoiceEconomicContractTest` (U1) | 14 OK |
| `tests/Feature/Billing` (U1) | 13 OK |
| `tests/Concurrency/NumberingRaceTest` | 6 omitidas (no se configuró la base de concurrencia en esta ejecución). La prueba `Incomplete` de rectificación concurrente se conserva sin tocar, pero **no se ejecutó en U2** |
Fallos: 0. Errores: 0. Preexistentes: los 6 de `HEAD` (`MixedInvoiceEditTest`, 2 de `GrapePurchaseInvoiceApiTest`, 3 de `VerifactuServiceTest`) no se ejecutaron ni se atribuyen a U2. No se ejecutó la suite completa: el motor no está conectado a nada, así que no hay consumidor que pueda regresar.

## 14. Calidad estática [EJEC]
Pint: sin cambios pendientes (23 archivos). PHPStan con la configuración del proyecto sobre `app/Services/Billing`: sin errores, sin exclusiones nuevas. `php -l` limpio. `git diff --check` limpio. `git status` en `app`, `database`, `routes`, `config`: solo la carpeta nueva.

## 15. Revisión independiente
Mecanismo: un subagente de contexto nuevo (sin mi conversación), con instrucción de solo lectura, que escribió sus propios scripts fuera del repositorio. Limitación: es el mismo modelo que yo, no un humano ni otro modelo; no es una auditoría externa. No leyó a fondo todos los tests.
Hallazgos: sin bloqueantes. 60 000 casos propios con `Fraction`: 0 discrepancias; 76 mutantes: 55 detectados y 21 no (la mayoría equivalentes). Defectos:
- IMPORTANTE (latente, corregido): `FixedPoint::parse` saturaba a `PHP_INT_MAX` si quien llama pedía más de 18 dígitos; no era alcanzable por el motor (máximo 10). Ahora `OUT_OF_RANGE`, con tests dedicados.
- MENOR (corregidos): `LineResult` construido a mano no imponía los límites ni validaba `taxes`; el código de concepto UTF-8 inválido fallaba tarde con `JsonException` (ahora se valida en el constructor: 1–32 caracteres ASCII imprimibles sin espacios).
- MENOR (huecos de tests, cubiertos): límite de cada importe con el campo informado, frontera de operandos, longitud 63/64/65, filas del desglose con cabecera que se compensa, invariantes de `DocumentTotals`.
- Sin cambio, por diseño: `DocumentTotals` con desglose vacío no comprueba `added`; `fromJsonNumber(0.10000000000000001, 3, 7)` acepta lo que es el mismo `double` que 0,1.
No repetí la revisión tras las correcciones: la verifiqué con mis tests y las ejecuciones anteriores.

## 16. Decisiones fiscales pendientes
Intactas: las 17 preguntas (`agro-billing-fiscal-brief-01.md`), compra de uva (D6), venta de cosecha, redondeo definitivo (D5), requisitos documentales sin VeriFactu. El motor no contiene ninguna regla fiscal.

## 17. Limitaciones
- Límites de cabecera y de líneas: propuestas provisionales; sin datos reales [NV].
- `sql_mode` de producción: sin confirmar [NV]. El motor valida antes de persistir.
- Datos históricos con tercer decimal distinto de cero: sin consultar [NV]. La rectificación de históricos debe usar `negateDecimalString`.
- `NumberingRaceTest` no se ejecutó (omitida).
- El guardarraíl estático es léxico: detecta `/`, literales `float`, `round()` y similares, no toda semántica.
- Las 2 500 + 250 muestras versionadas son una fracción; la ejecución de 150 000 vive fuera del repositorio (se regenera con el generador y la semilla).
- Rendimiento no medido más allá de 150 000 líneas en unos segundos.
- Los constructores públicos de `LineResult`/`DocumentTotals` permiten construir valores manualmente (con invariantes).

## 18. Dependencias y recomendación de la siguiente unidad
Recomendación: **U3, adaptador de cálculo en `InvoiceService`**, para los flujos de factura estándar y venta de producto únicamente: sustituir el cálculo `float` por llamadas al motor detrás de un interruptor, con el mapeo de compatibilidad, `fromJsonNumber` en la API, mensajes de validación de límite visibles, máximos coherentes en los traits `With*FormRules` y eliminación posterior de las otras dos copias de la fórmula (`InvoiceItem::booted`, controlador de compra de uva, esta última fuera de alcance hasta D6). Razón: es la que reduce el riesgo real (tres copias divergentes con `float`) y no depende de decisiones fiscales; la numeración común puede ir después o en paralelo. Antes del primer uso real necesita del propietario: confirmación de los límites, alcance del límite de línea (todos los importes o ampliar columnas), líneas negativas en documentos ordinarios y `sql_mode` de producción. Compra de uva y venta de cosecha esperan a D6.

## 19. Qué debo aprender de esta implementación
1. En PHP, un entero que desborda se convierte en `float` sin avisar: se comprueba antes con una división entera exacta.
2. Un parámetro que elige quien llama (aquí cuántos dígitos acepta `parse`) puede romper una garantía que el motor cumple por sus propios usos; hay que proteger la API, no solo el uso actual. El revisor lo encontró.
3. Los esperados de un test deben salir de otro mecanismo (aquí Python `Decimal`); si no, el test solo comprueba que el código se parece a sí mismo.
4. Un test que sobrevive a una mutación es un test que falta: la constante `GROSS_MAX` ±1 no estaba cubierta hasta que se probó.
5. La divergencia con el cálculo anterior no es un fallo del nuevo motor: es el `float` redondeando mal los empates; hay que clasificarla, no ocultarla ni «arreglarla» en el código antiguo.
