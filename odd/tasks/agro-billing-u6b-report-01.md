# AGRO-BILLING-U6-B — Informe

Rama `staging`, base `e1a901eb`. Solo datos sintéticos y bases desechables. Sin push, merge ni despliegue. Motor económico apagado.

## 1. Resumen ejecutivo

El Productor emite por el servicio común, la entrega de los tres roles pasa por un único servicio, las pantallas generales respetan el tipo de documento y una pantalla desactualizada ya no sobrescribe el cobro ni la entrega.

## 2. Git

Estado inicial: `e1a901eb`, sin cambios versionados pendientes; los archivos sin seguimiento eran ajenos y siguen sin tocarse.

| Commit | Contenido |
|---|---|
| `fe6f7fb5` | Emisión del Productor por el servicio común y precondiciones |
| `38d329bc` | Servicio común de entrega y venta de vino |
| `9a52bace` | Operaciones generales según el tipo de documento |
| `383179db` | Protección del estado de cobro |

Commits posteriores:

| Commit | Contenido |
|---|---|
| `5425c721` | Correcciones de la revisión |
| `f65cf663` | Informe y documentación |
| `841f7663` | Retirada de un docblock en las pruebas |

Estado final: rama `staging`, sin cambios versionados pendientes, sin push ni merge.

## 3. Defectos confirmados y correcciones

Confirmado significa que una prueba falló antes de corregir.

| Defecto | Corrección |
|---|---|
| Se emitía un borrador con la entrega cancelada | Precondición en `InvoiceEmissionGuard` |
| Emitir una liquidación de uva sustituía su número `GP-` por `FAC-` | Misma precondición |
| Venta de vino: la entrega se podía repetir, y cancelar o rectificar tras una entrega cancelada liberaba otra vez el lote | `InvoiceDeliveryService` |
| Las pantallas generales no movían el lote al cancelar, eliminar, entregar o rectificar | Mismo servicio |
| Cancelar o eliminar desde la pantalla general una venta de cosecha dejaba vínculos propios sin tratar | `GeneralInvoiceContext` la remite a su pantalla |
| Cancelar o eliminar un borrador de venta ya entregado | `GeneralInvoiceContext` |
| Cancelar un borrador de vino ya cobrado | `GeneralInvoiceContext` |
| Cancelar la entrega de una factura ya rectificada liberaba el lote por segunda vez | `InvoiceDeliveryGuard` |
| Un cobro desactualizado fallaba después de haber movido existencias | Cobro y entrega en la misma transacción |
| Una pantalla desactualizada sobrescribía el cobro o deshacía un «en tránsito» | `PersistsInvoiceStatuses` compara con lo que cargó |

Decisión reversible del agente, no del propietario: las liquidaciones de uva ya no se pueden emitir desde la pantalla general, que era la única vía web. La pantalla de Bodega nunca las emitió.

## 4. Componentes, consumidores y duplicaciones

| Pieza | Responsabilidad | Consumidores |
|---|---|---|
| `Billing\InvoiceEmissionService` | Transacción de emisión | Viticultor (listado y edición), Productor |
| `InvoiceEmissionGuard` | Borrador emitible y factura rectificable | Servicio de emisión, venta de vino, rectificativas |
| `InvoiceDeliveryGuard` | Decide si una transición de entrega es válida | Servicio de entrega, guardado de estados |
| `Billing\InvoiceDeliveryService` | Ejecuta la transición y el movimiento de lotes | Productor, Viticultor, Bodega, rectificativas, cancelación |
| `Billing\GeneralInvoiceContext` | Qué admite la pantalla general según el tipo | Listado, edición y entrega generales |
| `PersistsInvoiceStatuses` | Entrega y cobro bajo bloqueo | Tres pantallas de edición |

Duplicaciones eliminadas: el bloque de emisión del Productor, tres confirmaciones de entrega y el guardado de estados propio de Bodega.

Adaptaciones que se mantienen: la venta de vino emite con la guardia, no con el servicio de emisión; la cosecha conserva su pantalla y el observador.

Matriz de la pantalla general:

| Tipo | Emitir | Editar líneas | Entrega | Cancelar o eliminar |
|---|---|---|---|---|
| propio (`null`, `standard`) | sí | sí (no si tiene lotes) | sí | sí |
| `producer_sale` | sí | no | sí | no si está entregada |
| `wine_sale` | sí | solo sin lotes | sí | no si está entregada o cobrada |
| `harvest_sale` | sí | no | no | no |
| `grape_purchase` | no | no | sí | no si está cobrada |

Rectificar y cobrar no se restringen por tipo.

## 5. Fronteras transaccionales

| Operación | Transacción y orden |
|---|---|
| Emisión | Factura bloqueada → contador → guardado y efectos del observador |
| Entrega | `withInvoiceLocked` (cosechas → factura) → cobro validado → guardia → lotes → estado |
| Cancelar o eliminar | `withInvoiceLocked` → reglas de tipo → lotes → estado |
| Rectificar (general) | `withInvoiceLocked` → libro de cosecha → número `R-` → lotes → documento |
| Rectificar (Bodega) | Factura bloqueada → contador → documento → lotes |
| Guardar estados | `withInvoiceLocked` → comparación → guardado |

No se añadieron reintentos ni se cambió `ContainerStockService`, `ProductStockService` ni la numeración.

## 6. Pruebas

Datos sintéticos, en primer término sobre `agro365_mariadb_test` (3308) y la concurrencia sobre un contenedor propio (3391), ya detenido.

| Lote | Resultado |
|---|---|
| `tests/Feature/Billing` completo | 155 tests, 445 aserciones: 1 fallo de un dato de prueba nuevo (corregido) y 1 Incomplete |
| `InvoiceContextIntegrityTest` y `ReviewFindingsTest`, tras la corrección | 22 tests, 39 aserciones, en verde |
| 111 archivos relacionados, en seis tandas | 1.276 tests, 5.038 aserciones: 5 fallos, 1 error, 25 omitidos |
| Motor económico (`tests/Unit/Services/Billing`) | 163 tests, 57.688 aserciones, en verde |
| Concurrencia completa | 65 tests, 979 aserciones, en verde (base anterior: 64 y 963) |

El lote de 111 archivos y el de `tests/Feature/Billing` se solapan en parte: sus cifras no se suman.

**Los seis fallos preexistentes**, sin contar ninguno dos veces y con el mismo reparto que en el informe de U6:

| Prueba | Fallos | Errores |
|---|---|---|
| `VerifactuServiceTest` | 2 | 1 |
| `GrapePurchaseInvoiceApiTest` | 2 | 0 |
| `MixedInvoiceEditTest` | 1 | 0 |
| **Total** | **5** | **1** |

El Incomplete es el de borradores API y sigue abierto.

**Evidencia en rojo, antes de cada corrección**
- Emisión del Productor: 2 fallos y 1 en verde.
- Bodega, contextos y cobro: 31 tests, 23 fallos.
- Revisión: fallaron la cancelación de una rectificada, las dos retiradas de facturas entregadas y la pantalla de cobro desactualizada.

**Análisis estático:** PHPStan sin errores en los archivos de aplicación modificados; Pint aplicado a los archivos tocados; `php -l` correcto; `git diff --check` sin errores (avisos de CRLF en los JSON).

**Límites de la verificación**
- No se ejecutó la suite completa del proyecto.
- Una ejecución de los 111 archivos en un solo proceso alcanzó el límite de 600 s de PHP y una tanda se interrumpió por falta de memoria; se repitieron en tandas menores, sin ese límite.
- Las tandas relacionadas reutilizaron una base ya migrada mediante un arranque temporal fuera del repositorio.
- No hubo comprobación en navegador ni sobre servicios desplegados.

## 7. Revisión independiente

Dos pasadas de un revisor independiente, ambas **estáticas**: no ejecutó pruebas ni comprobó bloqueos reales.

- Primera, sobre los cuatro commits: un bloqueante (liberación doble al cancelar la entrega de una factura rectificada), cinco hallazgos importantes y varios menores.
- Antes de corregir, cuatro escenarios se reprodujeron con pruebas. El de líneas de vino no se reprodujo: la validación ya lo frenaba; se protegió igualmente.
- Segunda, sobre las correcciones: sin bloqueantes; bloqueante y hallazgos corregidos, cerrados.

Un primer intento con otro tipo de agente no pudo leer el código y no cuenta como revisión.

## 8. Limitaciones y riesgos pendientes

**Antes de desplegar**
- Auditar en solo lectura las facturas anteriores cuyo estado de entrega no coincide con su lote. Las pantallas generales cambiaban la entrega sin mover lotes; rectificarlas o cancelarlas ahora podría tomar existencias de otra venta o dejar una reserva.
- `DELETE /api/v1/account` corresponde a ADMIN; BILLING no lo toca.

**Preexistentes, sin corregir**
- API de Bodega (`update`, `destroy`, `store`): no filtra por tipo, acepta `status` y `payment_status`, y al borrar no libera lotes. Cambiarla afecta al cliente móvil.
- Editar líneas (Productor y Viticultor) no vuelve a comprobar el bloqueo dentro de la transacción.
- La venta de cosecha puede entregarse estando rectificada y, al rectificarse desde la pantalla general, conserva `marketed_harvests`.
- Los lotes se bloquean en el orden de las líneas, sin ordenar por identificador.
- `markPaid` de los listados no bloquea la fila.

**Menores de esta unidad, sin corregir**
- En Bodega, si falla el guardado de líneas se recargan también el cobro y su forma, y se pierde lo no guardado en esos campos.
- El botón de cancelar se muestra en ventas ya entregadas; al pulsarlo se rechaza.
- Una pantalla abierta durante el despliegue muestra el mensaje de entrega aunque solo se guardara el cobro.

**Decisiones abiertas**
D5, D6, D7, continuidad de series, exención, no sujeción, compensaciones agrarias, rectificaciones parciales y múltiples, y emisión de liquidaciones de uva. No se certifica cumplimiento fiscal.

## 9. Contrato mínimo para U7 (snapshots)

No implementado.

| Elemento | Propuesta |
|---|---|
| Momento | Dentro de la transacción de emisión, con el número ya asignado y antes del commit; también al crear una rectificativa |
| Emisor y destinatario | Nombre o razón social, identificador fiscal y dirección, copiados como valores |
| Identidad | La cuenta (`user_id`) y la identidad económica se guardan por separado; el snapshot no depende de que la cuenta o el cliente existan |
| Líneas | Concepto, cantidad, unidad, precio, descuento, referencias como datos y no como claves obligatorias |
| Importes y tributos | Los persistidos, sin recalcular, con tipo y nombre de cada concepto |
| Documento | Número, serie, fecha, tipo, moneda, convención de subtotal y `snapshot_version` |
| Históricos | Sin snapshot: se marcan como tales; no se inventa |
| Conservación | Sin borrado en cascada desde `users` ni `clients`; a coordinar con ADMIN |

Pasos propuestos:
1. U7-A: llevar la venta de vino a `InvoiceEmissionService`, para tener un único punto de congelación.
2. U7-B: tabla aditiva de snapshots y un colaborador `InvoiceSnapshotBuilder` que el servicio invoque; sin PDF.
3. U7-C: rectificativas y lectura desde el snapshot.

Requiere antes: D8 (históricos), D14 (almacenamiento) y el criterio de conservación de ADMIN.

## 10. Qué debo aprender de esta implementación

- **El documento manda sobre la pantalla.** Si cancelar libera un lote, debe hacerlo desde cualquier pantalla: por eso vive en un servicio y no en un componente.
- **Idempotencia.** Repetir una operación no debe repetir su efecto. El libro de cosecha ya lo garantizaba; los lotes no, y por eso hace falta comprobar el estado antes de mover.
- **Control optimista.** La pantalla recuerda lo que cargó (`#[Locked]` impide que el navegador lo altere) y solo escribe lo que cambió. No bloquea a nadie mientras el usuario piensa.
- **Validar todo antes de mover.** Si el cobro se comprueba después de la entrega, se queda media operación hecha.
- **Una revisión ajena encuentra otros fallos.** El bloqueante no estaba en mis pruebas.
