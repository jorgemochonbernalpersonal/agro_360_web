# Backlog (candidatos del explorador y propios; "deducido" = no reproducido todavía)

P1
- ADMIN-SEC-02 CSV con inyección de fórmulas en Users, Dashboard, Plots, Subscriptions, Support (Leads ya tiene `csvSafe`): extraer a un trait de Concerns y reutilizar. Observado en código.
- ADMIN-PERF-01 Dashboard: solo `buildStats` está en caché; gráficos, embudo, heatmap, geo y sospechosos se recalculan en cada render. Medir consultas antes/después. Dashboard.php:47-63.
- ADMIN-BUG-03 Support: `changeStatus` y `assignTo` sin validar (500 por enum); `deleteTicket` compara id string con int (deducido); `exportCsv` ignora filtros.
- ADMIN-BUG-04 FailedJobs `retryAll`: insert + `truncate()` sin atomicidad; `deleteJob` sin auditoría.

P2
- ADMIN-SEC-03 Plots `reassignViticulturist` acepta cualquier user id (incluido admin); Sigpac `deleteSigpac` sin comprobar parcelas asociadas.
- ADMIN-SEC-04 Exportaciones de PII sin auditoría ni límite (Dashboard, Plots, Support, Subscriptions, Users).
- ADMIN-BUG-05 Settings: `saveBeta` exige fecha posterior a hoy y el valor por defecto guardado (2026-06-30) ya pasó.
- ADMIN-PERF-02 Organizations carga todos los usuarios candidatos en cada render; Plots/Sigpac/Subscriptions con varios COUNT por render; Health `information_schema` sin throttle.
- ADMIN-SEC-05 Scheduler `runNow` ejecuta comandos destructivos en la petición, sin auditoría y cachea `last_run` aunque falle.
- ADMIN-TEST-01 Sin cobertura: Announcements, CannedResponses, FailedJobs, Health, Notifications, Plots, Scheduler, SecurityLog, Settings, Sigpac, Support y los 4 controladores API de Admin.

P3/P4 (propuesta, requiere decisión)
- Leads: `abort_if` 403 en vez de toast (inconsistente con el resto).
- API Admin: `AnnouncementController::update` y `SettingsController::update` sin auditoría completa.
- Subscriptions `cancel` no cancela en PayPal (deducido; es regla de negocio).
- Producto: onboarding, auditoría centralizada con filtros, alertas de calidad de datos, panel de salud con histórico (ver product-ideas por hacer).
