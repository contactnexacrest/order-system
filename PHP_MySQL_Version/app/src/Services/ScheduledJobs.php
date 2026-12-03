<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;

/**
 * Owner request 2 Dec 2026 ("Scheduled jobs check — yes"): one list of the jobs the server must run, and a record of
 * each run, so Settings › Scheduled jobs (and the morning e-mail, and the Setup checklist) show at once a job that was
 * never added in cPanel, has stopped, or failed — the same idea as the migration check, for cron jobs.
 * Every job calls ScheduledJobs::track('<key>') first thing; the run is recorded in `job_runs` (one row per job).
 * Backups have their own page (Admin › Backups, D-260) and are listed here with a link.
 * Node twin: src/services/scheduledJobs.js (same list, same states, same texts).
 */
final class ScheduledJobs
{
    /**
     * key => label, PHP script, Node job, when (IST), late after (hours), deployment-guide cron row.
     * A new job is added HERE (and to the deployment guide's cron table) — the page then shows it as "Never run".
     */
    public const JOBS = [
        'dispatch_deferred_emails' => ['E-mails waiting to be sent', 'dispatch_deferred_emails.php', 'dispatchDeferredEmails.js', 'every hour (Node: every 10 minutes)', 3, 1],
        'auto_confirm_oc_acknowledgments' => ['Order Confirmation auto-confirm', 'auto_confirm_oc_acknowledgments.php', 'autoConfirmOcAcknowledgments.js', '09:00 daily (Node: every 15 minutes)', 26, 2],
        'zoho_sync' => ['Zoho Books sync', 'zoho_sync.php', 'zohoSync.js', '23:00 daily (Node: every hour)', 26, 3],
        'check_alerts' => ['Alerts (licences, agreements, TDS, disputes)', 'check_alerts.php', 'checkAlerts.js', '06:00 daily', 26, 4],
        'fetch_fx_rate' => ['Exchange rate for prices (D-301)', 'fetch_fx_rate.php', 'fetchFxRate.js', '07:05 daily', 26, 5],
        'daily_digest' => ['Morning e-mail and associate reminders / payouts', 'daily_digest.php', 'dailyDigest.js', '08:15 daily', 26, 6],
        'document_copy_cleanup' => ['Document copies clean-up', 'document_copy_cleanup.php', 'documentCopyCleanup.js', '02:15 daily', 26, 7],
        'prospect_expiry' => ['Quick-quote prospects (D-394)', 'prospect_expiry.php', 'prospectExpiry.js', '06:40 daily', 26, 11],
        'associate_top_rate' => ['Associate top rate, new clients and agreement renewals (D-442, D-454)', 'associate_top_rate.php', 'associateTopRate.js', '06:50 daily', 26, 12],
    ];

    /** A run that started this long ago and never finished counts as failed. */
    public const STUCK_HOURS = 2;

    /** @var array<string,bool> */
    private static array $finished = [];

    /** @var int|null tests only: "now" as a Unix time */
    private static ?int $now = null;

    public static function setNow(?int $now): void
    {
        self::$now = $now;
    }

    /**
     * First line of every job: records the start, and at the end of the script the result — OK with the job's last
     * printed line, or FAILED with the fatal error. Never stops the job itself if the record cannot be written.
     */
    public static function track(string $key): void
    {
        self::start($key);
        $out = '';
        ob_start(static function (string $buf) use (&$out): string {
            $out = substr($out . $buf, -4000);
            return $buf;
        }, 1);
        register_shutdown_function(static function () use ($key, &$out): void {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            if (isset(self::$finished[$key])) {
                return;
            }
            $e = error_get_last();
            $fatal = $e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true);
            $lines = array_values(array_filter(array_map('trim', explode("\n", $out)), static fn (string $l): bool => $l !== ''));
            self::finish($key, !$fatal, $fatal ? (string) $e['message'] : ($lines !== [] ? (string) end($lines) : 'Finished.'));
        });
    }

    public static function start(string $key): void
    {
        try {
            Database::connection()->prepare(
                "INSERT INTO job_runs (job, last_started_at, last_result) VALUES (:j, NOW(), 'running')
                 ON DUPLICATE KEY UPDATE last_started_at = NOW(), last_result = 'running'"
            )->execute(['j' => $key]);
        } catch (\Throwable $e) {
            // The table may not exist yet (before migration 2026-12-02h): the job still runs.
        }
    }

    /** Records the end of a run (a job that sets its own exit code calls this before exit). */
    public static function finish(string $key, bool $ok, string $message): void
    {
        self::$finished[$key] = true;
        try {
            Database::connection()->prepare(
                'INSERT INTO job_runs (job, last_started_at, last_finished_at, last_result, last_message, last_ok_at)
                 VALUES (:j, NOW(), NOW(), :r, :m, ' . ($ok ? 'NOW()' : 'NULL') . ')
                 ON DUPLICATE KEY UPDATE last_finished_at = NOW(), last_result = VALUES(last_result), last_message = VALUES(last_message)'
                 . ($ok ? ', last_ok_at = NOW()' : '')
            )->execute(['j' => $key, 'r' => $ok ? 'ok' : 'failed', 'm' => mb_substr($message, 0, 500)]);
        } catch (\Throwable $e) {
            // see start()
        }
    }

    /**
     * One row per expected job: state ok | late | failed | never | running, with a plain message.
     * @return list<array<string,mixed>>
     */
    public static function status(): array
    {
        $rows = [];
        try {
            foreach (Database::connection()->query('SELECT * FROM job_runs')->fetchAll() as $r) {
                $rows[(string) $r['job']] = $r;
            }
        } catch (\Throwable $e) {
            $rows = null;
        }
        $now = self::$now ?? time();
        $out = [];
        foreach (self::JOBS as $key => [$label, $php, $node, $when, $lateHours, $row]) {
            $r = $rows[$key] ?? null;
            $item = ['key' => $key, 'label' => $label, 'php' => $php, 'node' => $node, 'when' => $when, 'guide_row' => $row,
                'state' => 'never', 'message' => 'Never run — add it in cPanel › Cron Jobs (deployment guide, section 10, row ' . $row . ').',
                'last_ok_at' => $r['last_ok_at'] ?? null, 'last_finished_at' => $r['last_finished_at'] ?? null];
            if ($rows === null) {
                $item['message'] = 'Run migration 2026-12-02h first — the app cannot record job runs yet.';
            } elseif ($r !== null) {
                $started = strtotime((string) ($r['last_started_at'] ?? '')) ?: 0;
                $okAt = strtotime((string) ($r['last_ok_at'] ?? '')) ?: 0;
                if ($r['last_result'] === 'running' && $started > 0 && $now - $started > self::STUCK_HOURS * 3600) {
                    $item['state'] = 'failed';
                    $item['message'] = 'Started ' . self::ago($now - $started) . ' and never finished — check its log.';
                } elseif ($r['last_result'] === 'running') {
                    $item['state'] = 'running';
                    $item['message'] = 'Running now (started ' . self::ago($now - $started) . ').';
                } elseif ($r['last_result'] === 'failed') {
                    $item['state'] = 'failed';
                    $item['message'] = 'Last run FAILED: ' . (string) $r['last_message'];
                } elseif ($okAt === 0 || $now - $okAt > $lateHours * 3600) {
                    $item['state'] = 'late';
                    $item['message'] = 'Last good run ' . ($okAt === 0 ? 'unknown' : self::ago($now - $okAt)) . ' — it should run ' . $when . '. Check the cron line.';
                } else {
                    $item['state'] = 'ok';
                    $item['message'] = (string) ($r['last_message'] ?? '');
                }
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * Warnings for the morning e-mail and the Setup checklist. Empty when every job is OK or running. "Never run" warns
     * only on a production server (a dev or test copy has no cron on purpose).
     * @return list<string>
     */
    public static function problems(): array
    {
        $production = strtolower((string) \App\Config\Env::get('APP_ENV', 'production')) === 'production';
        $out = [];
        foreach (self::status() as $s) {
            if (in_array($s['state'], ['late', 'failed'], true) || ($s['state'] === 'never' && $production)) {
                $out[] = $s['label'] . ': ' . $s['message'];
            }
        }
        return $out;
    }

    public static function ago(int $seconds): string
    {
        $h = intdiv(max(0, $seconds), 3600);
        if ($h < 1) {
            return intdiv(max(0, $seconds), 60) . ' minutes ago';
        }
        return $h < 48 ? "{$h} hours ago" : intdiv($h, 24) . ' days ago';
    }
}
