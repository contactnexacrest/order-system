<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\View;
use App\Services\BackupStatusService;

/** D-260: Admin › Backups — read-only status of the backup scripts (manage_company_settings). */
final class BackupController
{
    public function index(array $params): void
    {
        View::render('backups/index', [
            'jobs' => BackupStatusService::jobs(),
            'settings' => BackupStatusService::settings(),
            'problems' => BackupStatusService::problems(),
        ], 'layout/base');
    }

    /** Owner request 2 Dec 2026: Settings › Scheduled jobs — every cron job's last run (manage_company_settings). */
    public function scheduledJobs(array $params): void
    {
        View::render('backups/scheduled_jobs', [
            'jobs' => \App\Services\ScheduledJobs::status(),
            'problems' => \App\Services\ScheduledJobs::problems(),
        ], 'layout/base');
    }
}
