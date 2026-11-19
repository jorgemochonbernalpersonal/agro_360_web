# 01 · Auditoría maestra global: resumen y arquitectura actual

Estado: **solo análisis**. No se ha modificado código funcional. Rama `staging`, commit base `5cb141fa`.
Alcance: todos los roles (viticultor, bodega, productor, supervisor, administrador), pantallas, layouts, estilos, componentes Blade y Livewire, servicios, Policies y API.
Normas de referencia: `CLAUDE.md`. Documentos previos del rol viticultor: `docs/arquitectura/01–07`.

Índice de esta carpeta:

| Doc | Contenido |
|---|---|
| **01** (este) | Resumen y mapa de la arquitectura actual |
| 02 | Roles, rutas y autorización |
| 03 | Componentes Livewire, traits, servicios y capas auxiliares |
| 04 | Vistas, layouts, estilos y componentes Blade |
| 05 | Problemas encontrados (catálogo con severidad y evidencia) |
| 06 | Arquitectura propuesta |
| 07 | Propuesta de Design System común |
| 08 | Roadmap de consolidación progresiva |
| 09 | Decisiones tomadas, pendientes y límites de la auditoría |
| 10 | Verificación de capas muertas (D-9; sin eliminar nada) |
| 11 | Diseño de vinculaciones con solicitud y aceptación (D-1) |
| 12 | Inventario y estrategia de regularización de vínculos (D-2) |

## 1. Método y fiabilidad

- Cada área la analizó un agente de solo lectura con mediciones reproducibles (grep, `diff`, `route:list`, `tinker`). **No se ejecutaron tests ni se arrancó la aplicación.**
- Cada afirmación lleva **V** (verificada leyendo el código o midiendo) o **I** (inferida).
- Yo he vuelto a comprobar personalmente, leyendo el código, los hallazgos de seguridad más graves (G-1, G-2 y G-4 del doc 05) y varias cifras de limpieza (capas muertas, layout sin uso, copias de meteorología). Los demás datos de los agentes no se han re-leído uno a uno y se identifican como tales cuando importa.

## 2. La plataforma en una página

| Aspecto | Hecho (V) |
|---|---|
| Stack | PHP 8.2, Laravel 12, Livewire 3, Flux UI 2.9, Tailwind 4 (CSS-first), Vite 7, Alpine vía Livewire |
| Modelo de roles | `users.role` (string): `admin`, `supervisor`, `winery`, `viticulturist`, `producer`. Sin tabla de roles ni Spatie |
| Productor | Rol propio **híbrido**: pasa los accesos de viticultor y de bodega (`User.php:168-175`) |
| Planes y habilidades | `config/plans.php` + `user_abilities` (concedidas por la D.O.) + middleware `require.ability` / `winery.ability` |
| Modelos / Services / Policies | 175 / 76 ficheros (31 de primer nivel) / 35 |
| Livewire | 530 componentes (71 371 líneas): Viticulturist 220, Winery 156, Supervisor 25, Admin 21, Producer 12, resto compartido |
| Vistas | 644 ficheros Blade; 43 componentes `x-agro.*`; un único shell autenticado (`layouts/app`) |
| Rutas web | ~790 en 9 ficheros de rol (producer 349, viticulturist 200, winery 165, admin 21, supervisor 24…) |
| API | `api/v1` con Sanctum: 274 rutas de bodega, 110 de viticultor, 9 de productor, 5 de supervisor, 16 de admin |
| Tests | 382 ficheros Feature + 69 Unit; casos base por rol (`WineryTestCase`, `ViticulturistTestCase`…) |

## 3. Cómo está montada (arquitectura actual)

**Un panel, cinco roles.** Las rutas de cada rol viven en `routes/<rol>.php` bajo `role:` y apuntan a componentes Livewire. En lugar de duplicar pantallas por rol, la plataforma:

1. **Comparte namespaces role-aware** donde el dominio es el mismo: `Plots`, `Clients`, `Sigpac`, y teledetección por ruta. La diferencia de datos está en `PlotQueryBuilder::forUser` y `PlotPolicy`.
2. **Re-monta** componentes en otro prefijo de ruta: de las 317 rutas Livewire del productor, 169 apuntan a componentes de Viticulturist y 144 a componentes de Winery; solo 11 son exclusivas. Las funciones `roleRoute()` y `roleRouteIs()` (`app/Helpers/helpers.php:336,382`) resuelven nombres de ruta en las vistas compartidas.
3. **Reutiliza forma con clases base**: `Shared\AbstractCreate/Edit/Index` más bases por rol; 52 Create, 50 Edit y 59 Index extienden alguna.
4. **Un solo menú** (`components/sidebar.blade.php`) alimentado por menús por rol (`NavigationHelper::getMenu()`).

**Tres capas de aislamiento de datos, hoy mezcladas** (doc 02 §5): middleware de ruta (rol/plan), Policies o scopes (`forUser`) y comprobaciones inline en el componente.

**Lógica de negocio.** El patrón declarado es Services; los servicios no conocen Livewire. Pero solo el 13 % de los componentes usa un Service, y el acceso es sobre todo `app(X::class)` (120) frente a inyección en `boot()` (8 componentes). Hay componentes con cientos de líneas de consultas y persistencia (doc 03 §5).

## 4. Lo que funciona bien (a conservar)

1. **El panel híbrido funciona**: el productor se monta casi entero sobre componentes existentes (V). No hay copias por rol a escala; la duplicación entre Viticulturist y Winery en PHP es baja (3 parejas > 35 %).
2. **Los servicios no están acoplados a la interfaz** (V).
3. **Flux + `x-agro.*` ya forman un sistema visual**: Flux gobierna formularios (3 170 controles frente a 152 `<input` crudos) y `x-agro.card`, `page-header`, `empty-state`, `pagination` están ampliamente adoptados y son consistentes (`wire:confirm` 207 frente a 2 `confirm(`).
4. **El mínimo del patrón de listados se cumple en el 87 %** de las vistas índice.
5. **Policies bien hechas existen** (`PlotPolicy`, `HarvestPolicy`, `CampaignPolicy`…) y Fase 0 cerró los accesos directos más graves del viticultor.
6. **Bases de formularios con transacción y toast integrados** reducen código por componente.

## 5. Lo que no funciona (resumen; detalle en doc 05)

1. **Aislamiento de datos sin mecanismo único** (7 mecanismos) y flujos de **vinculación sin consentimiento** entre supervisor/bodega y viticultores (acceso a parcelas ajenas).
2. **Dos contratos incompatibles** para `indexRoute()`/rutas por rol.
3. **Duplicación interna de Create/Edit** (84 parejas, 14 004 líneas en 57 de ellas) y **forks de traits de facturación**.
4. **Capas muertas**: 5 Actions, 1 repositorio, DTOs, enums, 4 eventos con 5 listeners, 4 jobs, aliases de middleware.
5. **Diseño sin tokens semánticos**, mapas de color triplicados, 4 mecanismos de modal, 214 clases `dark:` sin efecto.
6. **Servicios y componentes sobredimensionados** (12 servicios > 400 líneas; 114 ficheros > 250 líneas).

## 6. Cifras de deuda reconocida (sin tocar)

- 61 fallos de test preexistentes y 10 errores de PHPStan en baseline (documentados en doc 06 del viticultor).
- La suite completa no cabe en un solo proceso por `ini_set('memory_limit')` en un comando y un job (doc 07 del viticultor §1).
