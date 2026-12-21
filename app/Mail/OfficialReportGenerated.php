<?php

namespace App\Mail;

use App\Models\OfficialReport;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OfficialReportGenerated extends Mailable
{
    use Queueable, SerializesModels;

    public $report;

    public function __construct(OfficialReport $report)
    {
        $this->report = $report;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '✅ '.__('Informe oficial generado — :type', ['type' => $this->report->report_type_name]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.official-report-generated',
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        if ($this->report->pdf_path && $this->report->pdfExists()) {
            if (! str_starts_with($this->report->pdf_path, storage_path())) {
                return [
                    Attachment::fromStorageDisk('local', $this->report->pdf_path)
                        ->as($this->report->pdf_filename)
                        ->withMime('application/pdf'),
                ];
            } else {
                return [
                    Attachment::fromPath($this->report->pdf_path)
                        ->as($this->report->pdf_filename)
                        ->withMime('application/pdf'),
                ];
            }
        }

        return [];
    }
}
