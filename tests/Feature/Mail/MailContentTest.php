<?php

namespace Tests\Feature\Mail;

use App\Mail\InvoiceMail;
use App\Mail\OfficialReportShared;
use App\Models\HarvestDelivery;
use App\Models\Invoice;
use App\Models\OfficialReport;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SupervisorRequest;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\WineryJoinRequest;
use App\Notifications as N;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MailContentTest extends TestCase
{
    use RefreshDatabase;

    public static function notifications(): array
    {
        $winery = fn () => self::person('Bodega Sol', 2, 'winery');

        return [
            'verify' => [fn () => new N\VerifyEmailNotification],
            'welcome' => [fn () => new N\WelcomeToAgro365],
            'temporary password' => [fn () => new N\TemporaryPasswordNotification('secret')],
            'invitation' => [fn () => new N\ViticulturistInvitationNotification($winery(), 'token')],
            'digest' => [fn () => new N\DailyDigestNotification(new Collection)],
            'export' => [fn () => new N\ExportReadyNotification('a.csv', 'plots', 'csv')],
            'payment' => [fn () => new N\PaymentConfirmation((new Payment)->forceFill(['id' => 1, 'amount' => 12.5, 'plan_type' => 'pro', 'paypal_order_id' => 'X']))],
            'subscription' => [fn () => new N\SubscriptionExpiringSoon((new Subscription)->forceFill(['id' => 1, 'plan_type' => 'pro', 'ends_at' => now()]), 1)],
            'delivery created' => [fn () => new N\HarvestDeliveryCreatedNotification(self::delivery())],
            'delivery matched' => [fn () => new N\HarvestDeliveryMatchedNotification(self::delivery())],
            'delivery disputed' => [fn () => new N\HarvestDeliveryDisputedNotification(self::delivery())],
            'delivery auto disputed' => [fn () => new N\HarvestDeliveryAutoDisputedNotification(self::delivery())],
            'delivery resolved' => [fn () => new N\HarvestDeliveryResolvedNotification(self::delivery())],
            'delivery delinked' => [fn () => new N\HarvestDeliveryDelinkedNotification(self::delivery(), 100, 200)],
            'delivery deleted' => [fn () => new N\HarvestDeliveryDeletedNotification('Ana', 'Tempranillo', 'La Loma', 2026, 12500, 'https://example.com')],
            'grape invoice' => [fn () => new N\GrapePurchaseInvoiceIssuedNotification((new Invoice)->forceFill(['id' => 1, 'invoice_number' => 'F-1', 'subtotal' => 1000, 'tax_amount' => 20, 'total_amount' => 980])->setRelation('user', $winery()))],
            'notebook requested' => [fn () => new N\NotebookAccessRequestedNotification($winery())],
            'notebook responded' => [fn () => new N\NotebookAccessRespondedNotification(self::person('Ana'), 'approved')],
            'assigned' => [fn () => new N\ViticulturistAssignedToWineryNotification($winery(), self::person('DO Sierra', 3, 'supervisor'))],
            'join requested' => [fn () => new N\WineryJoinRequestedNotification(self::person('Ana'))],
            'join responded' => [fn () => new N\WineryJoinRespondedNotification($winery(), WineryJoinRequest::STATUS_APPROVED)],
            'request due' => [fn () => new N\SupervisorRequestDueSoonNotification(self::supervisorRequest(), 3)],
            'request received' => [fn () => new N\SupervisorRequestReceivedNotification(self::supervisorRequest())],
            'request resolved' => [fn () => new N\SupervisorRequestResolvedNotification(self::supervisorRequest(), SupervisorRequest::STATUS_APPROVED)],
            'request responded' => [fn () => new N\SupervisorRequestRespondedNotification(self::supervisorRequest())],
            'request sent' => [fn () => new N\SupervisorRequestSentNotification(self::supervisorRequest())],
            'support ticket' => [fn () => new N\SupportTicketCreatedNotification((new SupportTicket)->forceFill(['id' => 1, 'title' => 'Fallo', 'type' => 'bug', 'priority' => 'high', 'description' => 'Texto'])->setRelation('user', self::person('Ana')))],
            'regulatory' => [fn () => new N\RegulatoryDeadlineNotification('Enero', '2026-12-31', 1, 'gran', 'monthly')],
            'verifactu certificate' => [fn () => new N\VerifactuCertificateExpiringNotification(10, '/x', '01/01/2027')],
        ];
    }

    #[DataProvider('notifications')]
    public function test_notification_mail_renders_in_every_locale(\Closure $make): void
    {
        foreach (['es', 'ca', 'eu', 'gl', 'en'] as $locale) {
            App::setLocale($locale);
            $html = (string) $make()->toMail(self::person('Destinatario', 9))->render();

            $this->assertStringNotContainsString('\n', $html, $locale);
            $this->assertDoesNotMatchRegularExpression('/:(name|winery|type|date|count|plot|variety|year|hours)\b(?![-\w])/', strip_tags(preg_replace('/<style.*?<\/style>/s', '', $html)), $locale);
        }
    }

    public function test_salutation_and_amounts_are_readable_in_spanish(): void
    {
        App::setLocale('es');
        $html = (string) (new N\HarvestDeliveryCreatedNotification(self::delivery()))->toMail(self::person('Ana'))->render();

        $this->assertStringContainsString('Saludos, El equipo de Agro365', $html);
        $this->assertStringNotContainsString('having trouble clicking', $html);
        $this->assertStringContainsString('12.500 kg', $html);
        $this->assertStringContainsString('20/09/2026', $html);
    }

    public function test_password_reset_mail_reports_the_configured_expiry(): void
    {
        config(['auth.passwords.users.expire' => 180]);
        App::setLocale('es');
        $user = self::person('Ana');
        $mail = (new \Illuminate\Auth\Notifications\ResetPassword('token'))->toMail($user);

        $this->assertContains('Este enlace expirará en 3 horas.', array_merge($mail->introLines, $mail->outroLines));
    }

    public function test_invoice_mail_uses_translated_subject_and_spanish_amounts(): void
    {
        $invoice = (new Invoice)->forceFill([
            'id' => 1,
            'invoice_number' => 'F-2026-1',
            'subtotal' => 1234.5,
            'tax_amount' => 259.25,
            'total_amount' => 1493.75,
            'billing_first_name' => 'Ana',
        ])->setRelation('client', null)->setRelation('items', new \Illuminate\Database\Eloquent\Collection);

        App::setLocale('ca');
        $this->assertSame('Factura F-2026-1 de Bodega Sol', (new InvoiceMail($invoice, 'Bodega Sol'))->envelope()->subject);

        App::setLocale('es');
        $html = self::invoiceMail($invoice)->render();

        $this->assertStringContainsString('1.493,75 €', $html);
        $this->assertMatchesRegularExpression('/<strong[^>]*>F-2026-1<\/strong>/', $html);
    }

    public function test_shared_report_mail_is_fully_translated(): void
    {
        $report = (new OfficialReport)->forceFill([
            'id' => 1,
            'report_type' => 'phytosanitary_treatments',
            'period_start' => '2026-01-01',
            'period_end' => '2026-12-31',
            'created_at' => now(),
            'verification_code' => 'ABC',
        ])->setRelation('user', self::person('Ana'));

        App::setLocale('en');
        $mail = new OfficialReportShared($report, 'Hola', 'Ana');

        $this->assertSame('📄 Ana has shared an official report with you', $mail->envelope()->subject);
        $mail->assertDontSeeInHtml('El PDF adjunto contiene');
    }

    public function test_report_panel_keeps_each_detail_on_its_own_paragraph(): void
    {
        App::setLocale('es');
        $report = (new OfficialReport)->forceFill([
            'id' => 1,
            'report_type' => 'phytosanitary_treatments',
            'period_start' => '2026-01-01',
            'period_end' => '2026-12-31',
            'created_at' => now(),
            'verification_code' => 'ABC',
        ])->setRelation('user', self::person('Ana'));

        $html = (new \App\Mail\ReportGenerationFailedMail($report, 'Fallo'))->render();

        $this->assertMatchesRegularExpression('/Tipo:<\/strong>[^<]*<\/p>\s*<p[^>]*><strong[^>]*>Periodo:/u', $html);
    }

    public static function mailables(): array
    {
        return [
            'invoice' => [fn () => self::invoiceMail(self::invoice())],
            'invoice verified' => [fn () => new \App\Mail\InvoiceVerifiedMail(self::invoice())],
            'report shared' => [fn () => new OfficialReportShared(self::report(), 'Hola', 'Ana')],
            'report generated' => [fn () => new \App\Mail\OfficialReportGenerated(self::report())],
            'report ready' => [fn () => new \App\Mail\ReportGeneratedMail(self::report())],
            'report failed' => [fn () => new \App\Mail\ReportGenerationFailedMail(self::report(), 'Fallo')],
            'signature reset' => [fn () => new \App\Mail\SignaturePasswordReset(self::person('Ana'), ['reset_at' => '01/01/2026 10:00', 'ip_address' => '127.0.0.1', 'browser' => 'Test', 'device' => 'PC'])],
            'broadcast' => [fn () => new \App\Mail\AdminBroadcastMail('Asunto', "Hola\n\nAdiós")],
            'disease confirm' => [fn () => new \App\Mail\DiseaseAlertConfirmMail('Haro', 'https://example.com/confirm')],
        ];
    }

    #[DataProvider('mailables')]
    public function test_mailable_uses_the_shared_theme_in_every_locale(\Closure $make): void
    {
        foreach (['es', 'ca', 'eu', 'gl', 'en'] as $locale) {
            App::setLocale($locale);
            $html = $make()->render();

            $this->assertStringContainsString('images/logo.png', $html, $locale);
            $this->assertStringContainsString('class="inner-body"', $html, $locale);
            $this->assertStringNotContainsString('&lt;div', $html, $locale);
            $this->assertStringNotContainsString('&lt;table', $html, $locale);
            $this->assertStringNotContainsString('<code>&lt;', $html, $locale);
        }
    }

    public function test_user_text_is_never_interpreted_as_html_or_markdown(): void
    {
        App::setLocale('es');
        $payload = "[pulsa](https://evil.test) <script>alert(1)</script>\n\n**negrita**";

        $broadcast = (new \App\Mail\AdminBroadcastMail('Asunto', $payload))->render();
        $shared = (new OfficialReportShared(self::report(), $payload, $payload))->render();
        $ticket = (string) (new N\SupportTicketCreatedNotification((new SupportTicket)->forceFill(['id' => 1, 'title' => $payload, 'type' => 'bug', 'priority' => 'high', 'description' => $payload])->setRelation('user', self::person('Ana'))))->toMail(self::person('Admin'))->render();

        foreach ([$broadcast, $shared, $ticket] as $html) {
            $this->assertStringNotContainsString('<script', $html);
            $this->assertStringNotContainsString('href="https://evil.test"', $html);
        }
    }

    public function test_maintenance_alert_lists_containers_in_the_shared_table(): void
    {
        App::setLocale('es');
        $container = (new \App\Models\Container)->forceFill(['id' => 1, 'name' => 'Depósito <1>', 'next_maintenance_date' => '2026-12-31']);
        $html = (string) (new N\ContainerMaintenanceAlertNotification(new Collection, new Collection([$container])))->toMail(self::person('Bodega', 2, 'winery'))->render();

        $this->assertStringContainsString('class="data-table"', $html);
        $this->assertStringContainsString('Depósito &lt;1&gt;', $html);
        $this->assertStringContainsString('31/12/2026', $html);
    }

    private static function invoiceMail(Invoice $invoice): InvoiceMail
    {
        return new class($invoice, 'Bodega Sol') extends InvoiceMail
        {
            public function attachments(): array
            {
                return [];
            }
        };
    }

    private static function invoice(): Invoice
    {
        $item = (new \App\Models\InvoiceItem)->forceFill(['name' => 'Uva', 'quantity' => 2, 'unit_price' => 1.5, 'total' => 3]);

        return (new Invoice)->forceFill([
            'id' => 1,
            'invoice_number' => 'F-2026-1',
            'delivery_note_code' => 'ALB-1',
            'invoice_date' => '2026-09-20',
            'subtotal' => 3,
            'tax_amount' => 0.63,
            'total_amount' => 3.63,
            'billing_first_name' => 'Ana',
            'sif_uuid' => 'CSV-123',
            'observations' => 'Nota',
        ])->setRelation('client', null)
            ->setRelation('items', new \Illuminate\Database\Eloquent\Collection([$item]))
            ->setRelation('user', self::person('Bodega Sol', 2, 'winery'));
    }

    private static function report(): OfficialReport
    {
        return (new OfficialReport)->forceFill([
            'id' => 1,
            'report_type' => 'phytosanitary_treatments',
            'period_start' => '2026-01-01',
            'period_end' => '2026-12-31',
            'created_at' => now(),
            'verification_code' => 'ABC',
        ])->setRelation('user', self::person('Ana'));
    }

    private static function person(string $name, int $id = 1, string $role = 'viticulturist'): User
    {
        return (new User)->forceFill(['id' => $id, 'name' => $name, 'email' => "user{$id}@example.com", 'role' => $role]);
    }

    private static function delivery(): HarvestDelivery
    {
        $delivery = (new HarvestDelivery)->forceFill([
            'id' => 1,
            'plot_planting_id' => 1,
            'vintage_year' => 2026,
            'delivered_kg' => 12500,
            'discrepancy_kg' => 1500,
            'delivery_date' => '2026-09-20',
            'dispute_note' => 'Nota',
            'dispute_resolution_note' => 'Respuesta',
        ]);

        return $delivery->setRelation('viticulturist', self::person('Ana'))
            ->setRelation('plotPlanting', null)
            ->setRelation('harvest', null);
    }

    private static function supervisorRequest(): SupervisorRequest
    {
        return (new SupervisorRequest)->forceFill([
            'id' => 1,
            'type' => SupervisorRequest::TYPE_NONCONFORMITY,
            'title' => 'Asunto de prueba',
            'due_date' => '2026-12-31',
        ])
            ->setRelation('winery', self::person('Bodega Sol', 2, 'winery'))
            ->setRelation('supervisor', self::person('DO Sierra', 3, 'supervisor'));
    }
}
