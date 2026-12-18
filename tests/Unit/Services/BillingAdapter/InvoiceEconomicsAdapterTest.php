<?php

namespace Tests\Unit\Services\BillingAdapter;

use App\Models\Tax;
use App\Services\Billing\BillingEngineSelector;
use App\Services\Billing\EconomicInputException;
use App\Services\Billing\InvoiceEconomicsAdapter;
use App\Services\InvoiceService;
use Illuminate\Support\Collection;
use Tests\TestCase;

class InvoiceEconomicsAdapterTest extends TestCase
{
    private InvoiceEconomicsAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adapter = new InvoiceEconomicsAdapter;
    }

    public function test_line_matches_the_independent_oracle_with_string_inputs(): void
    {
        $line = $this->adapter->line(['quantity' => '3.333', 'unit_price' => '1.0050', 'discount_percentage' => '10'], $this->tax(21));

        $this->assertSame([
            'quantity' => '3.333', 'unit_price' => '1.0050', 'discount_percentage' => '10.00',
            'subtotal' => '3.35', 'discount_amount' => '0.34', 'tax_base' => '3.01',
            'tax_rate' => '21.00', 'tax_amount' => '0.63', 'total' => '3.64',
        ], $line);
    }

    public function test_line_without_tax_has_zero_tax(): void
    {
        $line = $this->adapter->line(['quantity' => '7', 'unit_price' => '4.2'], null);

        $this->assertSame('29.40', $line['subtotal']);
        $this->assertSame('0.00', $line['tax_rate']);
        $this->assertSame('0.00', $line['tax_amount']);
        $this->assertSame('29.40', $line['total']);
    }

    public function test_integers_exact_floats_and_blank_values_are_accepted(): void
    {
        $line = $this->adapter->line(['quantity' => 7, 'unit_price' => 4.2, 'discount_percentage' => ''], $this->tax(10));

        $this->assertSame('29.40', $line['subtotal']);
        $this->assertSame('2.94', $line['tax_amount']);
        $this->assertSame('32.34', $line['total']);
    }

    public function test_floats_that_do_not_round_trip_are_rejected(): void
    {
        $this->rejects('PRECISION_EXCEEDED', fn () => $this->adapter->line(['quantity' => 0.1 + 0.2, 'unit_price' => '1'], null));
    }

    public function test_invalid_numbers_are_rejected(): void
    {
        foreach (['abc', '1e3', '.5', '1,5', true, [], '--1'] as $bad) {
            $this->rejects('INVALID_NUMBER', fn () => $this->adapter->line(['quantity' => $bad, 'unit_price' => '1'], null));
        }
    }

    public function test_negative_quantity_and_price_are_not_allowed(): void
    {
        $this->rejects('NEGATIVE_NOT_ALLOWED', fn () => $this->adapter->line(['quantity' => '-1', 'unit_price' => '1'], null));
        $this->rejects('NEGATIVE_NOT_ALLOWED', fn () => $this->adapter->line(['quantity' => '1', 'unit_price' => '-0.0001'], null));
        $this->assertSame('0.00', $this->adapter->line(['quantity' => '-0', 'unit_price' => '1'], null)['total']);
    }

    public function test_discount_outside_zero_to_hundred_is_rejected(): void
    {
        $this->rejects('OUT_OF_RANGE', fn () => $this->adapter->line(['quantity' => '1', 'unit_price' => '1', 'discount_percentage' => '100.01'], null));
        $this->rejects('NEGATIVE_NOT_ALLOWED', fn () => $this->adapter->line(['quantity' => '1', 'unit_price' => '1', 'discount_percentage' => '-1'], null));
    }

    public function test_line_limit_is_reported_as_a_validation_error_with_the_field(): void
    {
        try {
            $this->adapter->line(['quantity' => '9999999.999', 'unit_price' => '1.0000'], null);
            $this->fail('Debía rechazar el límite de línea');
        } catch (EconomicInputException $e) {
            $this->assertSame('LINE_LIMIT_EXCEEDED', $e->errorCode);
            $this->assertStringContainsString('9.999.999,99', $e->getMessage());
        }
    }

    public function test_totals_are_the_sum_of_rounded_lines(): void
    {
        $item = ['quantity' => '0.333', 'unit_price' => '1.0000', 'tax_id' => 1];
        $totals = $this->adapter->totals([$item, $item, $item], new Collection([1 => $this->tax(21)->forceFill(['id' => 1])]));

        $this->assertSame('0.99', $totals['gross_subtotal']);
        $this->assertSame('0.00', $totals['discount_amount']);
        $this->assertSame('0.99', $totals['tax_base']);
        $this->assertSame('0.21', $totals['tax_amount']);
        $this->assertSame('1.20', $totals['total']);
        $this->assertSame('21.2121', $totals['effective_tax_rate']);
    }

    public function test_empty_document_has_zero_totals(): void
    {
        $totals = $this->adapter->totals([], new Collection);

        $this->assertSame('0.00', $totals['total']);
        $this->assertSame('0.0000', $totals['effective_tax_rate']);
    }

    public function test_totals_error_names_the_offending_line(): void
    {
        $items = [['quantity' => '1', 'unit_price' => '1'], ['quantity' => 'x', 'unit_price' => '1']];

        try {
            $this->adapter->totals($items, new Collection);
            $this->fail('Debía rechazar la línea 2');
        } catch (EconomicInputException $e) {
            $this->assertSame('items.1.quantity', $e->field);
            $this->assertStringContainsString('Línea 2', $e->getMessage());
        }
    }

    public function test_more_than_500_lines_are_rejected(): void
    {
        $items = array_fill(0, 501, ['quantity' => '1', 'unit_price' => '1']);

        $this->rejects('TOO_MANY_LINES', fn () => $this->adapter->totals($items, new Collection));
    }

    public function test_document_limit_is_reported(): void
    {
        $item = ['quantity' => '999999.999', 'unit_price' => '10.0000'];
        $items = array_fill(0, 11, $item);

        $this->rejects('DOCUMENT_LIMIT_EXCEEDED', fn () => $this->adapter->totals($items, new Collection));
    }

    public function test_selector_is_disabled_by_default_and_ignores_unauthorized_flows(): void
    {
        $selector = new BillingEngineSelector;

        $this->assertFalse($selector->enabledFor(BillingEngineSelector::STANDARD_INVOICE));
        $this->assertFalse($selector->enabledFor(BillingEngineSelector::PRODUCT_SALE));

        config(['billing.engine_flows' => ['producer_sale', 'grape_purchase', 'harvest_sale']]);
        $this->assertTrue($selector->enabledFor('producer_sale'));
        $this->assertFalse($selector->enabledFor('grape_purchase'));
        $this->assertFalse($selector->enabledFor('harvest_sale'));
    }

    public function test_selector_enables_only_the_listed_authorized_flows(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::PRODUCT_SALE]]);
        $selector = new BillingEngineSelector;

        $this->assertTrue($selector->enabledFor(BillingEngineSelector::PRODUCT_SALE));
        $this->assertFalse($selector->enabledFor(BillingEngineSelector::STANDARD_INVOICE));
        $this->assertFalse($selector->enabledFor(null));
    }

    public function test_selector_ignores_malformed_configuration(): void
    {
        config(['billing.engine_flows' => 'product_sale']);

        $this->assertFalse((new BillingEngineSelector)->enabledFor(BillingEngineSelector::PRODUCT_SALE));
    }

    public function test_invoice_service_keeps_the_legacy_float_result_when_the_engine_is_off(): void
    {
        $service = new InvoiceService;
        $item = ['quantity' => '3.333', 'unit_price' => '1.0050', 'discount_percentage' => '10'];

        $legacy = $service->calculateVatLine($item, $this->tax(21));
        $flowOff = $service->calculateVatLine($item, $this->tax(21), BillingEngineSelector::PRODUCT_SALE);

        $this->assertSame($legacy, $flowOff);
        $this->assertIsFloat($flowOff['total']);
    }

    public function test_invoice_service_delegates_to_the_engine_only_for_a_selected_flow(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::PRODUCT_SALE]]);
        $service = new InvoiceService;
        $item = ['quantity' => '3.333', 'unit_price' => '1.0050', 'discount_percentage' => '10'];

        $engine = $service->calculateVatLine($item, $this->tax(21), BillingEngineSelector::PRODUCT_SALE);
        $other = $service->calculateVatLine($item, $this->tax(21), BillingEngineSelector::STANDARD_INVOICE);
        $none = $service->calculateVatLine($item, $this->tax(21));

        $this->assertSame('3.64', $engine['total']);
        $this->assertIsFloat($other['total']);
        $this->assertIsFloat($none['total']);
    }

    public function test_engine_errors_are_never_replaced_by_the_legacy_calculation(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::STANDARD_INVOICE]]);
        $service = new InvoiceService;

        $this->expectException(EconomicInputException::class);
        $service->calculateVatLine(['quantity' => '-1', 'unit_price' => '1'], null, BillingEngineSelector::STANDARD_INVOICE);
    }

    private function tax(float|int|string $rate): Tax
    {
        $tax = new Tax;
        $tax->rate = $rate;

        return $tax;
    }

    private function rejects(string $code, callable $work): void
    {
        try {
            $work();
            $this->fail('Se esperaba EconomicInputException '.$code);
        } catch (EconomicInputException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }
}
