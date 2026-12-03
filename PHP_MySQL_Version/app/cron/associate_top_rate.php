<?php

declare(strict_types=1);

/**
 * Owner decision D-442 (2 Dec 2026): keeping the top rate, once a day.
 *  1. Records each active associate's step under the new-client rule and, when it changes (down one step, up one
 *     step, or the agreement ends), notifies everyone with "Manage associate rules" and the associate.
 *  2. Reminds an associate short of his new-clients number the set months before his year ends (once per year).
 * The rate itself never waits for this job: the price check and the commission work it out from the orders.
 *  3. D-450 / D-454 (3 Dec 2026): Option 2 associates — renews ended agreements on the same rates and sends the two
 *     notices (one month before the end; on the renewal day) to the associate and the MD / ED.
 * Safe to run twice a day: a change is recorded once and a reminder is sent once per year end.
 *
 * Run on a cPanel Cron Job, e.g. 06:50 IST:
 *   php /path/to/app/cron/associate_top_rate.php
 * Node twin: src/jobs/associateTopRate.js (run by the app's own scheduler).
 */

require __DIR__ . '/../bootstrap.php';
\App\Services\ScheduledJobs::track('associate_top_rate'); // records this run for Settings › Scheduled jobs (2 Dec 2026)

$sent = \App\Services\AssociateTopRate::runDaily();
$renewals = \App\Services\AssociateRateCard::runDaily();
echo "Associate top rate: {$sent} notice(s) sent; agreements (Option 2): {$renewals} notice(s) sent.\n";
