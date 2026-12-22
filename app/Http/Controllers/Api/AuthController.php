<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\Api\UserResource;
use App\Models\User;
use App\Services\Accounts\AccountDeletionService;
use App\Services\Accounts\AccountRetentionPolicy;
use App\Services\Security\AccessRevocation;
use App\Services\Security\PasswordPolicy;
use App\Services\SecurityLogger;
use App\Services\UserRegistrationService;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

class AuthController extends BaseApiController
{
    private const MAX_LOGIN_ATTEMPTS = 5;

    private const LOCKOUT_MINUTES = 15;

    // ─── POST /register ───────────────────────────────────────────────────────

    public function register(Request $request): JsonResponse
    {
        if (! app(UserRegistrationService::class)->isPublicRegistrationOpen()) {
            return $this->registrationClosedResponse();
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email:rfc,dns|max:255|unique:users,email',
            'password' => ['required', 'confirmed', app(PasswordPolicy::class)->rule(10, true)],
            // 'supervisor' (DO) queda fuera del auto-registro: ese rol se adscribe
            // bodegas/viticultores sin su consentimiento, así que solo un admin lo asigna.
            'role' => 'sometimes|string|in:winery,viticulturist,producer',
            'device_name' => ['sometimes', 'string', 'max:255', 'regex:/^[a-zA-Z0-9\-_. ]+$/'],
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role' => $validated['role'] ?? 'winery',
            'can_login' => true,
        ]);

        $user->notify(new \App\Notifications\MobileVerifyEmailNotification);

        SecurityLogger::logSecurityEvent('register_success', [
            'user_id' => $user->id,
            'role' => $user->role,
        ]);

        // No emitir token hasta que el email esté verificado
        return response()->json([
            'message' => __('Cuenta creada. Verifica tu email para continuar.'),
            'email_unverified' => true,
            'user' => new UserResource($user),
        ], 201);
    }

    // ─── POST /email/verify ────────────────────────────────────────────────────
    // Verificación nativa para la app móvil: la app extrae id/hash/expires/signature
    // del deep-link firmado que genera MobileVerifyEmailNotification y los reenvía
    // aquí por POST (evita que un email-proxy/scanner "gaste" el enlace con un GET).
    // sha1(email) por sí solo NO es un secreto (cualquiera puede calcularlo a partir
    // del email); la seguridad real la da la firma HMAC (signature), que se valida
    // igual que en la ruta web `verification.verify` (routes/auth.php, ->middleware('signed')).

    public function verifyEmail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => 'required|integer',
            'hash' => 'required|string',
            'expires' => 'required|integer',
            'signature' => 'required|string',
        ]);

        $user = User::find($validated['id']);

        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $validated['hash'])) {
            return response()->json([
                'message' => __('Enlace de verificación inválido.'),
            ], 422);
        }

        $signedRequest = Request::create(
            route('verification.verify', ['id' => $validated['id'], 'hash' => $validated['hash']])
            .'?'.http_build_query([
                'expires' => $validated['expires'],
                'platform' => 'mobile',
                'signature' => $validated['signature'],
            ])
        );

        if (! URL::hasValidSignature($signedRequest)) {
            return response()->json([
                'message' => __('Enlace de verificación inválido o caducado.'),
            ], 422);
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));

            SecurityLogger::logSecurityEvent('email_verified', [
                'user_id' => $user->id,
                'role' => $user->role,
            ]);
        }

        return response()->json([
            'verified' => true,
            'message' => __('Email verificado correctamente.'),
        ]);
    }

    // ─── POST /login ──────────────────────────────────────────────────────────

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'device_name' => ['sometimes', 'string', 'max:255', 'regex:/^[a-zA-Z0-9\-_. ]+$/'],
        ]);

        $throttleKey = 'login:'.strtolower($request->email).'|'.$request->ip();

        // ── Bloqueo por intentos excesivos ────────────────────────────────────
        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_LOGIN_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            SecurityLogger::logAccountLocked($request->email);

            return response()->json([
                'message' => __('Demasiados intentos. Inténtalo en :minutes minutos.', ['minutes' => ceil($seconds / 60)]),
                'retry_after' => $seconds,
            ], 429);
        }

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_MINUTES * 60);
            SecurityLogger::logFailedLogin($request->email, 'credenciales_incorrectas');

            throw ValidationException::withMessages([
                'email' => ['Las credenciales no son correctas.'],
            ]);
        }

        if (! $user->can_login) {
            SecurityLogger::logAccessDenied($user->id, 'login', 'can_login=false');

            return response()->json(['message' => __('Cuenta desactivada. Contacta con soporte.')], 403);
        }

        // Permitir login sin verificación si fue creado por otro usuario (bodega, supervisor)
        // Consistente con el flujo web (Login.php)
        if (! $user->hasVerifiedEmail() && ! $user->wasCreatedByAnotherUser()) {
            return response()->json([
                'message' => __('Verifica tu email para continuar.'),
                'email_unverified' => true,
            ], 403);
        }

        // Login exitoso → loguear intentos fallidos previos y luego limpiar
        $failedAttempts = RateLimiter::attempts($throttleKey);

        if ($failedAttempts > 0) {
            SecurityLogger::logSuccessfulLoginAfterFailures(
                $user->id,
                $user->email,
                $failedAttempts
            );
        }

        RateLimiter::clear($throttleKey);

        // Beta expirada sin acceso básico gratuito → bloquear login
        if ($user->betaExpired() && ! $user->hasBasicFreeAccess()) {
            return response()->json([
                'message' => __('Tu periodo de prueba ha finalizado. Renueva tu suscripción para continuar usando Agro365.'),
                'beta_expired' => true,
            ], 403);
        }

        // Registrar última conexión real
        $user->update(['last_login_at' => now()]);

        $device = $request->device_name ?? 'mobile';

        // Revocar token previo del mismo dispositivo para no acumular
        $user->tokens()->where('name', $device)->delete();

        $token = $user->createToken($device, [$user->role], $this->tokenExpiresAt())->plainTextToken;

        return response()->json([
            'token' => $token,
            'expires_in' => $this->tokenExpiresIn(),
            'user' => new UserResource($user->load('profile')),
        ]);
    }

    // ─── GET /me ──────────────────────────────────────────────────────────────

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->betaExpired() && ! $user->hasBasicFreeAccess()) {
            return response()->json([
                'message' => __('Tu periodo de prueba ha finalizado.'),
                'beta_expired' => true,
            ], 403);
        }

        return response()->json([
            'user' => new UserResource($user->load('profile')),
        ]);
    }

    // ─── POST /claim-account ──────────────────────────────────────────────────

    public function claimAccount(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => 'required|string',
            'name' => 'required|string|max:255',
            'email' => 'required|email:rfc|max:255',
            'password' => ['required', 'confirmed', app(PasswordPolicy::class)->rule(10, true)],
            'device_name' => ['sometimes', 'string', 'max:255', 'regex:/^[a-zA-Z0-9\-_. ]+$/'],
        ]);

        [$user, $emailMatches, $error] = DB::transaction(function () use ($validated) {
            $user = User::claimableWith($validated['token'])->lockForUpdate()->first();

            if (! $user) {
                return [null, false, __('El token de invitación no es válido o ha expirado.')];
            }

            if (User::where('email', $validated['email'])->where('id', '!=', $user->id)->exists()) {
                return [null, false, __('Este email ya está registrado.')];
            }

            $emailMatches = strtolower($user->email) === strtolower($validated['email']);

            $user->update([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'can_login' => true,
                'email_verified_at' => $emailMatches ? ($user->email_verified_at ?? now()) : null,
                'invitation_token' => null,
                'invitation_expires_at' => null,
                'invitation_sent_at' => null,
            ]);

            return [$user, $emailMatches, null];
        });

        if ($error !== null) {
            return response()->json(['message' => $error], 422);
        }

        if (! $emailMatches) {
            $user->fresh()->notify(new \App\Notifications\MobileVerifyEmailNotification);
        }

        $device = $validated['device_name'] ?? 'mobile';
        $token = $user->fresh()->createToken($device, [$user->role], $this->tokenExpiresAt())->plainTextToken;

        return response()->json([
            'token' => $token,
            'expires_in' => $this->tokenExpiresIn(),
            'user' => new UserResource($user->fresh()),
        ], 201);
    }

    // ─── POST /logout ─────────────────────────────────────────────────────────

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => __('Sesión cerrada correctamente.')]);
    }

    // ─── POST /logout-all ─────────────────────────────────────────────────────

    public function logoutAll(Request $request): JsonResponse
    {
        $request->user()->tokens()->delete();

        return response()->json(['message' => __('Todas las sesiones han sido cerradas.')]);
    }

    // ─── PUT /me ──────────────────────────────────────────────────────────────

    public function updateMe(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'phone' => 'sometimes|nullable|string|max:20',
            'address' => 'sometimes|nullable|string|max:255',
            'city' => 'sometimes|nullable|string|max:100',
            'postal_code' => 'sometimes|nullable|string|max:10',
            'country' => 'sometimes|nullable|string|max:100',
            'province_id' => 'sometimes|nullable|integer|exists:provinces,id',
        ]);

        $user = $request->user();

        if (isset($validated['name'])) {
            $user->update(['name' => $validated['name']]);
        }

        $profileFields = array_intersect_key($validated, array_flip([
            'phone', 'address', 'city', 'postal_code', 'country', 'province_id',
        ]));

        if (! empty($profileFields)) {
            $user->profile()->updateOrCreate(['user_id' => $user->id], $profileFields);
        }

        return response()->json([
            'user' => new UserResource($user->fresh()->load('profile')),
        ]);
    }

    // ─── POST /change-password ────────────────────────────────────────────────

    public function changePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => 'required|string',
            'password' => ['required', 'confirmed', app(PasswordPolicy::class)->rule(10, true)],
        ]);

        $user = $request->user();

        if (! Hash::check($request->current_password, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['La contraseña actual no es correcta.'],
            ]);
        }

        $user->update([
            'password' => Hash::make($request->password),
            'password_must_reset' => false,
        ]);

        $currentTokenId = $user->currentAccessToken()->id;
        $user->tokens()->where('id', '!=', $currentTokenId)->delete();
        app(AccessRevocation::class)->endWebAccess($user);

        SecurityLogger::logSecurityEvent('password_changed', ['user_id' => $user->id]);

        return response()->json(['message' => __('Contraseña actualizada correctamente.')]);
    }

    // ─── POST /refresh ────────────────────────────────────────────────────────

    public function refresh(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentToken = $user->currentAccessToken();
        $device = $currentToken->name;

        // Beta expirada sin acceso básico gratuito → bloquear refresh
        if ($user->betaExpired() && ! $user->hasBasicFreeAccess()) {
            $currentToken->delete();

            return response()->json([
                'message' => __('Tu periodo de prueba ha finalizado. Renueva tu suscripción para continuar usando Agro365.'),
                'beta_expired' => true,
            ], 403);
        }

        $currentToken->delete();

        $token = $user->createToken($device, [$user->role], $this->tokenExpiresAt())->plainTextToken;

        return response()->json([
            'token' => $token,
            'expires_in' => $this->tokenExpiresIn(),
        ]);
    }

    // ─── POST /email/resend ───────────────────────────────────────────────────

    public function resendVerification(Request $request): JsonResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            return response()->json(['message' => __('El email ya está verificado.')]);
        }

        $request->user()->notify(new \App\Notifications\MobileVerifyEmailNotification);

        return response()->json(['message' => __('Correo de verificación enviado.')]);
    }

    // ─── DELETE /account ─────────────────────────────────────────────────────

    public function deleteAccount(Request $request, AccountDeletionService $accounts): JsonResponse
    {
        $request->validate([
            'password' => 'required|string',
        ]);

        $user = $request->user();

        if (! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'password' => ['La contraseña no es correcta.'],
            ]);
        }

        $context = ['user_id' => $user->id, 'role' => $user->role];

        try {
            $code = $accounts->remove($user);
        } catch (QueryException $e) {
            report($e);

            return response()->json(['message' => __('No se pudo eliminar la cuenta. No se ha realizado ningún cambio.')], 500);
        }

        if ($code !== null) {
            SecurityLogger::logSecurityEvent('account_deletion_blocked', $context + ['reason' => $code]);

            return $this->deletionBlockedResponse($code);
        }

        SecurityLogger::logSecurityEvent('account_deleted', $context);

        return response()->json(['message' => __('Cuenta eliminada correctamente.')], 200);
    }

    // ─── POST /forgot-password ────────────────────────────────────────────────

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => 'required|email']);

        // Throttle por email (no solo por IP): Password::createToken() no pasa por el
        // broker de Password::sendResetLink(), así que aquí no había ningún límite y
        // se podía bombardear de correos a una víctima rotando de IP.
        $throttleKey = 'forgot-password:'.strtolower($request->email);

        if (RateLimiter::tooManyAttempts($throttleKey, 3)) {
            return response()->json([
                'message' => __('Si el correo está registrado, recibirás un enlace de recuperación.'),
            ]);
        }

        RateLimiter::hit($throttleKey, 60 * 10);

        // Buscamos el usuario sin revelar si existe o no en la respuesta
        $user = User::where('email', $request->email)->first();

        if ($user) {
            $token = Password::createToken($user);
            $user->notify(new \App\Notifications\MobileResetPasswordNotification($token));
        }

        return response()->json([
            'message' => __('Si el correo está registrado, recibirás un enlace de recuperación.'),
        ]);
    }

    // ─── POST /auth/google ────────────────────────────────────────────────────

    public function loginWithGoogle(Request $request): JsonResponse
    {
        $request->validate([
            'id_token' => 'required|string',
            'device_name' => ['sometimes', 'string', 'max:255', 'regex:/^[a-zA-Z0-9\-_. ]+$/'],
        ]);

        // Verificar el ID token con Google
        $response = Http::timeout(10)->get('https://oauth2.googleapis.com/tokeninfo', [
            'id_token' => $request->id_token,
        ]);

        if (! $response->successful()) {
            return response()->json(['message' => __('Token de Google inválido.')], 422);
        }

        $payload = $response->json();

        // Verificar issuer válido de Google
        $validIssuers = ['accounts.google.com', 'https://accounts.google.com'];
        if (! in_array($payload['iss'] ?? '', $validIssuers, true)) {
            return response()->json(['message' => __('Token de Google inválido.')], 422);
        }

        // Verificar que el token no ha expirado (defensa en profundidad)
        if ((int) ($payload['exp'] ?? 0) < time()) {
            return response()->json(['message' => __('Token de Google expirado.')], 422);
        }

        // Verificar que el email está verificado por Google
        $emailVerified = $payload['email_verified'] ?? false;
        if ($emailVerified !== true && $emailVerified !== 'true') {
            return response()->json(['message' => __('El email de Google no está verificado.')], 422);
        }

        // Verificar que el token es para alguna de nuestras apps (web / Android / iOS).
        // Android emite el id_token con aud = Web client_id (serverClientId);
        // iOS lo emite con aud = iOS client_id. Aceptamos cualquiera de los configurados.
        $allowedAudiences = array_filter([
            config('services.google.client_id'),
            config('services.google.ios_client_id'),
            config('services.google.android_client_id'),
        ]);
        if (empty($allowedAudiences)) {
            // Sin client IDs configurados no hay nada que comparar: aceptar cualquier
            // id_token de Google (confused deputy) en vez de rechazar por configuración.
            SecurityLogger::logSecurityEvent('google_login_misconfigured', []);

            return response()->json(['message' => __('Token de Google inválido.')], 422);
        }
        if (! in_array($payload['aud'] ?? '', $allowedAudiences, true)) {
            return response()->json(['message' => __('Token de Google inválido.')], 422);
        }

        $googleId = $payload['sub'] ?? null;
        $email = $payload['email'] ?? null;
        $name = $payload['name'] ?? null;

        if (! $googleId || ! $email) {
            return response()->json(['message' => __('No se pudo obtener la información del perfil de Google.')], 422);
        }

        $user = User::where('google_id', $googleId)->first()
            ?? User::where('email', $email)->first();

        if ($user) {
            if (! $user->can_login) {
                return response()->json(['message' => __('Cuenta desactivada. Contacta con soporte.')], 403);
            }

            if ($user->google_id !== $googleId && ! $user->hasVerifiedEmail()) {
                app(AccessRevocation::class)->claimForEmailOwner($user);
            }

            if (! $user->google_id) {
                $user->update(['google_id' => $googleId]);
            }
        } else {
            if (! app(UserRegistrationService::class)->isPublicRegistrationOpen()) {
                return $this->registrationClosedResponse();
            }

            $user = User::create([
                'name' => $name ?? $email,
                'email' => $email,
                'google_id' => $googleId,
                'password' => Hash::make(str()->random(32)),
                'role' => 'winery',
                'can_login' => true,
                'email_verified_at' => now(),
            ]);

            SecurityLogger::logSecurityEvent('register_google', [
                'user_id' => $user->id,
                'email' => $email,
            ]);
        }

        if ($user->betaExpired() && ! $user->hasBasicFreeAccess()) {
            return response()->json([
                'message' => __('Tu periodo de prueba ha finalizado. Renueva tu suscripción para continuar usando Agro365.'),
                'beta_expired' => true,
            ], 403);
        }

        $device = $request->device_name ?? 'mobile';
        $user->tokens()->where('name', $device)->delete();
        $token = $user->createToken($device, [$user->role], $this->tokenExpiresAt())->plainTextToken;

        SecurityLogger::logSecurityEvent('login_google', ['user_id' => $user->id]);

        return response()->json([
            'token' => $token,
            'expires_in' => $this->tokenExpiresIn(),
            'user' => new UserResource($user->fresh()->load('profile')),
        ]);
    }

    // ─── POST /auth/apple ─────────────────────────────────────────────────────

    public function loginWithApple(Request $request): JsonResponse
    {
        $request->validate([
            'identity_token' => 'required|string',
            'device_name' => ['sometimes', 'string', 'max:255', 'regex:/^[a-zA-Z0-9\-_. ]+$/'],
        ]);

        // Verificar la firma RS256 del JWT contra las claves públicas de Apple (JWKS).
        // Antes se decodificaba el payload en base64 SIN comprobar la firma, lo que
        // permitía fabricar un identity_token con cualquier email (incluido el de un
        // admin) y obtener un token Sanctum de esa cuenta.
        try {
            $jwks = Cache::remember('apple_jwks', now()->addHours(6), function () {
                return Http::timeout(10)->throw()->get('https://appleid.apple.com/auth/keys')->json();
            });

            $payload = (array) JWT::decode($request->identity_token, JWK::parseKeySet($jwks));
        } catch (\Throwable $e) {
            SecurityLogger::logSecurityEvent('apple_jwt_invalid', ['error' => $e->getMessage()]);

            return response()->json(['message' => __('Token de Apple inválido.')], 422);
        }

        // Verificar issuer
        if (($payload['iss'] ?? '') !== 'https://appleid.apple.com') {
            return response()->json(['message' => __('Token de Apple inválido.')], 422);
        }

        // Verificar audience (bundle ID de la app) — obligatorio: sin bundle_id
        // configurado se aceptaría un token emitido para cualquier app de Apple.
        $bundleId = config('services.apple.bundle_id');
        if (! $bundleId || ($payload['aud'] ?? '') !== $bundleId) {
            return response()->json(['message' => __('Token de Apple inválido.')], 422);
        }

        $appleId = $payload['sub'] ?? null;
        $email = $payload['email'] ?? null;  // solo disponible en el primer login

        if (! $appleId) {
            return response()->json(['message' => __('No se pudo obtener la información del perfil de Apple.')], 422);
        }

        $user = User::where('apple_id', $appleId)->first()
            ?? ($email ? User::where('email', $email)->first() : null);

        if ($user) {
            if (! $user->can_login) {
                return response()->json(['message' => __('Cuenta desactivada. Contacta con soporte.')], 403);
            }

            if ($user->apple_id !== $appleId && ! $user->hasVerifiedEmail()) {
                if (! filter_var($payload['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    return response()->json(['message' => __('Token de Apple inválido.')], 422);
                }

                app(AccessRevocation::class)->claimForEmailOwner($user);
            }

            if (! $user->apple_id) {
                $user->update(['apple_id' => $appleId]);
            }
        } else {
            if (! $email) {
                return response()->json([
                    'message' => __('No se encontró una cuenta asociada. Inicia sesión con tu email o regístrate.'),
                ], 422);
            }

            if (! app(UserRegistrationService::class)->isPublicRegistrationOpen()) {
                return $this->registrationClosedResponse();
            }

            $user = User::create([
                'name' => $email,
                'email' => $email,
                'apple_id' => $appleId,
                'password' => Hash::make(str()->random(32)),
                'role' => 'winery',
                'can_login' => true,
                'email_verified_at' => now(),
            ]);

            SecurityLogger::logSecurityEvent('register_apple', [
                'user_id' => $user->id,
                'email' => $email,
            ]);
        }

        if ($user->betaExpired() && ! $user->hasBasicFreeAccess()) {
            return response()->json([
                'message' => __('Tu periodo de prueba ha finalizado. Renueva tu suscripción para continuar usando Agro365.'),
                'beta_expired' => true,
            ], 403);
        }

        $device = $request->device_name ?? 'mobile';
        $user->tokens()->where('name', $device)->delete();
        $token = $user->createToken($device, [$user->role], $this->tokenExpiresAt())->plainTextToken;

        SecurityLogger::logSecurityEvent('login_apple', ['user_id' => $user->id]);

        return response()->json([
            'token' => $token,
            'expires_in' => $this->tokenExpiresIn(),
            'user' => new UserResource($user->fresh()->load('profile')),
        ]);
    }

    // ─── POST /reset-password ─────────────────────────────────────────────────

    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => ['required', 'confirmed', app(PasswordPolicy::class)->rule(10, true)],
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill(['password' => Hash::make($password)])->save();
                app(AccessRevocation::class)->revoke($user);
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'message' => __('El enlace de recuperación no es válido o ha expirado.'),
            ], 422);
        }

        SecurityLogger::logSecurityEvent('password_reset_completed', [
            'email' => $request->email,
        ]);

        return response()->json([
            'message' => __('Contraseña actualizada correctamente. Por favor, inicia sesión de nuevo.'),
        ]);
    }

    private function deletionBlockedResponse(string $code): JsonResponse
    {
        if ($code === AccountDeletionService::ADMIN) {
            return response()->json([
                'message' => __('Las cuentas de administración no se pueden eliminar desde la aplicación.'),
                'code' => 'account_admin',
            ], 403, [], JSON_UNESCAPED_UNICODE);
        }

        $email = config('app.legal_contact_email');
        $message = $code === AccountRetentionPolicy::RELATIONS
            ? __('No hemos eliminado tu cuenta porque mantiene vinculaciones con otras cuentas. Tu cuenta sigue activa y no se han realizado cambios. Para solicitar la supresión de tus datos, escribe a :email.', ['email' => $email])
            : __('No hemos eliminado tu cuenta porque contiene documentación o actividad que debemos conservar. Tu cuenta sigue activa y no se han realizado cambios. Para solicitar la supresión de tus datos, escribe a :email.', ['email' => $email]);

        return response()->json([
            'message' => $message,
            'code' => 'account_retention',
            'reason' => $code,
            'support_email' => $email,
        ], 409, [], JSON_UNESCAPED_UNICODE);
    }

    private function registrationClosedResponse(): JsonResponse
    {
        return response()->json(['message' => __('El registro de nuevas cuentas está cerrado temporalmente.')], 403);
    }

    // ─── Helpers ──────────────────────────────────────────────────────────────

    private function tokenExpiresAt(): \Illuminate\Support\Carbon
    {
        return now()->addMinutes((int) config('sanctum.expiration', 43200));
    }

    private function tokenExpiresIn(): int
    {
        return (int) config('sanctum.expiration', 43200) * 60;
    }
}
