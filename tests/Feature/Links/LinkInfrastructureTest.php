<?php

namespace Tests\Feature\Links;

use App\Enums\LinkType;
use App\Models\SupervisorViticulturist;
use App\Models\SupervisorWinery;
use App\Models\WineryViticulturist;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Finder\Finder;

class LinkInfrastructureTest extends LinkTestCase
{
    public function test_every_link_type_has_a_switch_and_all_are_off_by_default(): void
    {
        $configured = config('links.enabled');

        $this->assertEqualsCanonicalizing(array_map(fn (LinkType $t) => $t->value, LinkType::cases()), array_keys($configured));
        foreach (LinkType::cases() as $type) {
            $this->assertFalse($type->enabled(), "{$type->value} debe nacer apagado");
        }
    }

    public function test_only_explicitly_true_env_values_turn_a_switch_on(): void
    {
        $variable = 'LINKS_WINERY_VITICULTURIST_OWN_ENABLED';
        $cases = ['no' => false, 'off' => false, '0' => false, '' => false, 'false' => false, 'x' => false, '1' => true, 'true' => true, 'on' => true];

        try {
            foreach ($cases as $value => $expected) {
                putenv("{$variable}={$value}");
                $loaded = require config_path('links.php');
                $this->assertSame($expected, $loaded['enabled']['winery_viticulturist_own'], "valor '{$value}'");
            }
        } finally {
            putenv($variable);
        }
    }

    public function test_link_request_id_is_a_nullable_column_on_the_three_link_tables(): void
    {
        foreach (['supervisor_winery', 'supervisor_viticulturist', 'winery_viticulturist'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'link_request_id'), $table);
        }
    }

    public function test_legacy_links_keep_working_and_have_no_request(): void
    {
        [$supervisor, $winery] = $this->makeSupervisorWithWinery();
        $viticulturist = $this->makeOwnViticulturist($winery);
        $plot = $this->makePlot($viticulturist);
        $this->makeViticulturistForSupervisor($supervisor);

        $this->assertNull(SupervisorWinery::sole()->link_request_id);
        $this->assertNull(SupervisorViticulturist::sole()->link_request_id);
        $this->assertNull(WineryViticulturist::sole()->link_request_id);
        $this->assertTrue($winery->can('view', $plot));
        $this->assertTrue($supervisor->can('view', $plot));
    }

    public function test_only_the_migrated_write_points_use_the_service(): void
    {
        $users = [];
        foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
            if (str_contains($file->getContents(), 'LinkRequestService')) {
                $users[] = $file->getRelativePathname();
            }
        }

        $this->assertEqualsCanonicalizing([
            'Services/LinkRecordStore.php',
            'Services/LinkRequestService.php',
            'Livewire/Winery/Viticulturists/Invite.php',
            'Http/Controllers/Api/Winery/ViticulturistController.php',
        ], array_map(fn ($p) => str_replace('\\', '/', $p), $users));
    }
}
