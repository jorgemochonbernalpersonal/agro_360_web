<?php

namespace Tests\Feature\Viticulturist\Pac\Declarations;

use App\Livewire\Viticulturist\Pac\Declarations\Create;
use App\Livewire\Viticulturist\Pac\Declarations\Edit;
use App\Models\PacDeclaration;
use App\Models\PacDeclarationItem;
use App\Models\Plot;
use App\Models\User;
use App\Models\WineryViticulturist;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

/**
 * Fase 0 — S-7: `items` es una propiedad pública de Livewire y sus claves son
 * ids de parcela. `save()` persistía cualquier clave marcada como `selected`
 * sin comprobar que la parcela perteneciera al usuario autenticado, de modo que
 * una declaración propia podía incluir (y exponer) parcelas ajenas.
 */
class DeclarationForeignPlotSecurityTest extends ViticulturistTestCase
{
    // ── Comportamiento legítimo preservado ───────────────────────────────────

    public function test_create_persists_own_plots(): void
    {
        $v = $this->makeViticulturist();
        $own = Plot::factory()->forViticulturist($v)->create(['area' => 2.5]);
        $this->actingAs($v);

        $this->selectPlot(Livewire::test(Create::class), $own)->call('save', 'draft');

        $declaration = PacDeclaration::where('viticulturist_id', $v->id)->firstOrFail();
        $this->assertSame([$own->id], $declaration->items()->pluck('plot_id')->all());
    }

    public function test_edit_persists_own_plots(): void
    {
        $v = $this->makeViticulturist();
        [$declaration, $existing] = $this->makeDeclaration($v->id);
        $other = Plot::factory()->forViticulturist($v)->create(['area' => 1.5]);
        $this->actingAs($v);

        $this->selectPlot(Livewire::test(Edit::class, ['declaration' => $declaration]), $other)
            ->call('save', 'draft');

        $this->assertEqualsCanonicalizing(
            [$existing->id, $other->id],
            $declaration->items()->pluck('plot_id')->all()
        );
    }

    // ── Parcelas ajenas rechazadas ───────────────────────────────────────────

    public function test_create_rejects_a_foreign_plot(): void
    {
        $attacker = $this->makeViticulturist();
        $foreign = Plot::factory()->forViticulturist($this->makeOtherViticulturist())->create(['area' => 2.5]);
        $this->actingAs($attacker);

        $this->selectPlot(Livewire::test(Create::class), $foreign)
            ->call('save', 'draft')
            ->assertForbidden();

        $this->assertSame(0, PacDeclaration::where('viticulturist_id', $attacker->id)->count());
        $this->assertSame(0, PacDeclarationItem::where('plot_id', $foreign->id)->count());
    }

    public function test_create_rejects_a_mix_of_own_and_foreign_plots_without_persisting_anything(): void
    {
        $attacker = $this->makeViticulturist();
        $own = Plot::factory()->forViticulturist($attacker)->create(['area' => 2.5]);
        $foreign = Plot::factory()->forViticulturist($this->makeOtherViticulturist())->create(['area' => 2.5]);
        $this->actingAs($attacker);

        $component = Livewire::test(Create::class);
        $this->selectPlot($component, $own);
        $this->selectPlot($component, $foreign)->call('save', 'draft')->assertForbidden();

        $this->assertSame(0, PacDeclaration::where('viticulturist_id', $attacker->id)->count());
        $this->assertSame(0, PacDeclarationItem::count());
    }

    public function test_edit_rejects_a_foreign_plot_and_keeps_existing_items(): void
    {
        $attacker = $this->makeViticulturist();
        [$declaration, $own] = $this->makeDeclaration($attacker->id);
        $foreign = Plot::factory()->forViticulturist($this->makeOtherViticulturist())->create(['area' => 2.5]);
        $this->actingAs($attacker);

        $this->selectPlot(Livewire::test(Edit::class, ['declaration' => $declaration]), $foreign)
            ->call('save', 'draft')
            ->assertForbidden();

        $this->assertSame([$own->id], $declaration->items()->pluck('plot_id')->all());
        $this->assertSame(0, PacDeclarationItem::where('plot_id', $foreign->id)->count());
    }

    /**
     * SEG-3: el control usaba `Plot::forUser()` (alcance de LECTURA), que incluye
     * las parcelas de otros viticultores de la misma bodega.
     */
    public function test_create_rejects_a_plot_of_a_winery_peer(): void
    {
        $attacker = $this->makeViticulturist();
        $peerPlot = Plot::factory()->forViticulturist($this->makePeerInSameWinery($attacker))->create(['area' => 2.5]);
        $this->actingAs($attacker);

        $this->selectPlot(Livewire::test(Create::class), $peerPlot)
            ->call('save', 'draft')
            ->assertForbidden();

        $this->assertSame(0, PacDeclaration::where('viticulturist_id', $attacker->id)->count());
        $this->assertSame(0, PacDeclarationItem::where('plot_id', $peerPlot->id)->count());
    }

    public function test_edit_rejects_a_plot_of_a_winery_peer_and_keeps_existing_items(): void
    {
        $attacker = $this->makeViticulturist();
        [$declaration, $own] = $this->makeDeclaration($attacker->id);
        $peerPlot = Plot::factory()->forViticulturist($this->makePeerInSameWinery($attacker))->create(['area' => 2.5]);
        $this->actingAs($attacker);

        $this->selectPlot(Livewire::test(Edit::class, ['declaration' => $declaration]), $peerPlot)
            ->call('save', 'draft')
            ->assertForbidden();

        $this->assertSame([$own->id], $declaration->items()->pluck('plot_id')->all());
    }

    public function test_create_rejects_a_plot_of_a_sub_viticulturist_created_by_the_user(): void
    {
        $parent = $this->makeViticulturist();
        $sub = $this->makeOtherViticulturist();
        WineryViticulturist::create([
            'viticulturist_id' => $sub->id,
            'source' => WineryViticulturist::SOURCE_VITICULTURIST,
            'parent_viticulturist_id' => $parent->id,
            'assigned_by' => $parent->id,
        ]);
        $subPlot = Plot::factory()->forViticulturist($sub)->create(['area' => 2.5]);
        $this->actingAs($parent);

        $this->selectPlot(Livewire::test(Create::class), $subPlot)
            ->call('save', 'draft')
            ->assertForbidden();

        $this->assertSame(0, PacDeclarationItem::where('plot_id', $subPlot->id)->count());
    }

    public function test_create_rejects_a_non_existent_plot_id(): void
    {
        $v = $this->makeViticulturist();
        $this->actingAs($v);

        Livewire::test(Create::class)
            ->set('items.999999', $this->itemPayload())
            ->call('save', 'draft')
            ->assertForbidden();

        $this->assertSame(0, PacDeclaration::count());
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function selectPlot($component, Plot $plot)
    {
        return $component->set("items.{$plot->id}", $this->itemPayload());
    }

    private function itemPayload(): array
    {
        return [
            'selected' => true,
            'declared_area' => '1.000',
            'eligible_area' => '0.800',
            'eco_schemes' => [],
            'name' => 'Parcela',
            'area' => 2.5,
        ];
    }

    private function makePeerInSameWinery(User $viticulturist): User
    {
        $wineryId = WineryViticulturist::where('viticulturist_id', $viticulturist->id)->value('winery_id');
        $peer = $this->makeOtherViticulturist();

        WineryViticulturist::create([
            'winery_id' => $wineryId,
            'viticulturist_id' => $peer->id,
            'source' => WineryViticulturist::SOURCE_OWN,
            'assigned_by' => $wineryId,
        ]);

        return $peer;
    }

    private function makeDeclaration(int $viticulturistId): array
    {
        $plot = Plot::factory()->create(['viticulturist_id' => $viticulturistId, 'area' => 2.5]);

        $declaration = PacDeclaration::create([
            'viticulturist_id' => $viticulturistId,
            'year' => now()->year,
            'status' => 'draft',
            'total_declared_area' => 2.5,
            'total_eligible_area' => 2.0,
        ]);

        PacDeclarationItem::create([
            'declaration_id' => $declaration->id,
            'plot_id' => $plot->id,
            'declared_area' => 2.500,
            'eligible_area' => 2.000,
        ]);

        return [$declaration, $plot];
    }
}
