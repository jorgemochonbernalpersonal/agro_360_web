<?php

namespace Tests\Feature\Viticulturist\PhytosanitaryProducts;

use App\Livewire\Admin\Users\Approvals;
use App\Livewire\Admin\Users\Index as AdminIndex;
use App\Livewire\Admin\Users\Show as AdminShow;
use App\Livewire\Viticulturist\ContainerReturns\Create as ReturnCreate;
use App\Livewire\Viticulturist\DigitalNotebook\CreatePhytosanitaryTreatment;
use App\Models\AgriculturalActivity;
use App\Models\Campaign;
use App\Models\Pest;
use App\Models\PhytosanitaryContainerReturn;
use App\Models\PhytosanitaryProduct;
use App\Models\PhytosanitaryTreatment;
use App\Models\Plot;
use App\Models\ProductStock;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GlobalPromotionCharacterizationTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'Mezcla privada de A';

    private const NUMBER = 'ES-12345678';

    private const API = '/api/v1/viticulturist';

    public function test_schema_contract(): void
    {
        $rows = DB::select(<<<'SQL'
            SELECT k.TABLE_NAME t, k.COLUMN_NAME c, k.REFERENCED_TABLE_NAME r, rc.DELETE_RULE d
            FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
              ON rc.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND rc.CONSTRAINT_NAME = k.CONSTRAINT_NAME
            WHERE k.CONSTRAINT_SCHEMA = DATABASE()
              AND (k.REFERENCED_TABLE_NAME = 'phytosanitary_products'
                   OR (k.TABLE_NAME = 'phytosanitary_products' AND k.REFERENCED_TABLE_NAME IS NOT NULL))
            ORDER BY 1, 2
        SQL);

        $map = collect($rows)->mapWithKeys(fn ($r) => ["{$r->t}.{$r->c}" => "{$r->r} {$r->d}"])->all();
        $this->report('foreign keys', $map);

        $this->assertSame('users SET NULL', $map['phytosanitary_products.user_id']);
        $this->assertFalse(DB::getSchemaBuilder()->hasColumn('users', 'deleted_at'));
    }

    public static function applicationDeletionPaths(): array
    {
        return collect(['api_account', 'admin_index', 'admin_show', 'cmd_delete_unverified', 'cmd_cleanup_unverified', 'cmd_purge_ghosts'])
            ->mapWithKeys(fn ($p) => [$p => [$p]])->all();
    }

    #[DataProvider('applicationDeletionPaths')]
    public function test_application_deletion_paths_keep_the_private_product_owned(string $path): void
    {
        $a = $this->actor();
        $b = $this->actor();
        $private = $this->product($a->id);

        $this->deleteThrough($path, $a);

        $this->assertNotNull(User::find($a->id));
        $this->assertSame($a->id, $private->fresh()->user_id);
        $this->assertSame([false, false], [$this->listed($b, $private->fresh()), $this->passesRule($b, $private->fresh())]);
    }

    public function test_rejecting_an_active_account_is_not_a_deletion_path(): void
    {
        $a = $this->actor();
        $private = $this->product($a->id);

        $this->expectException(ModelNotFoundException::class);

        try {
            $this->deleteThrough('admin_reject', $a);
        } finally {
            $this->assertNotNull(User::find($a->id));
            $this->assertSame($a->id, $private->fresh()->user_id);
        }
    }

    public function test_a_raw_sql_delete_promotes_the_private_product(): void
    {
        $path = 'raw_sql';
        $a = $this->actor();
        $b = $this->actor();
        $private = $this->product($a->id);
        $global = $this->product(null, 'Catalogo global', 'ES-00000001');

        $this->assertSame([false, false], [$this->listed($b, $private), $this->passesRule($b, $private)]);
        $this->assertSame([true, true], [$this->listed($b, $global), $this->passesRule($b, $global)]);

        $this->deleteThrough($path, $a);

        $this->assertNull(User::find($a->id), 'owner row must be gone');
        $fresh = $private->fresh();
        $this->assertNotNull($fresh);
        $this->assertNull($fresh->user_id);
        $this->assertSame([self::NAME, self::NUMBER], [$fresh->name, $fresh->registration_number]);
        $this->assertSame([true, true, true], [$this->listed($b, $fresh), $this->passesRule($b, $fresh), $fresh->isAvailableTo($b->id)]);
        $this->assertFalse(PhytosanitaryProduct::forUser($b->id)->whereKey($fresh->id)->exists());
        $this->assertSame(
            $fresh->getAttributes()['user_id'],
            $global->fresh()->getAttributes()['user_id'],
        );
    }

    public function test_what_another_user_can_do_before_and_after(): void
    {
        $a = $this->actor();
        $b = $this->actor();
        $private = $this->product($a->id);
        $pest = Pest::create(['type' => 'pest', 'name' => 'Plaga prueba', 'active' => true]);
        $pest->products()->attach($private->id, ['effectiveness_rating' => 3]);

        $before = $this->probe($b, $private, $pest);
        $this->deleteThrough('raw_sql', $a);
        $after = $this->probe($b, $private, $pest);

        $this->report('BEFORE', $before);
        $this->report('AFTER', $after);

        $this->assertSame(422, $before['api_container_return']);
        $this->assertSame(201, $after['api_container_return']);
        $this->assertSame(self::NAME, $after['api_container_return_reveals']['name']);
        $this->assertSame(self::NUMBER, $after['web_return_autofill_number']);
        $this->assertTrue($after['api_notebook_detail_shows_name']);
        $this->assertTrue($after['api_notebook_by_type_shows_name']);
        $this->assertSame(422, $before['api_notebook_phyto']);
        $this->assertSame(201, $after['api_notebook_phyto']);
        $this->assertSame(422, $before['api_notebook_post_harvest']);
        $this->assertSame(201, $after['api_notebook_post_harvest']);
        $this->assertFalse($before['web_treatment_preview_shows_number']);
        $this->assertTrue($after['web_treatment_preview_shows_number']);
        $this->assertSame('', $before['web_return_autofill']);
        $this->assertSame(self::NAME, $after['web_return_autofill']);
        // Independent of the deletion: these consumers never filtered by owner.
        foreach (['api_pests_shows_name'] as $key) {
            $this->assertSame($before[$key], $after[$key], $key);
        }
        // Consumers restricted to forUser() do not pick the orphan up.
        $this->assertFalse($after['api_product_list_shows_it']);
        $this->assertFalse($after['web_return_selector_shows_it']);
    }

    public function test_existing_references_and_cascades(): void
    {
        $a = $this->actor();
        $b = $this->actor();
        $private = $this->product($a->id);

        foreach ([$a, $b] as $user) {
            $this->containerReturn($user, $private);
            $this->treatment($user, $private);
            ProductStock::create(['user_id' => $user->id, 'product_id' => $private->id, 'quantity' => 5, 'unit' => 'L', 'active' => true]);
        }

        $count = fn (User $u) => [
            'returns' => DB::table('phytosanitary_container_returns')->where('viticulturist_id', $u->id)->where('phytosanitary_product_id', $private->id)->count(),
            'treatments' => PhytosanitaryTreatment::whereIn('activity_id', DB::table('agricultural_activities')->where('viticulturist_id', $u->id)->pluck('id'))->where('product_id', $private->id)->count(),
            'stocks' => ProductStock::where('user_id', $u->id)->where('product_id', $private->id)->count(),
        ];
        $shown = fn () => $this->actingAs($b, 'sanctum')->getJson(self::API.'/container-returns')->assertOk()->json('data.0.phytosanitary_product');
        $notebook = fn () => str_contains($this->actingAs($b, 'sanctum')->getJson(self::API.'/notebook/treatments')->assertOk()->getContent(), self::NAME);

        $before = ['a' => $count($a), 'b' => $count($b), 'b_return_resource' => $shown(), 'b_notebook_shows_name' => $notebook()];
        $this->deleteThrough('raw_sql', $a);
        $after = ['a' => $count($a), 'b' => $count($b), 'b_return_resource' => $shown(), 'b_notebook_shows_name' => $notebook()];

        $this->report('references BEFORE', $before);
        $this->report('references AFTER', $after);

        $this->assertSame(['returns' => 0, 'treatments' => 0, 'stocks' => 0], $after['a']);
        $this->assertSame($before['b'], $after['b']);
        $this->assertNull($before['b_return_resource']);
        $this->assertSame(self::NAME, $after['b_return_resource']['name']);
    }

    /** Read-only diagnostic queries, validated here against fixtures. Never run against production. */
    public function test_read_only_diagnostic_queries(): void
    {
        $a = $this->actor();
        $b = $this->actor();
        $original = $this->product(null, 'Catalogo global', 'ES-00000001');
        $orphan = $this->product($a->id);
        $owned = $this->product($b->id, 'Privado de B', 'ES-00000002');
        $this->containerReturn($b, $original);
        $this->treatment($b, $orphan);
        $this->treatment($a, $owned);
        $this->deleteThrough('raw_sql', $a);
        $this->treatment($this->actor(), $original);
        $this->treatment($this->actor(), $owned);
        DB::table('phytosanitary_products')->where('id', $original->id)->update(['created_at' => '2026-01-15 10:00:00']);

        $refs = <<<'SQL'
            SELECT t.product_id, a.viticulturist_id AS actor_id, 'treatment' AS source
              FROM phytosanitary_treatments t JOIN agricultural_activities a ON a.id = t.activity_id
            UNION ALL
            SELECT h.product_id, a.viticulturist_id, 'post_harvest'
              FROM post_harvest_treatments h JOIN agricultural_activities a ON a.id = h.activity_id
             WHERE h.product_id IS NOT NULL
            UNION ALL
            SELECT product_id, user_id, 'stock' FROM product_stocks
            UNION ALL
            SELECT phytosanitary_product_id, viticulturist_id, 'container_return'
              FROM phytosanitary_container_returns WHERE phytosanitary_product_id IS NOT NULL
            UNION ALL
            SELECT product_id, NULL, 'pest_link' FROM pest_product_effectiveness
            SQL;

        $counts = DB::select(<<<'SQL'
            SELECT COUNT(*) AS total,
                   SUM(user_id IS NULL) AS sin_propietario,
                   SUM(user_id IS NULL AND created_at < '2026-02-28') AS sin_propietario_previos_a_columna,
                   SUM(user_id IS NULL AND created_at IS NULL) AS sin_propietario_sin_fecha
              FROM phytosanitary_products
            SQL);
        $profile = DB::select(<<<SQL
            SELECT p.id, p.created_at, p.active,
                   COUNT(r.product_id) AS referencias,
                   COUNT(DISTINCT r.actor_id) AS usuarios,
                   GROUP_CONCAT(DISTINCT r.source ORDER BY r.source) AS origenes
              FROM phytosanitary_products p
              LEFT JOIN ({$refs}) r ON r.product_id = p.id
             WHERE p.user_id IS NULL
             GROUP BY p.id, p.created_at, p.active
             ORDER BY p.id
            SQL);
        $crossOwner = DB::select(<<<SQL
            SELECT r.source, COUNT(*) AS referencias, COUNT(DISTINCT r.product_id) AS productos
              FROM ({$refs}) r JOIN phytosanitary_products p ON p.id = r.product_id
             WHERE p.user_id IS NOT NULL AND r.actor_id IS NOT NULL AND p.user_id <> r.actor_id
             GROUP BY r.source
            SQL);

        $this->report('Q1 counts', $counts);
        $this->report('Q2 profile of ownerless', $profile);
        $this->report('Q3 references to someone else private product', $crossOwner);

        $this->assertSame([3, 2], [(int) $counts[0]->total, (int) $counts[0]->sin_propietario]);
        $this->assertSame([$original->id, $orphan->id], array_column($profile, 'id'));
        // Nothing in the row or its references says which one was born global.
        $this->assertSame([2, 1], array_map(fn ($r) => (int) $r->usuarios, $profile));
        $this->assertSame(1, (int) $counts[0]->sin_propietario_previos_a_columna);
        $this->assertSame(['treatment', 1], [$crossOwner[0]->source, (int) $crossOwner[0]->referencias]);
    }

    private function probe(User $b, PhytosanitaryProduct $product, Pest $pest): array
    {
        $api = $this->actingAs($b, 'sanctum');
        $plot = Plot::factory()->forViticulturist($b)->create();

        $return = $api->postJson(self::API.'/container-returns', [
            'phytosanitary_product_id' => $product->id, 'date' => '2026-05-01', 'product_name' => 'Texto de B',
            'container_type' => 'plastic', 'containers_quantity' => 1, 'collection_point' => 'P',
        ]);
        $notebook = fn (string $type) => $api->postJson(self::API.'/notebook', [
            'activity_type' => $type, 'plot_id' => $plot->id, 'activity_date' => '2026-05-01',
            'product_id' => $product->id, 'application_type' => 'copper_treatment',
        ]);
        $phyto = $notebook('phytosanitary');
        $postHarvest = $notebook('post_harvest');
        $list = $api->getJson(self::API.'/phytosanitary-products')->assertOk()->getContent();
        $pests = $api->getJson(self::API."/pests/{$pest->id}")->getContent();

        $this->actingAs($b);
        $form = Livewire::test(ReturnCreate::class)->set('phytosanitary_product_id', (string) $product->id);
        $treatment = Livewire::test(CreatePhytosanitaryTreatment::class)->set('product_id', (string) $product->id);

        return [
            'api_container_return' => $return->status(),
            'api_container_return_reveals' => $return->json('data.phytosanitary_product'),
            'api_notebook_phyto' => $phyto->status(),
            'api_notebook_phyto_reveals_name' => str_contains($phyto->getContent(), self::NAME),
            'api_notebook_post_harvest' => $postHarvest->status(),
            'api_notebook_post_harvest_reveals_name' => str_contains($postHarvest->getContent(), self::NAME),
            'api_product_list_shows_it' => str_contains($list, self::NAME),
            'api_pests_shows_name' => str_contains($pests, self::NAME),
            'web_return_autofill' => $form->get('product_name'),
            'web_return_autofill_number' => $form->get('registration_number'),
            'api_notebook_detail_shows_name' => $phyto->status() === 201
                && str_contains($api->getJson(self::API.'/notebook/'.$phyto->json('data.id'))->getContent(), self::NAME),
            'api_notebook_by_type_shows_name' => str_contains($api->getJson(self::API.'/notebook/treatments')->getContent(), self::NAME),
            'web_return_selector_shows_it' => $form->viewData('products')->contains('id', $product->id),
            'web_treatment_preview_shows_number' => str_contains($treatment->html(), self::NUMBER),
        ];
    }

    private function deleteThrough(string $path, User $a): void
    {
        $admin = fn () => $this->actingAs($this->actor(['role' => 'admin']));
        $age = fn (array $extra) => $a->forceFill(['created_at' => now()->subDays(200), ...$extra])->saveQuietly();

        match ($path) {
            'api_account' => $this->actingAs($a, 'sanctum')
                ->deleteJson('/api/v1/account', ['password' => 'password'])->assertStatus(409),
            'admin_index' => [$admin(), Livewire::test(AdminIndex::class)->call('confirmDeleteUser', $a->id)->call('deleteUser')],
            'admin_show' => [$admin(), Livewire::test(AdminShow::class, ['user' => $a])->call('deleteUser')],
            'admin_reject' => [$admin(), Livewire::test(Approvals::class)->call('reject', $a->id)],
            'cmd_delete_unverified' => [
                $age(['email_verified_at' => null]),
                $this->artisan('users:delete-unverified')->expectsConfirmation('Do you want to proceed with deletion?', 'yes')->assertSuccessful()->run(),
            ],
            'cmd_cleanup_unverified' => [
                $age(['email_verified_at' => null, 'can_login' => true]),
                $this->artisan('users:cleanup-unverified')->assertSuccessful()->run(),
            ],
            'cmd_purge_ghosts' => [
                $age(['can_login' => false, 'invitation_token' => null, 'invitation_sent_at' => null]),
                Campaign::where('viticulturist_id', $a->id)->delete(),
                $this->artisan('viticulturists:purge-abandoned-ghosts')->assertSuccessful()->run(),
            ],
            'raw_sql' => DB::delete('DELETE FROM users WHERE id = ?', [$a->id]),
        };

        $this->app['auth']->forgetGuards();
    }

    private function listed(User $user, PhytosanitaryProduct $product): bool
    {
        return PhytosanitaryProduct::availableTo($user->id)->whereKey($product->id)->exists();
    }

    private function passesRule(User $user, PhytosanitaryProduct $product): bool
    {
        return Validator::make(['id' => $product->id], ['id' => PhytosanitaryProduct::availableExistsRule($user->id)])->passes();
    }

    private function actor(array $extra = []): User
    {
        return User::factory()->create([
            'role' => 'viticulturist', 'email_verified_at' => now(), 'can_login' => true,
            'is_beta_user' => true, 'beta_ends_at' => now()->addYear(), 'beta_access_granted' => true,
            ...$extra,
        ]);
    }

    private function product(?int $owner, string $name = self::NAME, string $number = self::NUMBER): PhytosanitaryProduct
    {
        return PhytosanitaryProduct::create([
            'user_id' => $owner, 'name' => $name, 'registration_number' => $number,
            'withdrawal_period_days' => 7, 'active' => true,
        ]);
    }

    private function containerReturn(User $user, PhytosanitaryProduct $product): void
    {
        PhytosanitaryContainerReturn::create([
            'viticulturist_id' => $user->id, 'campaign_id' => Campaign::getOrCreateActiveForYear($user->id)->id,
            'phytosanitary_product_id' => $product->id, 'date' => '2026-05-01', 'product_name' => 'Texto libre',
            'container_type' => 'plastic', 'containers_quantity' => 1, 'collection_system' => 'sigfito',
            'collection_point' => 'P', 'active' => true,
        ]);
    }

    private function treatment(User $user, PhytosanitaryProduct $product): void
    {
        $activity = AgriculturalActivity::create([
            'activity_type' => 'phytosanitary', 'activity_date' => '2026-05-01', 'viticulturist_id' => $user->id,
            'plot_id' => Plot::factory()->forViticulturist($user)->create()->id,
            'campaign_id' => Campaign::getOrCreateActiveForYear($user->id)->id,
        ]);

        PhytosanitaryTreatment::create(['activity_id' => $activity->id, 'product_id' => $product->id]);
    }

    private function report(string $label, array $data): void
    {
        fwrite(STDERR, "\n[{$label}] ".json_encode($data, JSON_UNESCAPED_UNICODE));
    }
}
