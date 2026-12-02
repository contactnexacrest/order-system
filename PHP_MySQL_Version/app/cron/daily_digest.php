<?php

declare(strict_types=1);

/**
 * Owner decision 1 Nov 2026 (C-7b): the daily per-person digest. Run once
 * every morning on a cPanel Cron Job, e.g. 08:15 IST:
 *   php /path/to/app/cron/daily_digest.php
 * Safe to run twice: each person gets at most one digest a day.
 */

require __DIR__ . '/../bootstrap.php';
\App\Services\ScheduledJobs::track('daily_digest'); // records this run for Settings › Scheduled jobs (2 Dec 2026)

$result = \App\Services\DailyDigestService::run();
// QA Round 8, R8-N02: say plainly when nothing could leave.
echo \App\Services\DailyDigestService::summary($result) . "\n";

// Owner decision 1 Nov 2026 (AS-5, guarantee 7): associates' protection and agreement reminders (30 and 7 days), expired links.
$reminders = \App\Services\AssociateService::dailyReminders();
echo "Associate reminders: {$reminders} sent.\n";

// Owner decisions 11 Nov 2026 (D-293 / D-294): new bank details not confirmed in 7 days are cancelled (the old account stays);
// supplier bank changes whose waiting days are over are put in use.
$bankExpired = \App\Services\AssociateBankConfirmation::expireOverdue();
$vendorBank = \App\Services\VendorBankChangeService::daily();
echo "Bank changes: {$bankExpired} associate and {$vendorBank['expired']} supplier change(s) cancelled (not confirmed); {$vendorBank['applied']} supplier change(s) put in use.\n";

// Owner decision D-245 P4: N days before each payout run, remind the MD of orders ready to lock but not locked.
// D-264: associate commission fixed at full payment (catch-up), held / released for buyer claims, worked out again after a settlement, small abroad amounts carried.
$associatePayouts = \App\Services\AssociatePayoutService::daily();
echo 'Associate commission: ' . json_encode($associatePayouts) . "\n";
$lockReminders = \App\Services\IncentiveService::lockReminders();
echo "Incentive lock reminders: {$lockReminders} sent.\n";
