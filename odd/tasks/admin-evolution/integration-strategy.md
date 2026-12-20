# Estrategia de integración (propuesta, no ejecutada)

| Alternativa | Riesgo | Reversibilidad | Revisión y pruebas | Aísla regresiones | Impacto en facturación |
|---|---|---|---|---|---|
| A. Merge directo de toda la rama en staging | staging queda afectado si algo falla | un `revert -m 1`; volver a integrar exige revertir el revert | 52 commits de una vez; una tanda de pruebas | poco | interrumpe a BILLING si está trabajando |
| B. Por bloques funcionales (cherry-pick) | alto: `Users/Index`, `Dashboard` y `WithUserAdminActions` pasan por muchos commits de bloques distintos | por bloque | una tanda por bloque | bueno en teoría | duplica commits y conflictos |
| C. Progresiva por dependencias | como B, con menos roturas | por paso | varias tandas | medio | prolonga la convivencia: C1 reaparece cada vez que BILLING añade textos |
| D. Rama temporal de integración y después merge | bajo: staging no se toca hasta validar | se descarta la rama | plan completo una vez, sobre la combinación real | medio-alto: el historial conserva los commits para `bisect` | ninguno hasta aprobar |

## Recomendación: D

1. Esperar a un punto estable de BILLING: unidad confirmada y árbol limpio. Hoy `staging` cambia cada pocas horas.
2. C2 administrativo y el menú móvil quedaron resueltos en 05-A. El borrado por API y la apropiación de cuentas desactivadas o sin activar ya existen en `staging`: no los introduce Admin, así que no bloquean integrar; sí bloquean desplegar (`iteration-05b-report.md`).
3. Desde ese HEAD de `staging`, crear `integration/admin-into-staging` en un worktree y BD propios.
4. `git merge --no-ff improvement/admin-evolution` (merge, no cherry-pick: conserva hashes e historial).
5. Resolver C1 uniendo claves, sin recuperar `validation.*` en los JSON, y recompilar `public/build` si `staging` cambió plantillas o JS.
6. Ejecutar `integration-test-plan.md`.
7. Con la rama verde, pedir autorización para incorporarla a `staging`. Si `staging` avanzó, incorporar lo nuevo y repetir lo afectado.

**Por qué D y no B/C:** los bloques sirven para revisar y para localizar fallos, no para trocear la historia. Los commits se apoyan unos en otros (`5e61f10b` sobre `42ce05b1`; `e30c0ac1` sobre `3fbaa571`) y repetirlos uno a uno crea más ocasiones de equivocarse que un único merge con cinco conflictos triviales.

**Consecuencia de elegir A:** se ahorra un paso, pero cualquier fallo aparece en la rama donde BILLING trabaja.

## Vuelta atrás

- D termina en el mismo merge que A, así que comparte su limitación: tras `git revert -m 1`, volver a integrar exige revertir ese revert. D reduce la probabilidad de necesitarlo, no la elimina.
- No hacer merges intermedios de `staging` dentro de la rama temporal: si `staging` avanza, rehacer la rama desde el nuevo HEAD.
- Tras desplegar, revertir el código devuelve `registration_open` y la política de contraseñas a no tener efecto; los valores guardados permanecen. La migración `document_series` es de BILLING y su vuelta atrás borra los contadores.

## Antes de desplegar (no antes de integrar)

- Avisar al equipo móvil (C7).
- `check.can_login` en Livewire añade una consulta por actualización para todos los roles.
- Los ajustes `registration_open` y de contraseñas pasan a tener efecto real: revisar sus valores actuales en el entorno antes de desplegar.
- `document_series` necesita migración (de BILLING) y autorización.
