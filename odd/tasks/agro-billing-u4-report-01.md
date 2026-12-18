# AGRO-BILLING-U4 — Productor, API móvil de venta de vino y validaciones reutilizables (informe)

Rama `staging`, 2026-12-18. Etiquetas: **[EJEC]** ejecutado · **[LEC]** leído en código · **[DED]** deducido · **[NV]** no verificable · **[REC]** recomendación · **[ABIERTO]** decisión del propietario.

## 1. Resumen ejecutivo

- El flujo del Productor (`producer_sale`) y la API móvil de venta de vino (`product_sale`, facturas planas con subtotal y tipo) calculan ahora con el mismo `InvoiceEconomicsAdapter` cuando su flujo está seleccionado. **El motor sigue apagado por defecto y no se activó en datos reales.**
- No se escribió ninguna fórmula económica nueva. Lo nuevo es traducción de entradas (`flat()` para documentos planos), validación y orquestación.
- Las reglas de formulario de cantidad, precio y descuento se centralizaron (`EconomicDecimal` + `EconomicItemRules`) y los tres consumidores de formulario más el Productor las usan; con el motor apagado conservan exactamente las reglas antiguas.
- `tax_id` inexistente o fuera del catálogo del usuario se rechaza con el motor encendido; el 0 % explícito sigue siendo legítimo.
- Revisión independiente: 0 bloqueantes, 2 importantes (datos antiguos; son requisitos de activación, no defectos de código), menores corregidos.
- Quedan los 6 fallos preexistentes sin atribuir a U4 y la prueba `Incomplete` de rectificación concurrente.

## 2. Git

| | Inicial | Final |
|---|---|---|
| HEAD | `c9abb69b` | commit documental de este informe (ver §19) |
| Rama | `staging` | `staging` (sin cambio) |

Sin push, merge, amend, `git clean`, `checkout`/`restore`/`reset` sobre el árbol principal ni `git add` generalizado. Pint se ejecutó solo sobre listas explícitas de archivos propios. Se creó un worktree desechable en el scratchpad para intentar un RED sobre el código de partida; no arrancaba (el autoload de `vendor` apunta al repositorio principal), se retiró quitando primero la unión de `vendor` (solo el enlace; `vendor` quedó intacto) y después el worktree. Los archivos sin versionar ajenos siguen intactos.

## 3. Correspondencia entre las unidades del plan y las ejecutadas

| Encargo ejecutado | Plan original (`agro-billing-migration-plan-01.md`) | Contenido |
|---|---|---|
| U1 | U1 | Pruebas de contrato (sin cambios en `app/`) |
| U2 | U2 | Motor económico de precisión fija |
| U3 | parte de U2/U12 (12a `wine_sale`, 12e estándar) | Adaptador y dos consumidores web |
| U4 (este) | parte de U12 (12a completa con la API; 12d `producer_sale` solo en lo económico) | Productor, API móvil, validaciones |
| — | U3 del plan (pertenencia y Policy), U4 del plan, U5–U11, U13–U15 | No ejecutadas |

No se renombraron documentos ni unidades históricas.

## 4. Flujos incorporados y matriz de consumidores

| Consumidor | Flujo seleccionable | Cálculo con motor apagado | Con motor encendido | Estado |
|---|---|---|---|---|
| Factura estándar Viticultor (Create/Edit) | `standard_invoice` | antiguo | adaptador | U3 + reglas U4 |
| Venta de producto web (service, Create/Edit, albarán rápido) | `product_sale` | antiguo | adaptador | U3 + reglas U4 |
| **Productor** (`ProducerInvoiceService`, Create/Edit) | `producer_sale` | antiguo | adaptador | **U4** |
| **API móvil venta de vino** (`Api\Winery\InvoiceController`) | `product_sale` | `round()` propio | adaptador (`flat`/`totals`) | **U4** |
| Compra de uva (web y API) | no autorizable | antiguo | — | fuera de alcance (D5/D6) |
| Venta de cosecha (web y API) | no autorizable | antiguo | — | fuera de alcance (D5/D6) |
| Rectificativas, liquidaciones, cobros, presupuestos | — | — | — | fuera de alcance |

**Dependencia web/móvil de `product_sale`:** el mismo identificador gobierna la venta de producto web y la API móvil. Activarlo en producción conmuta ambos a la vez; no existe activación solo web. Los límites del Productor con cosechas: sus líneas de cosecha son ventas de mercancía con IVA en un albarán mixto; no son liquidaciones. Las compras de uva y ventas de cosecha, que sí llevan retención IRPF, siguen en el cálculo antiguo [LEC].

## 5. Componentes reutilizados y creados

Reutilizados: `InvoiceEconomicsAdapter`, `BillingEngineSelector`, `EconomicInputException`, `InvoiceService::calculateVatLine/Totals/ForDisplay`, motor de `Economics/`.

Creados (pequeños): `EconomicDecimal` (regla de validación), `EconomicItemRules` (reglas por flujo), `EconomicInputMessages` (mensajes, extraídos del adaptador para mantenerlo bajo 250 líneas), `WineSaleApiTotals` (orquestación de la API plana: 98 líneas). Métodos nuevos del adaptador: `flat()` (documento plano), `fieldError()` (para la regla). No se añadió ningún servicio monolítico: la API no tiene un servicio propio de cálculo, solo una orquestación de decisiones (¿motor?, ¿faltan campos?, ¿coinciden las líneas?).

**Duplicaciones eliminadas:** las tres copias de las reglas `items.*.quantity/unit_price/discount_percentage` (factura estándar, edición, venta de producto, Productor) pasan por una sola función [LEC]. **Fórmulas antiguas que aún tienen consumidores:** `InvoiceService::calculateVatLine/Totals` (rama antigua), `round()` de la API (rama antigua), `InvoiceItem::booted`, `ProducerInvoiceService` sin motor, compra de uva y venta de cosecha. No se eliminó ninguna. `InvoiceService.php` tiene 352 líneas (348 tras U3): U4 solo añadió 4 líneas (`try/finally` de `persistLine`); la lógica nueva se alojó fuera de él.

## 6. Validaciones y mensajes

Con el motor del flujo seleccionado: cantidad > 0 con 3 decimales, precio ≥ 0 con 4, descuento 0–100 con 2, sin notación científica, sin `+`, sin `.5`, sin dígitos no ASCII, sin negativos; mensaje en el campo (`items.N.quantity`…): «El campo cantidad no es un número válido.», «…tiene más decimales de los admitidos.», «…debe ser mayor que cero.», «…supera el máximo permitido.». Límites de línea, de documento y de 500 líneas los aplica el motor y el usuario los ve como aviso («Línea N: …»). Con el motor apagado: las reglas `numeric|min|max` de siempre, byte a byte [EJEC: tests `lineRules` y `EconomicFormValidationTest`].

El adaptador conserva sus propias garantías aunque el formulario haya validado antes [EJEC].

## 7. Referencias tributarias

- `tax_id` no nulo que no figure en el catálogo del usuario (`Tax` activos o los asignados al usuario por `user_taxes`; el catálogo es global y no tiene propietario individual [LEC]) → `TAX_REFERENCE_INVALID`, nada se guarda [EJEC].
- `tax_id` nulo o vacío → sin fila de impuesto (comportamiento antiguo); **no se interpreta como exención**: la exención con significado propio no está modelada y queda pendiente de la revisión fiscal [ABIERTO].
- Impuesto del 0 % explícito → legítimo, importe de impuesto 0 [EJEC].
- Con el motor apagado un `tax_id` fuera del catálogo sigue tratándose como 0 % (comportamiento antiguo, documentado y cubierto por un test) [EJEC].

## 8. Contrato de la API móvil

- Entrada actual [LEC]: JSON con `subtotal`, `tax_rate`, `total_amount` como `numeric` (el cliente puede mandar número o cadena; si manda número, PHP lo decodifica como `float`). Salida: `InvoiceResource` emite `float` (número JSON). **No se cambió la salida.**
- Con el motor encendido: el servidor es la única autoridad del total; el `total_amount` del cliente se descarta. `subtotal` admite hasta 2 decimales exactos (no se redondea una entrada con tercer decimal); un número JSON solo se acepta si su representación decimal es exacta (`JsonNumber`): `100.5` y `19.99` pasan; `0.1+0.2` y `10.005` dan 422. Nunca se convierte un `float` a cadena como recuperación [LEC].
- Cambios de contrato **solo con motor encendido** (nuevas 422): `subtotal` sin `tax_rate` (la ausencia de tipo no se convierte en exención; mandar `0` explícito); `total_amount` sin `subtotal`; subtotal con más de 2 decimales; tipo con más de 2 decimales también en la edición. Los errores usan el formato existente (`message` + `errors.<campo>`, 422), nunca 500 [EJEC].
- Una petición rechazada no consume número de factura: el cálculo se hace antes de asignarlo [EJEC].
- Edición con motor: recalcula desde las líneas si las hay (y rechaza con 422 si los importes guardados de las líneas no suman lo que calcula el motor), o desde subtotal y tipo guardados si no hay líneas [EJEC].
- **Compatibilidad con el cliente móvil [NV]:** no se inspeccionó el cliente móvil (no autorizado) y no se sabe si envía cadenas o números ni cuántos decimales. Un cliente que calcule en coma flotante y mande p. ej. `19.990000000000002` será rechazado con el motor encendido. **Bloquea la activación de `product_sale` hasta verificarlo.** Transición compatible propuesta [REC]: mientras no se verifique, mantener el motor apagado para este flujo en la API; después, que el cliente envíe cadenas decimales de 2 decimales o redondee antes de enviar, sin necesidad de nueva versión de la API, y reservar `/v2` solo si hay que cambiar la forma de la salida.

## 9. Autoridad económica y `economicsPrecomputed`

Revisado [LEC + EJEC]: es una propiedad pública que no es atributo ni está en `$fillable`; `make()` con ese nombre no la activa; no viaja desde ningún formulario. U4 añadió dos cosas, ambas con tests:

1. `persistLine` restablece el marcador en un `finally`, aunque el guardado falle: no persiste entre operaciones ni se filtra a la línea siguiente.
2. El observador `saving` solo recalcula con la fórmula del modelo si la línea es nueva o cambió una entrada económica (cantidad, precio, descuento, tipo). Antes, **cualquier** `update()` de una línea cargada de la BD (por ejemplo `marketed_harvest_id` en venta de cosecha) recalculaba con `float` y habría pisado importes del motor. Efecto en flujos antiguos [LEC, revisado por el revisor]: un update sin cambio económico ya no «cura» importes obsoletos; los cambios económicos siguen recalculando igual.

Decisión: **el mecanismo sigue siendo adecuado al ampliar consumidores** y no se añadieron marcadores por rol. El Productor crea las líneas con `withoutEvents`, así que el observador ni interviene; no necesita el marcador. Mutación [EJEC]: desactivar la guarda hizo fallar `test_updating_an_unrelated_column…`.

## 10. Selector

`BillingEngineSelector::AUTHORIZED` pasó a `standard_invoice`, `product_sale`, `producer_sale`. Compra de uva y venta de cosecha siguen sin poder activarse aunque aparezcan en `BILLING_ENGINE_FLOWS` [EJEC]. Decide el servidor (constante del código + configuración); ningún dato del cliente interviene. Si el motor está seleccionado y falla, el usuario ve el error: no hay vuelta silenciosa al cálculo antiguo. En la pantalla de totales en vivo se muestran ceros mientras la entrada sea inválida (ya era así en U3).

## 11. Comparación económica [EJEC, datos sintéticos]

**Documentos planos (API):** 20 000 casos, semilla 20261220, oráculo Python `Decimal` independiente (mitad hacia fuera de cero).

| Resultado | Casos |
|---|---|
| Aceptados por el adaptador | 19 066 |
| Discrepancias frente al oráculo | **0** |
| Rechazados | 934 (todos por superar el límite de línea; el oráculo también los marca fuera de límite) |
| Importes distintos del cálculo antiguo (`round(·,3)`) | 13 121 de 19 066 |

Clasificación de las 13 121 diferencias con el cálculo antiguo: **representación/precisión** (antiguo: 3 decimales en `tax_amount` y `total_amount`; motor: céntimos), máximo medio céntimo (0,005). No hay diferencias no explicadas. Un hallazgo propio durante la comparación: el primer `flat()` reutilizaba el límite de dígitos del precio (6) y rechazaba subtotales ≥ 1.000.000 €; se corrigió representando el subtotal como cantidad × 1,0000 y quedó fijado por un test.

**Productor:** el motor es el mismo ya comparado en U3 (6 000 documentos, 0 discrepancias); aquí solo cambia el consumidor. Caso de empate documentado en el test: 3 × 1,0050 con 10 % de descuento: antiguo subtotal 3,01 (el `float` 3,0149999 redondea a la baja), motor 3,02; base 2,71 frente a 2,72; total 3,28 frente a 3,29. Clasificación: **redondeo (empate exacto)**; el motor es el correcto según el contrato (mitad hacia fuera de cero).

**Regalos y significado de `subtotal`:** el Productor guarda en la línea `subtotal` = bruto (convención antigua y del motor para este consumidor) y `tax_base` = base neta; la factura estándar del Viticultor guarda `subtotal` = base neta (U3); la venta de producto, bruto. Siguen siendo tres convenciones. Un consumidor que sume `subtotal` de líneas de tipos distintos suma magnitudes distintas. **Implicaciones para PDF, exportaciones e informes [NV]:** no se auditó el PDF ni ninguna exportación; esas salidas leen los mismos campos, así que los totales de cabecera no cambian de significado, pero las cifras pueden diferir en un céntimo respecto a documentos antiguos en empates exactos. El Productor no tiene regalos.

## 12. Persistencia [EJEC, MariaDB 10.11.18 aislada, modo estricto]

`sql_mode` del contenedor de pruebas: `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION`. Los tests releen de la BD y comparan cadenas (`'121.610'`, `'4.020'`, `'0.570'`): columnas `decimal(10,3/4)`, `decimal(12,3)`, `decimal(5,2)` y casts conservan los valores sin pérdida; la cabecera es la suma de líneas (test con tres líneas de 0,333). Rollback: una línea inválida deja 0 facturas, 0 líneas y stock intacto (Productor); una edición que falla deja líneas, cabecera y reservas como estaban. **`sql_mode` de producción [NV]** y la existencia de importes históricos con escalas distintas siguen siendo requisitos de activación. No se recalculó ningún documento histórico ni se tocó producción.

## 13. Existencias [EJEC]

El adaptador no toca el inventario. Productor: reserva idéntica a la anterior con el motor (lote 100 → 88/12); rollback sin reservas parciales; edición sustituye líneas y re-reserva (96/4); una edición fallida deja 90/10; lote ajeno rechazado con 0 cambios. Un cambio de orden relevante: en `updateInvoice` los totales se calculan **antes** de `cancelAllForEdit`, de modo que un error de entrada ni siquiera toca las reservas (dentro de `withInvoiceLocked` ya había transacción; esto evita trabajo inútil). No se modificaron servicios compartidos de existencias.

## 14. Seguridad y no ampliación de permisos

Sin cambios de permisos, Policies ni scopes. Pertenencia de cliente, dirección y lote del Productor intactas; los tests de `PRODUCER-INVOICE-AUTH-01` pasan también con el motor encendido por entorno (diferencial: `BILLING_ENGINE_FLOWS=producer_sale` sobre `Feature/Producer/Invoices`: 63 tests, solo el fallo preexistente) y los 14 de `WineSaleInvoiceApiTest` con `product_sale` encendido.

## 15. Evidencias RED/GREEN

Mejora frente a U3 [EJEC]: los tests se escribieron antes que el código y se ejecutaron en el árbol real; los fallos son de garantías incumplidas, no de clases inexistentes.

| Grupo | RED (antes de implementar) | GREEN |
|---|---|---|
| Productor | 6 fallos de 15 (importes, impuesto fuera de catálogo, edición fallida, otros flujos) | 15 OK |
| API móvil | 10 fallos de 19 (importes exactos, total del cliente, notación científica, tercer decimal, float inexacto, límite, tipo obligatorio, total sin subtotal, número consumido, líneas discordantes) | 20 OK |
| Autoridad | 2 fallos de 7 (reseteo del marcador, update ajeno) | 7 OK |
| Validaciones reutilizables (commit 1) | **no se capturó RED**: el código se escribió antes que los tests; se compensa con una mutación | 16 + 5 OK |

Intento de RED sobre el código de partida con un worktree: fallido (autoload). **Mutación [EJEC]:** apagar a la vez el rechazo de referencias tributarias, la guarda del observador, el descarte del total del cliente y el flujo del Productor produjo 7 tests rojos distribuidos en los 4 archivos; revertido y comprobado sin diferencia en el árbol.

## 16. Resultados de regresión [EJEC] (un proceso cada vez, contenedor propio, sin paralelo)

Bloque final antes de las correcciones de la revisión (708 tests): Billing de U1, U3 y U4; `Unit/Services` (motor, adaptador, contrato económico, servicio); factura estándar; venta de cosecha web y API; venta de producto y compra de uva web; Productor; API de venta de vino y de compra de uva; stock, numeración y snapshot; `VerifactuServiceTest`. **Resultado: 702 superados, 6 preexistentes** (`MixedInvoiceEditTest` 1; `GrapePurchaseInvoiceApiTest` 2; `VerifactuServiceTest` 3: 1 error y 2 fallos), los mismos de HEAD, no atribuidos a U4 y no investigados. Después de las correcciones menores: 564 tests de `Unit/Services`, Billing, Productor, API de vino, factura estándar y venta de producto: solo el preexistente de `MixedInvoiceEditTest`.

**Concurrencia [EJEC]:** `NumberingRaceTest` en su base propia: 6 pruebas, 5 superadas y **1 Incomplete** (rectificación concurrente, pendiente y sin modificar).

## 17. Calidad estática [EJEC]

Pint `--test` sobre listas explícitas de archivos propios: limpio. `php -l`: limpio. `git diff --check`: limpio. PHPStan sobre `app/Services/Billing`, `app/Rules/Billing`, `InvoiceService`, `InvoiceItem`, `ProducerInvoiceService`, controlador de la API, componentes del Productor y los traits de reglas: sin errores (un aviso de «trait sin usar» al analizar un único trait aislado desaparece al analizar sus consumidores). Ningún archivo nuevo supera 250 líneas (adaptador: 227). Sin exclusiones nuevas.

## 18. Revisión independiente

Mecanismo: subagente de contexto nuevo, solo lectura, sin BD y sin ejecutar tests, mismo tipo de modelo que el autor: **no es una auditoría externa**. Leyó código y tests reales y ejecutó unos 45 valores hostiles × 5 campos y casos de `flat()` por línea de comandos sin Laravel.

- **Bloqueantes: 0.**
- **Importante 1:** facturas planas antiguas con tercer decimal (el `store` antiguo lo admite) no pueden editarse con el motor encendido (422 al intentar recalcular). No corrompe nada (la transacción revierte). → requisito de activación.
- **Importante 2:** facturas con líneas creadas por el cálculo antiguo y céntimos discordantes quedan igualmente sin poder editarse desde la API móvil con el motor encendido. Es intencionado y está cubierto por un test; → requisito de activación y decisión del propietario (migrar o aceptar el rechazo).
- **Menor, corregido (`20b2735f`):** `tax_rate` con 3 decimales en la edición se redondeaba por el cast antes del motor; ahora 422.
- **Menor, corregido (`20b2735f`):** `tax_id` array u objeto provocaba un `TypeError`; ahora `TAX_REFERENCE_INVALID`. (El código antiguo tenía el mismo fallo: no era regresión.)
- **Menores sin cambio:** `tax_id=true` coincide con el id 1 (no explotable: la regla `exists` lo rechaza antes); etiqueta genérica «valor» en un desbordamiento bruto (cosmético).
- **Debilidades de test señaladas:** cuatro tests del Productor pasarían también con el cálculo antiguo porque sus cifras no son empates (la cabecera como suma de líneas, la edición, el 0 % y la reserva de stock); sirven para estructura, stock y 0 %, no para distinguir el motor. Los que distinguen el motor son los de 3,010/3,020, notación científica, impuesto fuera de catálogo y límites. Algunos tests de rechazo solo comprueban «0 facturas», no el mensaje.
- **Limitaciones del revisor:** no ejecutó phpunit; deducciones sobre el cast `decimal:2` y los arrays de `exists` no ejecutadas.

Revisión proporcional del diff posterior al dictamen (`20b2735f`): ver §18-bis.

### 18-bis. Revisión del diff posterior

Mismo mecanismo y las mismas limitaciones (subagente de contexto nuevo, solo lectura, mismo tipo de modelo). Ejecutó `fieldError` por línea de comandos: acepta 21, 21.0, "21", 0, 10.5, 21.01, 100 y rechaza 21.005, "21.005", -1, true, [1], "abc", "1e1" y "21,5". **0 bloqueantes, 0 importantes, 2 menores:** el test de edición solo cubre 21.005 (no la cadena, ni valores legítimos por HTTP, ni el motor apagado) y `assertRate` solo cubre `tax_rate`; ambos aceptados y sin cambio. No verificó el rollback (por lectura, la comprobación ocurre antes de `update`).

## 19. Commits

| Commit | Contenido |
|---|---|
| `974a5ef4` | `feat(billing): centralizar validaciones economicas reutilizables del motor` |
| `cb91f20f` | `feat(billing): integrar el flujo del productor con el motor economico` |
| `513ece89` | `feat(billing): integrar la API movil de venta de vino con el motor economico` |
| `f8c3bda1` | `fix(billing): proteger los importes del motor frente a recalculos posteriores` |
| `20b2735f` | `fix(billing): rechazar referencias tributarias no escalares y tipos con decimales de mas` |
| siguiente | `docs(billing): documentar la unidad U4 ...` (este informe, plan, catálogo, contrato y arquitectura) |

Se ajustó la división sugerida: las reglas del Productor van en el commit del Productor, y la protección de la autoridad económica en un commit propio porque toca un modelo compartido y merece revisarse aislado. Un test de U3 (`test_selector_is_disabled_by_default…`) se actualizó porque afirmaba que `producer_sale` no podía activarse: es el cambio de contrato pedido por U4, no un ocultamiento de defecto; también se dio id a un impuesto de prueba de U3 (`test_totals_are_the_sum_of_rounded_lines`) porque la comprobación nueva de referencia lo exige.

## 20. Requisitos pendientes antes de activar en datos reales

1. `sql_mode` de producción y escalas de importes históricos [NV].
2. **Cliente móvil** [NV]: formato de envío de decimales (cadena o número, cuántos decimales); sin esto no activar `product_sale` (activa web y API a la vez).
3. Facturas planas antiguas con tercer decimal y facturas con líneas antiguas discordantes: no editables con el motor (Importantes 1 y 2) [ABIERTO].
4. Convenciones de `subtotal` distintas por consumidor y PDF/exportaciones sin auditar [NV].
5. Tratamiento fiscal de la exención y de la no sujeción: hoy `tax_id` nulo = sin fila de impuesto [ABIERTO, revisión fiscal independiente].
6. Límites provisionales (9.999.999,99 €/línea, 99.999.999,99 €/documento, 500 líneas) y líneas negativas rechazadas [ABIERTO].
7. D5/D6 para compra de uva y venta de cosecha; ambas siguen sin migrar.
8. Rectificación concurrente: la prueba sigue `Incomplete`.
9. Revisión fiscal independiente antes de cualquier activación real.
10. Seis fallos preexistentes sin investigar.
11. Productor: la vista `Edit` sigue mostrando errores del motor como aviso general, no por campo (las reglas de formulario sí dan error por campo).

## 21. Siguiente unidad recomendada

**No activar todavía.** Recomiendo, por este orden, antes de pensar en activar: (1) verificar el contrato del cliente móvil (decimales) y decidir qué hacer con los datos antiguos que el motor rechazaría (Importantes 1–2); es una decisión de producto, no de código; (2) la **numeración común y la emisión documental** (U5–U7 del plan), porque no dependen del cálculo y desbloquean el PDF y el congelado de importes; (3) la revisión fiscal D5/D6, que es lo único que desbloquea compra de uva y venta de cosecha. Razón: el cálculo ya está unificado en los consumidores con menos incertidumbre fiscal; lo que ahora reduce más riesgo no es migrar más flujos sino cerrar los dos requisitos de datos reales (cliente móvil y datos antiguos) y dar al documento un ciclo de vida común.

## 22. Qué debes aprender de esta implementación

1. **Reutilizar un límite equivocado es un error silencioso:** al construir el documento plano reutilicé el límite de dígitos del *precio* para un *importe*; solo la comparación con un oráculo independiente a gran escala lo destapó (rechazaba facturas legítimas de más de un millón).
2. **Validar antes de consumir recursos:** calcular el total antes de asignar el número de factura evita huecos de numeración en peticiones rechazadas; el orden de las operaciones es parte del contrato.
3. **Un test que pasa con el código antiguo y con el nuevo no protege nada:** el revisor encontró cuatro así. Para distinguir un cálculo de otro hacen falta empates exactos (3,015).
4. **«Ausente» no es «cero»:** exigir `tax_rate` explícito (0 si no hay impuesto) evita convertir un olvido del cliente en una exención fiscal.
5. **El contrato móvil no se cambia desde el servidor a ciegas:** por eso el motor sigue apagado y la propuesta de transición va por escrito, esperando verificar al cliente.
