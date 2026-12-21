<?php

if (! function_exists('format_area')) {
    /**
     * Formatear área en hectáreas
     */
    function format_area(float $hectares, int $decimals = 2): string
    {
        return number_format($hectares, $decimals, ',', '.').' ha';
    }
}

if (! function_exists('format_kg')) {
    function format_kg(float $kilograms, int $decimals = 0): string
    {
        return number_format($kilograms, $decimals, ',', '.').' kg';
    }
}

if (! function_exists('format_money')) {
    /**
     * Formatear cantidad de dinero
     */
    function format_money(float $amount, string $currency = 'EUR', int $decimals = 2): string
    {
        $formatted = number_format($amount, $decimals, ',', '.');

        return match ($currency) {
            'EUR' => $formatted.' €',
            'USD' => '$ '.$formatted,
            default => $formatted.' '.$currency,
        };
    }
}

if (! function_exists('calculate_tax')) {
    /**
     * Calcular impuesto sobre un monto
     */
    function calculate_tax(float $amount, float $taxRate): float
    {
        return round($amount * ($taxRate / 100), 2);
    }
}

if (! function_exists('calculate_total_with_tax')) {
    /**
     * Calcular total con impuesto incluido
     */
    function calculate_total_with_tax(float $amount, float $taxRate): float
    {
        return round($amount * (1 + $taxRate / 100), 2);
    }
}

if (! function_exists('spanish_date')) {
    /**
     * Formatear fecha en español
     *
     * @param mixed $date
     */
    function spanish_date($date, string $format = 'd/m/Y'): string
    {
        if (is_string($date)) {
            $date = \Carbon\Carbon::parse($date);
        }

        return $date->format($format);
    }
}

if (! function_exists('spanish_datetime')) {
    /**
     * Formatear fecha y hora en español
     *
     * @param mixed $date
     */
    function spanish_datetime($date): string
    {
        if (is_string($date)) {
            $date = \Carbon\Carbon::parse($date);
        }

        return $date->format('d/m/Y H:i');
    }
}

if (! function_exists('time_ago')) {
    /**
     * Mostrar tiempo transcurrido en español
     *
     * @param mixed $date
     */
    function time_ago($date): string
    {
        if (is_string($date)) {
            $date = \Carbon\Carbon::parse($date);
        }

        return $date->locale('es')->diffForHumans();
    }
}

if (! function_exists('campaign_year')) {
    /**
     * Obtener año de campaña actual
     */
    function campaign_year(): int
    {
        return now()->year;
    }
}

if (! function_exists('current_campaign')) {
    /**
     * Obtener campaña actual del usuario autenticado
     */
    function current_campaign(): ?\App\Models\Campaign
    {
        return auth()->user()?->campaigns()
            ->where('year', campaign_year())
            ->first();
    }
}

if (! function_exists('format_nif')) {
    /**
     * Formatear NIF/CIF español
     */
    function format_nif(string $nif): string
    {
        $nif = strtoupper(preg_replace('/[\s\-]/', '', $nif));

        if (strlen($nif) === 9) {
            return substr($nif, 0, 8).'-'.substr($nif, 8);
        }

        return $nif;
    }
}

if (! function_exists('mask_nif')) {
    /**
     * Enmascarar NIF/DNI para mostrar en pantalla (RGPD).
     * Muestra los 4 últimos caracteres y enmascara el resto con '*'.
     * Ej: 12345678A → *****678A
     */
    function mask_nif(?string $nif): string
    {
        if (empty($nif)) {
            return '—';
        }
        $nif = strtoupper(trim($nif));
        $len = strlen($nif);
        if ($len <= 4) {
            return $nif;
        }

        return str_repeat('*', $len - 4).substr($nif, -4);
    }
}

if (! function_exists('format_phone')) {
    /**
     * Formatear teléfono español
     */
    function format_phone(string $phone): string
    {
        $phone = preg_replace('/[\s\-]/', '', $phone);

        if (strlen($phone) === 9) {
            return '+34 '.substr($phone, 0, 3).' '.substr($phone, 3, 3).' '.substr($phone, 6);
        }

        return $phone;
    }
}

if (! function_exists('obfuscate_email')) {
    /**
     * Ofuscar email para privacidad
     */
    function obfuscate_email(string $email): string
    {
        [$local, $domain] = explode('@', $email);

        if (strlen($local) <= 2) {
            return substr($local, 0, 1).'***@'.$domain;
        }

        return substr($local, 0, 2).'***@'.$domain;
    }
}

if (! function_exists('flash_success')) {
    /**
     * Flash success message
     */
    function flash_success(string $message): void
    {
        session()->flash('success', $message);
    }
}

if (! function_exists('flash_error')) {
    /**
     * Flash error message
     */
    function flash_error(string $message): void
    {
        session()->flash('error', $message);
    }
}

if (! function_exists('flash_warning')) {
    /**
     * Flash warning message
     */
    function flash_warning(string $message): void
    {
        session()->flash('warning', $message);
    }
}

if (! function_exists('flash_info')) {
    /**
     * Flash info message
     */
    function flash_info(string $message): void
    {
        session()->flash('info', $message);
    }
}

if (! function_exists('is_production')) {
    /**
     * Verificar si estamos en producción
     */
    function is_production(): bool
    {
        return app()->environment('production');
    }
}

if (! function_exists('is_local')) {
    /**
     * Verificar si estamos en local
     */
    function is_local(): bool
    {
        return app()->environment('local');
    }
}

if (! function_exists('asset_versioned')) {
    /**
     * Asset con versioning automático
     */
    function asset_versioned(string $path): string
    {
        $timestamp = filemtime(public_path($path));

        return asset($path).'?v='.$timestamp;
    }
}

if (! function_exists('percentage')) {
    /**
     * Calcular porcentaje
     */
    function percentage(float $value, float $total): float
    {
        if ($total == 0) {
            return 0;
        }

        return round(($value / $total) * 100, 2);
    }
}

if (! function_exists('truncate_text')) {
    /**
     * Truncar texto manteniendo palabras completas
     */
    function truncate_text(string $text, int $length = 100, string $ending = '...'): string
    {
        if (strlen($text) <= $length) {
            return $text;
        }

        return rtrim(substr($text, 0, $length)).$ending;
    }
}

if (! function_exists('active_route')) {
    /**
     * Verificar si la ruta está activa (para menús)
     */
    function active_route(string $routeName, string $activeClass = 'active'): string
    {
        return request()->routeIs($routeName) ? $activeClass : '';
    }
}

if (! function_exists('producerRouteSuffix')) {
    /**
     * Traduce un sufijo de ruta compartido al nombre que usa el producer.
     *
     * Unos pocos módulos de bodega se nombran distinto bajo producer.* para no
     * colisionar con su homólogo de viñedo: las campañas de vendimia son
     * 'winery-campaigns' porque 'campaign' ya son las campañas de campo, y el
     * menú discrimina con el comodín 'producer.campaign*'.
     *
     * Acepta tanto sufijos exactos ('campaigns.index') como patrones
     * ('campaigns*'), para poder usarse desde roleRoute() y roleRouteIs().
     */
    function producerRouteSuffix(string $suffix): string
    {
        $aliases = [
            'campaigns' => 'winery-campaigns',
        ];

        foreach ($aliases as $from => $to) {
            if ($suffix === $from || preg_match('/^'.preg_quote($from, '/').'[.*]/', $suffix)) {
                return $to.substr($suffix, strlen($from));
            }
        }

        return $suffix;
    }
}

if (! function_exists('roleRoute')) {
    /**
     * Generate a role-aware URL for shared Blade views.
     *
     * - Producer  → producer.{suffix}
     * - Winery    → winery.{suffix}
     * - Others (viticulturist, etc.) → {suffix}  (no prefix)
     *
     * Use instead of route('winery.X') in views shared across roles.
     */
    function roleRoute(string $suffix, mixed $parameters = []): string
    {
        $user = auth()->user();

        // Strip existing role prefix if present (allows roleRoute('winery.X') and roleRoute('X'))
        $cleanSuffix = preg_replace('/^(winery|viticulturist|producer)\./', '', $suffix);

        if ($user?->isProducer()) {
            $producerRoute = 'producer.'.producerRouteSuffix($cleanSuffix);
            if (\Illuminate\Support\Facades\Route::has($producerRoute)) {
                return route($producerRoute, $parameters);
            }
            // Fallback: try winery, then viticulturist, then original
        }

        if ($user?->hasWineryAccess()) {
            $wineryRoute = "winery.{$cleanSuffix}";
            if (\Illuminate\Support\Facades\Route::has($wineryRoute)) {
                return route($wineryRoute, $parameters);
            }
        }

        if ($user?->hasViticulturistAccess()) {
            $vitRoute = "viticulturist.{$cleanSuffix}";
            if (\Illuminate\Support\Facades\Route::has($vitRoute)) {
                return route($vitRoute, $parameters);
            }
        }

        // Last resort: try the clean suffix (shared routes like plots.*, sigpac.*)
        return route($cleanSuffix, $parameters);
    }
}

if (! function_exists('roleRouteIs')) {
    /**
     * request()->routeIs() consciente del rol producer.
     *
     * El producer reutiliza las vistas de winery y viticulturist bajo el prefijo
     * producer.*, así que un patrón literal como 'winery.wines*' nunca casa
     * estando en 'producer.wines.index'. Esta función prueba además la variante
     * producer.* de cada patrón, aplicando los alias de producerRouteSuffix().
     *
     * Úsala en lugar de request()->routeIs() en helpers y vistas compartidas que
     * deciden estado activo, migas de pan o color de capítulo.
     */
    function roleRouteIs(string ...$patterns): bool
    {
        if (request()->routeIs(...$patterns)) {
            return true;
        }

        if (! auth()->user()?->isProducer()) {
            return false;
        }

        $producerPatterns = array_map(
            fn (string $pattern) => preg_match('/^(winery|viticulturist)\./', $pattern)
                ? 'producer.'.producerRouteSuffix(preg_replace('/^(winery|viticulturist)\./', '', $pattern))
                : $pattern,
            $patterns
        );

        return request()->routeIs(...$producerPatterns);
    }
}
