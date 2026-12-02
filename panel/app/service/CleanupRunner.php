<?php
declare(strict_types=1);

namespace app\service;

use NightPanel\Db;

/**
 * Retention housekeeping for the mirror. Shared by `php think cleanup` and the
 * cron-compatible `bin/cleanup.php` shim.
 */
final class CleanupRunner
{
    /**
     * @param array<string,mixed> $options days|treatments-days|logs-days|alerts-days|vacuum
     */
    public function run(array $options, ?callable $log = null): int
    {
        $log = $log ?? static function (string $line): void {
            fwrite(STDOUT, $line . "\n");
        };

        // Reports cover up to 90 days; keeping 120 leaves room for the sync
        // overlap window without pruning data a 90-day report still needs.
        $entryDays = isset($options['days']) ? max(1, (int)$options['days']) : 120;
        $treatmentDays = isset($options['treatments-days']) ? max(1, (int)$options['treatments-days']) : 365;
        $logDays = isset($options['logs-days']) ? max(1, (int)$options['logs-days']) : 7;
        $alertDays = isset($options['alerts-days']) ? max(1, (int)$options['alerts-days']) : 30;

        $pdo = Db::pdo();
        $now = time();

        $pdo->prepare('DELETE FROM panel_entries WHERE ts < ?')
            ->execute([($now - $entryDays * 86400) * 1000]);

        $pdo->prepare('DELETE FROM panel_treatments WHERE created_at < ?')
            ->execute([gmdate('c', $now - $treatmentDays * 86400)]);

        $pdo->prepare('DELETE FROM panel_sync_log WHERE started_at < ?')
            ->execute([gmdate('c', $now - $logDays * 86400)]);

        $pdo->prepare('DELETE FROM panel_alert_events WHERE ts < ?')
            ->execute([($now - $alertDays * 86400) * 1000]);

        // The per-day report cache is obsolete now that reports read the mirror.
        $pdo->exec('DROP TABLE IF EXISTS panel_day_cache');

        // Keep each backend's snapshot bounded even if a sync failed halfway
        // through pruning. Profiles are keyed by backend (several backends
        // share one table), so the limit has to apply per backend — a global
        // LIMIT would evict every record of a backend that has simply existed
        // longer, leaving its users without a target band until the next sync.
        $backendIds = $pdo->query('SELECT DISTINCT backend_id FROM panel_profiles')->fetchAll();
        $prune = $pdo->prepare(
            'DELETE FROM panel_profiles
              WHERE backend_id = ? AND ns_id NOT IN (
                SELECT ns_id FROM panel_profiles
                 WHERE backend_id = ? ORDER BY start_date DESC, fetched_at DESC LIMIT 30
              )'
        );
        foreach ($backendIds as $row) {
            $prune->execute([(int)$row['backend_id'], (int)$row['backend_id']]);
        }

        $pdo->exec('PRAGMA optimize');

        $vacuum = !empty($options['vacuum']);
        if ($vacuum) {
            $pdo->exec('VACUUM');
        }

        $log(sprintf(
            'cleanup: entries>%dd, treatments>%dd, logs>%dd, alerts>%dd%s',
            $entryDays,
            $treatmentDays,
            $logDays,
            $alertDays,
            $vacuum ? ', vacuumed' : ''
        ));

        return 0;
    }
}
