# QA Round 11 (commit 1d6ba0fd) — analysis and recommended fixes

Analysed 2 Dec 2026 against the decisions register and the code as it is now (HEAD after 1d6ba0fd). **Fixed the same day** (owner: "yes to all recommendations") — see section F for the status of every item.
Source: QA_Round11_1d6ba0fd.zip (FIX_BRIEF.md, R11_Test_Report.xlsx, OWNER_QUESTIONS.md, results/).

## A. Already fixed after the QA commit (today)

| Item | Status |
|---|---|
| R11-N19 (red suites) — clients without a country (≈35 PHP + Jest tests incl. orderSequenceConcurrency, stageGate, overLongFieldCrashGuard, qaRound6Concurrency, clientBillingAddressParts, clientDuplicate, clientEmailUnique, auditLogCoverage, cooTypeServerSideWhitelist, round5Validation), prospect form regex, commission level 12 % → 9 % (+ refusal check), Products bar "Destination markets", e2e country / BL fields | Fixed in commits 483c976c, a2c698b0, bca43404 |

## B. Stale tests still to update (no app change; the QA triage was right)

| Test (both stacks unless said) | Fix |
|---|---|
| QaUiBatchNov13 route inventory (`e2e/support/qa-inventory.json`) | Add the new routes: /pricing/markets…, /reports/destination-markets, /orders/{id}/destination-kept, /procurement/{id}/renegotiate, /associates/{id}/agreement-filled, /admin/scheduled-jobs |
| AssociateRulesD410 B8, RouteBehaviour (associate staff routes), AssociateOwnerDecisionsNov11 (payout day), AssociateSystem (register) | Their ladder-settings POST sends ₹5,00,000 while the setting is now ₹13,00,000, so the save asks for a reason; send the current values (or a reason) and expect the D-442 message text |
| FactoryQuarryReferenceDocsSeed | 10 → 11 seeded reference documents (D-445 Addendum) |
| ReportAccess default levels | 24 → 25 rows (destination_markets, D-441) |
| PricingSetup "who sees which price" (PHP) | Recompute the expected figure after D-441 (the product page now also shows the market table); check which number the assertion picks up |
| D245WorkedExamples example 2 (Q-R11-6) | D-440 is intended: a line approved below the associate's lowest price now earns commission at the lowest price minus the extra discount (was 0), so commission and the figures rise (34,418.40 / 1,458.44 / 1,21,050.52). Update the expected figures and the comment; no owner question |
| e2e support db.js, mail.js, moneyMatrixSeed.js, spec 13 | Absolute paths /home/user/order-system → path.resolve(__dirname, '../..') |
| e2e 06-responsive | Expects /products; the link is now /products?status=all |
| DevServerBanner, BackupFacility self-test | Environment of the QA machine (DEV_SERVER=true, /tmp hard links) — no change |

## C. Real defects and the recommended fix

| # | Severity | Issue | Recommended fix (both stacks, Standard + Kanban) | Decision basis |
|---|---|---|---|---|
| R11-N06 | High | Locking an order's incentive fails (DB error "Data too long", `order_cost_entries.description` VARCHAR(255)) when the associate's commission description lists two lines below the lowest price; "Lock all ready" stops there. | Widen `order_cost_entries.description` to TEXT (migration, plain ALTER per D-371, schema both stacks); check the other D-212 description columns and the Zoho field limit (send a shortened text to Zoho if its limit is lower); test with 3 below-lowest lines + a discount. | D-212 (full description), D-440 |
| R11-N09 | High | When the purchase price limit cannot be worked out (no thickness price, hand-typed line), an award of any price passes with no MD / ED. | See question Q2 — recommended: treat "no limit" like "above the limit" (waits for MD / ED, notified, message "No price limit could be worked out for this line"). | D-441 7(b) silent → question |
| R11-N01 | Medium | The migration check script stops with "Table destination_markets doesn't exist" on a database that still needs the 2 Dec migrations, so it cannot show what is needed. | Row 2026-12-02f: check only through information_schema (the secure_terms column); move the margin check to a separate statement. Add a test that runs the script on the previous release's schema. | D-371 |
| R11-N03 | Medium | On a CIF order the Step 9a insurance box starts empty and may be saved empty; the Freight Debit Note then bills insurance NIL. | Pre-fill 9a insurance with the order's calculated insurance; refuse an empty value on CIF (0 allowed when typed). No document change. | D-402 ("buyer billed the actual premium by Debit Note"), D-403, D-405 |
| R11-N17 | Medium | A typed 0 at Step 9a is stored as 0 on Node but empty on PHP, so a later freight change recalculates insurance on PHP only (parity; also R10-N02). | PHP keeps a typed 0 (blankToNull, as Node). | D-405: "he still has option to make it 0"; recalculation "stops once the actual premium is entered" |
| R11-N12 | Medium | My tasks gives "Approve the award" to directors without purchasing permission (Sales / Logistics Director); the link opens 403. | Build the approver list from approve_purchases (and see_purchase_limits when above the price limit) within the designation limit. | D-214 phase 3–4 |
| R11-N14 | Medium | The automatic CAFIN shows as "waiting on someone … no reviewer"; an assigned reviewer cannot approve it ("No template mapped…"); it stays in review for ever. | See question Q3 — recommended: CAFIN is internal; leave it out of the waiting list and reviewer assignment. No change to the CAFIN itself. | D-068 / D-106 (never to client) — review not decided |
| R11-N18 | Medium | A brand manager sees other brands' associates in the Incentive & Commission Register (filter and ?associate_id=) and in the Agreements register. | Apply the brand scoping (AssociateBrands) to the incentive register, person statement, owed / to-pay reports and the Agreements register's associate rows; tests per page. | D-432 (brand managers stay in their brand) |
| R11-N02 | Low | The check script has no SET NAMES utf8mb4: on a latin1 connection two rows wrongly say NEEDED. | Start the script with SET NAMES utf8mb4 (as the migrations do). | D-371 |
| R11-N04 | Low | "Keep the quoted price" (POST /orders/{id}/destination-kept) is not behind the order lock and writes on closed orders. | Add OrderLockGuard to the route; DestinationCheck::keep refuses an order that is not active or has no BL difference. | D-441 7(c) |
| R11-N05 | Low | Commission level error says "up to 50" though the maximum is 10 %. | Build the message from the highest commission % setting. | D-442 |
| R11-N07 | Low | Two links shown to people the page refuses: "Prices by destination market" (no report gate) and "Download filled" (shown with view_associates; page needs manage_associates + Manage associate rules). | PermittedLinks: report gate destination_markets; a rule needing manage_associate_rules for /associates/{id}/agreement-filled. | D-379, D-445 |
| R11-N08 | Low | The D-443 notice says "Change the payment terms" but not how. | Wording: "… change the payment terms with a Payment Terms Amendment (balance before shipment or LC) to use Value prices." + link to the order's Amendments page. | D-022 (terms change by amendment), D-443 |
| R11-N10 | Low | "Your approval limit as : ₹5,00,000" (empty designation). | Print " as <designation>" only when there is one. | — |
| R11-N11 | Low | SOP links to the Supplier & Logistics Payments Guide (PDF / Word) give 404. | A route serving docs/guides/<file> (only .pdf / .docx, same access as SOP), or point the links to the Reference Library copy. | — |
| R11-N13 | Low | PHP says "No file was uploaded" for a refused file type; Node says "We could not accept that file…". | Same (Node) message on PHP. | parity rule |
| R11-N15 | Low | 17 money fields per stack (pricing settings, configure, specifications, edit price, product edit) have no browser check for negative / too many decimals. | Add min / data-max-decimals attributes so app.js catches them. | CLAUDE.md browser-validation rule |
| R11-N16 | Low | Node rounds CBM / weight with Math.round(x*100)/100 in 4 places (HNT-L01 parity rule). | Use the shared round2() helper. | HNT-L01 |
| crawl | Low (new, not in the brief) | Icon-only buttons with no text / aria-label on the Kanban order cards and the order page (≈50 per stack). | Add aria-label to those buttons. | accessibility |
| crawl | — | 392 / 379 "exceptions" are CSV downloads the crawler opened as pages — not defects. | none | — |

## D. Round 9 / 10 items still open

| # | Issue | Recommended fix |
|---|---|---|
| R10-N02 | Same as R11-N17 (typed 0 at Step 9a). | Fix with R11-N17. |
| R10-N03 | Huge numbers still give HTTP 500 on order expenses, cost entries and product misc charges. | Server range check (and browser max) with a plain message, as already done on the order form. |
| R10-N04 | Getting-started page always shows a link to /sop. | Show it only to people who may open SOP. |
| R10-N07 | Incentives › Settings: browser stops bad values only with its own bubble, no message beside the field. | Route those inputs through app.js fieldError (data attributes). |
| R10-N09 | Client page "Full report" link → 403 for roles without report access. | Show the link only with that report access (PermittedLinks report gate). |
| R9-N01 | Could not be re-tested (definition lost in the 28 Nov reset). | Q5. |

## E. Questions (not decided in the register)

| # | Question | Recommendation |
|---|---|---|
| Q1 | Minimum insurance premium per shipment: one figure in the order's currency means different money on EUR / USD / GBP orders. | (a) One figure in USD, converted at the order's rate (prices are built in USD, D-245); it is empty by default, so nothing changes until it is set. |
| Q2 | Purchase limit cannot be worked out (R11-N09). | (a) Always wait for MD / ED approval, with the message "No price limit could be worked out for this line" — the same safety as D-441 7(b). |
| Q3 | Should the CAFIN go through document review? (R11-N14) | No: it is internal (D-068, D-106); take it out of the waiting list and reviewer assignment. |
| Q4 | Real MySQL 5.7.44 run | Information only — the next QA session should start on the "order-system" environment. |
| Q5 | R9-N01 definition lost | Send the Round 10 FIX_BRIEF.md if you still have it; otherwise close it. |
| Q6 | D-440 worked example | Not for the owner — handled in section B. |

## F. Status after the fixes (2 Dec 2026, both stacks, Standard and Kanban; tests written, not run — owner's instruction)

| Item | Status | Commit |
|---|---|---|
| Section B stale tests | Updated: D245 example 2 (per-role split to be recomputed at the test run), PricingSetup (one associate lowest 1,355.26), ladder saves send the current minimum and B8 expects the D-442 message, 12 routes added to qa-inventory.json, seed 10 → 11, report access 24 → 25, e2e paths and /products?status=all. DevServerBanner / BackupFacility: QA-machine environment, no change. | d0d2b8c2 |
| R11-N01 / N02 | Fixed — check script: SET NAMES utf8mb4; table names through information_schema only; data checks in a second query | d9247c1c |
| R11-N06 | Fixed — `order_cost_entries.description` TEXT (migration 2026-12-02i, check row) | 93884e36 |
| R11-N09 | Fixed — D-448 | 8c6d9369, a9c65d42 |
| R11-N03 / N17, R10-N02 | Fixed — 9a insurance pre-filled and required on CIF; typed 0 kept on PHP | dec74850 |
| R11-N12 | Fixed — My tasks approver list | bc0fe770 |
| R11-N14 | Fixed — D-449 | edd83315 |
| R11-N18 | Fixed — brand scoping of incentive reports and Agreements | 546e240a |
| R11-N04 / N05 / N07 / N10 | Fixed | a124fe15 |
| R11-N08 / N13 / N16 | Fixed | 64d0002a |
| R11-N11, R10-N09 | Fixed — `/sop-guides/{file}`; Full report link only for a client in scope | 197de069 |
| R10-N03 | Fixed — amount limit with a plain message | 5824329d |
| R11-N15, R10-N07 | Fixed — app.js `data-min-value` and plain number-box messages | 5cfd2d64 |
| R10-N04 | Already fixed in Round 10 (Getting Started shows the SOP link as plain text while the library is off) | — |
| Crawl "icon-only buttons" | Not a defect — they are text buttons ("Generate PI Form Link", "Save Shipping Bill" …) inside locked step cards; the crawler forced every card open, the app closes locked cards again, and the browser then reports their text as empty. A user never sees them. | — |
| Crawl "exceptions" | Not a defect — CSV downloads | — |
| R9-N01 | Closed (definition lost; owner, Q5) | — |
| Q1 → D-447 | **Not built yet** — needs one more owner answer: how a USD minimum becomes a EUR / GBP order's figure (see the review pack) | — |

