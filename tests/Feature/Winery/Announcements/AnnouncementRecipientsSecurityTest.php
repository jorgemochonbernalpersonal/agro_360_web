<?php

namespace Tests\Feature\Winery\Announcements;

use App\Livewire\Winery\Announcements\Index;
use App\Models\User;
use App\Models\WineryAnnouncement;
use App\Models\WineryViticulturist;
use App\Notifications\WineryAnnouncementNotification;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Feature\WineryTestCase;

/**
 * Fase S-B / G-2: `selectedViticulturists` es una propiedad pública de Livewire y
 * `publish()` adjuntaba y notificaba cualquier id recibido, sin comprobar que el
 * destinatario estuviera vinculado a la bodega que publica.
 */
class AnnouncementRecipientsSecurityTest extends WineryTestCase
{
    private User $winery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->winery = $this->makeWinery();
        $this->actingAs($this->winery);
        Notification::fake();
    }

    public function test_specific_announcement_reaches_linked_viticulturists(): void
    {
        $linked = $this->linkedViticulturist($this->winery);

        $this->publishTo([$linked->id])->assertHasNoErrors();

        $announcement = WineryAnnouncement::where('winery_id', $this->winery->id)->firstOrFail();
        $this->assertSame([$linked->id], $announcement->viticulturists()->pluck('users.id')->all());
        Notification::assertSentTo($linked, WineryAnnouncementNotification::class);
    }

    public function test_foreign_user_cannot_be_targeted(): void
    {
        $stranger = $this->viticulturist();

        $this->publishTo([$stranger->id])->assertHasErrors('selectedViticulturists.0');

        $this->assertSame(0, WineryAnnouncement::count());
        Notification::assertNothingSent();
    }

    public function test_viticulturist_linked_to_another_winery_cannot_be_targeted(): void
    {
        $other = $this->makeOtherWinery();
        $foreign = $this->linkedViticulturist($other);

        $this->publishTo([$foreign->id])->assertHasErrors('selectedViticulturists.0');

        $this->assertSame(0, WineryAnnouncement::count());
        Notification::assertNothingSent();
    }

    public function test_mixed_selection_is_rejected_without_publishing_or_notifying_anyone(): void
    {
        $own = $this->linkedViticulturist($this->winery);
        $stranger = $this->viticulturist();

        $this->publishTo([$own->id, $stranger->id])->assertHasErrors('selectedViticulturists.1');

        $this->assertSame(0, WineryAnnouncement::count());
        Notification::assertNothingSent();
    }

    public function test_non_numeric_recipient_is_rejected(): void
    {
        $this->publishTo(['abc'])->assertHasErrors('selectedViticulturists.0');

        $this->assertSame(0, WineryAnnouncement::count());
    }

    public function test_non_existent_user_id_is_rejected(): void
    {
        $this->publishTo([999999])->assertHasErrors('selectedViticulturists.0');

        $this->assertSame(0, WineryAnnouncement::count());
    }

    public function test_announcement_to_all_only_notifies_linked_viticulturists(): void
    {
        $linked = $this->linkedViticulturist($this->winery);
        $stranger = $this->viticulturist();

        Livewire::test(Index::class)
            ->call('openCreate')
            ->set('title', 'Aviso general')
            ->set('body', 'Cuerpo del aviso general.')
            ->set('type', 'info')
            ->set('target', 'all')
            ->call('publish')
            ->assertHasNoErrors();

        Notification::assertSentTo($linked, WineryAnnouncementNotification::class);
        Notification::assertNotSentTo($stranger, WineryAnnouncementNotification::class);
    }

    private function publishTo(array $ids)
    {
        return Livewire::test(Index::class)
            ->call('openCreate')
            ->set('title', 'Aviso dirigido')
            ->set('body', 'Cuerpo del aviso dirigido.')
            ->set('type', 'info')
            ->set('target', 'specific')
            ->set('selectedViticulturists', $ids)
            ->call('publish');
    }

    private function viticulturist(): User
    {
        return User::factory()->create([
            'role' => 'viticulturist',
            'email_verified_at' => now(),
            'can_login' => true,
        ]);
    }

    private function linkedViticulturist(User $winery): User
    {
        $viticulturist = $this->viticulturist();

        WineryViticulturist::create([
            'winery_id' => $winery->id,
            'viticulturist_id' => $viticulturist->id,
            'assigned_by' => $winery->id,
            'source' => WineryViticulturist::SOURCE_OWN,
        ]);

        return $viticulturist;
    }
}
