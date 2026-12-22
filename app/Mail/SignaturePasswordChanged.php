<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class SignaturePasswordChanged extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $changedAt,
        public ?string $ipAddress,
    ) {}

    public function build(): self
    {
        return $this
            ->subject(__('Tu contraseña de firma digital ha cambiado — Agro365'))
            ->markdown('emails.signature-password-changed');
    }
}
