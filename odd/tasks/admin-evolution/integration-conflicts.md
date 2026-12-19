# Matriz de conflictos Admin ↔ staging

Comparación: base `be688f59`, Admin `ed0450f0`, staging `714e2135` (2026-12-19). Repetir antes de integrar. Método: `git diff` por rama y `git merge-tree --write-tree` con los objetos en un directorio temporal (no escribe en el repositorio).

Resultado textual: **5 conflictos, todos en los catálogos JSON**; ningún otro fichero está modificado en ambas ramas. Staging no usa `AppSetting`, `SecurityLogger`, `PasswordPolicy` ni `CheckCanLogin` en sus líneas nuevas.

| Id | Responsabilidad | Admin | Staging | Tipo | Severidad | Resolución propuesta | Pruebas | ¿Decisión? |
|---|---|---|---|---|---|---|---|---|
| C1 | `resources/lang/{es,en,ca,eu,gl}.json` | +49 (gl +50) claves | +3 claves, 0 comunes, 0 modificadas | Textual | Media (seguro que ocurre) | Unir las dos tandas y ordenar por bytes; no quedarse con un lado | `AdminTranslationsTest`, `TranslationCoverageTest`, JSON válido y número de claves = base + Admin + staging | No |
| C2 | Fusionar y borrar usuarios ↔ integridad y numeración | `Duplicates::merge` mueve 6 tablas sin transacción y borra la cuenta | numeración: `invoicing_settings` (ordinarias) y `document_series` (rectificativas `R-`) | Semántico / Persistencia | **Alta** | Desactivar la fusión hasta rehacerla y guardar todas las vías de borrado | fusión con campañas, facturas y ambos contadores; borrado con y sin registros | **Sí** |
| C3 | `check.can_login` en Livewire | persistente para todos | componentes de factura modificados | Semántico (autorización) | Baja | Mantener. Comprobar por HTTP real: `Livewire::test` no ejecuta el middleware persistente | Emitir desde navegador con cuenta activa y desactivada | No |
| C4 | Dashboard Admin lee `invoices` | consultas agregadas | cambia estados y emisión, no columnas | Semántico | Baja | Nada | `DashboardMetricsTest` | No |
| C5 | Migración `document_series` | ninguna migración | una | Persistencia / Configuración | Baja para Admin | La BD de integración debe migrar | suite combinada | No aplicar sobre datos reales sin autorización |
| C6 | `config/billing.php` (`BILLING_ENGINE_FLOWS` vacío) | — | nuevo | Configuración | Ninguna | Mantener el motor apagado | — | No |
| C7 | API Admin frente al móvil | 422 al desactivar otro admin | — | Compatibilidad API | Media | Que el móvil muestre `message`; avisar antes de desplegar | prueba manual móvil | Sí (equipo móvil) |
| C8 | `x-agro.*` en pantallas de facturación | nombre accesible por defecto, `tabs`, `data-table`, `filter-*` | sin cambios en componentes | Interfaz | Baja | Nada | `tests/Feature/Components`, `View` | No |
| C9 | Autenticación y contraseñas | cambiadas | sin cambios | Sin conflicto | — | — | `tests/Feature/Auth`, `AuthApiTest` | No |
| C10 | Dependencias (`composer`, `package`) | sin cambios | sin cambios | Sin conflicto | — | — | — | No |

## C2 en detalle (leído, no reproducido)

**La fusión es destructiva y no atómica (preexistente en `be688f59`):**
- `merge` mueve parcelas, actividades, tickets, facturas, suscripciones y clientes, sin transacción, y borra la cuenta.
- No mueve campañas. `campaigns.viticulturist_id` no tiene cascada: si la cuenta eliminada tiene una, el borrado falla **después** de mover todo lo anterior, y las actividades quedan con el viticultor conservado y el `campaign_id` del otro.
- Si el borrado prospera, la cascada destruye depósitos, vinos, lotes, ajustes de facturación y demás datos no movidos.
- No comprueba que los roles sean compatibles.

**Numeración:**
- Facturas ordinarias: contador de `invoicing_settings` (`InvoiceEmissionService`), que no se traslada ni comprueba si el número está libre. Una coincidencia daría una violación del índice único `(user_id, invoice_number)`; que se repita en cada intento es deducido.
- Rectificativas `R-`: `DocumentNumberAllocator` y `document_series` (en cascada por usuario). Aquí el conflicto es controlado (`assertFree`).

**Borrado:** `restrictOnDelete` en `invoice_audit_logs` y `sif_records` hace que la BD rechace borrar cuentas cuyas facturas tengan esos registros; las facturas sin ellos se borran en cascada.

**Vías que la guardia debe cubrir:** `Users/Index`, `Users/Show`, `Approvals::reject`, `Duplicates::merge`, API `deleteAccount` y los comandos `users:delete-unverified`, `users:cleanup-unverified` y `PurgeAbandonedGhosts`.

**Criterio de bloqueo propuesto (BILLING, 19/12/2026):** alguna factura con `invoice_number`, en cualquier estado (anuladas, `HS-` y `GP-` incluidas), o alguna fila en `document_series`. Ofrecer desactivar. Cubre la facturación, **no** el resto de datos de la fusión. `document_series` solo existe en `staging`. Decide el propietario.
