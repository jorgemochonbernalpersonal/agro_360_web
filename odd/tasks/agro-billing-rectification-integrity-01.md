# AGRO-BILLING-RECTIFICATION-INTEGRITY-01 — Rectificación concurrente

Estado: DOCUMENTADA, NO IMPLEMENTADA. Sin autorización para tocar `app/`. Fecha: 2026-12-18.
Etiquetas: [EJEC] ejecutado, [LEC] leído, [DED] deducido (no probado), [REC] recomendación, [ABIERTO] decisión pendiente.

## 1. Evidencia existente

- [EJEC] `tests/Concurrency/NumberingRaceTest.php::test_diagnostic_rectifications_of_different_invoices_keep_integrity_even_if_one_is_lost`. Dos procesos PHP reales rectifican a la vez dos facturas distintas del mismo usuario, sobre una base MariaDB desechable. Resultado repetido en las ejecuciones de U1 (tres): se crea 1 de 2. El proceso perdedor registra: «La operación no se pudo completar porque las existencias cambiaban a la vez. Inténtalo de nuevo.» No quedan documentos a medias ni números duplicados.
- [EJEC] `test_two_rectifications_of_the_same_invoice_create_exactly_one_document`: dos procesos sobre la misma factura crean exactamente una; el otro recibe «Esta factura ya tiene una rectificativa asociada». Comportamiento correcto y estable.
- [EJEC] `test_acceptance_two_rectifications_of_different_invoices_both_succeed`: prueba de aceptación del comportamiento deseado, marcada `Incomplete` (no verde, no omitida en silencio). Quien implemente la corrección debe retirar la línea `markTestIncomplete`.
- [EJEC] Prueba de caracterización de la numeración de rectificativas (Feature): la serie `R-` no consume el contador de `FAC-`.

## 2. Garantías incumplidas

| Garantía deseada | Estado |
|---|---|
| Dos rectificaciones legítimas de facturas distintas no se interfieren | Incumplida: una se pierde [EJEC] |
| El error informa de la causa real | Incumplida: aparece un mensaje de existencias en una factura sin líneas con existencias [EJEC] |
| Reintentar es seguro | Cumplida [EJEC] (el reintento crea el documento) |
| Sin duplicados ni documentos a medias | Cumplida en lo observado [EJEC] |
| Una rectificativa por factura | Cumplida [EJEC] |
| Una rectificativa no puede rectificarse | Cumplida solo en la apertura del modal (`openCorrectiveModal` comprueba `corrective`); `confirmCorrective` NO lo comprueba [LEC] |

Hallazgo adicional de la revisión independiente, confirmado por lectura [LEC], no reproducido: `confirmCorrective` valida `status === 'sent'` y «ya rectificada», pero no `corrective === true`. Si el cliente manipula `correctiveId` (propiedad pública Livewire, sin comprobar aquí si lleva `#[Locked]`) hacia una rectificativa propia emitida, se aceptaría una rectificativa de rectificativa. Requiere una prueba de caracterización directa antes de afirmarlo. No pertenece a la concurrencia, pero sí a la misma unidad [ABIERTO].

## 3. Comportamiento legítimo esperado

1. Dos rectificaciones simultáneas de facturas distintas terminan ambas, con números distintos y correlativos de la serie `R-`.
2. Dos sobre la misma factura: exactamente una; la otra recibe el mensaje de «ya rectificada».
3. Un deadlock real o timeout no se presenta como problema de existencias; si el sistema reintenta de forma acotada, el usuario no ve el error.
4. Ningún documento a medias ante cualquier fallo (transacción atómica).
5. La rectificativa conserva el original intacto y la serie no deja huecos por fallos (la numeración se confirma o se revierte con la transacción).

## 4. Relación con la numeración

[LEC] `nextCorrectiveNumber()` calcula el número como `count(correctivas del año del usuario) + 1`, con `lockForUpdate()` sobre la consulta de recuento. Consecuencias:
- No hay contador propio: si se borra una correctiva, el número siguiente puede repetir uno anterior. La restricción `UNIQUE(user_id, invoice_number)` lo detendría con un error genérico.
- El año sale de `invoice_date`, no del instante de emisión.
- El recuento con bloqueo toma bloqueos de rango sobre los índices de `invoices`.

Contraste: las facturas ordinarias usan un contador (`invoicing_settings.invoice_counter`, fila bloqueada) y es seguro [EJEC en 2 procesos]. Es el modelo a reutilizar.

## 5. Integridad transaccional y orden de bloqueos

[LEC] Orden global del stock (`ContainerStockService::lockForInvoice`): factura → cosechas por id → contenedores por id. `confirmCorrective` entra por `withInvoiceLocked` (bloquea la factura original y sus cosechas), y dentro llama a `nextCorrectiveNumber()`, que bloquea un rango de facturas del usuario.

[DED] Hipótesis de la causa: dos transacciones toman cada una el bloqueo de fila de su factura original; después ambas ejecutan el recuento con `FOR UPDATE` sobre el mismo rango de índice (que abarca ambas filas) y cada una espera a la otra. MariaDB elige una víctima (error 1213) y `atomically()` lo traduce a `StockConcurrencyException`, de ahí el mensaje equivocado. Esta cadena NO está demostrada: no se ha leído el `SHOW ENGINE INNODB STATUS` ni se ha registrado el grafo de espera. Solo está probado el resultado (1 de 2) y el texto del error. No debe darse por confirmada.

Experimento barato para confirmarla [REC]: repetir la prueba con un contador bloqueado en una fila de `invoicing_settings` (sin recuento de rango) y ver si desaparece; y leer el último deadlock con `SHOW ENGINE INNODB STATUS` en la base desechable.

## 6. Mensajes de error

- Hoy: se registra «Error al crear factura rectificativa: …» y se muestra al usuario el texto de la excepción si es `RuntimeException`.
- Deseado: distinguir `ya rectificada` (definitivo), `conflicto temporal, reintenta` (transitorio) y error interno.
- No introducir cadenas nuevas sin las traducciones es/en/ca/eu/gl que exige el proyecto.

## 7. Propuesta de corrección [REC], no implementada

Opción A, en el sistema actual (cambio pequeño):
- Sustituir el recuento por un contador propio de rectificativas por usuario y año, bloqueado por fila (reutilizando `InvoicingSetting` o una tabla análoga). Requiere decidir si es migración (campo nuevo) → NO autorizado hoy.
- Alternativa sin esquema: mantener el recuento pero sin `FOR UPDATE` de rango, apoyándose en `UNIQUE(user_id, invoice_number)` y reintento acotado ante duplicado. Riesgo: huecos y reintentos; hay que probarlo.
- Traducir el deadlock a un mensaje de conflicto transitorio, no a existencias.

Opción B, absorberla en la nueva arquitectura (D3: numeración transaccional por serie en un servicio común). Ventaja: se resuelve una sola vez para todas las series y roles. Inconveniente: el defecto vive hasta entonces en producción.

Recomendación [REC, no decisión]: tratar la numeración de rectificativas como requisito de U3/numeración del núcleo común y NO parchear `WithCorrectiveInvoice` salvo que el propietario considere el riesgo operativo (1 de 2 solo bajo simultaneidad real de dos rectificaciones del mismo usuario, reintentable, sin corrupción) inaceptable. Si lo considera inaceptable, la Opción A sin esquema es la más pequeña y las pruebas ya existen. [ABIERTO]: decisión del propietario.

## 8. Archivos afectados (si se corrige)

- `app/Livewire/Concerns/WithCorrectiveInvoice.php` (numeración, comprobación `corrective`, mensajes).
- `app/Services/ContainerStockService.php` (solo si se revisa la traducción de 1213 en `atomically`; compartido con stock, cambiar con cautela).
- Posible migración y `app/Models/InvoicingSetting.php` si hay contador (no autorizado).
- Traducciones `lang/*.json` si hay mensajes nuevos.

## 9. Pruebas necesarias

1. Retirar `markTestIncomplete` y que `test_acceptance_two_rectifications_of_different_invoices_both_succeed` pase (dos procesos, base `_concurrency`).
2. Ajustar el diagnóstico para exigir 2 de 2, o eliminarlo.
3. Prueba nueva: rectificar una rectificativa vía `correctiveId` manipulado debe rechazarse (caracterizar primero el estado actual).
4. Prueba de numeración: sin huecos tras un fallo; sin reutilizar número tras borrar.
5. Repetir la suite de concurrencia completa (54 + las nuevas) en la base desechable, un proceso cada vez.

## 10. No se hace ahora

No se modifica `app/`, no se crean migraciones, no se toca producción.

## Estado tras U5-B (2026-12-19)

Corregido. La numeración `R-` toma su número de una fila de serie (sin `count(*) … for update` sobre un rango), con lo que desaparece el interbloqueo 1213 entre rectificaciones de facturas distintas: las dos ahora terminan con números consecutivos (probado con dos procesos). `confirmCorrective` comprueba en servidor que el original esté emitido, no sea rectificativa y no tenga rectificativa, bajo el bloqueo de la factura. La rectificativa de Bodega relee y bloquea el original, por lo que dos envíos simultáneos crean un único documento; sigue numerándose con `FAC-` (D7 abierta). No se añadió ninguna restricción única en `corrected_invoice_id`, para no fijar una política provisional.
