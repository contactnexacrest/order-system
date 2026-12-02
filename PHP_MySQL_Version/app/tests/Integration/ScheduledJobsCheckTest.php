<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Services\ScheduledJobs;
use App\Tests\Support\DbTestCase;

/**
 * Owner request 2 Dec 2026: the Scheduled jobs check — every job records its run; Settings › Scheduled jobs, the
 * morning e-mail and the Setup checklist show OK / late / failed / never run. One list for both stacks, the SQL check,
 * the cron files and the deployment guide. Node twin: tests/integration/scheduledJobsCheck.test.js.
 */
final class ScheduledJobsCheckTest extends DbTestCase
{
    protected function tearDown(): void
    {
        Database::connection()->exec('DELETE FROM job_runs');
        ScheduledJobs::setNow(null);
        unset($_ENV['APP_ENV']);
        parent::tearDown();
    }

    private static function root(): string
    {
        return dirname(__DIR__, 4);
    }

    public function testStatesFromTheRecordedRuns(): void
    {
        $pdo = Database::connection();
        $pdo->exec('DELETE FROM job_runs');
        $now = time();
        ScheduledJobs::setNow($now);
        $at = static fn (int $hoursAgo): string => date('Y-m-d H:i:s', $now - $hoursAgo * 3600);
        $ins = $pdo->prepare('INSERT INTO job_runs (job, last_started_at, last_finished_at, last_result, last_message, last_ok_at) VALUES (?, ?, ?, ?, ?, ?)');
        $ins->execute(['fetch_fx_rate', $at(2), $at(2), 'ok', 'Rate 84.10 kept.', $at(2)]);
        $ins->execute(['check_alerts', $at(30), $at(30), 'ok', 'done', $at(30)]);
        $ins->execute(['daily_digest', $at(1), $at(1), 'failed', 'SMTP refused', $at(30)]);
        $ins->execute(['zoho_sync', $at(3), null, 'running', null, null]);
        $ins->execute(['prospect_expiry', date('Y-m-d H:i:s', $now - 600), null, 'running', null, $at(20)]);
        $s = array_column(ScheduledJobs::status(), null, 'key');
        self::assertSame(['ok', 'late', 'failed', 'failed', 'running', 'never'],
            [$s['fetch_fx_rate']['state'], $s['check_alerts']['state'], $s['daily_digest']['state'], $s['zoho_sync']['state'], $s['prospect_expiry']['state'], $s['associate_top_rate']['state']]);
        self::assertSame('Last run FAILED: SMTP refused', $s['daily_digest']['message']);
        self::assertStringContainsString('never finished', $s['zoho_sync']['message']);
        self::assertSame('Never run — add it in cPanel › Cron Jobs (deployment guide, section 10, row 12).', $s['associate_top_rate']['message']);
    }

    public function testNeverRunWarnsOnlyOnAProductionServer(): void
    {
        Database::connection()->exec('DELETE FROM job_runs');
        $_ENV['APP_ENV'] = 'local';
        self::assertSame([], ScheduledJobs::problems());
        $_ENV['APP_ENV'] = 'production';
        self::assertCount(count(ScheduledJobs::JOBS), ScheduledJobs::problems());
    }

    public function testARunIsRecorded(): void
    {
        Database::connection()->exec('DELETE FROM job_runs');
        ScheduledJobs::start('fetch_fx_rate');
        self::assertSame('running', Database::connection()->query("SELECT last_result FROM job_runs WHERE job = 'fetch_fx_rate'")->fetchColumn());
        ScheduledJobs::finish('fetch_fx_rate', true, 'Rate 84.10 kept.');
        $r = Database::connection()->query("SELECT * FROM job_runs WHERE job = 'fetch_fx_rate'")->fetch();
        self::assertSame(['ok', 'Rate 84.10 kept.'], [$r['last_result'], $r['last_message']]);
        self::assertNotNull($r['last_ok_at']);
    }

    public function testOneListEverywhere(): void
    {
        $root = self::root();
        $sql = (string) file_get_contents($root . '/docs/checks/check_cron_jobs.sql');
        $guide = (string) file_get_contents($root . '/docs/guides/DEPLOYMENT_GUIDE_BLUEHOST.md');
        $node = (string) file_get_contents($root . '/NODE_MySQL_Version/app/src/services/scheduledJobs.js');
        foreach (ScheduledJobs::JOBS as $key => [$label, $php, $nodeJob, $when, $late, $row]) {
            self::assertStringContainsString("'{$key}'", $sql, "{$key} is in check_cron_jobs.sql");
            self::assertStringContainsString("app/cron/{$php}", $guide, "{$php} is in the deployment guide");
            self::assertStringContainsString("ScheduledJobs::track('{$key}')", (string) file_get_contents($root . "/PHP_MySQL_Version/app/cron/{$php}"), "{$php} records its run");
            self::assertStringContainsString("track('{$key}'", (string) file_get_contents($root . "/NODE_MySQL_Version/app/src/jobs/{$nodeJob}"), "{$nodeJob} records its run");
            self::assertStringContainsString("{$key}: ['{$label}', '{$php}', '{$nodeJob}', '{$when}', {$late}, {$row}]", $node, "{$key} is the same on the Node stack");
        }
    }
}
