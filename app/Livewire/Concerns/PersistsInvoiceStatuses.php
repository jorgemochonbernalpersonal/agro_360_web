<?php

namespace App\Livewire\Concerns;

use App\Models\Invoice;
use App\Services\Billing\InvoiceDeliveryService;
use App\Services\ContainerStockService;
use App\Services\InvoiceDeliveryGuard;
use Livewire\Attributes\Locked;
use RuntimeException;

trait PersistsInvoiceStatuses
{
    /** @var array{delivery?: string, payment?: array{string, string, string}} */
    #[Locked]
    public array $loadedStatuses = [];

    private function persistStatuses(): void
    {
        try {
            app(ContainerStockService::class)->withInvoiceLocked(
                $this->invoice,
                fn () => $this->invoice->update($this->deliveryChange() + $this->paymentChange()),
            );
        } catch (RuntimeException $e) {
            if ($e instanceof \PDOException) {
                throw $e;
            }

            $this->showPersistedStatuses();
            $this->toastError($e->getMessage());

            return;
        }

        $this->showPersistedStatuses();
        $this->toastSuccess(__('Estados actualizados correctamente.'));
    }

    private function persistDelivery(string $status): void
    {
        try {
            app(ContainerStockService::class)->withInvoiceLocked($this->invoice, function () use ($status) {
                $payment = $this->paymentChange();
                app(InvoiceDeliveryService::class)->complete($this->invoice, $status);
                $this->invoice->update($payment);
            });
        } finally {
            $this->showPersistedStatuses();
        }
    }

    private function rememberStatuses(): void
    {
        $this->loadedStatuses = [
            'delivery' => $this->invoice->delivery_status ?? 'pending',
            'payment' => $this->persistedPayment($this->invoice),
        ];
    }

    private function showPersistedStatuses(): void
    {
        $this->invoice->refresh();
        $this->rememberStatuses();
        $this->delivery_status = $this->loadedStatuses['delivery'];
        [$this->payment_status, $this->payment_type, $this->payment_date] = $this->loadedStatuses['payment'];
    }

    private function loaded(string $status): mixed
    {
        return $this->loadedStatuses[$status]
            ?? throw new RuntimeException(__('La entrega ya se había actualizado. Revisa el estado actual.'));
    }

    /** @return array<string, string> */
    private function deliveryChange(): array
    {
        $loaded = $this->loaded('delivery');
        $persisted = $this->invoice->delivery_status ?? 'pending';
        $changed = $this->delivery_status !== $loaded;

        app(InvoiceDeliveryGuard::class)->assertCanSave(
            $this->invoice,
            $changed ? (string) $this->delivery_status : $persisted,
        );

        if (! $changed) {
            return [];
        }

        if ($persisted !== $loaded && $persisted !== $this->delivery_status) {
            throw new RuntimeException(__('La entrega ya se había actualizado. Revisa el estado actual.'));
        }

        return ['delivery_status' => $this->delivery_status];
    }

    /** @return array<string, string|null> */
    private function paymentChange(): array
    {
        $loaded = $this->loaded('payment');
        $screen = $this->payment((string) $this->payment_status, (string) $this->payment_type, (string) $this->payment_date);

        if ($screen === $loaded) {
            return [];
        }

        $persisted = $this->persistedPayment($this->invoice);

        if ($persisted !== $loaded && $persisted !== $screen) {
            throw new RuntimeException(__('El cobro ya se había actualizado. Revisa el estado actual.'));
        }

        [$status, $type, $date] = $screen;

        return ['payment_status' => $status, 'payment_type' => $type ?: null, 'payment_date' => $date ?: null];
    }

    /** @return array{string, string, string} */
    private function persistedPayment(Invoice $invoice): array
    {
        return $this->payment(
            $invoice->payment_status ?? 'unpaid',
            $invoice->payment_type ?? '',
            $invoice->payment_date?->format('Y-m-d') ?? '',
        );
    }

    /** @return array{string, string, string} */
    private function payment(string $status, string $type, string $date): array
    {
        return [$status, $type, $status === 'paid' ? $date : ''];
    }
}
