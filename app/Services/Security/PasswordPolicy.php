<?php

namespace App\Services\Security;

use App\Models\AppSetting;
use Illuminate\Validation\Rules\Password;

class PasswordPolicy
{
    public const FLOOR = 8;

    public const CEILING = 32;

    public function minLength(): int
    {
        return max(self::FLOOR, (int) AppSetting::get('password_min_length', self::FLOOR));
    }

    public function requiresStrong(): bool
    {
        return AppSetting::getBool('require_strong_password', false);
    }

    public function rule(int $minimum = self::FLOOR, bool $mixedAndNumbers = false): Password
    {
        $rule = Password::min(max($minimum, $this->minLength()));

        if ($mixedAndNumbers || $this->requiresStrong()) {
            $rule->mixedCase()->numbers();
        }

        if ($this->requiresStrong()) {
            $rule->symbols();
        }

        return $rule;
    }

    public function requirements(): array
    {
        $requirements = [__('Mínimo :min caracteres', ['min' => $this->minLength()])];

        if ($this->requiresStrong()) {
            $requirements[] = __('Mayúsculas y minúsculas');
            $requirements[] = __('Al menos un número');
            $requirements[] = __('Al menos un símbolo');
        }

        return $requirements;
    }

    public function hint(): string
    {
        return implode(', ', $this->requirements());
    }

    public function minLengthSettingRule(): string
    {
        return 'integer|min:'.self::FLOOR.'|max:'.self::CEILING;
    }
}
