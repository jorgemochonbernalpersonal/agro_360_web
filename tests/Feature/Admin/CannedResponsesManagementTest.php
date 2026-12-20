<?php

namespace Tests\Feature\Admin;

use App\Livewire\Admin\CannedResponses\Index;
use App\Livewire\Admin\Support\Index as SupportIndex;
use App\Models\CannedResponse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CannedResponsesManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->makeAdmin();
    }

    public function test_only_admins_can_open_the_page(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'viticulturist', 'email_verified_at' => now(), 'can_login' => true]))
            ->get(route('admin.canned-responses.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.canned-responses.index'))->assertOk();
    }

    public function test_a_response_is_created_with_its_author(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('openCreate')
            ->set('title', 'Gracias por avisar')
            ->set('body', 'Hemos recibido tu incidencia y la revisaremos.')
            ->set('category', 'General')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showModal', false);

        $response = CannedResponse::first();
        $this->assertSame($this->admin->id, $response->admin_id);
        $this->assertSame('General', $response->category);
    }

    public function test_an_empty_category_is_stored_as_null(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('openCreate')->set('title', 'Sin categoria')->set('body', 'Texto')->call('save');

        $this->assertNull(CannedResponse::first()->category);
    }

    public function test_validation_rejects_missing_and_oversized_fields(): void
    {
        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('openCreate')
            ->set('title', '')->set('body', '')
            ->call('save')->assertHasErrors(['title', 'body'])
            ->set('title', str_repeat('a', 121))->set('body', 'Texto')->set('category', str_repeat('c', 51))
            ->call('save')->assertHasErrors(['title', 'category']);

        $this->assertSame(0, CannedResponse::count());
    }

    public function test_editing_updates_the_selected_response_only(): void
    {
        $keep = $this->response(['title' => 'Intacta']);
        $edit = $this->response(['title' => 'Original']);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('openEdit', $edit->id)
            ->assertSet('title', 'Original')
            ->set('title', 'Modificada')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Modificada', $edit->fresh()->title);
        $this->assertSame('Intacta', $keep->fresh()->title);
    }

    public function test_delete_removes_the_response_and_unknown_ids_fail(): void
    {
        $response = $this->response();

        Livewire::actingAs($this->admin)->test(Index::class)->call('delete', $response->id);

        $this->assertNull(CannedResponse::find($response->id));
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        Livewire::actingAs($this->admin)->test(Index::class)->call('delete', 999999);
    }

    public function test_readonly_admin_cannot_create_update_or_delete(): void
    {
        $response = $this->response(['title' => 'Original']);
        $readonly = $this->makeAdmin();
        $readonly->forceFill(['is_readonly_admin' => true])->save();

        Livewire::actingAs($readonly)->test(Index::class)
            ->call('openCreate')->set('title', 'Nueva')->set('body', 'Texto')->call('save')
            ->call('openEdit', $response->id)->set('title', 'Cambiada')->call('save')
            ->call('delete', $response->id);

        $this->assertSame(1, CannedResponse::count());
        $this->assertSame('Original', $response->fresh()->title);
    }

    public function test_the_list_is_ordered_by_sort_order_then_title(): void
    {
        $this->response(['title' => 'Beta', 'sort_order' => 1]);
        $this->response(['title' => 'Alfa', 'sort_order' => 1]);
        $this->response(['title' => 'Zeta', 'sort_order' => 0]);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->assertViewHas('responses', fn ($r) => $r->pluck('title')->all() === ['Zeta', 'Alfa', 'Beta']);
    }

    public function test_support_can_insert_a_canned_response_into_the_comment_box(): void
    {
        $response = $this->response(['body' => 'Cuerpo de la plantilla']);

        Livewire::actingAs($this->admin)->test(SupportIndex::class)
            ->call('selectCannedResponse', $response->id)
            ->assertSet('newComment', 'Cuerpo de la plantilla')
            ->call('selectCannedResponse', 999999)
            ->assertSet('newComment', 'Cuerpo de la plantilla');
    }

    public function test_the_support_screen_lists_the_available_templates(): void
    {
        $this->response(['title' => 'Plantilla visible']);

        Livewire::actingAs($this->admin)->test(SupportIndex::class)
            ->assertViewHas('cannedResponses', fn ($list) => $list->pluck('title')->all() === ['Plantilla visible']);
    }

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => 'admin', 'email_verified_at' => now(), 'can_login' => true, 'is_readonly_admin' => false]);
    }

    private function response(array $attributes = []): CannedResponse
    {
        return CannedResponse::create(array_merge([
            'admin_id' => $this->admin->id, 'title' => 'Plantilla', 'body' => 'Texto base', 'sort_order' => 0,
        ], $attributes));
    }
}
