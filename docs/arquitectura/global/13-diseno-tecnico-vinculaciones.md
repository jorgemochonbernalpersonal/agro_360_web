# 13 · Diseño técnico del sistema de vinculaciones con consentimiento

Estado: **decisiones aprobadas por el propietario; F0 (infraestructura), F1-0 (caracterización de C1), F1-1 (solicitud desde la web) y F1-2 (regla de «otra bodega» y solicitud desde la API) completadas y commiteadas, con C1 apagado**. Todos los interruptores nacen apagados y C1 no se activa mientras quede abierto algún bloqueante de §13.4. Este documento es la fuente de verdad técnica del diseño del sistema de vinculaciones y de los criterios para activarlo; amplía el doc 11 (diseño funcional) y el doc 12 (inventario y regularización), que no se duplican aquí.

Alcance de este documento: **qué se construye y en qué orden**. Hasta que cada fase se apruebe, **ningún comportamiento funcional cambia**: los interruptores nacen apagados y ningún punto de escritura existente se migra en F0.

## 1. Decisiones aprobadas

| # | Decisión |
|---|---|
| 1 | `link_request_id` nullable distingue vínculos nuevos (con consentimiento acreditado) de heredados (`NULL`, sin acreditar). Los heredados conservan su funcionamiento; no hay backfill. |
| 2 | Una vinculación nueva Supervisor–Bodega **no concede acceso transitivo** a parcelas de viticultores reales sin consentimiento específico. |
| 3 | En C3, C4 y E el **viticultor real debe aceptar**. Además se valida que la bodega destinataria está autorizada a recibirla, sin conceder permisos adicionales no aprobados. |
| 4 | El administrador normal puede **revocar, cancelar o reasignar con motivo registrado**; **no acepta** en nombre del titular. El administrador de solo lectura no interviene. |
| 5 | `WineryJoinRequest` (C2) no se migra ahora. |
| 6 | El acceso al cuaderno requiere **consentimiento separado y explícito** (D no cambia). |
| 7 | C1 se mantiene **desactivado** hasta comprobar compatibilidad con la app móvil y su flujo de solicitudes. |
| 8 | Los invariantes se aplicarán de forma centralizada, **pero primero se comprueba su compatibilidad** con datos y flujos existentes (inventario del doc 12). F0 **no** impone «una bodega por viticultor» ni «una D.O. por bodega». |
| 9 | Una D.O. debe **aceptar** la adscripción de una bodega que la selecciona en el registro. |
| 10 | Excepción a la decisión 8 solo para C1 (2026-11-19): con el interruptor activo, una solicitud C1 **no puede conceder un segundo vínculo con otra bodega**. `LinkRequestService` lo comprueba al solicitar y lo **revalida al aceptar**, con la misma regla que la web: cuenta cualquier vínculo con otra bodega, sea cual sea su origen, y no cuentan las filas sin bodega. Con el interruptor apagado, la API conserva su comportamiento heredado (lo permite). |

Principios (aprobados): ninguna solicitud pendiente concede acceso; consiente el titular o responsable autorizado; no se modifican ni eliminan automáticamente los vínculos existentes; las cuentas fantasma se revisan al reclamarse; las diferencias web/API se analizan antes de tocarse; ningún vínculo nuevo amplía permisos de supervisor, bodega o viticultor por efecto indirecto.

## 2. Arquitectura

### 2.1 Solicitud y vínculo son cosas distintas

- `link_requests` guarda **la solicitud y su historia**. Ninguna consulta de lectura de datos agrícolas la usa, así que una solicitud pendiente **no puede** conceder acceso.
- Las tres tablas de vínculo (`supervisor_winery`, `supervisor_viticulturist`, `winery_viticulturist`) siguen siendo las que conceden acceso. Una fila se crea **solo al aceptar** y lleva `link_request_id` apuntando a la solicitud.
- Se descartó añadir un estado «pendiente» a las tablas de vínculo: una fila pendiente sería leída como vínculo por unas 40 consultas existentes.

### 2.2 Piezas (F0)

| Pieza | Responsabilidad |
|---|---|
| `LinkType` (enum) | Reglas declarativas por tipo: roles de solicitante y de quien consiente, `source` resultante, si se solicita por este sistema, si su interruptor está activo |
| `LinkRequestStatus` (enum) | `pending`, `accepted`, `rejected`, `cancelled`, `expired`, `revoked` |
| `LinkRequest` (modelo) | Solicitud, relaciones, scopes, sin lógica de negocio |
| `LinkRequestService` | **Único escritor** del ciclo de vida: `request`, `accept`, `reject`, `cancel`, `revoke`, `expire`. Transaccional. Limita `message` y `revoke_reason` a 500 caracteres antes de escribir |
| `LinkRecordStore` | Lee y escribe las filas de las tres tablas de vínculo (existencia, contexto C3/C4, alta y baja por modelo). Solo lo usa el servicio |
| `LinkRequestPolicy` | Quién puede ver, responder, cancelar y revocar |
| `config/links.php` | Interruptor por tipo (todos `false`), caducidad, recordatorio, espera de reenvío |
| `AuditLog` (existente) | Traza de cada transición; `auditable` = `LinkRequest` |

`link_requests.context_id` guarda el tercero de los vínculos derivados: la **bodega** en C3 (el supervisor pide, el viticultor responde) y la **D.O.** en C4 (la bodega pide, el viticultor responde). Es `NULL` en el resto de tipos.

### 2.3 Tipos

| Tipo | Relación | Solicita | Consiente | Tabla / `source` |
|---|---|---|---|---|
| `supervisor_winery` (A) | Supervisor → Bodega | supervisor | bodega | `supervisor_winery` |
| `supervisor_viticulturist` (B) | Supervisor → Viticultor | supervisor | viticultor | `supervisor_viticulturist` |
| `winery_viticulturist_own` (C1) | Bodega → Viticultor real | bodega | viticultor | `winery_viticulturist` / `own` |
| `winery_viticulturist_self` (C2) | Viticultor → Bodega | viticultor | bodega | `winery_viticulturist` / `self`. **Sigue en `WineryJoinRequest`**; el tipo existe para revocar y para la política común, no se solicita por el servicio nuevo |
| `winery_viticulturist_do` (C3) | Supervisor asigna del pool a bodega | supervisor | viticultor (y la bodega debe estar supervisada por él) | `winery_viticulturist` / `supervisor` |
| `winery_viticulturist_pool` (C4) | Bodega toma del pool de su D.O. | bodega | viticultor (y la bodega debe tener a esa D.O. vigente) | `winery_viticulturist` / `supervisor` |
| `viticulturist_viticulturist` (E) | Viticultor crea/vincula viticultor | viticultor | titular (viticultor vinculado, si es cuenta real) | `winery_viticulturist` (`winery_id` NULL) / `viticulturist` + `parent_viticulturist_id` |

**Productor (rol híbrido).** El tipo define el *lado* (bodega o viticultor), no el rol. La elegibilidad usa `hasWineryAccess()` y `hasViticulturistAccess()`, y siempre responde el propio productor. No se corrige aquí la inconsistencia de que `PlotQueryBuilder::forUser` y `PlotPolicy::view` traten al productor solo como viticultor: un vínculo que lo sitúe en el lado bodega **no** cambia su visibilidad de parcelas.

## 3. Matriz de permisos y datos compartidos

«Qué concede» es **lo que el vínculo, por sí mismo, hace posible con los datos**. Nada de lo que no figure aquí se concede por efecto indirecto.

| Tipo | Quién ve a quién | Datos del viticultor compartidos al aceptar | Cuaderno / actividades / estadísticas | Edición |
|---|---|---|---|---|
| A | El supervisor ve la ficha de la bodega y su actividad agregada según módulos habilitados | Ninguno del viticultor. **No** hereda las parcelas de los viticultores reales de la bodega (decisión 2; ver §8.1) | Sin acceso | El supervisor no edita datos de la bodega |
| B | El supervisor ve al viticultor en su pool | Ficha y parcelas del viticultor (lectura) | Solo con consentimiento D separado | Sin edición, salvo fantasma gestionado por quien lo creó |
| C1 | La bodega ve al viticultor | Ficha y parcelas (lectura) | Solo con consentimiento D separado | La bodega edita únicamente fantasmas creados por ella (`PlotPolicy::canEditViticulturistForPlot`, sin cambios) |
| C2 | La bodega ve al viticultor | Ficha y parcelas (lectura) | Según flag de cuaderno ya existente | Sin cambios |
| C3 | La bodega ve al viticultor asignado; el supervisor ya lo veía por B | Ficha y parcelas (lectura) | Solo con consentimiento D separado | Sin edición |
| C4 | Igual que C3 | Ficha y parcelas (lectura) | Solo con consentimiento D separado | Sin edición |
| E | El viticultor creador ve al vinculado | Ficha y parcelas (lectura) y edición solo si es fantasma creado por él (`canEditViticulturist`, sin cambios) | Sin cambios | Sin cambios |

D (`NotebookAccessRequest`) no cambia: sigue siendo el único consentimiento que abre cuaderno, actividades y estadísticas. **Aceptar un vínculo nunca activa el flag de cuaderno.** El diálogo de aceptación puede ofrecer el consentimiento del cuaderno como casilla separada, que dispara una solicitud D explícita.

## 4. Compatibilidad de los flujos heredados con el interruptor apagado

- Con el interruptor de un tipo apagado, **el sistema se comporta exactamente como hoy**: los puntos de escritura existentes crean el vínculo directamente (con `link_request_id` `NULL`).
- F0 **no** migra ningún punto de escritura: el servicio existe pero nadie lo llama. El comportamiento es idéntico por construcción.
- Cuando una fase migre un punto de escritura, la rama «interruptor apagado» debe producir **el mismo efecto** que el código actual (mismos campos, mismas notificaciones, mismos códigos HTTP). Se prueba con un test de equivalencia por punto.
- `LinkRequestService::request()` **rechaza** tipos con el interruptor apagado: es una barrera contra uso accidental, no una vía alternativa.
- Los vínculos con `link_request_id NULL` se tratan como «heredados sin verificar»; `source = self` se considera consentido (clase L1 del doc 12). No se escribe nada en ellos.
- Sin versión de app: no hay camino heredado por cabecera o versión móvil (sería una puerta trasera al consentimiento).

## 5. Concurrencia, caducidad, duplicados y reenvío

### Concurrencia
- Cada transición va en `DB::transaction`. Aceptar, rechazar, cancelar, revocar y expirar leen la solicitud con `lockForUpdate` y **revalidan** estado, caducidad, roles vigentes y existencia previa del vínculo; no se fían de lo comprobado al solicitar.
- Dos aceptaciones simultáneas: la segunda ve el estado ya cambiado y falla. Los índices únicos de las tablas de vínculo son la segunda barrera. En `winery_viticulturist` el índice único solo cubre el mismo par `(winery_id, viticulturist_id)`: no impide que dos bodegas distintas acepten a la vez solicitudes C1 para el mismo viticultor (ver §13.3).
- **Verificación y limitación.** Los tests automáticos son secuenciales: no ejercen concurrencia real, porque `RefreshDatabase` envuelve cada test en una única transacción. El 2026-11-19 se comprobó a mano con dos procesos PHP sincronizados por reloj sobre la BD de test: 6 rondas de aceptación de la misma solicitud (siempre un único vínculo y una única entrada de auditoría) y 6 rondas de solicitud del mismo par (siempre una única solicitud pendiente). No se puede distinguir en esa prueba si el proceso rechazado lo paró la comprobación previa o el índice único; el índice tiene su propio test. Esta comprobación **no forma parte de la suite**; debe repetirse si cambian `accept` o `request`.

### Duplicados
- **Una sola solicitud pendiente** por `(type, requester_id, target_id)`: `pending_flag` vale `1` si está pendiente y `NULL` en otro caso, con `unique(type, requester_id, target_id, pending_flag)`. MariaDB no tiene índices parciales; los `NULL` no colisionan. El servicio comprueba antes para dar un mensaje claro, y el índice protege la carrera.
- No se solicita si el vínculo del mismo par ya existe.

### Caducidad y recordatorio
- `expires_at = ahora + 30 días`; recordatorio a los 7 días (`reminded_at` evita duplicarlo). Configurable en `config/links.php`.
- Una solicitud caducada **no puede aceptarse** aunque el comando de caducidad no haya corrido todavía: `accept` comprueba `expires_at`.
- El comando programado de caducidad/recordatorio y las notificaciones se implementan en la fase que migre el primer punto de escritura; F0 solo incluye el método `expire()` del servicio.

### Reenvío
- Tras **rechazo**: no se puede volver a pedir el mismo par y tipo durante `resend_cooldown_days` (propuesta: 30; **pendiente de confirmar**).
- Tras **cancelación** o **caducidad**: se puede volver a pedir de inmediato.
- Solo el solicitante puede cancelar; cancelar libera el índice de pendientes.

## 6. Cuentas fantasma y reclamación

- Una cuenta fantasma (`can_login = false`) **no puede consentir**: no tiene a nadie que responda. Los vínculos con un fantasma que crea o gestiona quien lo vincula **quedan exentos de solicitud** (el responsable es quien lo creó) y no se pasan por este flujo.
- Al **reclamar** la cuenta (`ClaimAccount`), la revisión de vínculos (F5) mostrará al titular los vínculos existentes y le pedirá confirmar cada uno. Hoy el formulario aplica una única casilla de cuaderno a todos los vínculos: se sustituye por decisión por vínculo.
- Hasta F5 `ClaimAccount` no cambia.
- Un vínculo nunca se convierte de «fantasma» a «real» sin que el titular lo vea.

## 7. Política de revocación

- **Quién:** cualquiera de las dos partes. El administrador normal con motivo registrado. El administrador de solo lectura, nunca.
- **Qué hace:** marca la solicitud como `revoked` (con `revoked_at`, `revoked_by`, `revoke_reason`, `revoked_by_admin`) y **elimina la fila del vínculo**. La solicitud **se conserva** como historia.
- **Datos históricos:** parcelas, actividades, facturas y demás datos **no se borran ni se reasignan**; la revocación quita el acceso, no los datos. El registro de `AuditLog` conserva quién, cuándo y por qué.
- **Efectos laterales de los modelos:** `SupervisorWinery::deleting` convierte vínculos `supervisor` en `own` y borra habilidades; eso es el comportamiento actual de desvincular y se mantiene, pero **debe revisarse antes de activar A** (§9, F3).
- **Notificación y evaluación de impacto:** la parte afectada es notificada; el diálogo de revocación muestra el impacto (qué dejará de ver). Se implementa junto a la fase que active la revocación (F5).
- **Vínculos heredados** (`link_request_id NULL`) no tienen solicitud que marcar: su revocación por el titular es F5.

## 8. Riesgos de efectos indirectos sobre permisos

### 8.1 Transitividad A → C
Hoy el supervisor lee las parcelas de los viticultores de sus bodegas (`forSupervisor` rama 1: A ⨝ C). Una A **nueva** ampliaría de golpe el acceso a todos los viticultores reales ya vinculados a esa bodega. Mitigación (fase F3, **antes** de activar A): para A con `link_request_id` no nulo, la rama exige además que el viticultor sea fantasma o tenga vínculo B o consentimiento propio con ese supervisor. Las A heredadas (`NULL`) no cambian. **F0 no toca `PlotQueryBuilder` ni `PlotPolicy`.**

### 8.2 Otros
| Riesgo | Mitigación |
|---|---|
| Un punto de escritura aparte del servicio crea vínculos sin consentimiento | Test guardarraíl (como el de `roleRoute`) con lista de excepciones que solo decrece |
| C3/C4 dan a la bodega acceso consentido solo a la D.O. | El viticultor real acepta (decisión 3) |
| Aceptar C1 abre el cuaderno | Aceptar nunca toca `notebook_access`; test que lo comprueba |
| Un administrador acepta por otro | La Policy solo deja responder a `target_id`; test negativo para admin |
| Revocar A borra módulos y reconvierte vínculos | Revisión de `deleting` antes de F3 |
| Productor en ambos lados | El tipo fija el lado; el productor responde siempre él mismo |
| Invariantes (una bodega, una D.O.) incompatibles con datos reales | No se imponen hasta medir con el inventario del doc 12 (decisión 8) |
| Búsqueda parcial de la API (`LIKE`) permite localizar cuentas ajenas | Pasa a coincidencia exacta al activar C1 |

## 9. Fases, criterios de aceptación y tests focalizados

Cada fase es un conjunto de commits atómicos, revisado antes de la siguiente. Los tests se ejecutan solo sobre lo tocado; nunca la suite completa por defecto ni dos ejecuciones sobre la misma base de datos.

| Fase | Contenido | Cambia comportamiento | Criterios de aceptación | Tests focalizados |
|---|---|---|---|---|
| **F0** | Migraciones aditivas, `LinkRequest`, enums, servicio, Policy, `config/links.php`, `AuditLog` | **No** | Migraciones aplican y revierten; ningún interruptor activo; ningún punto de escritura llama al servicio; pendiente no concede acceso; transiciones y Policy correctas | Servicio por operación; Policy por rol; esquema y vínculos heredados intactos |
| **F1** | Migrar los puntos de C1 al servicio (interruptor apagado) | No | Equivalencia exacta con interruptor apagado; contrato API sin cambios | Equivalencia por punto; contrato API; guardarraíl |
| **F2** | B | No hasta activar | Igual | Operaciones × B; equivalencia |
| **F3** | A, regla transitiva, revisión de `deleting`, aceptación de la D.O. en el registro | Solo con interruptor | La A nueva no amplía lectura de parcelas; A heredada igual | Acceso supervisor a reales y fantasmas, antes y después; `PlotPolicy` por rol |
| **F4** | C3, C4 y E | No hasta activar | El viticultor real acepta; bodega autorizada validada | Operaciones × tipo |
| **F5** | Revocación por el viticultor, revisión en `ClaimAccount`, notificaciones, comando de caducidad | Sí (nuevas capacidades) | Ambas partes revocan con notificación y trazabilidad | Revocación; reclamación; comando |
| **API** | `POST /link` 202 + endpoint de pendientes + respuesta móvil | Contrato | Coordinado con la app (decisión 7) | Contrato 201 apagado / 202 encendido |

## 10. Compatibilidad web y API

- La web (`forWinery`, `forSupervisor`) y la API de bodega (`Api/Winery/PlotController`) difieren hoy en cómo tratan `notebook_access`. **No se alinean aquí**: primero se mide con el inventario (doc 12) y se decide aparte.
- El único cambio de contrato previsto: `POST /winery/viticulturists/link` pasa de **201** con el vínculo a **202** con la solicitud pendiente cuando C1 esté activo. Cambios aditivos previos: endpoint de solo lectura de solicitudes pendientes y campo `link_status`.
- **Contrato 202 (F1-2, solo con el interruptor C1 activo).** `{message, data}` con `data = {id, name, link_status: "pending", link_request: {id, status, requested_at, expires_at}}`; `data.id` es el viticultor, como en el 201. No incluye email, `can_login`, `source`, `notes` ni `notebook_access`: aún no hay vínculo. Una `LinkRequestException` responde **422** `{message}`, como el 422 «ya vinculado». Los reintentos de una solicitud pendiente responden 422 de forma provisional; la idempotencia se revisará al coordinar la app. Los errores técnicos no se capturan y los resuelve el manejador global (ver §13.2).
- El viticultor no puede responder hoy en ningún sitio: ni la web ni la API tienen bandeja ni endpoints de respuesta. C1 no se activa hasta resolverlo.
- **No verificado:** versión de la app en producción, si envía su versión y si gestiona un 202.

## 11. Verificación previa a F0

Comprobado en código (sin ejecutar nada):
- Las tres tablas de vínculo tienen `$fillable` explícito; una columna nueva nullable no entra en asignación masiva.
- Ningún código serializa filas de vínculo enteras ni lista columnas.
- `AuditLog` es polimórfico (`auditable_type/id`), con `old_values`, `new_values` y `metadata`; sirve sin cambios.
- La Policy se resuelve por convención de nombres (`App\Models\LinkRequest` → `App\Policies\LinkRequestPolicy`). El mapa `$policies` de `AppServiceProvider` no se utiliza en ningún sitio, así que no se añade ahí.
- Los puntos de escritura existentes no se tocan: la F0 solo añade ficheros y migraciones.

## 12. Qué no está verificado

- Datos reales: volumen y calidad de los vínculos (inventario del doc 12 sin ejecutar).
- Comportamiento de la app móvil con respuestas nuevas.
- El valor del tiempo de espera de reenvío (30 días) es una propuesta.

## 13. Pendientes prioritarios

### 13.1 `POST /api/v1/winery/viticulturists/link` responde 500 y deja el vínculo creado (defecto heredado)

- **Síntoma:** si el par bodega–viticultor ya tiene una `NotebookAccessRequest` respondida (aprobada o rechazada), la llamada responde **500**.
- **Causa:** `notebook_access_requests` tiene clave única `(winery_id, viticulturist_id)` y `Api\Winery\ViticulturistController::link` solo busca solicitudes **pendientes** antes de insertar una nueva.
- **Efecto:** no hay transacción. La fila de `winery_viticulturist` se crea (o se reutiliza la fila sin bodega) **antes** del `INSERT` que falla, así que la operación queda **parcialmente completada**: el cliente recibe un error, el vínculo existe y un reintento responde 422 «ya vinculado».
- **Caracterizado en:** `ViticulturistLinkCharacterizationTest::test_link_after_an_answered_notebook_request_fails_with_500_but_keeps_the_link_row_inherited_defect`.
- **No se corrige en F1.** Será una tarea independiente: transacción que englobe vínculo y solicitud de cuaderno, test de regresión que sustituya al de caracterización y contrato público (201 y esquema de respuesta) sin cambios salvo autorización expresa.

### 13.2 El manejador global de la API expone mensajes técnicos fuera de producción (transversal)

- **Síntoma:** en `bootstrap/app.php:104-111`, cualquier excepción no controlada en `api/*` responde `$e->getMessage()` cuando el entorno no es `production`. En un entorno accesible desde fuera (por ejemplo staging), un error SQL llegaría al cliente con la consulta y la conexión.
- **Relacionado:** el 404 de `findOrFail` se convierte en `NotFoundHttpException` conservando el mensaje («No query results for model [App\Models\User] N»), y el render de `HttpException` (`bootstrap/app.php:96-101`) lo devuelve tal cual en cualquier entorno. Comprobado leyendo `Handler::render` y `prepareException`, sin ejecutarlo.
- **Alcance:** toda la API, no solo las vinculaciones. Ni F1-1 ni F1-2 lo agravan: solo `LinkRequestException` se convierte en mensaje funcional.
- **No se corrige en F1.** Será una tarea independiente, a decidir: condicionar el detalle a `app.debug` en vez de al entorno y dar un mensaje genérico en los 404 de modelo. Comprobar antes si la app móvil o las herramientas de soporte dependen de esos mensajes.

### 13.3 La aceptación concurrente de solicitudes C1 de bodegas distintas puede crear dos vínculos (BLOQUEANTE DE ACTIVACIÓN de C1)

- **Estado: BLOQUEANTE DE ACTIVACIÓN de C1.** El interruptor `links.enabled.winery_viticulturist_own` no se enciende hasta que exista una solución verificable (ver «Requisito para activar C1»). El propietario lo clasificó así el 2026-11-20 y pidió no descartarlo por improbable: la frecuencia real no está medida.
- **Escenario:** las bodegas A y B tienen cada una una solicitud C1 pendiente para el mismo viticultor V. Las solicitudes no se excluyen entre sí (la unicidad de pendientes incluye `requester_id`, §5) y las dos aceptaciones se ejecutan a la vez.
- **Causa 1, el bloqueo:** `LinkRequestService::accept` delega en `transition`, que abre una `DB::transaction` y aplica `lockForUpdate` a **la fila de `link_requests` de su propia solicitud, no al viticultor**. Las dos aceptaciones bloquean filas distintas y no se esperan.
- **Causa 2, comprobar y escribir no son atómicos:** dentro de esa transacción, `assertNoConflict` revalida la decisión 10 con `LinkRecordStore::belongsToAnotherWinery`, una lectura **sin bloqueo**, y después `LinkRecordStore::create` inserta el vínculo. Si las dos aceptaciones comprueban antes de que la otra confirme, ambas ven «sin vínculo con otra bodega» y ambas insertan.
- **Causa 3, la base de datos no lo impide:** la única unicidad de `winery_viticulturist`, además de la clave primaria, es `(winery_id, viticulturist_id)`; no hay unicidad por `viticulturist_id`. Los vínculos (A, V) y (B, V) no colisionan.
- **Efecto previsto:** V queda con vínculos vigentes con dos bodegas, lo que la decisión 10 prohíbe para C1. Cada aceptación es válida por separado (V consintió ambas): el fallo es de invariante, no de consentimiento.
- **Deducido del código, no reproducido:** las causas 1 y 2 salen de leer `LinkRequestService` y `LinkRecordStore`; la causa 3, de las migraciones y del esquema de la BD de test (`information_schema.STATISTICS`; el esquema de producción no se ha consultado). No se ha observado el doble vínculo en ninguna ejecución.
- **Comprobado con tests secuenciales:** la regla funciona cuando el vínculo con otra bodega ya existe, al solicitar (`LinkRequestRequestTest::test_request_is_refused_by_the_service_when_the_viticulturist_is_linked_to_another_winery`) y al aceptar (`LinkRequestAcceptTest::test_accepting_c1_is_refused_when_the_viticulturist_joined_another_winery_meanwhile`). Eso no ejercita dos aceptaciones simultáneas.
- **No comprobado:** ninguna prueba, automática ni manual, ha ejecutado dos aceptaciones simultáneas de solicitudes de bodegas distintas. La suite no puede (§5: `RefreshDatabase` envuelve cada test en una transacción) y la comprobación manual del 2026-11-19 (§5) cubrió la aceptación de la **misma** solicitud, no este caso. Es un **riesgo deducido, no un fallo reproducido**.
- **Relación con §5:** §5 cubre la aceptación simultánea de la misma solicitud: la segunda ve el estado ya cambiado y falla, y el índice único es la segunda barrera. Aquí son dos solicitudes: el bloqueo de la solicitud no las serializa y el índice `(winery_id, viticulturist_id)` no las detiene, así que esa segunda barrera no cubre este caso.
- **Requisito para activar C1:** la exclusividad de la decisión 10 debe quedar garantizada por una **solución transaccional verificable**: comprobación e inserción serializadas respecto al viticultor, no solo respecto a la solicitud. La verificación exige concurrencia real (dos procesos), que la suite secuencial no ofrece. Cómo se serializa, cómo se reproduce el fallo y cómo se prueba la solución se decide en una **revisión específica**; no se implementa hasta entonces.
- **Lo que este apartado no decide:** no elige la técnica de bloqueo y **no impone ninguna restricción única de base de datos**. Antes de plantearla habría que medir los datos heredados (decisión 8; inventario del doc 12 sin ejecutar): con el interruptor apagado la API permite varias bodegas por viticultor, así que pueden existir ya, y las filas sin bodega no cuentan para la regla.
- **Compatibilidad con vínculos heredados:** la solución no puede modificar ni eliminar automáticamente vínculos existentes (principios aprobados, §1); los heredados (`link_request_id` `NULL`) conservan su funcionamiento (decisión 1) y con el interruptor apagado el comportamiento sigue siendo el actual (§4). La regla solo impide **crear** un segundo vínculo con C1; no repara los que ya existan.
- **Alcance:** este apartado trata de dos aceptaciones C1 entre sí. Otros puntos de la web, la API y el registro crean filas de `winery_viticulturist` sin pasar por `LinkRequestService` (búsqueda de `WineryViticulturist::create` en `app/`); la revisión específica decidirá si la garantía debe alcanzarlos.

### 13.4 Bloqueantes de activación de C1 (lista consolidada)

- **Estado: C1 apagado.** `links.enabled.winery_viticulturist_own` y los demás interruptores nacen apagados y solo se encienden dentro de los tests. C1 no se activa mientras quede abierto cualquiera de estos nueve bloqueantes. **Ninguno está resuelto.**
- **Origen y fuente de verdad.** El propietario los fijó el 2026-11-20: el primero, con la orden expresa de no descartarlo por improbable (§13.3), y los otros ocho como «otros bloqueantes de activación» que se mantienen pendientes. Esta es la única lista y aquí se mantiene el estado de cada uno. El roadmap de consolidación del viticultor ([doc 10](../viticultor-consolidacion/10-roadmap-consolidacion.md), §7) la resume y remite a este apartado.
- **Niveles.** **L** = comprobado leyendo el código en `HEAD`, sin reproducción. **H** = hipótesis o dato sin medir. **R** = reproducido con una prueba ejecutada: solo el 9, con el test de caracterización de §13.1 (suite `Api`, que CI no ejecuta).

| # | Bloqueante | Situación comprobada | Dónde se trata | Estado |
|---|---|---|---|---|
| 1 | Carrera al aceptar a la vez solicitudes C1 de bodegas distintas | Riesgo deducido del código, no reproducido (**L**) | §13.3 | Abierto |
| 2 | Compatibilidad con la app móvil | Sin verificar: versión de la app en producción, si envía su versión y si gestiona un 202 (**H**) | Decisión 7; §10; §12 | Abierto |
| 3 | Pantalla y endpoints para que el viticultor responda | Solo `request()` tiene llamadores (`Livewire/Winery/Viticulturists/Invite.php:148`, `Api/Winery/ViticulturistController.php:331`). Ninguna ruta, vista o clase de `app/` llama a `accept`, `reject`, `cancel`, `revoke` ni `expire` fuera de los tests (**L**) | §10 | Abierto |
| 4 | Notificaciones, recordatorios y caducidad | `expire()` existe (`LinkRequestService.php:109`), pero ningún comando programado ni notificación usa `LinkRequest`. El §5 preveía ambos para la fase que migrase el primer punto de escritura (**L**) | §5; F5 en §9 | Abierto |
| 5 | Gestión segura de las filas antiguas con `winery_id` NULL | La vía heredada reutiliza la fila sin bodega (`Api/Winery/ViticulturistController.php:135-145`, `Livewire/Winery/Viticulturists/Invite.php:109-118`); aceptar crea siempre una fila nueva (`LinkRecordStore.php:110-118`) y la regla de la decisión 10 no cuenta las filas sin bodega. Falta definir qué ocurre con la fila antigua (**L**) | Decisión 10; §13.1 | Abierto |
| 6 | Herencia de beta según origen | `inheritBeta` se aplica al crear la cuenta (`ViticulturistOnboardingService.php:47`) y en la vía heredada de la web (`Invite.php:128`), no en la de la API ni en `LinkRequestService::accept` (**L**). Falta definir la herencia según el origen del vínculo | — | Abierto |
| 7 | Solicitud explícita del consentimiento del cuaderno | Con C1 activo el 202 no crea ninguna `NotebookAccessRequest` y la API no tiene otro endpoint para pedirla; el 201 heredado la crea sin que la respuesta lo indique (`Api/Winery/ViticulturistController.php:157-169`). La web sí puede pedirla (`Livewire/Winery/Viticulturists/Show.php:122`) (**L**) | Decisión 6; §3 | Abierto |
| 8 | Revocación coherente con el historial | `LinkRequestService::revoke` (`:81`) no tiene llamadores; la desvinculación web (`Livewire/Winery/Viticulturists/Index.php:102`) borra la fila del vínculo sin marcar la solicitud como revocada (**L**) | §7 | Abierto |
| 9 | 500 heredado de `POST /link` | Defecto heredado, reproducido por el test de caracterización y sin corregir (**R**) | §13.1 | Abierto |

- **Lo que este apartado no decide:** no resuelve ni prioriza ningún bloqueante, no cambia ninguna decisión funcional y no asigna fases. Cada uno exige su propia revisión antes de activar C1.
