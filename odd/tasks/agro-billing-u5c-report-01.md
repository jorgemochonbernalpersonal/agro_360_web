# AGRO-BILLING-U5-B-CLOSE + U5-C — Informe

Etiquetas: [EJEC] ejecutado, [LEC] lectura de código, [DED] deducido, [NV] no verificado, [REC] recomendación, [ABIERTO] decisión pendiente.

## 1. Resumen ejecutivo

Se cerró U5-B con las verificaciones pendientes y se incorporó el Productor a la guardia común de emisión. No hubo bloqueantes en las dos revisiones independientes (ambas de lectura). Se confirmó por ejecución el riesgo residual de inicializar una serie con tres procesos: es una incidencia recuperable, sin pérdida de integridad. No se tocaron inventario, API, cliente móvil, motor económico ni datos reales. Sin push, amend, merge ni cambio de rama.

## 2. Git

- Inicio: `c867a5b9` en `staging`.
- `5d3e0a98` test(billing): carrera de tres procesos al inicializar una serie y arnés de N participantes.
- `421f7b88` fix(billing): emitir facturas del Productor con la guardia común de emisión.
- Commit de documentación: el siguiente en `git log` con el asunto «docs(billing): informe de U5-C y cierre de U5-B».
- Solo permanecen sin seguimiento los archivos ajenos de siempre.

## 3. Cierre de U5-B

Detalle en `agro-billing-u5b-report-01.md`, sección «Cierre de U5-B»: dictamen del diff final, concurrencia de inicialización con 3 procesos, fiabilidad del arnés, regresiones pendientes, alcance del observer, política de `year` y orden de bloqueos. La revisión que se omitió en U5-B se hizo ahora y no pidió cambios de código.

## 4. Consumidor incorporado: Productor [EJEC]

`WithProducerInvoiceStatuses::markAsSent` sustituye su bloqueo en línea por `InvoiceEmissionGuard::lockDraftForEmission($id, Auth::id(), 'producer_sale')`. La guardia acota por propietario y tipo, y relee el estado bajo bloqueo. Se actualiza el modelo bloqueado (el observer sigue disparándose) y después `refresh()` de la pantalla. El contador sigue siendo `invoicing_settings` (`FAC-`): `DocumentNumberAllocator` no es compatible con esa política (contador del emisor, no serie por año) y no se usó. No se creó guardia específica del Productor.

Preservado: pertenencia (`mount` y guardia), clientes y referencias (no se tocó `ProducerInvoiceService`), existencias y entregas (la emisión no mueve stock), atomicidad (misma transacción) y snapshot de facturación (test existente en verde).

## 5. Garantías y resultados [EJEC]

- Feature: `tests/Feature/Producer` + `tests/Feature/Billing`: 266 tests, 665 aserciones, 1 fallo (`MixedInvoiceEditTest`, preexistente), 1 Incomplete (borradores API, fuera de alcance), 0 errores.
- Tests nuevos del Productor: emisión asigna el siguiente número una vez; pantalla obsoleta no reemite ni consume contador; la guardia rechaza propietario y tipo ajenos.
- Concurrencia: doble emisión del Productor consume exactamente un número (tras corregir mi propia barrera: `for update` dejaba esperando al compañero bloqueado). Subconjunto repetido: 7 tests, 89 aserciones, exit 0, más 3 pasadas previas sin fallos. Verificación posterior (2026-12-19, sobre `e82cc5f9`): como el arnés compartido cambió en `5d3e0a98`, se repitió la suite completa de concurrencia en una base desechable propia (MariaDB 10.11, puerto 3391): 62 tests, 931 aserciones, exit 0, en primer plano. Es una sola pasada.
- Regresiones: ver informe de U5-B. Los seis fallos preexistentes siguen identificados y no se atribuyen a U5-B ni a U5-C.
- Estática: Pint `--test` (6 archivos), PHPStan (archivo de aplicación modificado) y `php -l` limpios; `git diff --check` limpio.

## 6. Revisión independiente de U5-C [LEC]

Sin bloqueantes. Importantes: (1) el observer recibe ahora el modelo bloqueado, sin relaciones cargadas: la equivalencia se apoya en el test existente del snapshot de facturación, que pasó; (2) el Productor usa un contador distinto del allocator: deuda de reutilización anotada. Menores aceptados sin cambio de código: `refresh()` dentro de la transacción (hoy sin efecto), falta de test de componente sobre factura ajena (la protege `mount`), y el test de 3 procesos admite varios fallos «ocupada» siempre que haya al menos un éxito (mide integridad, no disponibilidad). No se modificó código tras el dictamen, por lo que no procede revisión proporcional adicional. No se hizo prueba de mutación (quitar guardia/bloqueo): [NV].

## 7. Integridad logística del Productor [LEC]

`confirmDeliveryStatus` (mismo trait) no relee `delivery_status` bajo bloqueo antes de `ProductStockService::moveForInvoice` y de actualizar el estado, de modo que una pantalla obsoleta podría repetir el movimiento. No está relacionado con la guardia de emisión (que concierne al estado `draft`). No se reprodujo ni se modificó. Se conserva como unidad propia: `PRODUCER-INVOICE-DELIVERY-INTEGRITY-01`.

## 8. D7, borradores API y política de series

Diseño en `agro-billing-numbering-design-01.md` (sección «Actualización tras U5-C»): propuesta de serie para rectificativas de Bodega sin activar, y tres identidades para borradores (interna, referencia visible de borrador, número definitivo) sin cambiar contrato ni cliente móvil. `year` actúa como reinicio anual implícito (ya existía en el recuento anterior): no aprobado como política [ABIERTO].

## 9. Riesgos y decisiones pendientes

- Interbloqueo con 3 o más transacciones al crear una serie: recuperable, usuario reintenta.
- Observer: protección solo de aplicación.
- API F y G, fallback del observer, `HS-`, `GP-` sin migrar.
- Entrega repetida del Productor.
- D5, D6, D7, continuidad de series entre años, rectificaciones, exención, no sujeción y compensaciones agrarias: abiertas. Sin certificación de cumplimiento legal.
- Independiente: revisión fiscal pendiente.

## 10. Siguiente unidad

Servicio común de emisión que componga motor económico, adaptador, validaciones, allocator, guardia y libro de existencias. No iniciada.

## 11. Qué debes aprender

1. Una guardia común convierte un patrón copiado en cuatro sitios en un contrato único: bloquear, releer el estado y solo entonces actuar.
2. Reutilizar no es forzar: el allocator no sirve para el contador del Productor porque su política de numeración es distinta, y adaptarla habría alterado números.
3. Una barrera de test no puede colocarse después de una sentencia que bloquea: el compañero nunca llegará. Hay que situarla antes del bloqueo y aceptar que prueba solapamiento, no retención.
4. Distinguir incidencia recuperable de pérdida de integridad: un «reintenta» con rollback completo es aceptable; un duplicado o un contador perdido no lo es.
5. Una revisión de lectura propone hipótesis; la ejecución las confirma (el interbloqueo de tres procesos se predijo leyendo y se confirmó corriendo).
