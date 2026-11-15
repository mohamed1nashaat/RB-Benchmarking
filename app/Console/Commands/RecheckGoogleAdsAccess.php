<?php

namespace App\Console\Commands;

use App\Models\AdAccount;
use App\Models\Scopes\TenantScope;
use App\Services\GoogleAdsAccessChecker;
use Illuminate\Console\Command;

/**
 * Re-checks Google Ads accounts flagged "access denied" (and erroring ones) and
 * sets their real state: active again, closed in Google (canceled), suspended
 * (inactive), or still denied. Runs daily so nobody has to click "Reset to Active".
 */
class RecheckGoogleAdsAccess extends Command
{
    protected $signature = 'google-ads:recheck-access {--force : Check even if checked in the last 24 hours} {--dry-run : Show results without saving}';

    protected $description = 'Re-check access-denied Google Ads accounts and set their real status';

    public function handle(GoogleAdsAccessChecker $checker): int
    {
        $accounts = AdAccount::withoutGlobalScope(TenantScope::class)
            ->whereIn('status', ['permission_denied', 'error'])
            ->whereHas('integration', fn ($q) => $q->where('platform', 'google'))
            ->with('integration')->get()
            ->filter(fn ($a) => $this->option('force') || GoogleAdsAccessChecker::dueForCheck($a));

        $summary = [];
        foreach ($accounts as $account) {
            $result = $this->option('dry-run') ? $checker->check($account) + ['previous' => $account->status] : $checker->recheck($account);
            $summary[$result['status']][] = $account->id;
            $this->line("  #{$account->id} {$account->account_name}: {$result['previous']} → {$result['status']} ({$result['reason']})");
        }
        $this->info('Checked '.$accounts->count().' accounts: '.collect($summary)->map(fn ($ids, $s) => "{$s} ".count($ids))->implode(', ').($this->option('dry-run') ? ' (dry run)' : ''));

        return self::SUCCESS;
    }
}
