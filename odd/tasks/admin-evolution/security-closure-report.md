# ADMIN-SECURITY-CLOSURE-01 — Informe de cierre

Base `8925b834`, rama `improvement/admin-evolution`. `staging` observado: `383179db`. Sin push, integración ni despliegue.

Los detalles de la incidencia están fuera del repositorio, en una nota confidencial entregada al propietario.

## Commits

`03f6811f` estados y migración; `7b4988cd` activación y borrado propio; `0d4a5f0c` cuentas vinculadas; `5873b21a` página pública; `3e842281` pruebas. La documentación va en el commit posterior.

## Garantías y cómo se han comprobado

Pruebas en `tests/Feature/Accounts`, con datos sintéticos en la BD aislada.

| Garantía | Comprobación |
|---|---|
| Ni el correo ni el DNI activan una cuenta existente | Ejecutada |
| Una cuenta desactivada no recupera acceso por registro, invitación, Google web o API ni recuperación de contraseña | Ejecutada |
| Apple API rechaza cuentas sin acceso | Solo lectura de código (sin cambios) |
| Las históricas quedan restringidas tras la migración | Ejecutada (ida y vuelta) |
| Una cuenta vinculada no cambia la identidad de una desactivada o sin clasificar, ni las invita o elimina | Ejecutada en API de bodega, edición web y lista de productor; invitaciones web de denominación, productor y ficha de bodega solo leídas |
| Contrato 200, 403, 409, 422 y 500 | Ejecutada |
| Organizaciones con vínculos no se eliminan | Ejecutada |
| Activación bajo bloqueo de fila | Solo lectura; no probada con dos procesos |
| Página pública sin promesas inexistentes | Ejecutada (contenido) |

## Cambios de comportamiento

- El registro ya no activa ni fusiona fichas; el usuario necesita una invitación.
- Solo se invita, edita o elimina desde una cuenta vinculada una ficha pendiente. Una ficha sin correo solo recibe uno desde un vínculo propio.
- Las invitaciones ya enviadas a cuentas históricas dejan de valer hasta clasificarlas.
- Ni el administrador ni la limpieza de cuentas sin verificar borran una cuenta con vínculos. Una denominación con bodegas se borra después de desvincularlas, y al desvincular la bodega recupera sus permisos.
- Google web en el alta nueva sin cambios.

Pruebas anteriores modificadas:

- Exigían el comportamiento corregido: `DniMergeTest` (reescrita), `RegistrationOpenSettingTest`, `ViticulturistApiTest::test_invite_sends_notification`, `SendInvitationTest` y `ViticulturistsTest::test_edit_saves_changes`.
- Sus datos creaban una cuenta con acceso y la desactivaban para simular una ficha pendiente: `GrowerManagementTest` y `StatisticsDataTest`.
- Borraban cuentas con vínculos: `CleanupUnverifiedUsersTest` y `AbilitiesTest`.

## Pruebas

| Tanda | Resultado |
|---|---|
| `Accounts`, `Auth`, `Api` | 867 pruebas, 8 fallos: 7 conocidos de la base y el de invitación, corregido y repetido en la tanda siguiente |
| Resto afectado (86 archivos más las carpetas `Commands`, `Links`, `Personal`, `Observers`, etc.) | 1245 pruebas, 3 errores y 16 fallos, 25 omitidas |
| Archivos corregidos tras esa tanda | 110 pruebas, 3 fallos (`ToggleAccessTest`) |
| Pint, `php -l`, `git diff --check` sobre los archivos propios | Sin incidencias |
| PHPStan | 16 errores en la primera pasada: 14 de la base y 2 propios, corregidos; los dos archivos se repitieron sin errores |

Fallos conocidos: `ClaimAccountTest` (1), `AuthApiTest` `verify_email` (3), `GrapePurchaseInvoiceApiTest` (2), `ViticulturistApiTest::update_modifies_own_viticulturist` (1), `GrowersShowTest` (3, carga diferida) y `ToggleAccessTest` (3, `toggleAccess()` solo avisa; código no modificado). Los seis últimos no se han repetido sobre la base en esta unidad.

No ejecutado: el resto de `tests/Feature/Viticulturist` y `Winery` sin relación con cuentas, navegador, aplicación móvil, dos procesos simultáneos, rama combinada con `staging` y servicios desplegados.

## Revisión independiente

Un agente aparte revisó el diff de forma **estática**, sin ejecutar nada, y repitió la revisión sobre los cambios posteriores. Sin bloqueantes en ninguna de las dos. Corregido tras su dictamen: invitación desde vínculo no propio a una ficha sin correo, activación sin bloqueo de fila, subcuentas fuera de la regla de vínculos y numeración de la página pública.

## Riesgos pendientes

1. El despliegue exige ejecutar y revisar la clasificación de cuentas históricas.
2. Una bodega puede editar el teléfono de una cuenta activa vinculada como propia (anterior).
3. Google y Apple vinculan a cuentas cuyo correo nunca se verificó (anterior).
4. La cola de aprobaciones puede reactivar cuentas desactivadas verificadas sin avisar (anterior).
5. El alta nueva por Google web no fija `can_login` en memoria y podría rechazar a quien acaba de registrarse (anterior, leído, no reproducido).
6. Texto jurídico y política de privacidad sin revisión especializada.
7. `document_series` sin probar hasta integrar.
8. Hay vínculos sin forma de deshacerse desde la aplicación (subcuenta que ya activó su acceso; relaciones de bodega que no son propias): el mensaje pide finalizarlos y solo soporte puede hacerlo.
9. Al desvincular una denominación a una bodega, sus fichas pendientes pasan a vínculo propio y la bodega puede elegir su correo. La conversión es anterior; falta confirmar que se quiere.
