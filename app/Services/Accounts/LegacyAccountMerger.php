<?php

namespace App\Services\Accounts;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class LegacyAccountMerger
{
    public function merge(User $keep, User $delete): void
    {
        DB::table('plots')->where('viticulturist_id', $delete->id)->update(['viticulturist_id' => $keep->id]);
        DB::table('agricultural_activities')->where('viticulturist_id', $delete->id)->update(['viticulturist_id' => $keep->id]);
        DB::table('support_tickets')->where('user_id', $delete->id)->update(['user_id' => $keep->id]);
        DB::table('invoices')->where('user_id', $delete->id)->update(['user_id' => $keep->id]);
        DB::table('subscriptions')->where('user_id', $delete->id)->update(['user_id' => $keep->id]);
        DB::table('clients')->where('user_id', $delete->id)->update(['user_id' => $keep->id]);

        $delete->delete();
    }
}
