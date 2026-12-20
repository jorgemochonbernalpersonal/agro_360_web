<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\Sigpac\Index;
use App\Models\Plot;
use App\Models\SecurityEvent;
use App\Models\SigpacCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class SigpacManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => false]);
        $this->owner = User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now(), 'can_login' => true, 'is_beta_user' => false]);
    }

    public function test_deleting_an_orphan_code_removes_it_and_audits(): void
    {
        $orphan = $this->code('ORFANO-1');

        Livewire::actingAs($this->admin)->test(Index::class)->call('deleteSigpac', $orphan->id);

        $this->assertNull(SigpacCode::find($orphan->id));
        $event = SecurityEvent::where('event', 'sigpac_deleted')->firstOrFail();
        $this->assertSame($orphan->id, $event->context['sigpac_id']);
    }

    public function test_a_code_in_use_cannot_be_deleted_and_its_links_survive(): void
    {
        $used = $this->code('EN-USO-1');
        $plot = $this->link($used);

        Livewire::actingAs($this->admin)->test(Index::class)->call('deleteSigpac', $used->id);

        $this->assertNotNull(SigpacCode::find($used->id));
        $this->assertSame(1, DB::table('multipart_plot_sigpac')->where('plot_id', $plot->id)->count());
        $this->assertSame(0, SecurityEvent::where('event', 'sigpac_deleted')->count());
    }

    public function test_a_code_linked_only_through_the_legacy_pivot_is_not_deleted(): void
    {
        $legacy = $this->code('LEGADO-1');
        $plot = Plot::factory()->create(['viticulturist_id' => $this->owner->id]);
        DB::table('plot_sigpac_code')->insert(['plot_id' => $plot->id, 'sigpac_code_id' => $legacy->id]);

        $component = Livewire::actingAs($this->admin)->test(Index::class);
        $component->call('deleteSigpac', $legacy->id)->call('deleteOrphaned');

        $this->assertNotNull(SigpacCode::find($legacy->id));
        $this->assertSame(1, DB::table('plot_sigpac_code')->where('plot_id', $plot->id)->count());
    }

    public function test_delete_orphaned_removes_only_orphans_and_reports_the_exact_count(): void
    {
        $this->code('ORFANO-1');
        $this->code('ORFANO-2');
        $used = $this->code('EN-USO-1');
        $this->link($used);

        Livewire::actingAs($this->admin)->test(Index::class)->call('deleteOrphaned');

        $this->assertSame(['EN-USO-1'], SigpacCode::pluck('code')->all());
        $this->assertSame(2, SecurityEvent::where('event', 'sigpac_orphaned_deleted')->firstOrFail()->context['count']);
    }

    public function test_delete_orphaned_without_orphans_changes_nothing(): void
    {
        $used = $this->code('EN-USO-1');
        $this->link($used);

        Livewire::actingAs($this->admin)->test(Index::class)->call('deleteOrphaned');

        $this->assertSame(1, SigpacCode::count());
        $this->assertSame(0, SecurityEvent::where('event', 'sigpac_orphaned_deleted')->count());
    }

    public function test_read_only_admin_cannot_delete(): void
    {
        $readOnly = User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => true]);
        $orphan = $this->code('ORFANO-1');

        Livewire::actingAs($readOnly)->test(Index::class)->call('deleteSigpac', $orphan->id)->call('deleteOrphaned');

        $this->assertNotNull(SigpacCode::find($orphan->id));
        $this->assertSame(0, SecurityEvent::whereIn('event', ['sigpac_deleted', 'sigpac_orphaned_deleted'])->count());
    }

    public function test_search_and_role_filter_narrow_the_list(): void
    {
        $this->link($this->code('BUSCADO-77'));
        $this->code('OTRO-11');

        Livewire::actingAs($this->admin)->test(Index::class)
            ->set('search', 'buscado')
            ->assertViewHas('sigpacs', fn ($p) => $p->total() === 1 && $p->first()->code === 'BUSCADO-77')
            ->set('search', '')
            ->set('roleFilter', 'winery')
            ->assertViewHas('sigpacs', fn ($p) => $p->total() === 0);
    }

    public function test_only_admins_can_open_the_page(): void
    {
        $this->actingAs($this->owner)->get(route('admin.sigpac.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.sigpac.index'))->assertOk();
    }

    private function code(string $code): SigpacCode
    {
        return SigpacCode::create(['code' => $code]);
    }

    private function link(SigpacCode $code): Plot
    {
        $plot = Plot::factory()->create(['viticulturist_id' => $this->owner->id]);
        DB::table('multipart_plot_sigpac')->insert(['plot_id' => $plot->id, 'sigpac_code_id' => $code->id]);

        return $plot;
    }
}
