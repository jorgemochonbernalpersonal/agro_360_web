<?php

namespace Tests\Unit\Services\BillingAdapter;

use App\Models\Tax;
use App\Rules\Billing\EconomicDecimal;
use App\Services\Billing\BillingEngineSelector;
use App\Services\Billing\EconomicInputException;
use App\Services\Billing\EconomicItemRules;
use App\Services\Billing\InvoiceEconomicsAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class EconomicValidationTest extends TestCase
{
    private InvoiceEconomicsAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adapter = new InvoiceEconomicsAdapter;
    }

    public function test_field_error_accepts_values_within_scale_and_range(): void
    {
        $this->assertNull($this->adapter->fieldError('3.333', 'quantity'));
        $this->assertNull($this->adapter->fieldError('1.0050', 'unit_price'));
        $this->assertNull($this->adapter->fieldError(12.5, 'unit_price'));
        $this->assertNull($this->adapter->fieldError(0, 'unit_price'));
    }

    public function test_field_error_rejects_scientific_notation_excess_decimals_and_garbage(): void
    {
        $this->assertSame('El campo cantidad no es un número válido.', $this->adapter->fieldError('1e3', 'quantity'));
        $this->assertSame('El campo cantidad tiene más decimales de los admitidos.', $this->adapter->fieldError('1.0001', 'quantity'));
        $this->assertSame('El campo precio unitario tiene más decimales de los admitidos.', $this->adapter->fieldError('1.00001', 'unit_price'));
        $this->assertSame('El campo precio unitario no es un número válido.', $this->adapter->fieldError('abc', 'unit_price'));
        $this->assertSame('El campo precio unitario no es un número válido.', $this->adapter->fieldError('.5', 'unit_price'));
    }

    public function test_field_error_rejects_negative_zero_quantity_and_range_overflow(): void
    {
        $this->assertSame('El campo precio unitario no puede ser negativo.', $this->adapter->fieldError('-1', 'unit_price'));
        $this->assertSame('El campo cantidad debe ser mayor que cero.', $this->adapter->fieldError('0', 'quantity', positive: true));
        $this->assertNotNull($this->adapter->fieldError('99999999999', 'quantity'));
        $this->assertSame('El campo descuento supera el máximo permitido.', $this->adapter->fieldError('100.01', 'discount', maximum: 10000));
        $this->assertNull($this->adapter->fieldError('100', 'discount', maximum: 10000));
    }

    public function test_the_rule_reports_the_message_on_the_field(): void
    {
        $validator = Validator::make(['q' => '1e3'], ['q' => [new EconomicDecimal('quantity', positive: true)]]);

        $this->assertTrue($validator->fails());
        $this->assertSame('El campo cantidad no es un número válido.', $validator->errors()->first('q'));
    }

    public function test_line_rules_keep_the_legacy_strings_when_the_engine_is_off(): void
    {
        $rules = EconomicItemRules::lineRules(BillingEngineSelector::PRODUCER_SALE);

        $this->assertSame('required|numeric|min:0.001', $rules['items.*.quantity']);
        $this->assertSame('required|numeric|min:0', $rules['items.*.unit_price']);
        $this->assertSame('nullable|numeric|min:0|max:100', $rules['items.*.discount_percentage']);
    }

    public function test_line_rules_use_the_engine_rules_only_for_the_selected_flow(): void
    {
        config(['billing.engine_flows' => [BillingEngineSelector::PRODUCER_SALE]]);

        $on = EconomicItemRules::lineRules(BillingEngineSelector::PRODUCER_SALE);
        $other = EconomicItemRules::lineRules(BillingEngineSelector::PRODUCT_SALE);

        $this->assertInstanceOf(EconomicDecimal::class, $on['items.*.quantity'][1]);
        $this->assertSame('required|numeric|min:0.001', $other['items.*.quantity']);
        $this->assertSame('required|numeric|min:0.001', EconomicItemRules::lineRules(null)['items.*.quantity']);
    }

    public function test_the_selector_never_enables_unauthorized_flows(): void
    {
        config(['billing.engine_flows' => ['grape_purchase', 'harvest_sale', 'producer_sale']]);
        $selector = new BillingEngineSelector;

        $this->assertTrue($selector->enabledFor('producer_sale'));
        $this->assertFalse($selector->enabledFor('grape_purchase'));
        $this->assertFalse($selector->enabledFor('harvest_sale'));
        $this->assertFalse($selector->enabledFor('standard_invoice'));
    }

    public function test_an_unknown_tax_reference_is_rejected_instead_of_becoming_zero_percent(): void
    {
        $this->expectException(EconomicInputException::class);
        $this->expectExceptionMessage('el impuesto seleccionado no existe o no está disponible.');

        $this->adapter->totals([['quantity' => '1', 'unit_price' => '10', 'tax_id' => 99]], new Collection);
    }

    public function test_a_tax_outside_the_users_catalog_is_rejected_in_line_and_totals(): void
    {
        $tax = $this->tax(5, 21);

        foreach ([fn () => $this->adapter->line(['quantity' => '1', 'unit_price' => '10', 'tax_id' => 6], $tax),
            fn () => $this->adapter->totals([['quantity' => '1', 'unit_price' => '10', 'tax_id' => 6]], collect([5 => $tax]))] as $call) {
            try {
                $call();
                $this->fail('Se esperaba EconomicInputException');
            } catch (EconomicInputException $e) {
                $this->assertSame('TAX_REFERENCE_INVALID', $e->errorCode);
            }
        }
    }

    public function test_an_explicit_zero_percent_tax_is_legitimate_and_a_missing_tax_id_means_no_tax_row(): void
    {
        $zero = $this->tax(7, 0);

        $with = $this->adapter->line(['quantity' => '2', 'unit_price' => '10', 'tax_id' => 7], $zero);
        $without = $this->adapter->line(['quantity' => '2', 'unit_price' => '10'], null);

        $this->assertSame('0.00', $with['tax_amount']);
        $this->assertSame('20.00', $with['total']);
        $this->assertSame($with['total'], $without['total']);
    }

    public function test_flat_document_computes_totals_from_subtotal_and_rate(): void
    {
        $totals = $this->adapter->flat(100.5, 21);

        $this->assertSame(['gross_subtotal' => '100.50', 'discount_amount' => '0.00', 'tax_base' => '100.50', 'tax_amount' => '21.11', 'total' => '121.61', 'effective_tax_rate' => '21.0050', 'tax_rate' => '21.00'], $totals);
    }

    public function test_flat_document_rejects_a_third_decimal_instead_of_rounding_it(): void
    {
        $this->expectException(EconomicInputException::class);

        $this->adapter->flat('10.005', 21);
    }

    public function test_flat_document_rejects_negative_and_scientific_inputs(): void
    {
        foreach ([['-1', 21, 'subtotal'], ['10', -1, 'tax_rate'], ['1e3', 21, 'subtotal'], ['10', '2e1', 'tax_rate']] as [$subtotal, $rate, $field]) {
            try {
                $this->adapter->flat($subtotal, $rate);
                $this->fail("Se esperaba rechazo en {$field}");
            } catch (EconomicInputException $e) {
                $this->assertSame($field, $e->field);
            }
        }
    }

    public function test_flat_document_reaches_the_line_limit_not_the_price_limit(): void
    {
        $totals = $this->adapter->flat('5975985.16', '7.5');

        $this->assertSame('448198.89', $totals['tax_amount']);
        $this->assertSame('6424184.05', $totals['total']);
        $this->assertSame('8264462.80', $this->adapter->flat('8264462.80', 0)['total']);
        $this->expectException(EconomicInputException::class);
        $this->adapter->flat('8264462.81', 21);
    }

    public function test_a_non_scalar_tax_reference_is_a_validation_error_not_a_type_error(): void
    {
        foreach ([[1], new \stdClass] as $reference) {
            try {
                $this->adapter->totals([['quantity' => '1', 'unit_price' => '10', 'tax_id' => $reference]], collect([1 => $this->tax(1, 21)]));
                $this->fail('Se esperaba EconomicInputException');
            } catch (EconomicInputException $e) {
                $this->assertSame('TAX_REFERENCE_INVALID', $e->errorCode);
            }
        }
    }

    public function test_flat_zero_rate_is_explicit_and_exact(): void
    {
        $this->assertSame('50.00', $this->adapter->flat('50', 0)['total']);
    }

    private function tax(int $id, int $rate): Tax
    {
        return (new Tax)->forceFill(['id' => $id, 'rate' => $rate]);
    }
}
