<?php

namespace Tests\Feature\Billing;

use App\Exceptions\DocumentNumberException;
use App\Models\Client;
use App\Models\DocumentSeries;
use App\Models\Invoice;
use App\Models\User;
use App\Services\DocumentNumberAllocator;
use Illuminate\Support\Facades\DB;
use Tests\Feature\ViticulturistTestCase;

class DocumentNumberAllocatorTest extends ViticulturistTestCase
{
    private User $owner;

    private DocumentNumberAllocator $allocator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->makeViticulturist();
        $this->allocator = new DocumentNumberAllocator;
    }

    public function test_a_new_series_starts_at_one_and_advances_by_one(): void
    {
        $this->assertSame(['R-2026-0001', 'R-2026-0002'], [$this->next(), $this->next()]);
        $this->assertSame(2, $this->row($this->owner, 'R-', 2026)->last_number);
    }

    public function test_initialization_continues_after_the_highest_historical_number_even_with_gaps(): void
    {
        $this->issued('R-2026-0001');
        $this->issued('R-2026-0007');
        $this->issued('R-2026-0003');

        $this->assertSame('R-2026-0008', $this->next());
    }

    public function test_initialization_ignores_other_years_other_owners_other_series_and_irregular_numbers(): void
    {
        $stranger = $this->makeViticulturist();
        $this->issued('R-2025-0040');
        $this->issued('R-2026-0099', $stranger);
        $this->issued('FAC-2026-0500');
        $this->issued('R-2026-ABC');
        $this->issued('R-2026-0004-bis');
        $this->issued('XR-2026-0077');
        $this->issued('R-2026-0002');

        $this->assertSame('R-2026-0003', $this->next());
    }

    public function test_the_counter_is_independent_for_each_owner_series_and_year(): void
    {
        $stranger = $this->makeViticulturist();

        $this->assertSame('R-2026-0001', $this->next());
        $this->assertSame('R-2026-0001', $this->allocator->next($stranger->id, 'R-', 2026));
        $this->assertSame('R-2027-0001', $this->allocator->next($this->owner->id, 'R-', 2027));
        $this->assertSame('X-2026-0001', $this->allocator->next($this->owner->id, 'X-', 2026));
        $this->assertSame('R-2026-0002', $this->next());
    }

    public function test_an_existing_counter_is_never_reset_by_later_documents_or_deleted_invoices(): void
    {
        $this->assertSame('R-2026-0001', $this->next());
        $created = $this->issued('R-2026-0001');
        $created->delete();

        $this->assertSame('R-2026-0002', $this->next());
    }

    public function test_a_number_already_taken_is_refused_without_advancing_the_counter(): void
    {
        $this->assertSame('R-2026-0001', $this->next());
        $this->issued('R-2026-0002');

        try {
            $this->next();
            $this->fail('Se ha reutilizado un número existente.');
        } catch (DocumentNumberException $e) {
            $this->assertStringContainsString('R-2026-0002', $e->getMessage());
        }

        $this->assertSame(1, $this->row($this->owner, 'R-', 2026)->last_number);
    }

    public function test_the_number_is_rolled_back_with_the_transaction_of_the_consumer(): void
    {
        $this->assertSame('R-2026-0001', $this->next());

        try {
            DB::transaction(function () {
                $this->assertSame('R-2026-0002', $this->next());
                throw new \RuntimeException('forced failure');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(1, $this->row($this->owner, 'R-', 2026)->last_number);
        $this->assertSame('R-2026-0002', $this->next());
    }

    public function test_highest_issued_reports_zero_when_the_series_is_empty(): void
    {
        $this->assertSame(0, $this->allocator->highestIssued($this->owner->id, 'R-', 2026));
    }

    private function next(): string
    {
        return $this->allocator->next($this->owner->id, 'R-', 2026);
    }

    private function row(User $user, string $series, int $year): DocumentSeries
    {
        return DocumentSeries::where(['user_id' => $user->id, 'series' => $series, 'year' => $year])->firstOrFail();
    }

    private function issued(string $number, ?User $owner = null): Invoice
    {
        $owner ??= $this->owner;
        $client = Client::factory()->create(['user_id' => $owner->id]);

        return Invoice::withoutEvents(fn () => Invoice::create([
            'user_id' => $owner->id, 'client_id' => $client->id, 'invoice_type' => 'wine_sale',
            'delivery_note_code' => 'ALB-'.uniqid(), 'order_date' => '2026-10-01', 'invoice_date' => '2026-10-01',
            'status' => 'sent', 'payment_status' => 'unpaid', 'delivery_status' => 'pending',
            'invoice_number' => $number, 'corrective' => true,
            'subtotal' => 1, 'discount_amount' => 0, 'tax_base' => 1, 'tax_amount' => 0, 'total_amount' => 1,
        ]));
    }
}
