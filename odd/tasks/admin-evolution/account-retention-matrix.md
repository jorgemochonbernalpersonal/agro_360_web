# Matriz de conservación por categoría (propuesta)

Sin plazos legales: los fija la asesoría (`account-privacy-legal-questions.md`). «Cascada» = comportamiento actual de la clave foránea al borrar la cuenta. «Anonimizar» siempre condicionado a revisión jurídica. Fuente: esquema consultado en la BD aislada (121 `CASCADE`, 2 `RESTRICT`, 52 `SET NULL` hacia `users`) y `AccountRetentionPolicy`.

| Categoría | Finalidad | Al borrar hoy | ¿Conservar? | ¿Eliminar? | ¿Anonimizar? | Impacto histórico / pendiente |
|---|---|---|---|---|---|---|
| Credenciales (`users`: contraseña, google_id, apple) | Acceso | Se van con la fila | No más allá del acceso | Sí | Sí | Ninguno si la fila se conserva desactivada y se invalidan. Pendiente: cuándo |
| Sesiones | Acceso | Sin clave foránea; quedan | No | Sí | — | Ninguno |
| Tokens (`personal_access_tokens`, `device_tokens`) | Acceso y avisos | Los de API sin clave foránea; push en cascada | No | Sí | — | Revocar siempre al borrar o desactivar |
| Preferencias y ajustes | Uso | Cascada | No | Sí | — | Ninguno |
| Datos personales (nombre, DNI, imagen, perfil) | Identificar | Con la fila / cascada | Solo lo que exija un documento | En cuenta vacía | A estudiar | Los documentos sin snapshot dependen hoy de estos datos |
| Contacto | Comunicación | Cascada | No, salvo documento o solicitud abierta | Sí | Sí | Necesario para responder a la supresión |
| Datos fiscales (`user_taxes`, NIF, certificado) | Facturar | Cascada | En el documento emitido | El certificado, sí | No en documentos | Requiere snapshot (BILLING) |
| Clientes | Destinatarios | Cascada | Sí si aparecen en documentos | Los no usados | A estudiar | Datos de terceros |
| Organizaciones | Metadatos fiscales | `SET NULL` en propietario | Si emiten documentos | Las huérfanas sin uso | A estudiar | Puede quedar huérfana |
| Parcelas | Trazabilidad | Cascada o `SET NULL` | Sí si tienen actividad | Las vacías | Titular, a estudiar | Cuaderno de campo |
| Cosechas y entregas | Trazabilidad y albaranes | Cascada | Sí | No | Titular, a estudiar | Afecta a bodegas y facturas |
| Campañas | Agrupar y firmar | Cascada | Sí si se usaron o firmaron | Las vacías | No las firmadas | La firma identifica a la persona |
| Vinos, depósitos | Trazabilidad | Cascada | Sí | Solo sin movimientos | — | |
| Existencias y movimientos | Inventario | Cascada | Sí | No | — | Rompe saldos |
| Facturas (todos los estados, anuladas, rectificativas) | Obligación económica | **Cascada** | **Sí** | No | No | Protegidas por la política; no por la BD |
| Albaranes | Entrega | Van con factura o `harvest_deliveries` en cascada | Sí | No | No | |
| Cobros y pagos | Económico | Cascada | Sí | No | A estudiar | |
| Series FAC-, R-, HS-, GP- y contadores (`users`, `invoicing_settings`) | No reutilizar números | Con la fila / cascada | **Sí** si se emitió | Solo sin uso | — | Recrear la cuenta reiniciaría numeración |
| `document_series` (rama `staging`) | Ídem | **Cascada** | **Sí** | No | — | Listada en la política; sin probar combinada |
| Auditoría (`*_audit_logs`, `security_events`) | Trazabilidad | `SET NULL`, cascada o sin clave | Sí, con plazo | Tras el plazo | Autoría, a estudiar | `agricultural_activity_audit_logs` cae en cascada |
| Soporte | Atención | Cascada | Con plazo | Sí tras el plazo | Sí | Hoy bloquea el borrado |
| Suscripciones | Cobro del servicio | Cascada | Sí si hubo cobro | Pruebas sin cobro, a estudiar | No | Borrar la fila no cancela en la pasarela [C, sin verificar] |
| Archivos (firmas, PDF, documentos, imágenes) | Evidencia | **No se borran del disco** (solo se ha leído el código) | Los de documentos, sí | Los demás | — | Falta inventario de rutas |
| Copias de seguridad | Recuperación | No las toca nadie | Según política | Por rotación | — | No inspeccionadas |

## Tras ADMIN-SECURITY-CLOSURE-01

Se añade el motivo `relations`: figurar como bodega, denominación o responsable de subcuentas de otra cuenta impide el borrado físico, por cualquier vía.
