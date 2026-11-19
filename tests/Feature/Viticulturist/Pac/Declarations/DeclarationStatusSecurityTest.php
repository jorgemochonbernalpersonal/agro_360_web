<?php

namespace Tests\Feature\Viticulturist\Pac\Declarations;

use App\Livewire\Viticulturist\Pac\Declarations\Create;
use App\Livewire\Viticulturist\Pac\Declarations\Edit;
use App\Models\PacDeclaration;
use App\Models\PacDeclarationItem;
use App\Models\Plot;
use Livewire\Livewire;
use Tests\Feature\ViticulturistTestCase;

/**
 * Fase 0 — S-4: `save(string $status = 'draft')` es una acción pública de
 * Livewire y el valor llegaba tal cual a `pac_declarations.status`: el
 * viticultor podía fijar `approved`/`rejected` en su propia declaración (o
 * devolver a borrador una ya presentada o validada).
 *
 * Política restrictiva: el viticultor solo puede fijar `draft` o `submitted`, y
 * `Edit::save()` solo opera sobre declaraciones que siguen en borrador. No se
 * habilita ninguna transición nueva (quién valida está pendiente de decisión
 * funcional).
 */
class DeclarationStatusSecurityTest extends ViticulturistTestCase
{
    // ── Comportamiento legítimo preservado ───────────────────────────────────

    public function test_create_as_draft_keeps_draft_without_submitted_at(): void
    {
        $v = $this->makeViticulturist();
        $plot = Plot::factory()->forViticulturist($v)->create(['area' => 2.5]);
        $this->actingAs($v);

        $this->fillCreate(Livewire::test(Create::class), $plot)->call('save', 'draft');

        $this->assertDatabaseHas('pac_declarations', [
            'viticulturist_id' => $v->id,
            'status' => 'draft',
            'submitted_at' => null,
        ]);
    }

    public function test_create_as_submitted_sets_submitted_status_and_timestamp(): void
    {
        $v = $this->makeViticulturist();
        $plot = Plot::factory()->forViticulturist($v)->create(['area' => 2.5]);
        $this->actingAs($v);

        $this->fillCreate(Livewire::test(Create::class), $plot)->call('save', 'submitted');

        $declaration = PacDeclaration::where('viticulturist_id', $v->id)->firstOrFail();
        $this->assertSame('submitted', $declaration->status);
        $this->assertNotNull($declaration->submitted_at);
    }

    public function test_edit_can_save_draft_and_then_submit(): void
    {
        $v = $this->makeViticulturist();
        [$declaration, $plot] = $this->makeDeclaration($v->id);
        $this->actingAs($v);

        $this->fillEdit(Livewire::test(Edit::class, ['declaration' => $declaration]), $plot)
            ->call('save', 'draft');
        $this->assertSame('draft', $declaration->fresh()->status);

        $this->fillEdit(Livewire::test(Edit::class, ['declaration' => $declaration]), $plot)
            ->call('save', 'submitted');

        $declaration->refresh();
        $this->assertSame('submitted', $declaration->status);
        $this->assertNotNull($declaration->submitted_at);
    }

    // ── Auto-aprobación / auto-rechazo bloqueados ────────────────────────────

    /**
     * @dataProvider forbiddenStatuses
     */
    public function test_edit_rejects_statuses_the_viticulturist_may_not_set(string $status): void
    {
        $v = $this->makeViticulturist();
        [$declaration, $plot] = $this->makeDeclaration($v->id);
        $this->actingAs($v);

        $this->fillEdit(Livewire::test(Edit::class, ['declaration' => $declaration]), $plot)
            ->call('save', $status)
            ->assertStatus(422);

        $this->assertSame('draft', $declaration->fresh()->status);
    }

    /**
     * @dataProvider forbiddenStatuses
     */
    public function test_create_rejects_statuses_the_viticulturist_may_not_set(string $status): void
    {
        $v = $this->makeViticulturist();
        $plot = Plot::factory()->forViticulturist($v)->create(['area' => 2.5]);
        $this->actingAs($v);

        $this->fillCreate(Livewire::test(Create::class), $plot)
            ->call('save', $status)
            ->assertStatus(422);

        $this->assertSame(0, PacDeclaration::where('viticulturist_id', $v->id)->count());
    }

    public static function forbiddenStatuses(): array
    {
        return [
            'approved' => ['approved'],
            'rejected' => ['rejected'],
            'valor arbitrario' => ['lo-que-sea'],
            'vacío' => [''],
        ];
    }

    // ── Una declaración ya presentada/validada no se puede reabrir ───────────

    /**
     * @dataProvider lockedStatuses
     */
    public function test_edit_save_does_not_reopen_a_declaration_that_left_draft_after_mount(string $lockedStatus): void
    {
        $v = $this->makeViticulturist();
        [$declaration, $plot] = $this->makeDeclaration($v->id);
        $this->actingAs($v);

        // El componente se monta con la declaración en borrador (pestaña abierta)…
        $component = $this->fillEdit(Livewire::test(Edit::class, ['declaration' => $declaration]), $plot);

        // …y mientras tanto la declaración sale de borrador (presentada o validada).
        $declaration->update(['status' => $lockedStatus]);

        $component->call('save', 'draft')->assertForbidden();

        $this->assertSame($lockedStatus, $declaration->fresh()->status);
    }

    public static function lockedStatuses(): array
    {
        return [
            'submitted' => ['submitted'],
            'approved' => ['approved'],
            'rejected' => ['rejected'],
        ];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function fillCreate($component, Plot $plot)
    {
        return $component
            ->set("items.{$plot->id}.selected", true)
            ->set("items.{$plot->id}.declared_area", '2.500')
            ->set("items.{$plot->id}.eligible_area", '2.000');
    }

    private function fillEdit($component, Plot $plot)
    {
        return $component
            ->set("items.{$plot->id}.selected", true)
            ->set("items.{$plot->id}.declared_area", '1.800')
            ->set("items.{$plot->id}.eligible_area", '1.500');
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
