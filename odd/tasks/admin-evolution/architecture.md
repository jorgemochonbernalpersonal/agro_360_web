# Arquitectura del rol Admin

## Entrada
- Rutas web `routes/*.php` bajo prefijo `admin`, middleware `auth` + comprobación de rol admin (`CheckRole`, probado en `CheckRoleMiddlewareTest`). 21 rutas, todas a componentes Livewire de página completa salvo `POST admin/users/stop-impersonate` (`Http\Controllers\Admin\StopImpersonationController`).
- API: `api/v1/admin/*` con `auth:sanctum` y rol admin: `AnnouncementController`, `DashboardController`, `SecurityLogController`, `SettingsController`, `UserController` (16 rutas).

## Capas
- **Exclusivo de Admin**: `app/Livewire/Admin/**` (18 módulos), `app/Http/Controllers/Admin`, `app/Http/Controllers/Api/Admin`, vistas `resources/views/livewire/admin/**`.
- **Compartido** (cualquier cambio exige autorización): `WithReadOnlyGuard`, `WithToastNotifications`, `WithUserAdminActions` (Usuarios Index/Show), `WithListing`, `SecurityLogger`, modelos `User`, `Plot`, `SupportTicket`, `Subscription`, `Organization`, `SecurityEvent`, cola `jobs`/`failed_jobs` de Laravel, layout `layouts.app`, componentes `x-agro.*`.
- **Nuevo en esta rama**: `app/Livewire/Concerns/WithSafeCsvExport.php`, usado solo por componentes Admin (no modifica ningún trait existente).

## Patrones
- Componentes Livewire monolíticos con consultas `DB::table` o Eloquent en `render()`; sin capa de Services propia para Admin.
- Autorización: rol por middleware + `isReadOnly()` en cada escritura (read-only admin) + auditoría con `SecurityLogger::logSecurityEvent` (tabla `security_events`).
- Dashboard: `buildStats()` en `Cache::remember` 5 min con clave por mes, sin invalidación salvo `refreshStats()`; el resto se calcula en cada render.
- Exportaciones: `response()->streamDownload` con BOM UTF-8 y `fputcsv`.

## Dependencias hacia otros dominios (no tocadas)
Facturación (`invoices`), cosecha, inventario y cuaderno digital se consultan solo como agregados del dashboard (`invoices`, `agricultural_activities`).

## Cuentas

`HasAccountAccess` (estado de acceso, en el modelo), `AccountRetentionPolicy` (qué se conserva) y `AccountDeletionService` (borrado atómico). La verificación sigue en `email_verified_at`; la autorización, en cada pantalla y API. No hay autenticación paralela.
