# AGRO-BILLING-U3 — Adaptador e integración controlada (informe)

Rama `staging`, 2026-12-18. Etiquetas: **[EJEC]** ejecutado · **[LEC]** leído en código · **[DED]** deducido · **[NV]** no verificable · **[REC]** recomendación · **[ABIERTO]** decisión del propietario.

## 1. Resumen ejecutivo

- Existe un adaptador único y reutilizable (`InvoiceEconomicsAdapter`) que traduce las entradas actuales al motor de U2 y devuelve las mismas claves que `InvoiceService::calculateVatLine/calculateVatTotals`, pero con cadenas decimales exactas. No contiene fórmulas: parsea, delega en `EconomicEngine` y da formato.
- Se conectó a **dos** flujos, ambos **apagados por defecto**: `standard_invoice` (factura estándar del Viticultor, Create/Edit) y `product_sale` (venta de producto: `ProductSaleService`, Create/Edit y albarán rápido). Productor, compra de uva, venta de cosecha y la API móvil de venta de vino **no** se tocan.
- El selector es una lista en `config/billing.php` leída de `BILLING_ENGINE_FLOWS`. Una lista fija de dos flujos autorizados en el código impide activar los demás aunque figuren en la configuración [EJEC: test del selector].
- Hallazgo de autoridad: `InvoiceItem::booted` recalculaba todo con la fórmula `float` antigua en cada `save()`. Sin un cambio mínimo en el modelo, el cálculo nuevo habría sido sobrescrito. Se añadió un marcador no persistente y no rellenable (`economicsPrecomputed`) que solo activa `InvoiceService::persistLine` cuando el flujo está seleccionado.
- Todos los flujos validados siguen en verde. Los 6 fallos preexistentes siguen visibles y no se atribuyen a U3.
- **No hay bloqueantes abiertos para el estado actual (motor apagado). Sí hay requisitos antes de activar el motor en datos reales (§20).**

## 2. Estado inicial y final de Git

| | Inicial | Final |
|---|---|---|
| HEAD | `111dd555` | `36b7a256` + commit documental de este informe (ver §19) |
| Rama | `staging` | `staging` (sin cambio) |
| Seguimiento | solo archivos sin versionar ajenos (`.atl/`, `docs/seguridad/`, tests sin versionar de otras unidades, etc.) | los mismos ajenos siguen sin versionar; intactos |

Sin push, merge, amend, `git clean`, cambio de rama ni `git add` generalizado. El Pint ejecutado sobre carpetas enteras reformateó por error 12 archivos ajenos; se restauraron uno a uno con `git checkout -- <archivo>` y se comprobó que el diff final solo contiene archivos propios.

## 3. Revisión final de U2 antes de conectar

Revisor: subagente de contexto nuevo, solo lectura. Es el mismo tipo de modelo que el autor, **no una auditoría externa** [LEC del informe del revisor].

- Resultado: 0 bloqueantes, 2 importantes, 4 menores. Fuzz de 30 000 casos con semilla fija frente a un oráculo Python: 0 discrepancias. Sin float fuera de `JsonNumber`.
- Importantes (constructores públicos construidos a mano): `DocumentTotals` no validaba límites de documento, `lineCount` ni forma del desglose, y con desglose vacío dejaba `added/subtracted` libres; `LineResult` no validaba las filas `TaxAmount` (base distinta de la de la línea, importe no coherente con la tasa).
- Menores: `format` aceptaba escalas negativas o enormes; `multiply` aceptaba cualquier código y un máximo no positivo; `negateDecimalString` no aplicaba el límite de longitud.
- Corregido en un commit independiente (**`e190f251`**, no se modificó `111dd555`): 10 tests nuevos, 9 en rojo antes del cambio, 163 en verde después (57 688 aserciones) [EJEC]. PHPStan sin errores.
- No verificado por el revisor: JsonNumber con oráculo, consumidores, tests con base de datos.

## 4. Arquitectura implementada

```text
Livewire / Servicio de flujo
   → InvoiceService::calculateVatLine|calculateVatTotals(…, $flow)
        ├─ $flow nulo o no seleccionado → fórmula antigua (float), sin cambios
        └─ seleccionado → InvoiceEconomicsAdapter → EconomicEngine (U2)
   → InvoiceService::persistLine(…, $flow) → InvoiceItem (observer saltado solo si seleccionado)
```

Responsable de cada cálculo (§10 del encargo):

| Cálculo | Responsable con motor apagado | Con motor seleccionado |
|---|---|---|
| Línea (flujos autorizados) | `InvoiceService::calculateVatLine` (float) | Adaptador → `EconomicEngine::calculateLine` |
| Cabecera (flujos autorizados) | `InvoiceService::calculateVatTotals` (suma de líneas, float) | Adaptador → `EconomicEngine::totals` |
| Importes persistidos de línea | `InvoiceItem::booted` (`saving`) **sobrescribe** la línea en `create()` | No se ejecuta: importes del motor intactos |
| Productor (`ProducerInvoiceService`) | `calculateVatLine` antiguo + `withoutEvents` | **Sin cambio** (no autorizado) |
| Compra de uva / venta de cosecha | `calculateIrpf*` y observer | **Sin cambio** (D5/D6) |
| API `Api\Winery\InvoiceController` (venta de vino móvil) | `round()` propio en el controlador | **Sin cambio**; ver §20 |

[LEC] `InvoiceItem::booted` ya no recalcula únicamente cuando `economicsPrecomputed` es `true`; ese campo no es `fillable`, no va en `$attributes` y solo lo escribe `persistLine`.

## 5. Adaptador creado

`app/Services/Billing/` (capa Laravel, separada de `Economics/`, que sigue sin dependencias del framework):

| Clase | Responsabilidad |
|---|---|
| `InvoiceEconomicsAdapter` (179 líneas) | Conversión de entradas, impuesto IVA como concepto explícito, formato de salida, errores |
| `BillingEngineSelector` | Interruptor temporal; solo `standard_invoice` y `product_sale` son activables |
| `EconomicInputException` (`RuntimeException`) | Error de validación visible (mensaje en español, `errorCode`, `field`) |
| `config/billing.php` | `engine_flows` desde `BILLING_ENGINE_FLOWS`; vacío por defecto |

Reglas de conversión: cadena → exacta (se admite `trim`); entero → cadena; `float` → solo si `JsonNumber` confirma que es exacto a esa escala (`0.1+0.2` se rechaza); `null`/`''` → 0 (misma semántica que la fórmula antigua); cualquier otro tipo → `INVALID_NUMBER`. Cantidad, precio y descuento negativos → `NEGATIVE_NOT_ALLOWED` (el motor sigue pudiendo representar negativos). `effective_tax_rate` es un dato derivado de visualización que se calcula con `FixedPoint::multiply` y `Rounding::divide`, no es un importe.

Errores: los códigos de validación se convierten en `EconomicInputException` con prefijo `Línea N:` y campo `items.N.campo`. Los técnicos (`INTEGER_OVERFLOW`, `INVARIANT_VIOLATED`) se registran y se relanzan sin traducir. **Nunca se recurre al cálculo antiguo.** La única excepción de captura está en `calculateVatTotalsForDisplay`, que solo alimenta los totales en vivo de la pantalla (devuelve ceros mientras el usuario escribe un valor inválido); el guardado nunca la usa.

## 6. Consumidores autorizados

| Flujo | Archivos | Cambio |
|---|---|---|
| `standard_invoice` | `Viticulturist\Invoices\Create`, `Edit` | pasa el flujo, `persistLine`, totales de pantalla |
| `product_sale` | `ProductSaleService`, `ProductSale\Create`, `Edit`, `Traits\WithQuickInvoiceModal` | idem; ayudante `scaleAmount` para regalo sin float; el albarán rápido pasa cantidad y precio como cadenas |

## 7. Archivos modificados (commit `36b7a256`, 16 archivos, +1039 −63)

Código: `InvoiceService`, `ProductSaleService`, `InvoiceItem`, 5 componentes Livewire, 3 clases nuevas y `config/billing.php`. Tests: `InvoiceEconomicsAdapterTest` (19), `ProductSaleEngineIntegrationTest` (9), `StandardInvoiceEngineIntegrationTest` (11), `QuickInvoiceEngineIntegrationTest` (4). `InvoiceService.php` queda en 348 líneas (ya tenía 305 antes; por encima del objetivo de 250 desde antes; no se refactoriza por la métrica).

## 8. Fronteras de precisión

| Punto | Estado con el motor seleccionado |
|---|---|
| Propiedades Livewire (`items.*`) | Cadenas del navegador: exactas. Los enteros y flotantes que ya vengan como número JSON se aceptan solo si son exactos. Un `float` que ya perdió precisión se rechaza, no se "recupera" |
| Validación `numeric` | **Desajuste [EJEC en adaptador]**: `numeric` acepta `1e3`, `.5`, `+5`, 5 decimales de precio o 4 de cantidad; el adaptador los rechaza con mensaje visible. Debe alinearse en las reglas antes de activar (§20) |
| Casts de `InvoiceItem` | `decimal:3/4/2/3`: compatibles con la salida de 2 decimales del motor |
| Mutators | No hay |
| Persistencia | Cadena decimal exacta → columna `decimal`. [EJEC] lectura con `DB::table` devuelve exactamente `3.010`, `0.340`, etc. |
| Regalo (`is_gift`) | `scaleAmount` devuelve `'0.00'` sin pasar por `float`; la ruta antigua conserva `round(x*0,3)` |
| Stock | `ProductStockService::moveOnCreate` recibe `(float) $qty`: **pérdida preexistente e idéntica a la ruta antigua**; la cantidad de la línea se guarda exacta |
| Pantalla | Los getters de totales castean a `float` explícitamente (solo visualización) |
| PDF / serialización | No auditados en U3 [NV]; leen las columnas persistidas |
| Observer | Saltado solo en el flujo seleccionado |

## 9. Mecanismo de selección

Desactivado por defecto; decisión exclusivamente de servidor (configuración y variable de entorno); sin dato de cliente ni de rol; los componentes pasan constantes. Para pruebas: `config(['billing.engine_flows' => ['product_sale']])`. Un valor malformado (cadena, no lista) se trata como apagado. **Retirada futura:** cuando todos los tipos hayan migrado y su periodo de estabilidad haya pasado, borrar `BillingEngineSelector`, `config/billing.php`, el parámetro `$flow`, `persistLine` y la rama antigua de `InvoiceItem::booted` (U15 del plan). Mientras tanto, cualquier flujo nuevo debe añadirse a `AUTHORIZED` con autorización expresa.

## 10. Comparación antiguo frente a nuevo (datos sintéticos, semilla 20261219) [EJEC]

Generador Python `Decimal` independiente; 6 000 documentos de 1 a 8 líneas (40 % ordinarios, 25 % con empates, 25 % fraccionarios grandes, 10 % extremos) y IVA de 0, 4, 5,5, 7,5, 10, 12,35 y 21 %.

| Resultado | Cifra |
|---|---|
| Documentos aceptados por el adaptador | 3 859 (17 225 líneas) |
| Discrepancias adaptador frente al oráculo (líneas y cabeceras) | **0** |
| Líneas donde coincide el cálculo antiguo | 17 177 |
| Líneas donde el antiguo diverge | 48 (0,28 %), diferencia máxima 2 céntimos |
| Documentos rechazados por el adaptador | 2 141 |

| Clasificación | Casos | Explicación |
|---|---|---|
| Diferencia por redondeo | 48 | Todas con un empate exacto en algún paso: el `float` antiguo redondea mal; el motor coincide con el oráculo |
| Limitación de columnas / límite | 2 141 documentos | En los 2 141 el cálculo antiguo habría producido un valor superior al máximo de columna (9 999 999,999); el nuevo lo rechaza con mensaje. Ninguno cabía en la columna |
| Diferencia por precisión | 0 en esta muestra | El `float` antiguo no falló fuera de los empates |
| Diferencia de representación | Persistencia (§12) | El observer antiguo guardaba un subtotal de línea distinto según la ruta |
| Regla fiscal pendiente | No aplica | Solo IVA, sin D5/D6 |
| Error de integración / no explicada | 0 | — |

Limitación: la muestra está sesgada hacia empates y extremos; **no es una tasa de producción**. El motor no se aprueba "por ser nuevo": cada divergencia se contrastó con el oráculo.

## 11. Persistencia [EJEC, MariaDB 10.11.18 aislada]

`sql_mode` del entorno de pruebas: `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION` (un test lo exige estricto). **[NV] El `sql_mode` de producción no está verificado y no se afirma que coincida; sigue siendo requisito de activación.** Verificado: línea máxima `9 999 999,99 €` (826 446,280 × 10,0000 con IVA 21 %) persiste y se lee exacta; 0,001 más se rechaza sin escribir; cantidades fraccionarias y precios de cuatro decimales exactos; cabecera igual a la suma de líneas; rollback completo ante entrada inválida (ni factura, ni líneas, ni stock).

## 12. Compatibilidad histórica y convención de subtotal

- Documentos antiguos: [EJEC] abrir `Edit` con el motor encendido no altera las filas; el adaptador no recalcula ni convierte escalas de ningún documento existente; no se rellena información inexistente.
- Con el motor apagado la ruta es la misma de antes [LEC del diff y tests existentes en verde].
- **Cambio de representación (solo con el motor seleccionado):** en venta de producto, `create()` pasaba por el observer, que guardaba como `subtotal` de línea el importe neto y recalculaba ignorando el regalo, mientras que `update()` (con `withoutEvents`) guardaba el bruto. Con el motor el subtotal de línea es siempre el bruto (coherente con la cabecera `subtotal = gross_subtotal`) y el regalo deja líneas y cabecera a cero. En factura estándar se conserva la convención existente (subtotal de línea = base neta).

## 13. Integridad de existencias

[EJEC] Cantidad fraccionaria `2,500` reserva exactamente 2,5 sin tocar `ProductStockService`; el rechazo por límite o por entrada inválida deja el stock intacto; las 50 pruebas de stock, numeración y reservas siguen verdes. El adaptador no modifica inventario ni contratos de servicios de existencias.

## 14. Seguridad

El servidor decide los importes: el marcador no es asignable en masa ni viene del cliente. [EJEC] Productor, compra de uva y venta de cosecha no cambian aunque el motor figure para otros flujos. Propiedad de recursos, validaciones de lote y de cliente: sin cambios y con sus tests en verde (29 de venta de producto, 39 de factura estándar). Sin pruebas ofensivas ni servicios desplegados.

## 15. Evidencias RED/GREEN

| Grupo | Rojo | Verde |
|---|---|---|
| Endurecimiento de U2 | 9 de 10 fallaban | 163 OK |
| Adaptador y selector | La primera ejecución quedó colgada (clase inexistente) y **no capturé un rojo limpio**; después, 2 fallos por entradas mal elegidas en mis propios tests (corregidos) | 19 OK |
| Marcador anti-sobrescritura | Mutación: forzar `economicsPrecomputed = false` → 2 fallos (importes del motor sobrescritos; regalo) | 9 OK restaurado |
| Albarán rápido | 2 errores `EconomicInputException` no capturada | 4 OK |

## 16. Resultados de regresión [EJEC] (un proceso cada vez, contenedor propio, sin paralelo)

| Grupo | Resultado |
|---|---|
| U2 `tests/Unit/Services/Billing` | 163 OK, 57 688 aserciones |
| Adaptador + `InvoiceEconomicContractTest` + `InvoiceServiceTest` | 41 OK |
| `tests/Feature/Billing` (13 de U1 + 24 nuevos) | 37 OK |
| Factura estándar (`Viticulturist/Invoices`) | 39 OK |
| Venta de producto (`Winery/Billing/ProductSale`) | 29 OK |
| Stock, numeración, snapshots | 50 OK |
| Compra de uva (`Winery/Billing/GrapePurchase`) | 23 OK |
| Venta de cosecha (web, API y stock) | 36 OK |
| API venta de vino | 14 OK |
| Factura del Productor | 63 ejecutados, 1 fallo (`MixedInvoiceEditTest`, preexistente) |
| Seis fallos preexistentes de HEAD | Siguen: 1 error + 5 fallos en `MixedInvoiceEditTest`, `GrapePurchaseInvoiceApiTest` y `VerifactuServiceTest`. **No son de U3 y no se resolvieron ni se investigaron** |
| Banco de concurrencia (`NumberingRaceTest`, base `agro365_concurrency` de mi contenedor) | 6 ejecutados: 5 OK, **1 Incomplete** (rectificación concurrente, pendiente conocido, sin modificar) |

No ejecutado: suite completa; `InventoryRaceTest` (no cambia el inventario); PDF; clientes móviles.

## 17. Calidad estática [EJEC]

Pint sin pendientes en los 30 archivos propios; `php -l` limpio; `git diff --check` limpio; PHPStan sin errores en `app/Services/Billing`, `InvoiceService`, `ProductSaleService`, `InvoiceItem` y los componentes tocados, sin exclusiones nuevas. Un primer PHPStan sobre `Invoices\Harvest\Index.php` mostró 5 errores de un archivo no modificado (preexistentes, fuera de alcance).

## 18. Revisión independiente de U3

Subagente de contexto nuevo, solo lectura, sin base de datos (la leyó y ejecutó scripts PHP puros con ~90 entradas contra el adaptador). Mismo tipo de modelo que el autor; **no es auditoría externa**.

- **Importante (corregido):** en el albarán rápido el cálculo estaba fuera del `try`, de modo que una entrada como `1e3` habría producido un error 500. Ahora se captura y muestra un aviso; 4 tests nuevos.
- **Menores corregidos:** género gramatical de los mensajes ("el campo cantidad…"); getters de pantalla tipados `float` ahora con conversión explícita.
- **Menores aceptados y documentados:** desajuste entre `numeric` y el adaptador (§8); `tax_id` fuera de la colección se trata con IVA 0 como la ruta antigua, que debe decidirse antes de activar; el índice de error se reindexa (`Línea N` es la posición, no la clave); el marcador `economicsPrecomputed` en una instancia ya guardada la dejaría sin recalcular (ningún código lo hace hoy).
- Verificado por lectura y ejecución: selector, ausencia de recurso silencioso, marcador no asignable, ausencia de fórmulas en el adaptador, rutas de otros flujos intactas.
- Limitaciones: no ejecutó los tests de integración ni vio el render de las vistas; huecos señalados (modal rápido, `Edit` de venta de producto con stock) cubiertos en parte por los tests nuevos.
- **Revisión proporcional de las correcciones posteriores:** ver §18-bis.

## 18-bis. Revisión proporcional del diff posterior al dictamen

Mismo revisor, sobre el commit `36b7a256`, solo lectura, sin ejecutar tests ni usar base de datos. **Sin bloqueantes; el importante queda resuelto** (el cálculo del albarán rápido está dentro del `try`, no deja estado a medias y con el motor apagado el `catch` es inalcanzable; mensajes y casts de pantalla correctos; el test nuevo cubre el hallazgo y no fija nada incorrecto).

Dos menores aceptados, no corregidos en U3:
- Un error técnico (`INTEGER_OVERFLOW`, `INVARIANT_VIOLATED`) durante el cálculo del albarán rápido no se captura y daría un error 500, mientras que un error en la transacción da un aviso genérico. Es una excepción técnica y esperada visible, no de validación. [REC] capturarla con mensaje genérico en la unidad siguiente.
- Huecos del test del modal: no asevera el texto del aviso ni que el modal sigue abierto, no compara importes con el motor apagado y no cubre regalo ni impuesto nulo.

Limitación: el revisor no ejecutó los tests; los resultados de ejecución son los de §16.

## 19. Documentación versionada y hashes

| Commit | Contenido |
|---|---|
| `e190f251` | `fix(billing): endurecer los constructores publicos del motor economico` (U2) |
| `7e009253` | `docs(billing): versionar arquitectura contratos y plan de migracion` (14 documentos de `odd/tasks/agro-billing-*`) |
| `36b7a256` | `feat(billing): integrar motor economico mediante adaptador controlado` |
| siguiente | `docs(billing): documentar la unidad U3 de integracion controlada` (este informe, plan y catálogo) |

Revisión previa al commit documental: sin secretos, credenciales, correos ni datos reales; sin rutas personales; no están ignorados por `.gitignore`. Se añadió una nota de estado al informe de U1 (decía "sin commit"). Ninguna otra pieza queda obsoleta; los demás documentos son registros fechados. **Numeración:** `AGRO-BILLING-U3` de este encargo no es la U3 del plan de migración (allí U3 = pertenencia y Policy); corresponde a una parte de U2/U12 del plan y queda anotado en el plan. Las decisiones pendientes siguen como pendientes.

## 20. Limitaciones y requisitos pendientes para activación real

1. **`sql_mode` de producción [NV]** y datos históricos con tercer decimal distinto de cero [NV].
2. **Alinear las reglas de formulario con las escalas** (cantidad 3, precio 4, descuento 2, sin notación científica) para que el usuario vea el error en el campo y no un aviso general [REC].
3. **API `Api\Winery\InvoiceController`** (venta de vino móvil) sigue con `round()` propio: activar `product_sale` sin migrarla dejaría dos cálculos distintos para el mismo tipo.
4. **Líneas de venta de producto históricas** guardadas por el observer tienen un subtotal de línea distinto del bruto (§12): decidir si se muestra distinto o se documenta.
5. **`tax_id` inexistente** debe rechazarse en vez de tratarse como 0 % [ABIERTO].
6. **PDF y presentación** de importes en cadena: sin auditar.
7. **Límites de negocio** (9 999 999,99 € por línea, 99 999 999,99 € por documento, 500 líneas): provisionales; confirmar [ABIERTO].
8. **Líneas negativas** en documentos ordinarios: rechazadas por defecto; decisión del propietario [ABIERTO].
9. **D5/D6** (retención y redondeo fiscal) y la compra de uva: sin tocar.
10. El flujo del Productor sigue con la fórmula antigua y el observer; su migración exige su propia autorización.
11. Prueba de rectificación concurrente: sigue `Incomplete`.

## 21. Siguiente unidad recomendada

**U4: migración del flujo de Productor y de la API móvil de venta de vino al mismo adaptador, y alineación de las reglas de formulario**, antes de activar nada en datos reales. Razón: la mayor parte del riesgo que queda en U3 es la coexistencia de varios cálculos para el mismo tipo; cerrar esa coexistencia y las reglas de formulario reduce el riesgo más que añadir funcionalidad. La numeración común y la emisión pueden ir en paralelo porque no dependen del cálculo. No iniciar activación, ni compra de uva ni venta de cosecha hasta cerrar D5/D6.

## 22. Qué debes aprender de esta implementación

1. **Un cálculo nuevo no manda si hay otro código que lo vuelve a calcular después.** El observer del modelo habría anulado en silencio el motor; encontrarlo exigió seguir el dato hasta el guardado.
2. **Los interruptores se diseñan para que fallar sea ruidoso:** si el motor está seleccionado y falla, el usuario ve el error; no se vuelve al cálculo antiguo.
3. **Una lista fija de flujos autorizados en el código protege más que una configuración abierta:** un error de configuración no puede encender un flujo que nadie ha revisado.
4. **Una revisión independiente se amortiza:** encontró un 500 real (el albarán rápido) que mis tests no cubrían porque no pensé en esa vía de entrada.
5. **Una mutación que sobrevive o que se detecta dice qué protege cada test:** apagar el marcador rompió justo los tests que debían romperse.
