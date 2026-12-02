'use strict';

const db = require('../config/db');
const logger = require('../helpers/logger');
const associateTopRate = require('../services/associateTopRate');

/**
 * Owner decision D-442 (2 Dec 2026): keeping the top rate, once a day
 * (06:50 IST — `node src/jobs/associateTopRate.js` from an external cron, or the in-process scheduler).
 * Port of PHP cron/associate_top_rate.php.
 *  1. Records each active associate's step under the new-client rule and, when it changes (down one step, up one
 *     step, or the agreement ends), notifies everyone with "Manage associate rules" and the associate.
 *  2. Reminds an associate short of his new-clients number the set months before his year ends (once per year).
 * The rate itself never waits for this job. Safe to run twice a day.
 */
async function runJob() {
  return associateTopRate.runDaily();
}

/** Records each run for Settings › Scheduled jobs (owner request 2 Dec 2026). */
function run(...args) {
  return require('../services/scheduledJobs').track('associate_top_rate', () => runJob(...args),
    (sent) => `Associate top rate: ${sent} notice(s) sent.`); // the same line the job prints
}

if (require.main === module) {
  run()
    .then((sent) => {
      console.log(`Associate top rate: ${sent} notice(s) sent.`);
      return db.pool.end();
    })
    .catch((e) => {
      logger.error('associateTopRate', e);
      process.exit(1);
    });
}

module.exports = { run };
