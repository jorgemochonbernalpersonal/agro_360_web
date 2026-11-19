# 12 · Inventario y estrategia de regularización de los vínculos existentes (D-2)

Estado: **PROPUESTA para revisión**. Decisión D-2: los vínculos existentes **se conservan**; no se migran ni se eliminan automáticamente. **No se ha ejecutado ninguna consulta contra datos reales** (CLAUDE.md §10); este documento contiene el inventario como consultas de solo lectura para que las revises y las ejecutes, o autorices a ejecutarlas, sobre una copia o con un usuario de solo lectura.

## 1. Qué se quiere saber

Las tres relaciones (doc 11 §2) se han creado de formas distintas. Para regularizarlas hay que clasificar cada fila en una de estas clases:

| Clase | Descripción | ¿Regularización necesaria? |
|---|---|---|
| **L1 — Consentida** | `winery_viticulturist.source = 'self'` (el viticultor solicitó y la bodega aceptó mediante `WineryJoinRequest`) | No |
| **L2 — Cuenta creada por el vinculador** | La persona era una cuenta fantasma (`can_login=false`) creada por quien la vinculó, y activó la cuenta después | Revisar solo la activación (doc 11 §4.3) |
| **L3 — Cuenta real vinculada unilateralmente** | Cuenta con `can_login=1` anterior al vínculo, creada sin intervención del vinculador (`Invite::link`, API `link`, `linkExistingGrower`, `assignFromDO`, `assignViticulturist`) | **Sí: principal objetivo** |
| **L4 — Supervisor → bodega** | `supervisor_winery`: no existe ningún flujo de consentimiento; todas las filas creadas por el supervisor (salvo registro propio) son candidatas | **Sí** |
| **L5 — Derivadas** | `winery_viticulturist` con `source = 'supervisor'` | **Sí** (la persona consintió, como mucho, a la D.O.) |
| **L6 — Anómalas** | Huérfanas, duplicadas o que rompen invariantes | Corrección aparte |

Limitación: `users` no tiene `created_by` (según las migraciones leídas), por lo que «cuenta creada por el vinculador» se aproxima con fechas (`users.created_at` frente a la fecha del vínculo) y con `users.activated_at` (lo fija `UserObserver` al activar un fantasma). Son **heurísticas**, no pruebas. Verifica los nombres de columna contra el esquema real antes de ejecutar (el volcado `database/schema/pgsql-schema.sql` está desfasado respecto al uso de MySQL, V).

## 2. Inventario (consultas MySQL de solo lectura; no ejecutadas)

Ejecutar sobre una réplica o una copia, con un usuario de solo lectura. Para la revisión basta el **resultado agregado**; los listados con ids solo se usan si hace falta investigar un caso, sin volcar datos personales fuera del entorno.

```sql
-- 1. Volumen por tipo y por origen
SELECT 'supervisor_winery', COUNT(*) FROM supervisor_winery
UNION ALL SELECT 'supervisor_viticulturist', COUNT(*) FROM supervisor_viticulturist
UNION ALL SELECT 'winery_viticulturist', COUNT(*) FROM winery_viticulturist
UNION ALL SELECT 'notebook_access_requests', COUNT(*) FROM notebook_access_requests;
SELECT source, COUNT(*) FROM winery_viticulturist GROUP BY source;
SELECT status, COUNT(*) FROM notebook_access_requests GROUP BY status;

-- 2. L3: cuentas reales vinculadas unilateralmente (heurística por fechas)
SELECT wv.source, COUNT(*) AS filas
FROM winery_viticulturist wv
JOIN users u ON u.id = wv.viticulturist_id
WHERE u.can_login = 1
  AND wv.source IN ('own', 'supervisor')
  AND u.created_at < wv.created_at - INTERVAL 1 MINUTE
GROUP BY wv.source;
-- Separar las que fueron fantasmas activadas (L2): añadir  AND u.activated_at IS NOT NULL

SELECT COUNT(*) FROM supervisor_viticulturist sv
JOIN users u ON u.id = sv.viticulturist_id
WHERE u.can_login = 1 AND u.created_at < sv.created_at - INTERVAL 1 MINUTE;

-- 3. L4: supervisor → bodega
SELECT COUNT(*) AS filas, SUM(assigned_by = supervisor_id) AS autoasignadas
FROM supervisor_winery;

-- 4. L5: derivadas
SELECT COUNT(*) FROM winery_viticulturist WHERE source = 'supervisor';

-- 5. L6: anomalías
SELECT COUNT(*) AS sin_bodega FROM winery_viticulturist WHERE winery_id IS NULL;
SELECT viticulturist_id, COUNT(*) AS n FROM winery_viticulturist
 WHERE winery_id IS NULL GROUP BY viticulturist_id HAVING n > 1;                -- duplicados que esquivan la unicidad
SELECT viticulturist_id, COUNT(DISTINCT winery_id) AS bodegas FROM winery_viticulturist
 WHERE winery_id IS NOT NULL GROUP BY viticulturist_id HAVING bodegas > 1;      -- invariante «una bodega»
SELECT winery_id, COUNT(*) AS das FROM supervisor_winery GROUP BY winery_id HAVING das > 1;
SELECT viticulturist_id, COUNT(*) AS supervisores FROM supervisor_viticulturist
 GROUP BY viticulturist_id HAVING supervisores > 1;
SELECT COUNT(*) FROM notebook_access_requests
 WHERE (winery_id IS NULL AND supervisor_id IS NULL) OR (winery_id IS NOT NULL AND supervisor_id IS NOT NULL);

-- 6. Coherencia del flag de cuaderno
SELECT COUNT(*) FROM winery_viticulturist wv
LEFT JOIN notebook_access_requests nar
  ON nar.winery_id = wv.winery_id AND nar.viticulturist_id = wv.viticulturist_id
WHERE wv.notebook_access = 1 AND nar.id IS NULL;

-- 7. Exposición cruzada: pool de un supervisor con viticultores en bodegas que ese supervisor NO supervisa
SELECT COUNT(*) FROM supervisor_viticulturist sv
JOIN winery_viticulturist wv ON wv.viticulturist_id = sv.viticulturist_id AND wv.winery_id IS NOT NULL
LEFT JOIN supervisor_winery sw ON sw.supervisor_id = sv.supervisor_id AND sw.winery_id = wv.winery_id
WHERE sw.id IS NULL;

-- 8. Solicitudes de cuaderno sin respuesta
SELECT COUNT(*) FROM notebook_access_requests
WHERE status = 'pending' AND requested_at < NOW() - INTERVAL 30 DAY;
```

**Entregable para revisión:** una tabla con una fila por clase (L1–L6) y su recuento, sin datos personales.

## 3. Estrategia de regularización (no destructiva)

Principios: **nada se elimina ni se migra automáticamente (D-2)**; el acceso actual **se mantiene** hasta que la parte afectada decida; todo avance es reversible.

| Paso | Qué ocurre | Cambia datos |
|---|---|---|
| 1 | **Inventario** (§2) revisado por el propietario | No |
| 2 | **Marcar** los vínculos heredados: añadir una marca nullable (p. ej. `consent_status` con valores `legacy_unverified`, `confirmed`, `declined`) a las tres tablas de vínculo, con valor por defecto `legacy_unverified` para las filas existentes. Es una migración aditiva y sin pérdida | Sí, aditivo |
| 3 | **Informe de solo lectura** para el administrador con los vínculos `legacy_unverified` por clase y por antigüedad | No |
| 4 | **Campaña de confirmación opcional** para L3, L4 y L5: se notifica a la parte afectada («X tiene acceso a tus datos; ¿lo confirmas?»). Respuesta `confirmed` mantiene el vínculo; `declined` lo **revoca** (acción de esa persona, no del sistema) | Solo por decisión del afectado |
| 5 | Las filas sin respuesta **permanecen** como `legacy_unverified`. Una decisión posterior del propietario podría fijar una política (p. ej. limitar capacidades, no borrar) | No |
| 6 | Las anomalías L6 se corrigen en tareas independientes, una por tipo, con revisión caso a caso | Sí, caso a caso |
| 7 | Cuando existan solicitudes de vínculo (doc 11), los vínculos nuevos nacen `confirmed` | — |

Decisiones que quedan en tus manos (doc 11 §7 y estas):
- ¿Se envía la campaña de confirmación o se queda solo el informe?
- ¿Qué se hace tras un plazo sin respuesta? (por defecto: nada).
- ¿Se informa a las personas afectadas de que existe un vínculo no confirmado?
- Las clases L2 se considerarán legítimas si activaron la cuenta desde la invitación del propio vinculador; confirmar.

## 4. Riesgos

| Riesgo | Mitigación |
|---|---|
| Las heurísticas de fechas clasifican mal algunas filas | El inventario es un punto de partida; no decide acciones por sí solo |
| La campaña de confirmación genera ruido o desconfianza | Opcional; texto revisado por el propietario; envío por lotes |
| Una revocación por el afectado rompe flujos de la bodega o la D.O. (facturas, informes) | Avisar al vinculador y mostrar el impacto antes de revocar |
| Datos reales expuestos al ejecutar el inventario | Usuario de solo lectura, copia o réplica, solo agregados |
| La marca nueva requiere migración | Aditiva y nullable; sin tocar datos existentes; se prueba en el entorno de test |

## 5. Qué no he verificado

- Ningún dato real ni el volumen de filas.
- Que los nombres de columna usados coincidan con el esquema de producción.
- Qué porcentaje de L3 corresponde a cuentas que realmente aceptaron de palabra a la bodega o a la D.O. fuera de la aplicación.
