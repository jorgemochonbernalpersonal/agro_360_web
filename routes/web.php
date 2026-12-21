<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
})->name('home');

// FAQ Page
Route::get('/faqs', function () {
    return view('faqs');
})->name('faqs');

// Páginas públicas de contenido SEO
Route::permanentRedirect('/servicios', '/software-gestion-agricola');
Route::permanentRedirect('/noticias', '/blog');
Route::permanentRedirect('/contacto', '/faqs');
Route::permanentRedirect('/quienes-somos', '/');
Route::permanentRedirect('/tutoriales', '/blog');
Route::permanentRedirect('/subvenciones-pac-2024', '/subvenciones-pac');

// SEO: slugs antiguos con ñ → versión ASCII (evita URLs percent-encodeadas)
Route::permanentRedirect('/digitalizar-viñedo', '/digitalizar-vinedo');
Route::permanentRedirect('/control-plagas-viñedo', '/control-plagas-vinedo');
Route::permanentRedirect('/plantaciones-viñedo-variedades', '/plantaciones-vinedo-variedades');
Route::permanentRedirect('/rendimientos-cosecha-viñedo', '/rendimientos-cosecha-vinedo');
Route::permanentRedirect('/ndvi-viñedo-teledeteccion', '/ndvi-vinedo-teledeteccion');
Route::permanentRedirect('/gestion-campañas-agricolas', '/gestion-campanas-agricolas');

// SEO: consolidación del cluster "cuaderno digital 2027". El post de blog se fusiona con la
// guía de contenido (URL de nivel superior, prioridad 0.9 y más enlazada) para evitar la
// canibalización entre ambas por la misma intención de búsqueda. Debe declararse ANTES de
// la ruta dinámica /blog/{slug} para que tenga prioridad.
Route::permanentRedirect('/blog/cuaderno-campo-digital-obligatorio-2027', '/cuaderno-campo-digital-2027');

// Herramientas públicas gratuitas (calculadoras y tests sin registro)
Route::get('/herramientas', [App\Http\Controllers\ToolsController::class, 'index'])->name('tools.index');
Route::get('/herramientas/{slug}', [App\Http\Controllers\ToolsController::class, 'show'])
    ->whereIn('slug', App\Http\Controllers\ToolsController::slugs())
    ->name('tools.show');
Route::get('/herramientas/alertas-mildiu-oidio/baja/{token}', [App\Http\Controllers\ToolsController::class, 'showUnsubscribe'])
    ->name('tools.disease-alerts.unsubscribe');
Route::post('/herramientas/alertas-mildiu-oidio/baja/{token}', [App\Http\Controllers\ToolsController::class, 'unsubscribe'])
    ->middleware('throttle:20,1')
    ->name('tools.disease-alerts.unsubscribe.confirm');

// Doble opt-in de las alertas públicas de mildiu/oídio: confirma la suscripción a partir
// del token enviado por email (evita activar alertas a terceros no consentidos).
Route::get('/herramientas/alertas-mildiu-oidio/confirmar/{token}', function (string $token) {
    $subscription = \App\Models\DiseaseAlertSubscription::where('confirmation_token', $token)->first();

    if (! $subscription) {
        abort(404);
    }

    if (! $subscription->confirmed_at) {
        $subscription->confirmed_at = now();
        $subscription->confirmation_token = null;
        $subscription->save();
    }

    return response(
        '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">'
        .'<meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>Suscripción confirmada | Agro365</title></head>'
        .'<body style="font-family: -apple-system, sans-serif; text-align: center; padding: 4rem 1.5rem; color: #1f2937;">'
        .'<h1 style="margin-bottom: .5rem;">✅ Suscripción confirmada</h1>'
        .'<p>Ya recibirás un aviso gratuito por email cuando el riesgo de mildiu u oídio sea alto en tu municipio.</p>'
        .'<p><a href="'.e(route('tools.show', ['slug' => \App\Livewire\Tools\DiseaseAlerts::TOOL])).'" style="color:#166534;">Volver a la herramienta</a></p>'
        .'</body></html>'
    );
})->middleware('throttle:20,1')->name('tools.disease-alerts.confirm');

// ✅ REFACTOR: Rutas de contenido SEO dinámicas
// Todas las páginas de contenido ahora pasan por ContentController
Route::get('/{slug}', [App\Http\Controllers\ContentController::class, 'show'])
    ->where('slug', implode('|', App\Http\Controllers\ContentController::getAllSlugs()))
    ->name('content.show');

// ✅ REFACTOR: Rutas de blog dinámicas
Route::get('/blog', [App\Http\Controllers\BlogController::class, 'index'])->name('blog.index');
Route::get('/blog/{slug}', [App\Http\Controllers\BlogController::class, 'show'])
    ->where('slug', implode('|', App\Http\Controllers\BlogController::getAllSlugs()))
    ->name('blog.show');

// ── Cypress test helpers (solo en entorno testing) ────────────────────────
if (app()->environment('testing')) {
    // Login programático para Cypress — evita la complejidad del form Livewire
    Route::post('/__cypress/login', function (\Illuminate\Http\Request $request) {
        $email = $request->input('email');
        $user = \App\Models\User::where('email', $email)->firstOrFail();
        \Illuminate\Support\Facades\Auth::login($user, true);
        session()->regenerate();

        return response()->json(['id' => $user->id, 'email' => $user->email, 'role' => $user->role]);
    });

    // Logout programático
    Route::post('/__cypress/logout', function () {
        \Illuminate\Support\Facades\Auth::logout();
        session()->invalidate();
        session()->regenerateToken();

        return response()->json(['ok' => true]);
    });

    // Info de sesión actual (para validación)
    Route::get('/__cypress/me', function () {
        $user = \Illuminate\Support\Facades\Auth::user();
        if (! $user) {
            return response()->json(null, 401);
        }

        return response()->json(['id' => $user->id, 'email' => $user->email, 'role' => $user->role]);
    });
}

// Dusk debug (solo testing) — registrada únicamente en entorno de testing para no
// exponer información del entorno (BD, driver de sesión) en producción.
if (app()->environment('testing')) {
    Route::get('/dusk-env', function () {
        return response()->json([
            'env' => app()->environment(),
            'db' => DB::connection()->getDatabaseName(),
            'session' => config('session.driver'),
        ]);
    })->middleware('throttle:60,1');
}

// Debug locale (verificar que SetLocale middleware funciona correctamente)
Route::get('/debug/locale', function () {
    return response()->json([
        'app_locale' => app()->getLocale(),
        'session_locale' => session('locale'),
        'user_locale' => auth()->user()?->locale,
        'translated_test' => __('Buscar'),
    ]);
})->middleware('auth');

// Health Check Endpoint para UptimeRobot y monitoreo
Route::get('/health', function () {
    try {
        // Verificar conexión a base de datos
        \DB::connection()->getPdo();

        // Verificar que la aplicación está funcionando
        $checks = [
            'status' => 'ok',
            'database' => 'connected',
            'timestamp' => now()->toIso8601String(),
        ];

        return response()->json($checks, 200);
    } catch (\Exception $e) {
        return response()->json([
            'status' => 'error',
            'message' => 'Service unavailable',
            'timestamp' => now()->toIso8601String(),
        ], 503);
    }
})->middleware('throttle:10,1')->name('health');

// Rutas públicas legales
Route::get('/privacidad', fn () => view('legal.privacy'))->name('privacy');
Route::get('/terminos', fn () => view('legal.terms'))->name('terms');
Route::get('/cookies', fn () => view('legal.cookies'))->name('cookies');
Route::get('/aviso-legal', fn () => view('legal.aviso-legal'))->name('aviso-legal');
Route::get('/eliminacion-cuenta', fn () => view('legal.account-deletion'))->name('account-deletion');

// Sitemap dinámico
Route::get('/sitemap.xml', [App\Http\Controllers\SitemapController::class, 'index'])->name('sitemap');

// Verificación pública de informes oficiales
Route::get('/verify-report/{code}', [App\Http\Controllers\ReportVerificationController::class, 'verify'])
    ->middleware('throttle:20,1')
    ->name('reports.verify');

// Trazabilidad pública de vinos (sin auth, por token UUID)
Route::get('/vino/{token}', [App\Http\Controllers\WineTraceController::class, 'show'])
    ->name('wine.trace');

// Ruta de beta expirada (requiere auth)
Route::middleware('auth')->get('/beta/expired', \App\Livewire\Beta\Expired::class)->name('beta.expired');

// Ruta para forzar cambio de contraseña (debe estar fuera del middleware 'auth' principal)
Route::middleware('auth')->get('/password/force-reset', \App\Livewire\Auth\ForcePasswordReset::class)->name('password.force-reset');

require __DIR__.'/auth.php';

// Activación de cuenta por invitación de bodega (pública, sin auth)
Route::middleware('guest')->get('/activar-cuenta/{token}', \App\Livewire\Auth\ClaimAccount::class)
    ->name('auth.claim-account');

// Rutas protegidas: password cambiado Y email verificado
// require.password.change debe ejecutarse ANTES de verified para usuarios creados por otro
Route::middleware(['auth', 'check.can_login', 'password.changed', 'require.password.change', 'verified'])->group(function () {
    // Laravel Log Viewer - Solo para administradores.
    // El paquete acepta ?del=, ?delall= y ?clean= por GET para borrar logs, lo que lo hace
    // vulnerable a CSRF (un <img> o enlace visitado por un admin autenticado borraría logs).
    // Bloqueamos esos parámetros antes de delegar al controlador del paquete, dejando
    // pasar únicamente la visualización/descarga (acciones de solo lectura).
    Route::middleware('role:admin')
        ->get('logs', function (\Illuminate\Http\Request $request) {
            abort_if(
                $request->hasAny(['del', 'delall', 'clean']),
                403,
                'Esta acción no está permitida desde el visor de logs.'
            );

            return app('\Rap2hpoutre\LaravelLogViewer\LogViewerController')->index();
        })
        ->name('logs');

    require __DIR__.'/plots.php';
    require __DIR__.'/clients.php';
    require __DIR__.'/map.php';
    require __DIR__.'/sigpac.php';
    // require __DIR__ . '/config.php'; // Eliminado - no es útil
    require __DIR__.'/profile.php';
    require __DIR__.'/subscription.php';
    require __DIR__.'/payment.php';

    Route::get('/dashboard', fn () => redirect()->route(auth()->user()->dashboardRouteName()))
        ->name('dashboard');

    Route::middleware(['role:producer'])
        ->get('/producer/dashboard', \App\Livewire\Producer\Dashboard::class)
        ->name('producer.dashboard');

    // Dashboards por rol
    require __DIR__.'/admin.php';
    require __DIR__.'/supervisor.php';
    require __DIR__.'/winery.php';
    require __DIR__.'/viticulturist.php';
    require __DIR__.'/producer.php';
    require __DIR__.'/remote-sensing.php';
    require __DIR__.'/do.php';
});
