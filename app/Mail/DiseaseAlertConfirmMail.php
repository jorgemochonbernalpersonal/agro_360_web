<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class DiseaseAlertConfirmMail extends Mailable
{
    public function __construct(
        public string $municipalityName,
        public string $confirmUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Confirma tu suscripción a las alertas de Agro365'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.disease-alert-confirm');
    }
}
