# 07 · Tareas independientes tras la Fase 0

Estado: **solo análisis**. No se ha modificado código ni `CLAUDE.md`.

## 1. `memory_limit` y la ejecución completa de la suite

### Qué ocurre

`php artisan test` (suite completa en un solo proceso) muere con
`Allowed memory size of 805306368 bytes exhausted` tras ~2180 tests, pese a que
`phpunit.xml:35` declara `<ini name="memory_limit" value="-1"/>`.
805 306 368 bytes son exactamente **768M**.

### Quién modifica el límite

| Archivo | Valor | ¿Restaura? | Por qué lo hace |
|---|---|---|---|
| `app/Console/Commands/ImportPhytoRegistryCommand.php:22` | `768M` | **No** | La exportación del MAPA pesa ~90 MB y decodificarla necesita ~250 MB |
| `app/Jobs/GenerateOfficialReportJob.php:40-41` | `512M` y `set_time_limit(600)` | **No** | Generación de PDFs largos |
| `app/Services/Reports/Generators/PhytosanitaryReportGenerator.php:119-149` | `config('reports.storage.memory_limit')` = `512M` | Sí (`finally`) | Consulta pesada de tratamientos |
| `app/Services/VerifactuService.php:836-848` | `default_socket_timeout` | Sí | No afecta a la memoria |

### Por qué rompe la suite

`ini_set` es global al proceso y los tests corren todos en el mismo. En cuanto un test ejecuta el comando o el job, el límite queda fijado para el resto de la ejecución y sustituye al `-1` de `phpunit.xml`:

- `tests/Feature/Tools/PhytoSearchTest.php:129,142` invoca `phyto:import-registry` → 768M.
- `tests/Unit/Jobs/GenerateOfficialReportJobTest.php` ejecuta `handle()` del job → 512M (`OfficialReports\CreateTest` usa `Queue::fake()` y no lo ejecuta).

Verificado con una sonda desechable: partiendo de `-1`, tras `Artisan::call('phyto:import-registry', …)` el valor pasa a `768M`.

Lo que **no** está medido: cuánta memoria necesita realmente la suite completa sin tope. La suite acumula más de 805 MB hasta ese punto, lo que apunta a acumulación normal (contenedor, Eloquent, Livewire) y no a una fuga concreta; con `-1` terminaría, pero no sé a qué pico.

### Alcance fuera de los tests

- **Comando:** `Schedule::command('phyto:import-registry')` (`routes/console.php:87`) lo lanza como proceso propio; no contamina a nadie.
- **Job:** en un *queue worker* de larga vida, el `ini_set` persiste para **todos los jobs siguientes** del mismo worker. Si el límite base del worker fuera mayor de 512M, el job lo **reduciría**.
- **CI:** `.github/workflows/tests.yml:83,93` ejecuta `Unit` y `Feature` en pasos separados. `Feature` incluye `PhytoSearchTest`, por lo que el tope de 768M le afecta igual. No he comprobado si CI lo roza.

### Solución apropiada (no aplicada)

Restaurar el valor original en un `finally`, el mismo patrón que ya usa `PhytosanitaryReportGenerator`:

1. `ImportPhytoRegistryCommand::handle()` y `GenerateOfficialReportJob::handle()`: guardar `ini_get('memory_limit')` antes del `ini_set` y restaurarlo en `finally` (y `set_time_limit` del job al valor anterior con `ini_get('max_execution_time')`).
2. Test de regresión por cada sitio: el límite tras ejecutarlo es igual al previo.
3. No crear un helper: son dos usos y un tercero ya resuelto in situ (CLAUDE.md §2 y §8).

Alternativa descartada: subir el límite en `phpunit.xml` no sirve, porque el `ini_set` de la app lo pisa.

Riesgo del cambio: bajo y acotado a dos ficheros. Aun así, tras aplicarlo conviene lanzar la suite en una sola ejecución para medir el pico real y confirmar que CI no depende del tope actual.

## 2. Coherencia de `CLAUDE.md` con el repositorio

Medido sobre el árbol actual (rama `staging`).

| Norma | Realidad del repo | Valoración | Propuesta de ajuste |
|---|---|---|---|
| §3 250 líneas por archivo | 114 de 1292 archivos de `app/` la superan (57 de 530 en `app/Livewire`); el mayor, `ContainerStockService`, 1043 | Es un objetivo, pero hoy lo incumple casi el 9 % | Precisar que aplica a **código nuevo o tocado**; lo existente se aborda por oleadas, sin refactor solo por la métrica (ya implícito en §12) |
| §2 «No crear clases base genéricas sin casos reales» | Existen 9 bases (`Shared/`, `Viticulturist/`, `Winery/` × `AbstractCreate/Edit/Index`) usadas por 167 componentes, y 54 traits en `Livewire/Concerns` | **Patrón válido y ya consolidado** (unificación de formularios). La norma, leída literal, podría interpretarse como crítica a algo que funciona | Reconocerlas expresamente como patrón vigente: el código nuevo las extiende; no se crean más sin reutilización demostrada |
| §2 Services, sin Actions por defecto | 76 Services; `app/Actions/` tiene 5 clases con **0 referencias** fuera de su carpeta (comprobado por nombre en `app`, `routes`, `config`, `tests`, `resources`, `database`, `bootstrap`) | Coherente | Retirar las 5 en un commit aparte cuando lo apruebes; no se ha tocado |
| §6 Policies | 35 Policies; quedan 19 `abort_if/abort_unless` en `app/Livewire` | Coherente con la migración incremental aprobada | Mencionar que la migración es incremental y que no se reescribe lo existente sin motivo |
| §2 «No duplicar módulos por rol» | Panel híbrido: el productor reutiliza casi todo el panel del viticultor; hay helpers `roleRoute()`/`roleRouteIs()` (`app/Helpers/helpers.php:336,382`) para vistas compartidas | Coherente, pero la norma no menciona el mecanismo | Citar `roleRoute()` como la forma de compartir vistas entre roles |
| §5 `#[Locked]` | 3 componentes en `app/Livewire` lo usan (`Sigpac\EditGeometry`, `Tools\LeadCapture` y, desde la Fase 0, `Machinery\Edit`) | Coherente («donde corresponda») | Añadir criterio: identificadores y rutas de fichero que el cliente no debe cambiar → `#[Locked]` |
| §7 Design System «se documentará tras la auditoría» | Ya existe `docs/patron-vista-listado.md` («patrón oficial», componentes `x-agro.*`) y `resources/views/components/agro/` | Hay una fuente parcial de verdad | Enlazarla desde §7 para no abrir un segundo sistema (§13) |
| §9 «Ejecutar la suite completa» | No completa en una ejecución (§1 de este doc); 61 fallos preexistentes; 10 errores PHPStan | **Tensión**: no se puede cumplir literalmente | Redactar: suite por bloques si hace falta, comparar contra `HEAD`, documentar preexistentes por separado (ya decidido por ti) |
| §9 PHPStan «con la configuración del proyecto» | CI usa `php -d memory_limit=2G vendor/bin/phpstan analyse --no-progress`; el límite por defecto de CLI es 128M | Falta el comando exacto | Añadir el comando |
| §9/§10 Entorno de pruebas | BD en Docker (`agro365_mariadb_test`, puerto 3308), nunca dos ejecuciones a la vez, sin `--parallel` | No está en el repo (solo en notas fuera de él) | Sección corta «Entorno de pruebas» o README |
| §11 Identidad «del propietario» | `git config user.name/email` **vacíos**; el historial tiene **dos autores** (ver §3) | **Ambigua** | Indicar «la configurada localmente; si no hay, preguntar» (sin escribir correos en el fichero) |
| §11 «Sin Co-Authored-By de asistentes» | 52 de 1796 commits existentes lo llevan (último: 2026-06-18) | Compatible: la norma es para commits **nuevos** y prohíbe reescribir el historial | Dejar explícito «solo commits nuevos» |
| §11 Conventional Commits en español | Coincide con el historial reciente (`fix(csp): …`, `docs: …`) | Coherente | — |
| §13 Una fuente de verdad | `docs/` ya mezcla verifactu, sitemap, patrón de listados y `arquitectura/` | Sin conflicto | — |

Ninguna norma contradice un patrón válido del repositorio; los puntos a tocar son aclaraciones (bases abstractas, alcance de las métricas, identidad, comandos reales). **No se ha editado `CLAUDE.md`**: es el texto que aportaste y los cambios los apruebas tú.

## 3. Identidad Git (dato para decidir)

- `git config user.name` y `user.email`: vacíos en este repositorio.
- Autores en el historial: `jorgemochonbernalpersonal` (1705 commits, incluido el último) y `jmochon-ctrl` (91 commits, con correo corporativo distinto).
- Un commit antiguo incluye además un trailer con la cuenta de correo asociada a tu sesión de Claude Code, pero no la asumo como identidad Git.

Hasta que indiques cuál usar, no se crea ningún commit.
