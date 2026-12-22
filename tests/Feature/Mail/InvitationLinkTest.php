<?php

namespace Tests\Feature\Mail;

use App\Livewire\Auth\ClaimAccount;
use App\Models\User;
use App\Models\WineryViticulturist;
use App\Notifications\ViticulturistInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class InvitationLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_invitation_button_goes_straight_to_the_claim_page(): void
    {
        $winery = User::factory()->create(['role' => 'winery']);

        $mail = (new ViticulturistInvitationNotification($winery, 'secret-token'))->toMail(User::factory()->create());

        $this->assertSame(route('auth.claim-account', ['token' => 'secret-token']), $mail->actionUrl);
        $this->assertNull(parse_url($mail->actionUrl, PHP_URL_QUERY));
    }

    public function test_the_claim_page_still_opens_the_mobile_app(): void
    {
        $winery = User::factory()->create(['role' => 'winery']);
        $account = User::factory()->create(['can_login' => false]);
        $account->forceFill([
            'invitation_token' => hash('sha256', 'secret-token'),
            'invitation_expires_at' => now()->addDays(7),
        ])->save();
        WineryViticulturist::create([
            'winery_id' => $winery->id,
            'viticulturist_id' => $account->id,
            'assigned_by' => $winery->id,
            'source' => WineryViticulturist::SOURCE_OWN,
        ]);

        Livewire::test(ClaimAccount::class, ['token' => 'secret-token'])
            ->assertSet('tokenValid', true)
            ->assertSeeHtml('href="agro365://claim/secret-token"');
    }
}
