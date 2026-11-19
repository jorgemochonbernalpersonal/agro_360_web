# 06 · Arquitectura propuesta

Estado: **PROPUESTA**, nada implementado. Se rige por `CLAUDE.md` (§2 «no clases base genéricas sin casos reales», §8 «no perseguir el 100 %»). Cada propuesta indica el hallazgo que resuelve (doc 05) y el criterio de parada.

## 0. Principio rector

> Un solo panel con un contrato explícito por capa. Se unifican **contratos** (autorización, rutas por rol, tokens visuales), no pantallas. Una pantalla solo se comparte cuando la lógica es la misma; las diferencias funcionales legítimas (doc 03 §8) se conservan.

No se propone ninguna capa nueva (ni Repositories, ni interfaces, ni Actions). Se **retira** lo muerto y se **consolida** lo que ya existe.

## 1. Autorización: una escalera de tres peldaños

Hoy hay siete mecanismos (doc 02 §6). Se propone una única escalera, de lo grueso a lo fino:

| Peldaño | Qué decide | Mecanismo canónico | Ya existe |
|---|---|---|---|
| 1. Puerta de ruta | ¿Puede este rol/plan entrar al módulo? | Middleware `role:`, `require.ability`, `winery.ability` | Sí |
| 2. Política por registro | ¿Puede este usuario ver/editar/borrar/transitar **este** registro? | Policy + `authorize()` | Sí (35 Policies; migración incremental ya aprobada) |
| 3. Alcance de datos | ¿Qué filas puede **listar**? | Scope de Eloquent (`forUser`, `PlotQueryBuilder`) | Sí (~61 scopes) |

Reglas de convivencia:
- **El peldaño 3 (alcance) y el 2 (política) deben coincidir** para el mismo modelo. Hoy no coinciden en parcelas (G-7 M y N): una fila aparece en la lista y da 403 al abrirla. La política debe apoyarse en el mismo alcance que el listado.
- Las comprobaciones inline `abort_if` y los closures de `WithOwnershipRules` migran a Policy por oleadas, sin reescribir lo que funciona (CLAUDE.md §6, migración incremental).
- Propiedades públicas y parámetros de acción de Livewire se tratan siempre como entrada del cliente (CLAUDE.md §5). Los hooks `updated*` que consultan por id aplican el alcance (G-9).
- Se evalúa registrar las Policies de forma explícita o eliminar el array muerto de `AppServiceProvider` (G-6).
- **Middleware de rol en Livewire:** decidir si se vuelve persistente o si se comprueba el rol dentro de los componentes sensibles (G-5). Es una decisión de coste/beneficio; ver doc 09.

### 1.1 Relaciones de acceso con consentimiento (resuelve G-1)

Las tablas pivote (`supervisor_winery`, `supervisor_viticulturist`, `winery_viticulturist`) son el **grafo que concede acceso a datos**. Hoy se crean por autoservicio. Se propone un contrato único:

1. Una vinculación solo concede acceso cuando está **aceptada por la parte vinculada** (o por un admin).
2. El flujo ya existe para el cuaderno (`NotebookAccessRequest`, `notebook_access`): se **reutiliza ese patrón** en lugar de inventar uno nuevo.
3. La búsqueda de candidatos no devuelve `email` ni `dni`; solo lo mínimo necesario para identificar a quien se invita.

La forma exacta (solicitud + aceptación, invitación por email, código de la D.O.) es **decisión funcional tuya** (doc 09 D-1). Se implementaría en un commit propio, con tests de acceso positivo y negativo.

## 2. Contrato de rutas y bases de formularios

- **Una sola resolución de ruta por rol.** Hoy conviven `Shared\AbstractCreate::resolveIndexRoute` y `Viticulturist\AbstractCreate::rolePrefix()` (G-12). Se propone un único punto —el que ya ofrece `roleRoute()` en `app/Helpers/helpers.php`— del que ambas bases se alimenten. Es la Fase 1 ya aprobada (`indexRoute()`); este documento no la cambia.
- **Mantener las bases existentes** (`Shared`, `Viticulturist`, `Winery`): son un patrón válido y consolidado (167 componentes). No se crean más bases salvo reutilización demostrada (G-22). Las bases de Winery, casi vacías, no se tocan por la métrica.
- **No fusionar Create y Edit en un componente** por defecto: las 57 parejas ≥ 0,70 son candidatas, pero solo si hay un cambio que ya toque ambas. Se aprovecha el trabajo en una pareja para extraer lo común (trait de reglas `With*FormRules`, ya existente para 6 dominios) y no al revés.

## 3. Servicios y lógica de negocio

1. **Regla:** la lógica de dominio no vive en `render()` ni en `save()` de un componente. Cuando un componente tiene más de ~60 líneas de consultas o persistencia, se extrae a un Service existente o nuevo del dominio (CLAUDE.md §2 y §5).
2. **Inyección:** unificar a inyección por `boot()`/type-hint (ya usado en 8 componentes) frente a `app()` y `new`, **al tocar** cada componente. No se reescribe en bloque (G-23).
3. **Servicios sobredimensionados:** `ContainerStockService` y `VerifactuService` se dividen por responsabilidad (reservar/confirmar/liberar; generar/firmar/enviar), solo con tests de regresión previos, y `Auth::id()` pasa a ser un parámetro explícito. Los tres servicios de stock se consolidan tras un análisis propio (G-14).
4. **Duplicidades de dominio:** extraer la vinculación entrega↔recepción a una sola implementación (G-13).
5. Los forks de facturación (G-18) se consolidan en el trait `WithInvoiceStatusManagement` y variantes, empezando por el par con 0,93 de similitud, sin tocar las reglas fiscales.

## 4. Qué se retira (capas muertas, G-20)

Tras confirmar por grep dinámico y por tu aprobación: las 5 Actions, `PlotRepository` (y su registro), los 4 DTOs y `DateRange` sin uso, los 3 enums, los 4 eventos y 5 listeners, los 4 jobs sin referencias, `RouteHelpers`, los aliases de middleware muertos y el array `$policies`. Un commit atómico por familia. **Nada se borra sin tu aprobación.**

## 5. Qué se conserva expresamente

Entrega frente a recepción de cosecha, depósitos de bodega, relaciones viticultor↔bodega, verticales exclusivos de bodega (Silicie, Verifactu, INFOVI, embotellado, etiquetado), consolas de supervisión y administración, agregadores del productor, menús por rol y los dos lados de la factura de uva (doc 03 §8). Un dashboard por rol es razonable (similitud 0,05–0,17).

## 6. Lo que se propone no hacer

- No fusionar `Viticulturist/Containers` con `Winery/Cellar/Containers`.
- No crear un componente Create/Edit genérico «configurable».
- No migrar las 25 Policies de plantilla `update/delete` en bloque: se completan cuando el dominio se toca.
- No centralizar los dashboards.
- No introducir un framework de permisos (Spatie, etc.): el modelo `role` + plan + habilidades + pivotes cubre lo que existe; el coste de cambiarlo supera el beneficio mientras no haya más roles.

## 7. Cómo se mide que funciona

| Objetivo | Métrica |
|---|---|
| Aislamiento | Cada ruta de escritura con test positivo y negativo; test de matriz rol × módulo (puertas de ruta) |
| Contratos de ruta | Un único mecanismo; test guardarraíl que recorra los componentes con base y compruebe el nombre de ruta de índice por rol |
| Duplicación | Parejas Create/Edit ≥ 0,70 bajan de 57; copias entre roles (G-19) a 0 |
| Código muerto | 0 referencias huérfanas confirmadas |
| Tamaño | Ningún fichero tocado queda por encima de 250 líneas sin excepción documentada |
