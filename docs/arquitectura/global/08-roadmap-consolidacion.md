# 08 · Roadmap de consolidación progresiva

Estado: **PROPUESTA** para tu aprobación. Respeta el orden ya aprobado: Fase 0 (hecha) → Fase 1 (`indexRoute()`) → Fase 2 (piloto `HarvestDeclarations`) → Fase 3. **`HarvestDeclarations` no se inicia.** Este roadmap añade carriles paralelos (seguridad, limpieza, diseño) que no dependen del piloto.

## 1. Reglas de la ejecución

1. **Una oleada = un tema = commits atómicos**; nunca mezclar seguridad, refactor y funcionalidad (CLAUDE.md §11).
2. **Cada oleada tiene criterio de entrada y de salida.** No se pasa a la siguiente si la salida no se cumple.
3. **Tests antes que refactor**: en servicios y componentes grandes, primero tests de caracterización.
4. Suite por bloques frente a `HEAD` para separar los 61 fallos preexistentes de los nuevos; PHPStan sin errores nuevos; Pint sobre lo tocado.
5. **Parar cuando no mejora**: si una oleada no reduce líneas ni riesgo medibles, se detiene el patrón (como en doc 05 del viticultor §5).
6. Todo lo que borre código necesita tu aprobación y un commit propio.
7. Cada entrega termina con la explicación pedagógica de CLAUDE.md §15.

## 2. Carriles

### Carril S — Seguridad y aislamiento (prioridad 1)

| Oleada | Contenido | Entrada | Salida | Riesgo |
|---|---|---|---|---|
| **S-A** | **Consentimiento en vinculaciones** (G-1): decidir flujo (doc 09 D-1), reutilizar el patrón del cuaderno, quitar `email`/`dni` de las búsquedas | Decisión D-1 | Tests positivos y negativos de las tres vinculaciones; ninguna fila de pivote concede acceso sin aceptación | **Alto**: cambia un flujo de producto y hay datos existentes (migración de vínculos actuales: decisión D-2) |
| S-B | Destinatarios de anuncios (G-2), `Plots/Show::saveEnvironment` (G-4), admin de solo lectura en Sigpac/Plots/Clients (G-3) | Ninguna | Un fix y un test por hallazgo | Bajo |
| S-C | Hooks `find()` sin ámbito en Winery (G-9) | S-B | Todos acotados con scope | Bajo |
| S-D | Coherencia Policy ↔ alcance en parcelas (G-7) y web ↔ API (G-8) | Decisión D-3 | Mismo conjunto en lista, vista y API | Medio |
| S-E | Rol y plan en peticiones de Livewire (G-5) | Decisión D-4 | Cambio de rol a mitad de sesión rechazado | Medio |
| S-F | Abiertos de Fase 0 (S-5…S-15, caché sin ámbito de usuario) | Ninguna | Cerrados o descartados con justificación | Variable |
| S-G | Test de matriz rol × módulo y tests de Policy (de ~8 a las críticas) | S-A | Matriz verde y ejecutable en CI | Bajo |

### Carril C — Contratos y arquitectura (prioridad 2)

| Oleada | Contenido | Entrada | Salida | Riesgo |
|---|---|---|---|---|
| **C-1** | **Fase 1 ya aprobada**: contrato único de `indexRoute()`/ruta por rol (G-12) con test guardarraíl | Aprobación de la Fase 1 | Un solo mecanismo; guardarraíl verde | Bajo-medio |
| C-2 | **Piloto `HarvestDeclarations`** (Fase 2): **NO se inicia** hasta tu orden | C-1 y decisión de quién valida (aprobada/rechazada) | Criterios del doc 05 del viticultor §4 | — |
| C-3 | Limpieza de capas muertas (G-20), un commit por familia | Tu aprobación | 0 referencias huérfanas | Bajo |
| C-4 | Corrección de la documentación (G-23) y aclaraciones de `CLAUDE.md` (doc 07 del viticultor §2) | Tu aprobación | Documentos coherentes con el repo | Nulo |
| C-5 | Extraer lógica de `render()`/`save()` más pesada (G-15), empezando por `Financial/Stats` y `Admin/Dashboard` | Tests de caracterización | Componente < 250 líneas; servicio con test | Medio |
| C-6 | Unificar la vinculación entrega↔recepción (G-13) | Test sobre ambos caminos | Una sola implementación | Medio |
| C-7 | Facturación: consolidar los forks de traits (G-18), empezando por el par 0,93 | Tests de facturas existentes en verde | Un trait por responsabilidad | Medio-alto (afecta a numeración y fiscalidad) |
| C-8 | Servicios de stock y `VerifactuService` (G-14) | Análisis y tests propios | División por responsabilidad | Alto: se programa al final y de forma separada |
| C-9 | Oleadas de Create/Edit (G-17), por dominio, solo con la regla «mejora medible» | Éxito del piloto | Pareja ≥ 0,70 reducida | Medio |

### Carril V — Diseño visual (prioridad 3; oleadas V-n; sin riesgo de seguridad)

| Oleada | Contenido | Entrada | Salida |
|---|---|---|---|
| **V-1** | Aprobar el Design System (doc 07) y enlazarlo desde `CLAUDE.md` §7 | Tu aprobación | Fuente de verdad única |
| V-2 | Tokens de estado y paleta de capítulos en un solo sitio (G-25, G-26), **equivalentes** a los valores actuales | V-1 | Sin cambio visual; un solo mapa de color |
| V-3 | Modal único (G-27) con accesibilidad (G-31) | V-2 | 38 manuales migrados por dominios |
| V-4 | Tabla y insignia oficiales (G-28) | V-2 | 30 tablas crudas migradas |
| V-5 | Retirada de lo heredado (G-30) y de `dark:` si así se decide (G-29) | Decisión D-5 | Sin ficheros ni clases sin efecto |
| V-6 | Copias entre roles (G-19): `settings` del productor sobre los traits compartidos; meteorología; onboarding | V-1 | Cada una con un único Blade |
| V-7 | Test guardarraíl de tokens (hex, `style=color`, `green-*` de marca) | V-2 | Lista de excepciones decreciente |
| V-8 | Cobertura del patrón de listados en admin/producer/supervisor (G-32) | V-1 | Mínimo del 100 % |

## 3. Orden recomendado

```
Ahora    S-B  →  C-4  →  V-1 (aprobación)           [bajo riesgo, desbloquea decisiones]
Luego    S-A  (tras D-1/D-2 de decisiones)   ‖   C-1 (Fase 1)
Después  S-C, S-D, S-E   ‖   C-3   ‖   V-2 → V-3 → V-4
Más tarde  C-2 (piloto, solo con tu orden) → C-5, C-6 → C-7, C-9
Al final C-8 (stock y Verifactu), V-5…V-8
```

Los carriles S, C y V son independientes entre sí; solo S-A y C-2 esperan decisiones.

## 4. Qué NO está en el roadmap

- Reescritura de Livewire o de dashboards.
- Dark mode (salvo decisión D-5).
- Cambio de librería de permisos o de UI.
- Cualquier cosa dentro de `HarvestDeclarations` antes de tu orden.
- La corrección del `memory_limit` y la investigación de los 61 fallos preexistentes: siguen como tareas independientes (doc 07 del viticultor).

## 5. Métricas de seguimiento

| Métrica | Hoy | Objetivo de la consolidación |
|---|---|---|
| Vinculaciones sin consentimiento | 3 flujos | 0 |
| Mecanismos de aislamiento | 7 | 3 peldaños (ruta, Policy, alcance) |
| Contratos de ruta por rol | 2 | 1 |
| Parejas Create/Edit ≥ 0,70 | 57 (14 004 líneas) | Disminución por oleada |
| Capas muertas | ver doc 03 §7 | 0 |
| Mapas de color | 3 + paleta duplicada | 1 |
| Mecanismos de modal | 4 | 1 |
| Listados con patrón completo | ~10 % | Objetivo en los listados tocados |
| Tests de Policy | ~8 de 35 | Cobertura de las críticas |
