<?php

namespace App\Livewire\Profile;

use App\Livewire\Concerns\WithToastNotifications;
use App\Services\Security\AccessRevocation;
use App\Services\Security\PasswordPolicy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;
use Livewire\Component;
use Livewire\WithFileUploads;

class Edit extends Component
{
    use WithFileUploads, WithToastNotifications;

    // Información Personal
    public $name;

    public $email;

    public $profile_image;

    public $current_profile_image;

    public $profile_image_preview;

    // Cambio de Contraseña
    public $current_password = '';

    // Confirmación exigida solo cuando se cambia el email (ver updatePersonalInfo)
    public $current_password_for_email = '';

    public $password = '';

    public $password_confirmation = '';

    // Información de Contacto
    public $address;

    public $city;

    public $postal_code;

    public $province_id;

    public $country = 'España';

    public $phone;

    // Control de Tabs
    public $activeTab = 'personal';

    public function mount()
    {
        $user = Auth::user();

        // Cargar datos del usuario
        $this->name = $user->name;
        $this->email = $user->email;

        // Cargar perfil si existe
        $profile = $user->profile;
        if ($profile) {
            $this->address = $profile->address;
            $this->city = $profile->city;
            $this->postal_code = $profile->postal_code;
            $this->province_id = $profile->province_id;
            $this->country = $profile->country ?? 'España';
            $this->phone = $profile->phone;
            $this->current_profile_image = $profile->profile_image;
        }
    }

    public function getProvincesProperty()
    {
        return \App\Models\Province::orderBy('name')->get();
    }

    public function updatedProfileImage()
    {
        // Validar la imagen cuando se selecciona
        $this->validateOnly('profile_image', [
            'profile_image' => ['nullable', 'image', 'max:2048'],  // Max 2MB
        ]);

        // Solo marcar que hay una imagen seleccionada
        // El preview se maneja completamente con JavaScript (FileReader)
        // para evitar duplicación y problemas de sincronización
        if ($this->profile_image) {
            $this->profile_image_preview = 'pending';
        } else {
            $this->profile_image_preview = null;
        }
    }

    public function updatePersonalInfo()
    {
        $user = Auth::user();
        $emailChanging = mb_strtolower(trim($this->email ?? '')) !== mb_strtolower($user->email);

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,'.Auth::id()],
            'profile_image' => ['nullable', 'image', 'max:2048'],  // Max 2MB
        ];

        // Cambiar el email es sensible: con una sesión robada bastaría con cambiarlo y
        // luego pedir un "olvidé mi contraseña" para tomar la cuenta. Exigir la
        // contraseña actual y volver a verificar el nuevo email antes de darlo por bueno.
        if ($emailChanging) {
            $rules['current_password_for_email'] = ['required', 'current_password'];
        }

        $this->validate($rules, [
            'current_password_for_email.required' => __('Confirma tu contraseña actual para cambiar el email.'),
            'current_password_for_email.current_password' => __('La contraseña actual no es correcta.'),
        ]);

        $user->name = $this->name;

        if ($emailChanging) {
            $user->email = $this->email;
            $user->email_verified_at = null;
            $user->save();
            $user->sendEmailVerificationNotification();
            $this->current_password_for_email = '';
            $this->toastSuccess(__('Email actualizado. Te hemos enviado un correo para verificarlo.'));
        } else {
            $user->save();
        }

        $imageUpdated = false;

        // Manejar subida de imagen
        if ($this->profile_image) {
            try {
                // Eliminar imagen anterior si existe
                if ($user->profile && $user->profile->profile_image) {
                    Storage::disk('public')->delete($user->profile->profile_image);
                }

                // Guardar nueva imagen
                $path = $this->profile_image->store('profile-images', 'public');

                if (! $path) {
                    throw new \Exception(__('No se pudo guardar la imagen. Verifica los permisos del directorio.'));
                }

                // Actualizar o crear perfil con la imagen
                $profile = $user->profile()->updateOrCreate(
                    ['user_id' => $user->id],
                    ['profile_image' => $path]
                );

                // Recargar la relación del perfil para obtener la imagen actualizada
                $user->refresh();
                $user->load('profile');

                // Actualizar la imagen actual con la nueva ruta
                $this->current_profile_image = $path;

                // Reset el input y preview
                $this->profile_image = null;
                $this->profile_image_preview = null;

                $imageUpdated = true;

                // Disparar evento para actualizar la imagen en el DOM sin recargar
                $this->dispatch('profile-image-updated', imageUrl: \Illuminate\Support\Facades\Storage::url($path));
            } catch (\Exception $e) {
                \Log::error('Error al guardar imagen de perfil: '.$e->getMessage(), [
                    'user_id' => $user->id,
                    'exception' => $e,
                ]);
                $this->addError('profile_image', __('Error al guardar la imagen: :message', ['message' => $e->getMessage()]));

                return;
            }
        }

        // El toast de email cambiado ya se mostró arriba (mensaje más específico)
        if (! $emailChanging) {
            $this->toastSuccess(__('Información personal actualizada correctamente.'));
        }

        // Solo disparar evento de recarga si no se actualizó la imagen
        if (! $imageUpdated) {
            $this->dispatch('profile-updated');
        }
    }

    public function updatePassword()
    {
        $this->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ], [
            'current_password.required' => __('El campo contraseña actual es obligatorio.'),
            'current_password.current_password' => __('La contraseña actual no es correcta.'),
            'password.required' => __('El campo nueva contraseña es obligatorio.'),
            'password.confirmed' => __('Las contraseñas no coinciden. Por favor, verifica que ambas contraseñas sean iguales.'),
            'password.min' => __('La contraseña debe tener al menos :min caracteres.', ['min' => app(PasswordPolicy::class)->minLength()]),
        ]);

        $user = Auth::user();
        $user->password = Hash::make($this->password);
        $user->save();
        app(AccessRevocation::class)->revoke($user);

        $this->current_password = '';
        $this->password = '';
        $this->password_confirmation = '';

        $this->toastSuccess(__('Contraseña actualizada correctamente.'));
    }

    public function updateContactInfo()
    {
        $this->validate([
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:255',
            'postal_code' => 'nullable|string|max:10',
            'province_id' => 'nullable|exists:provinces,id',
            'phone' => 'nullable|string|max:20',
        ]);

        $user = Auth::user();

        $user->profile()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'address' => $this->address,
                'city' => $this->city,
                'postal_code' => $this->postal_code,
                'province_id' => $this->province_id,
                'country' => __('España'),  // Siempre España
                'phone' => $this->phone,
            ]
        );

        $this->toastSuccess(__('Información de contacto actualizada correctamente.'));
    }

    public function setActiveTab($tab)
    {
        $this->activeTab = $tab;
        // Limpiar mensajes flash al cambiar de tab
        session()->forget(['message', 'password_message', 'contact_message']);
    }

    public function render()
    {
        return view('livewire.profile.edit');
    }
}
