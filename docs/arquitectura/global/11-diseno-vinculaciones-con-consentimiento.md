# 11 · Diseño: vinculaciones con solicitud y aceptación explícita (D-1)

Estado: **DISEÑO para revisión**. No se ha implementado nada ni se han cambiado las reglas de vinculación vigentes (decisión del propietario mientras D-1 y D-2 estén en diseño). Marcas: **V** = verificado leyendo el código; **I** = inferido.

## 1. Dirección aprobada

Toda vinculación que concede acceso a datos requiere **solicitud y aceptación explícita** de la parte cuyos datos se exponen. Se reutiliza `NotebookAccessRequest` donde su comportamiento encaje. Los vínculos existentes se conservan (D-2). Mínimo privilegio (D-3).

## 2. Qué hay hoy (resumen verificado)

| Relación | Tabla / modelo | Quién la crea hoy | ¿Consentimiento del vinculado? |
|---|---|---|---|
| A. Supervisor → bodega | `supervisor_winery` / `SupervisorWinery` | El supervisor (`Oversight/Wineries/Index::linkWinery`, `Census/Index::assignWinery`); también `UserRegistrationService` al registrar una bodega propia | **No** |
| B. Supervisor → viticultor («pool») | `supervisor_viticulturist` | El supervisor (`Concerns/WithGrowerLink`, `WithGrowerCreate`) | **No** para cuentas reales |
| C. Bodega → viticultor | `winery_viticulturist` (`source`: `own`, `supervisor`, `viticulturist`, `self`) | Bodega (`Invite::link`, API `POST /winery/viticulturists/link`), supervisor (`assignViticulturist`, `Growers/Show::assignWinery`), bodega desde la D.O. (`assignFromDO`), viticultor (`WineryJoinRequest` → `approveJoinRequest`, `source=self`) | **Solo en `self`**; el resto, no |
| D. Acceso al cuaderno | `notebook_access_requests` + flag `notebook_access` en B y C | Bodega o supervisor solicita; el viticultor responde | **Sí**, pero presupone que el vínculo C o B ya existe |

Datos concretos que cada vínculo concede (V, doc de investigación): `forWinery` y `forSupervisor` devuelven **todas las parcelas** del viticultor vinculado, sin mirar `notebook_access`; la bodega puede crear parcelas a su nombre y seleccionarlo en facturas de uva y recepciones; el supervisor ve cosechas y notas de la bodega y, vía `toggleAbility`, **activa o retira módulos de la bodega**. La búsqueda de candidatos devuelve `email` y `dni` con coincidencia parcial.

Además (V): ni `Invite::link` ni el endpoint API aplican de forma homogénea la regla «un viticultor solo en una bodega» (solo Livewire `Invite`); `SupervisorWinery` permite varias D.O. por bodega a pesar del comentario del modelo; y el vínculo C con `NULL` en `winery_id` evita la unicidad.

## 3. Ajuste honesto a «reutilizar `NotebookAccessRequest`»

`NotebookAccessRequest` **no encaja como almacén de las solicitudes de vínculo** (V):
- Está atado a dos formas de solicitante (`winery_id` XOR `supervisor_id`) y a un único destino, el viticultor (`viticulturist_id NOT NULL`). No puede expresar supervisor → bodega.
- Representa el consentimiento de **un flag sobre un vínculo ya creado**, no el vínculo.
- No tiene tipo, caducidad ni estado de revocación (una revocación se guarda como `rejected` o se borra).
- Textos y pantallas son específicos del cuaderno.

Sí es reutilizable **su flujo completo**: estados, notificación al destinatario (`NotebookAccessRequestedNotification` y `Responded`), bandeja de entrada del destinatario (`Viticulturist/WineryAccess/Index`), recordatorio semanal (`SendNotebookAccessReminders`) y el patrón de tests. Y existe una plantilla más cercana para la solicitud de vínculo: `WineryJoinRequest` (viticultor → bodega) con `status`, `message`, `requested_at`/`responded_at` y unicidad por pareja.

**Propuesta:** una tabla nueva de **solicitudes de vínculo** (`link_requests`) que generaliza `WineryJoinRequest` a las tres relaciones y copia el flujo de notificación y bandeja; `NotebookAccessRequest` se queda como **segunda capa** (vínculo ≠ acceso al cuaderno). Es la opción que menos toca lo existente. Alternativa descartada: ampliar `NotebookAccessRequest` con tipo y destinos nulos (dos claves únicas con columnas nulas, difícil de evolucionar).

### 3.1 Modelo de datos propuesto (no implementado)

`link_requests`:

| Columna | Significado |
|---|---|
| `type` | `supervisor_winery`, `supervisor_viticulturist`, `winery_viticulturist` |
| `requester_id`, `target_id` | usuarios (FK, `cascade`); siempre dos usuarios distintos |
| `origin` | `direct` (solicitado por el que gana acceso), `derived` (basado en otro vínculo: p. ej. el supervisor asigna a una bodega un viticultor de su pool), `join` (iniciado por el viticultor: sustituye a `WineryJoinRequest`, `source=self`) |
| `status` | `pending`, `accepted`, `rejected`, `cancelled`, `expired`, `revoked` |
| `message` | texto opcional del solicitante |
| `requested_at`, `responded_at`, `responded_by`, `expires_at` | trazabilidad |
| único | `(type, requester_id, target_id)` donde `status = pending` (restricción de aplicación o columna generada) |

Los vínculos (`supervisor_winery`, `supervisor_viticulturist`, `winery_viticulturist`) **se crean al aceptar** y siguen siendo las tablas que consultan las Policies y los scopes: no se cambia el modelo de lectura. El historial de la solicitud sirve de auditoría.

## 4. Flujos por tipo de relación

### 4.1 Reglas comunes

1. **Solicita** quien obtendría acceso; **acepta o rechaza** quien lo concede (el usuario cuyos datos se exponen). Un administrador puede intervenir como excepción registrada.
2. Sin aceptación **no existe el vínculo**: ni `forWinery`/`forSupervisor` ni Policies lo ven, ni se heredan beneficios (`inheritBeta`) ni se envían anuncios.
3. **Cancelar** la solicitud: solo el solicitante, mientras esté `pending`.
4. **Revocar** un vínculo aceptado: cualquiera de las dos partes, con efecto inmediato (se elimina la fila del vínculo, se revoca el flag de cuaderno y se notifica a la otra parte). El rastro queda en `link_requests` (`revoked`).
5. **Caducidad:** una solicitud sin respuesta pasa a `expired` tras un plazo (propuesta: 30 días; decisión del propietario). Hay recordatorio a los 7 días, como en el cuaderno.
6. **Búsqueda de destinatarios:** coincidencia **exacta** de email o DNI (no parcial por nombre), con resultado mínimo (nombre y una máscara del identificador) y limitación de intentos por solicitante. Evita enumerar usuarios y filtrar `email`/`dni`.
7. **Sin autoservicio sobre uno mismo, ni sobre admins; sin duplicados** pendientes por pareja y tipo.
8. Invariantes que hoy se cumplen solo en una parte del código se aplican **en todos los puntos de entrada** (Livewire y API): un viticultor solo en una bodega (decisión confirmable); un supervisor no puede solicitar una bodega que ya es de otra D.O. salvo decisión contraria.

### 4.2 Matriz por relación

| Relación | Solicita | Acepta / rechaza | Revoca | Cancela |
|---|---|---|---|---|
| **A. Supervisor → bodega** | Supervisor | **Bodega** (o admin) | Bodega, supervisor o admin | Supervisor |
| **B. Supervisor → viticultor (pool)** | Supervisor | **Viticultor** (o productor) | Viticultor, supervisor o admin | Supervisor |
| **C1. Bodega → viticultor (cuenta real)** | Bodega | **Viticultor** | Viticultor o bodega | Bodega |
| **C2. Viticultor → bodega (`join`)** | Viticultor | **Bodega** | Bodega o viticultor | Viticultor |
| **C3. Derivada: la bodega toma un viticultor del pool de su D.O.** (`assignFromDO`) | Bodega | **Viticultor** (consintió a la D.O., no a la bodega) | Viticultor o bodega | Bodega |
| **C4. Derivada: el supervisor asigna un viticultor del pool a una bodega supervisada** (`assignViticulturist`, `Growers/Show::assignWinery`) | Supervisor | **Viticultor** (y la bodega, si se decide que ha de aceptar a quien le asignan) | Viticultor, bodega o supervisor | Supervisor |
| **D. Acceso al cuaderno** | Bodega / supervisor | Viticultor (ya existe) | Viticultor (ya existe) | Solicitante (ya existe) |

Notas:
- **Productor** (rol híbrido): como destino acepta en su condición de viticultor o de bodega según el tipo de solicitud. Hay que decidir quién responde si una bodega solicita a un productor (propuesta: el propio productor, siempre).
- **C3 y C4 son los casos que requieren decisión funcional**: hoy la persona vinculada solo consintió, como mucho, a la D.O.; propagar su visibilidad a una bodega es un acceso nuevo (mínimo privilegio, D-3).

### 4.3 Cuentas «fantasma» y activación

Una cuenta `can_login=false` **creada por el solicitante** (`ViticulturistOnboardingService::create`, `WithGrowerCreate`, `Viticulturist/Viticulturists/Create`) es legítima sin aceptación: el solicitante creó a la persona y esa persona aún no tiene acceso. El vínculo se crea directamente, como hoy.

El consentimiento se traslada al momento de **activación o fusión**:
- **`ClaimAccount`:** mostrar quién tiene vinculada la cuenta y dejar aceptar o rechazar cada vínculo (hoy la casilla «compartir cuaderno» aplica a todos los vínculos de golpe).
- **Fusión por DNI/email en el registro** (`activateGhostByEmail`, `mergeGhostByDni`): hoy hereda todos los vínculos sin paso de consentimiento (V). Se propone una pantalla de confirmación previa. Es una fase posterior, sin cambiar los vínculos ya existentes (D-2).

### 4.4 API móvil

- `POST /winery/viticulturists/link` pasaría a **crear una solicitud** (hoy crea el vínculo y una solicitud de cuaderno sin notificar).
- Faltan endpoints para el viticultor: listar, aceptar, rechazar y revocar (hoy solo hay `GET /viticulturist/winery-access` y `GET /viticulturist/denomination`).
- No he comprobado qué espera la app móvil: el cambio de contrato debe coordinarse con ella.

## 5. Autorización y seguridad del propio flujo

- Una `LinkRequestPolicy`: `respond` solo para el destino y solo si `pending`; `cancel` solo para el solicitante; `revoke` para ambas partes del vínculo; `create` según tipo y rol del solicitante. Admin con registro de motivo.
- Las acciones Livewire reciben el id de la solicitud: se cargan siempre con el alcance (`where target_id = Auth::id()`), como en la Fase 0.
- Las notificaciones no incluyen datos personales del solicitante más allá del nombre y su rol.
- Al aceptar, la creación del vínculo y el cambio de estado van en una transacción.
- La activación de módulos de la bodega por parte del supervisor (`toggleAbility`) **solo es posible con A aceptado**, y el efecto de borrar A (`SupervisorWinery::deleting` reinicia habilidades) debe revisarse para el caso de varias D.O. por bodega.

## 6. Cómo se introduciría sin cambiar el comportamiento actual

La regla vigente («no cambiar las reglas de vinculación mientras D-1 y D-2 estén en diseño») se respeta así:

| Fase | Contenido | ¿Cambia el comportamiento? |
|---|---|---|
| 0 | Aprobar este diseño y las preguntas del §7 | No |
| 1 | Tabla, modelo, Policy, notificaciones y bandeja del destinatario, con tests; **detrás de un interruptor de configuración desactivado** | No |
| 2 | Activar el interruptor para **un tipo de relación** cada vez (propuesta: C1, la más expuesta, luego B y A) | Sí, por tipo y con aviso |
| 3 | Endpoints de API y coordinación con la app móvil | Sí |
| 4 | Regularización de los vínculos existentes (doc 12) | No destructiva |
| 5 | Retirar los caminos de autoservicio antiguos | Sí, tras aprobación |

Cada fase es un commit (o más) de seguridad independiente, sin mezclar diseño ni refactor.

## 7. Preguntas para el propietario

1. ¿Plazo de caducidad de una solicitud (propuesta 30 días) y recordatorio a los 7?
2. En A (supervisor → bodega): ¿acepta la propia bodega o solo un admin? (propuesta: la bodega).
3. En C3 y C4: ¿exige la asignación derivada aceptar al viticultor? ¿Y a la bodega en C4? (propuesta: el viticultor siempre).
4. ¿Se mantiene «un viticultor, una bodega» como invariante, y «una bodega, una D.O.»? Hoy solo se cumple en parte.
5. ¿Qué respuesta da el productor cuando es destino? (propuesta: él mismo).
6. ¿Se acepta que la búsqueda pase a coincidencia exacta de email o DNI?
7. ¿Orden de implementación por tipo? (propuesta: C1, B, A, y después C2–C4).
8. ¿Hay que coordinar el cambio de la API con una versión de la app móvil?

## 8. Qué no se resuelve aquí

- No cubre el acceso a datos **entre viticultores de una misma bodega** (visibilidad entre iguales, G-7 N): D-3 pide no ampliarla; queda como pregunta funcional separada.
- No sustituye a la regularización de los vínculos existentes (doc 12).
- No cambia el modelo de lectura (`PlotQueryBuilder`, Policies): solo a quién se le concede un vínculo.
