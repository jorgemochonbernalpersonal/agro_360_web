<?php

namespace App\Services\Accounts;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

class AccountRetentionPolicy
{
    public const ECONOMIC = 'economic';

    public const ACTIVITY = 'activity';

    public const RELATIONS = 'relations';

    private const ORGANIZATION_LINKS = [
        ['winery_viticulturist', 'winery_id', 'viticulturist_id'],
        ['supervisor_winery', 'supervisor_id', 'winery_id'],
        ['supervisor_winery', 'winery_id', 'supervisor_id'],
        ['supervisor_viticulturist', 'supervisor_id', 'viticulturist_id'],
        ['winery_viticulturist', 'parent_viticulturist_id', 'viticulturist_id'],
    ];

    private const ECONOMIC_TABLES = [
        'document_series',
        'external_grape_purchases',
        'invoice_groups',
        'invoices',
        'invoicing_settings',
        'payments',
        'subscriptions',
        'verifactu_records',
    ];

    private const DISPOSABLE_REFERENCES = [
        'admin_notes.admin_id',
        'admin_notes.user_id',
        'device_tokens.user_id',
        'digital_signatures.user_id',
        'link_requests.requester_id',
        'link_requests.target_id',
        'notebook_access_requests.supervisor_id',
        'notebook_access_requests.viticulturist_id',
        'notebook_access_requests.winery_id',
        'onboarding_progress.user_id',
        'plot_alert_preferences.user_id',
        'sessions.user_id',
        'supervisor_requests.supervisor_id',
        'supervisor_requests.winery_id',
        'supervisor_viticulturist.supervisor_id',
        'supervisor_viticulturist.viticulturist_id',
        'supervisor_winery.supervisor_id',
        'supervisor_winery.winery_id',
        'user_abilities.user_id',
        'user_catalog_hidden.user_id',
        'user_profiles.user_id',
        'user_taxes.user_id',
        'viticulturist_settings.viticulturist_id',
        'winery_announcement_viticulturist.viticulturist_id',
        'winery_join_requests.viticulturist_id',
        'winery_join_requests.winery_id',
        'winery_viticulturist.viticulturist_id',
        'winery_viticulturist.winery_id',
    ];

    private const ACCOUNT_NUMBERING_COUNTERS = [
        'grape_purchase_seq',
        'harvest_sale_seq',
        'wine_sale_seq',
    ];

    private const KEPT_REFERENCES_NULLED_ON_DELETE = [
        'campaigns.final_validation_user_id',
        'campaigns.mid_validation_user_id',
        'harvest_stocks.user_id',
        'harvests.winery_id',
        'invoices.viticulturist_id',
        'irrigation_types.user_id',
        'phytosanitary_products.user_id',
        'plots.owner_id',
        'plots.viticulturist_id',
        'property_types.user_id',
        'sites.user_id',
        'soil_types.user_id',
        'topographies.user_id',
        'training_systems.user_id',
        'valleys.user_id',
        'wine_analyses.user_id',
    ];

    private ?array $references = null;

    private ?array $campaignTables = null;

    public function retentionCategory(User $user): ?string
    {
        if ($this->issuedOwnNumbers($user->id)) {
            return self::ECONOMIC;
        }

        $category = null;

        foreach ($this->references() as [$table, $column]) {
            if (! $this->holdsDataToKeep($table, $column, $user->id)) {
                continue;
            }

            if (in_array($table, self::ECONOMIC_TABLES, true)) {
                return self::ECONOMIC;
            }

            $category = self::ACTIVITY;
        }

        return $category ?? ($this->holdsOrganizationLinks($user->id) ? self::RELATIONS : null);
    }

    private function holdsOrganizationLinks(int $userId): bool
    {
        foreach (self::ORGANIZATION_LINKS as [$table, $own, $other]) {
            if (DB::table($table)->where($own, $userId)->where($other, '!=', $userId)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function issuedOwnNumbers(int $userId): bool
    {
        return DB::table('users')
            ->where('id', $userId)
            ->where(function ($counters) {
                foreach (self::ACCOUNT_NUMBERING_COUNTERS as $counter) {
                    $counters->orWhere($counter, '>', 0);
                }
            })
            ->exists();
    }

    private function holdsDataToKeep(string $table, string $column, int $userId): bool
    {
        $query = DB::table($table)->where($column, $userId);

        if ($table === 'campaigns' && $column === 'viticulturist_id') {
            return $query->get()->contains(fn (object $campaign) => $this->campaignWasUsed($campaign));
        }

        if ($table === 'invoicing_settings') {
            $query->where(fn ($counters) => $counters
                ->where('invoice_counter', '>', 1)
                ->orWhere('delivery_note_counter', '>', 1));
        }

        return $query->exists();
    }

    private function campaignWasUsed(object $campaign): bool
    {
        if ($campaign->locked_at !== null || $campaign->mid_validation_signed || $campaign->final_validation_signed) {
            return true;
        }

        foreach ($this->campaignTables() as $table) {
            if (DB::table($table)->where('campaign_id', $campaign->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function references(): array
    {
        return $this->references ??= $this->loadReferences();
    }

    private function loadReferences(): array
    {
        $rows = DB::select(
            'SELECT k.table_name AS table_name, k.column_name AS column_name, r.delete_rule AS delete_rule
             FROM information_schema.key_column_usage k
             JOIN information_schema.referential_constraints r
               ON r.constraint_schema = k.constraint_schema
              AND r.constraint_name = k.constraint_name
              AND r.table_name = k.table_name
             WHERE k.table_schema = DATABASE() AND k.referenced_table_name = ?',
            ['users']
        );

        if ($rows === []) {
            throw new LogicException('No se pudieron leer las referencias a las cuentas de usuario.');
        }

        $references = [];

        foreach ($rows as $row) {
            $name = "{$row->table_name}.{$row->column_name}";
            $kept = $row->delete_rule === 'SET NULL'
                ? in_array($name, self::KEPT_REFERENCES_NULLED_ON_DELETE, true)
                : ! in_array($name, self::DISPOSABLE_REFERENCES, true);

            if ($kept) {
                $references[] = [$row->table_name, $row->column_name];
            }
        }

        return $references;
    }

    private function campaignTables(): array
    {
        return $this->campaignTables ??= array_column(DB::select(
            'SELECT table_name AS table_name FROM information_schema.columns
             WHERE table_schema = DATABASE() AND column_name = ?',
            ['campaign_id']
        ), 'table_name');
    }
}
