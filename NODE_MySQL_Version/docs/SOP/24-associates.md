# Associates

Owner decision 1 Nov 2026 ("AS all as recommended", register D-217).

## What this is

Associates are outside people, in India or abroad, who introduce buyers to
NexaCrest under a signed Associate Agreement. They are **not staff**: they
have their own **Associate Portal** (`/associate`), with its own login, and
never see the staff app. In the portal an associate sees only their own
clients and those clients' orders.

| The associate sees | The associate never sees |
|---|---|
| Their clients: registered, protected until, first order, the 10-day window | Unit prices, discounts, costs, profit, margin |
| Each order: reference, products (description only), product FOB value, stage in plain words (Quotation · Order confirmed · In production · Shipping · Shipped; Cancelled / Did not go ahead) — the same words the buyer sees in the client portal (D-330) | Suppliers, purchase prices, freight |
| Whether the buyer has paid in full — yes / no, no amounts | CAFIN, the annexure, any PI / CI / BL or other document |
| Their commission per order: rate (personal or standard), amount, and state (waiting for full payment · earned · on hold · paid with date, TDS and bank reference); orders below ₹5,00,000 (except the client's first) marked "no commission" | The buyer's payment amounts and bank references |
| Their statement (CSV and printable), Form 16A / 15CA / 15CB uploaded by NexaCrest, their agreement, profile, bank details masked (••••1234) | Other associates and their clients, staff notes, team incentives |

## Staff permissions

| Permission | Who has it | What it allows |
|---|---|---|
| Manage associates (`manage_associates`) | MD, ED, Admin | The register, rates, status, portal access, personal codes, linking a client already on file, documents, messages, holds and take-backs, TDS and bank wait (commission settings: MD only, `manage_pricing`), the report |
| View associates (`view_associates`) | Export Executive, Sales/Export Manager, Sales Director (and MD, ED, Admin) | Who introduced which client — no rates, amounts, bank details or agreements |
| Associate bank & tax details (`manage_associate_bank`) | Finance Manager, Finance Director, MD, Admin | Bank details: enter, first check, verify, reject, see the full number (every view is in the audit log) |
| Manage associate rules (`manage_associate_rules`, D-411) | MD, ED (Admin › Roles can give it to any role or one person) | Change the associate commission rules: commission levels and the ladder, what the client's price includes, an associate's own rule, Associates › Settings, payment advice corrections, a client's associate, the portal access levels — always with a reason |
| Pay incentives (`pay_incentives`) | Accounts | Pay due commission on Incentive Payouts (chapter 20) |

Only the **MD, the ED and people with Manage associate rules** (or a Super Admin) can remove a client's
associate or move the client to another associate, always with a written
reason that the associate(s) are shown.

The associate's line appears at the top of the client page and on the order
page ("Associate client — introduced by …, protected until …") for everyone
with View or Manage associates.

## The register (Associates)

**Associates** (left menu, Operations) lists every associate with status
chips (All · Invited · Active · Suspended · Agreement ended) and a search box.
A Kanban user sees the same as a board with one column per status; both have
the same links, filters and actions, and switch to each other.

### Adding an associate

1. **Add an associate**: name, India / abroad, country, currency, the e-mail
   (their portal login — one associate per e-mail), phone, PAN / GSTIN or
   foreign tax ID, address, **Reports to** (the staff member the associate
   reports to — for visibility only; it changes no commission), agreement dates and the
   signed agreement (PDF, with its signing date).
   **The agreement to sign (D-451, 3 Dec 2026):** on the associate's page, **Generate agreement**. The
   **document** is shown as one line, "Document: Associate Agreement" (for the associate's option: Option 1 the ladder,
   Option 2 the per-client rate card). For an Option 1 associate who signed the earlier agreement (before 2 Dec 2026),
   click **"Signed the earlier agreement (before 2 Dec 2026)? Make an Addendum instead"** under it; "Back to the
   Associate Agreement" undoes it (D-518). Then choose 1. **NexaCrest's signature** —
   **wet ink** (the file has a signature line and "(Company seal)" / "(Director seal)" boxes and no seal or
   signature image at all) or **seal and signature images printed** (the MD or the ED only — the app prints the company seal
   uploaded in Settings › Documents › Assets and the Managing Director's signature and designation seal uploaded in
   Signatories › People & signatures; if one is missing it makes no file and says which to upload, D-510); 3. the **file** —
   PDF to print or e-mail, Word if a clause must be edited. Check the **agreement number** (given by the app,
   next in the series; he keeps it if you generate again), **Agreement starts on** and **Place of signing**, then
   **Generate**. Every field is filled in — company details, his details and ID, his rates or ladder — so nothing is
   typed; only the signatures, date and place are left. If something is missing (for example his address, his ID
   proof, or the CIN in Admin › Settings), the box lists it and where to add it, and no file is made. Print, sign
   (in ink, with the seal, for wet ink), and upload the signed PDF here. Only "Manage associate rules" sees it;
   every generated copy is in the Audit Log. The agreement never shows internal limits such as the highest
   commission % (D-452).
2. **Commission** (owner decisions D-245 P3, D-450). Choose **Option 2 — per-client rate card** (the
   default, see "Option 2" below), **Option 1 — standard ladder** (the
   level follows the associate's counting orders) or **Fixed level** (one
   of the levels in Associates › Commission › Commission levels, e.g. 5 %). There
   are no per-associate rates any more. Tick **No commission** for an
   associate who introduces without commission.
3. The associate starts as **Invited**. Upload their KYC (PAN card, ID,
   address proof, GST certificate; abroad: passport / company registration,
   tax residency certificate, Form 10F, no-PE declaration) under
   **Documents**, or the associate uploads it in the portal.
4. Bank details are confirmed by the associate in the portal and checked by one staff member who did not enter them (below; two people if Associates › Commission settings says so). Only then can the
   associate be set **Active** (Change status, with a reason).
5. **Send portal access**: the associate gets an e-mail with a link to set
   their password (valid 72 hours) and their personal code is made.

### Status

**Change status** needs a reason, which the associate is shown.
- **Suspended**: every commission waiting to be paid is put **on hold**,
  and new commission is earned on hold; nothing is paid until the MD
  releases each one (**Release** on the associate's page). The associate
  can still log in and see their clients, orders and commission, but the
  portal is **read-only** (QA Round 8, Q-R8-2): every page shows "Your
  account is suspended — you can see your clients, orders and commission,
  but cannot invite clients or change your details." Creating or
  cancelling a link, choosing the code, saving the profile, uploading a
  document and changing bank details are refused with "Your account is
  suspended — you cannot invite clients or change your details. Please
  contact your NexaCrest relationship manager." **Messages** to NexaCrest
  and the **invoice upload** for a payout stay open, so they can still ask
  a question and be paid what was already earned.
- **Agreement ended**: the portal closes. Commission already earned is
  still paid; no new clients.

### Commission settings (Admin)

**Associates › Commission › Commission settings and ladder** (`/associates/ladder`). The MD, the ED
and people with Manage associate rules (`manage_associate_rules`, D-411) set, and every change is in the audit log:
- **Waiting days after the client's last payment is cleared** (D-421, 25 Nov 2026; default 0). Counted from
  the day the last payment (advance, balance, freight, milestone, LC) is marked **Cleared** — the day the money
  is in our bank, not the day the client sends it.
- **Cut-off day (monthly run)** (D-421; default the 20th; 1st–28th, before the payment day): a commission ready on
  or before it is paid in that month's run, after it in the next month's run. Example with 0 waiting days and the
  20th: cleared 15 Dec → paid 31 Dec; cleared 24 Dec → paid 30 Jan (31 Jan is a Sunday). The page's **How it
  works with these settings** table shows examples and updates while the settings are changed, before saving.
  These are company settings, the same for every associate (no per-associate override).
- **Payment run** (D-292, 11 Nov 2026): monthly on the 1st–28th or the
  **Last day of the month**, or weekly on a weekday (default: the last day
  of the month). **If the payment day is a Sunday or holiday**: pay on the
  working day before (default) or after — the **Holiday Calendar** is used.
  The portal and e-mails always show the actual date (e.g. "31 Dec 2026").
  Commission due on or before a run date is paid in that run. Changing the
  run, the day or the Sunday/holiday rule needs a **reason** (Audit Log).
- **Hold while a buyer claim is open** (default on): a claim raised on or
  before the due date holds the payout until it is settled.
- **Counting order threshold** (default ₹13,00,000 of invoiced FOB since D-442, 2 Dec 2026).
- **Keeping the top rate** (D-442): **new clients a year** (default 4), the **reminder** months before the
  associate's year ends (default 3) and the **highest commission % allowed** (default 10, MD only). See
  "Keeping the top rate" below.
- **Buyer registration valid** for N months with no order (default 6).
- **GST on commission** % (default 18 %), added for GST-registered
  associates once their tax invoice is on file.
- **Commission period shown to associates** (D-263, 6 Nov 2026): 3, 6, 9,
  12, 15, 18 or 24 months (default 12). The associate's portal shows the
  commission of that many months — the totals ("Earned in the last 12
  months", "Paid in the last 12 months") and the commission list, the CSV and
  the printable statement. Commission still waiting to be paid or on hold is
  always shown, however old. Staff screens always show everything.
- **Zoho GST tax for commission** (D-256, 5 Nov 2026): the Zoho Books tax
  id put on the associate's commission bill when GST is paid on top (find
  it in Zoho Books → Settings → Taxes; e.g. `460000000067890`). Empty is
  allowed, but then a commission with GST is not sent to Zoho until it is
  chosen — see [CA-03](./ca-03-zoho-sync.md).

Every setting on this page has a line beneath it with a worked example
(D-256), e.g. "Example: 30 → buyer pays in full on 4 Nov, commission due on 4 Dec."

The MD also sets (11 Nov 2026) **Suggest "Quoting" access after this many paid orders**
(default 3). (The "Personal code changes allowed per year" setting was removed by D-479, 4 Dec 2026.)

Staff with Manage associates set the TDS % (section 194H, default 2 %) and
**Bank details (associates and suppliers)** (D-293): **Bank details check** —
One person (default; not the one who entered them) or Two people; the wait
before a **first** bank account is used (default 0 days) and before a
**changed** account is used (default 15 days), each 0–90. The other fields
are shown to them read-only. The levels themselves and the standard ladder
are in **Associates › Commission › Commission levels**.

### Commission rule per associate (owner decisions 11 Nov 2026, D-291 / D-292)

Every associate starts on the **Standard ladder**. On the associate's page,
section **Commission**, the MD, the ED and people with Manage associate rules (D-411) can:
- **+ Add own ladder for this associate** — opens a copy of the standard
  ladder to change (steps from order 1, no gaps, last step "onward"). It
  overrides the standard ladder for this associate. **Edit own ladder** /
  **Remove own ladder — use the standard ladder** later.
- **Set a fixed %** — the same % (a commission level) on every order.
A **reason** is needed (kept in the Audit Log). A change applies to **new
orders only**: an order keeps the % fixed on it when its Proforma Invoice
was issued.

**Who sees what.** Staff with **See associate commission rules** (Admin, MD,
ED, Finance Director, Finance Manager) see the rule (who set it, when, why),
"Next order earns 5% — Level 2", "Ladder steps so far 3 of 5 — 2 more
to reach 7%", the step boxes, the counting rule (D-410: "An order of
₹13,00,000 or more counts as one ladder step once its advance has cleared …
Orders of the same client within 15 days of the first order of the group
are one step"), the "Ladder step" column on the orders table, **Commission
in the client's price** (company setting or this associate's own choice —
the MD or the ED changes it under "Change for this associate", with a reason), the
**Right now** line and **Paid from our margin so far** (this financial
year). Other staff see **"Set by the MD / ED."** The associate sees
**only their current %** — "5% of the FOB value of each order from the
clients you introduced" — with **How it works** (1. fixed when we send the
Proforma Invoice; 2. worked out on the FOB value on the Commercial Invoice;
3. yours when the buyer has paid in full; 4. paid N days later in our
monthly payment on the last day of the month), the % on each order, and
these stages (D-453, 3 Dec 2026 — the same words as the agreement and the staff screens): ⚪ "Waiting for the
buyer's advance" / 🟠 "Eligible — waiting for the buyer's full payment" (the advance is in our bank, or the letter
of credit is accepted) / 🔵 "Earned — to be paid on <date>" (the buyer has paid in full) / 🟢 "Paid on <date> ·
bank ref <UTR>" / "On hold — a buyer claim on this order is open". The column heading says "Your commission";
the stages under it do not repeat the word. Their profile
shows their **associate number** (A + 4 digits, e.g. A0119). Never a level name, the ladder, counts or the next step.

**The level is fixed on the order when its Proforma Invoice is issued**
(the order shows "Level 2 — 5%" and "fixed at PI on …"). Until then the
order shows the level the associate would get today. Staff see the level
name; the associate sees only the rate ("5%"), and only when their access
level shows the commission % (D-263).
If the MD later moves the client to another associate, the level fixed at
the PI stays with the associate it was fixed for: the new associate earns on
the order at their own level, the same level the order's price check uses.
A fixed USD amount per unit is converted at the pricing exchange rate when
the buyer's order is in another currency.

### Option 2 — the per-client rate card (owner decisions 3 Dec 2026, D-450 / D-454)

New associates get **Option 2** unless you choose Option 1 (the ladder) when adding them; a brand can set its own
default. With Option 2:

- A client's **first order** earns the **first-order %** and each **later order** the **repeat %**, for the
  **earning period** (e.g. 36 months) counted from the client's first order. After it, that client's orders earn
  nothing. Every order counts, whatever its value. A cancelled or lost first order: the next order is the first.
- Each **agreement period** (12 months by default) has its own rates. A client gets the rates of the period in
  which he was registered with the associate and **keeps them** for his whole earning period, even if later
  periods have other rates.
- **Renewal:** at the end of a period, if no next rates were set, the agreement renews automatically on the same
  rates. One month before, the associate is told "Your agreement renews on [date]…" and the MD / ED "Review
  [name]'s rates for the next agreement…"; on the renewal day both are told it has renewed.
- **Setting his rates now:** associate page › Commission › **Change to Option 2** (or the rule page): choose
  **Option 2**, type his **first-order %, repeat %, earning months and agreement length** (pre-filled with his current
  or the default rates), give a reason and **Save the rule**. The form shows only the fields of the chosen rule.
  **Save first shows "Check before saving"** (now → after); tick "I have checked this change" and **Yes, save the
  change** — or **No — go back**, and nothing is saved (owner 4 Dec 2026). New rates apply to clients registered from
  today; clients already registered keep theirs.
- **Setting the next agreement's rates:** associate page › Commission › **+ Next agreement (renewal)**: start
  date, length, first-order %, repeat %, earning months, reason. Only new clients registered from that date get
  them.
- **Changing or removing one client:** associate page › Clients and their rates › **Change rates / remove**
  (the MD, the ED and "Manage associate rules"), with a reason shown to the associate. A removed client earns
  nothing on orders whose PI is issued from that day; orders whose PI was already sent keep their commission.
- **Company defaults:** Associates › Commission settings › **Commission option for new associates** and
  **Option 2 — default rate card** (3 % / 2 % / 36 months / 12 months by default; the highest % allowed is the
  MD's; minimum order none). These limits are internal: the associate and his agreement never show them (D-452).
- **The associate sees** on Home "Your commission" (his current rates) and on My clients each client's rates
  and "Earns until <date>".

## How a buyer becomes an associate's client

The buyer always registers **themselves**, with their own company's
details, on the quotation form — the associate never types the buyer's
details. Two ways, in any mix:

- **Buyer registration link** (one buyer): in the portal, **My clients → Buyer registration link — for one buyer**
  (company name and country). The link `…/invite/<token>` is valid for 30
  days and for **one registration**: the first registration sent through it
  takes it, and anyone opening or sending it again is told "This invitation
  link has expired or was already used. Ask the person who sent it for a
  new one, or send your request without it." (QA Round 8, R8-N04). Accept
  links the associate only for the registration recorded on the link. If
  the buyer registered under a different company name from the one the
  link was made for, staff see "The associate made this link for …, but the
  buyer registered as …" on Quotation Intake. The associate can cancel an
  unused link.
- **His agreement in the register** (D-488, 4 Dec 2026): the associate page's
  "Other agreements (e.g. NDA)" card lists only other agreements. In Operations ›
  Agreements an Option 2 agreement reads "Renews every 12 months · current period
  ends …". To give his agreement an end date: Edit details → "Agreement ends on".
- **Copy his link again** (D-486, 4 Dec 2026): on **Links and requests** every
  link that still works has **Copy link**, so he can send it again until it
  expires.
- **Buyer e-mail** (D-485, 4 Dec 2026): when inviting, he may add each buyer's
  e-mail (optional; CSV column *email*). Only NexaCrest uses it, to reach the
  buyer when he asks for help — we never e-mail the buyer automatically, and the
  buyer still registers with their own details. Staff see it on Buyer
  registration links; Quotation Intake shows both e-mails when they differ.
- **Money in his portal** (D-484, 4 Dec 2026): every commission amount on his
  screens reads **₹ first, the order currency in brackets** — e.g. ₹1,00,800.00
  (USD 1,200.00); nothing yet: ₹0.00 (USD 0.00). Each order shows the same once
  fixed; before the buyer has paid in full: "USD … — in ₹ once the buyer has paid
  in full". A grey line under the totals says each amount is fixed at the
  exchange rate of that buyer's payment. The printable statement reads the same, and the
  statement CSV lists the rupee amount first.
- **Staff: his buyer links** (D-483, 4 Dec 2026): on his page, **Clients &
  links** starts with every link he made — the status he sees, his question to
  NexaCrest (⚠), **Copy link** (the same link), **Change expiry…** (tomorrow to
  90 days from today; reopens an expired, unused link) and **End this link
  now…**, each with a reason; he gets a portal notice. When he asks for help,
  his note should carry the buyer's e-mail, WhatsApp or phone.
- **Example with numbers** (D-482, 4 Dec 2026): on My profile → How commission
  works and on My commission the associate can open **See an example with
  numbers** — one made-up order from Proforma Invoice to payment, with his own %
  (Option 2, when he may see %), his India or abroad wording and the payment date
  from the commission settings.
- **Several buyers at once** (D-480, 4 Dec 2026): on **My clients → Invite a
  client** the associate types up to 10 buyers (company and country, "+ Add a
  row"), or chooses **Or upload a list (CSV)** — two columns *company, country*,
  at most 10 rows — which fills the rows to check. **Create links** makes one
  link per buyer (nothing is made if any row is wrong; the rows come back with
  the reason). He gets each link with **Copy** and **Copy all**, and sends each
  buyer their own link himself — NexaCrest e-mails nothing to the buyers.
- **Personal code** (D-479, 4 Dec 2026): every associate has one code, e.g.
  `NXA-ASSOCIATE-7K`. It is **his reference only** (printed on his agreement,
  shown on My profile). It does **not** register a buyer: there is no
  quotation link, and a code in an address is ignored — the buyer carries on
  as a direct buyer. Why: a permanent link could be posted on social media
  and every new buyer using it would earn him commission.

Then:

1. The buyer fills in the form. The associate's link is picked up
   automatically and carried as a **hidden field**: the buyer sees no
   checkbox, no associate name and no code box (owner decision 1 Nov 2026).
   A buyer who opens the plain form without a link is not linked to
   any associate.
2. The buyer is e-mailed a **6-digit code** (valid 30 minutes) and enters it
   on the next page to confirm the request.
3. The associate sees the invitation move: Link created → Opened →
   Registered → Accepted — your client / Not accepted / Expired.
4. On **Quotation Intake** (list or board) staff see "Associate: <name> —
   buyer’s e-mail verified" and any warnings: the buyer used the associate's
   own e-mail or phone, a free-mail address, an e-mail domain not matching
   the website, the same company as another associate's client, or the
   e-mail not yet verified.
5. **Accept** creates the client and links it to the associate: the
   **protection** starts (default 6 months; it lapses if the buyer places no order in that time) and the associate is told; the
   client then shows in the associate's **My clients** list. Once the client has ordered, it stays
   the associate's client while the agreement runs (D-426). There is no registration certificate
   to print or download (D-428).
   - Not verified yet: Accept is refused until the buyer has entered the code.
   - **First completed registration wins**: if another associate's
     registration of the same company was completed (code entered) earlier
     and is still pending, decide that one first.
6. **Reject** tells the associate, with the reason.

**A direct approach is caught.** A company is recognised by its legal name,
VAT / tax number, e-mail domain (not free-mail) or phone. If an associate's
client sends a new enquiry without the code, the associate is notified and
staff see "Same company as …, already the client of associate …".

Reminders are e-mailed 30 and 7 days before the protection of a client that
has not ordered yet ends, and before an agreement ends (daily job, chapter
15 — the same cron as the daily digest).

A client already on file can be linked by Manage associates (**Link a client
already on file**, with how they introduced it). After that, only the MD, the ED
and people with Manage associate rules can change it.

## Commission

Owner decision D-245 P3 (4 Nov 2026) replaces the client numbering
(R8-N05), the per-associate rung rates and pro rata (AS-9).

- **Which orders** (D-410, 24 Nov 2026): **every order** of the client while
  the agreement is active, when the value of the goods (FOB) is at least
  **₹13,00,000** (D-442, 2 Dec 2026; was ₹5,00,000); the client's **first order always earns**, whatever its
  size. The MD can still set "associate: yes" (the minimum still
  applies) or "associate: no" on an order, with a written reason (10–300
  characters); it is recorded in the audit log. Orders whose Proforma
  Invoice was issued before the change keep the old rule (the client's
  first 10 days).
- **Basis**: the **final invoiced FOB of the goods**, line by line
  (services and charges excluded). A line the MD approved **below the
  floor** earns **0**. Only an **agreed discount** or a **settled buyer
  claim** lowers the basis; bank charges never do.
- **Level**: the level fixed on the order at the PI. On the ladder the step
  is set by the associate's **ladder steps**: an order of ₹13 lakh or more
  counts once its **advance has cleared** (LC orders: once the LC is
  confirmed; no advance and no LC: once paid in full). Orders of the same
  client within **15 days** (Associates › Settings, 7–45, reason needed) of
  the first order of the group are **one step** and share its level. A
  cancelled order loses its step.
- **Keeping the top rate (D-442, 2 Dec 2026).** Once the associate reaches the top rate of
  his ladder (order 21 on the company ladder; his own or his brand's ladder may differ), he
  keeps it by bringing **4 new clients a year** (clients, not orders; his own number or his
  brand's may differ — set on the commission rule page / the brand page). A year with 1–3 new
  clients moves him **down one step** of his ladder (10 → 7 → 5 → 2); at the lowest step he
  stays. A year with **no new client** takes him **straight to the lowest step**; a year with
  no new client while at the lowest step **ends the agreement** (no commission on orders whose
  PI is issued after that day). Reaching the number again during the year moves him **up one
  step** straight away. The associate page › Commission shows "Top rate and new clients"; the
  associate sees "Your rate and new clients" on the portal Home; a reminder goes out the set
  months before his year ends, and every change is notified to the people with "Manage
  associate rules". No level, ladder or own ladder may pay more than the **highest commission %
  allowed** (10%, MD only). A negotiated start (e.g. 5 → 7 → 10%) is set once as his **own
  ladder**; the order count never restarts.
- **Price** (D-410): the client's price includes a set % of commission
  (Admin › Pricing › Settings › "Associate commission in the client's
  price": Starting rate / A fixed %, default 5 % / Ladder rate). An
  associate above that % is paid the rest from our margin (the MD and ED
  see a margin box on the order page); below it, the associate has room to
  negotiate. Staff prices do not change.
- **Full payment only**: earned only when the buyer has paid the order in
  full. A shortfall cleared as "not paid by the buyer" means **no
  commission**; there is no pro rata. When a manager clears a short payment
  (chapter 8) they must say what the short is: an agreed discount, a
  settled buyer claim, or not paid by the buyer.
- **Rupees**: worked out in the order currency and converted at the rate
  actually realised on the order's receipts (bank charges added back).
- **When**: ready on the day the client's last payment is cleared (+ the waiting days), paid in that month's
  payout run when ready on or before the cut-off day, otherwise in the next month's run (D-421) against the associate's **invoice** (uploaded per payout
  in the portal). Before the due date, or while a buyer claim is open, the
  payout cannot be marked paid ("Not due until …" / "On hold: a buyer claim
  is open").
- **GST**: added on top for a GST-registered associate (GSTIN on file) once
  their tax invoice is uploaded. TDS is worked out on the commission before
  GST, as before.
- **Registration lapses**: a buyer registered by an associate with no
  order within the set months (default 6) is unlinked by the daily job and
  the associate is told.
- **Cancelled** or not-proceeding orders: no commission.
- **No commission** associates: none, the portal says so.
- **Take-back after payment**: only for the associate's **fraud** or
  **breach of the agreement**. On the associate's page, under Payouts,
  **Take back** an amount (at most what is left of what was paid), choose
  fraud or breach and write the reason. Two take-backs saved at the same
  moment are checked one after the other (QA Round 8, R8-N12). It becomes a
  negative line deducted from the associate's next payment ("Deducted from
  payout no. …"). A buyer refund alone is not a reason.
- **Statement**: the order page (Incentive card) and the associate's
  portal order page show the commission statement: each goods line, its
  basis, any reduction, the level, the rate realised, the amount, the state
  (estimated / earned / paid), due date and payout run. "Counts toward the
  ladder" (with the counting-order number and the threshold) is shown to
  staff only; the associate's statement has no counts row at all (D-393,
  19 Nov 2026, following D-292 — it replaced the D-263 "yes / no").
- **Plain words for the associate (D-330, 11 Nov 2026).** The statement's columns and rows read
  **Invoice value of the goods · Price within range? (Yes / Sold below your lowest price (we agreed
  to it), with "Commission at your lowest price USD x − extra discount USD y" (D-440, 26 Nov 2026) —
  a line approved before D-440 still reads "… — no commission on this line") · Your commission rate · Agreed discount or settled claim ·
  Commission worked out on · When we pay ("due <date>, paid on <date>")** (staff also see "Counts
  toward the ladder" and the rupee basis; the associate's "Counts toward your next commission rate"
  row was removed by D-393, 19 Nov 2026). Notices and
  e-mails say the same in short sentences: "We have sent the proforma invoice for order … Your
  commission rate on this order is now final: 5%.", "… stays your client until …", "We have paid
  your commission for order …: INR …, on …, bank reference …. Before tax it was INR …; we deducted
  INR … tax (TDS, Income Tax Act section 194H, 5%).", "We will pay it on <date> into your checked
  bank account". My commission: "We will take this off your next payment" for a deduction, and
  "Before tax ₹… · Tax we deducted (TDS) ₹… (Income Tax Act section 194H, 5%) · Paid to you ₹…".

### Fixed at full payment — never changes (owner decision 7 Nov 2026, D-264)

- **Automatic.** When the buyer has paid the order in full — the last buyer
  receipt cleared **with its rupees credited recorded** (advance, balance,
  freight, milestones, LC) — the app fixes the associate's commission by
  itself: in the order currency and in rupees at the rate of **all** the
  buyer's payments (rupees credited plus bank charges ÷ foreign amount). The
  payout is created at once (ready on the day the last payment is cleared + the waiting days, paid in the
  payout run by the cut-off rule, D-421), the associate gets a notice and an e-mail, and the order's
  profit uses the fixed amount. Nobody has to lock it. If a receipt's rupees
  are recorded later, the daily job fixes it then.
- **It never changes.** A later move in the exchange rate does not raise or
  lower it. If a buyer claim is opened the payout goes **On hold** by itself
  (and back when the claim is resolved). A settled claim or agreed discount
  works it out again **at the same fixed rate**.
- **MD correction.** Order page › Incentive card › **Change commission**
  (MD only, before it is paid): the new amount in the order currency and a
  reason (10–500 characters); rupees at the same fixed rate; audit-logged;
  the associate is told.
- **Team incentive.** Unchanged: the MD locks it on "Ready to lock" (D-245).
  Locking or unlocking the team never touches the fixed commission.
- **What the associate sees.** The order currency (USD) and, once fixed, the
  rupees: "We will pay you ₹X (exchange rate ₹R per USD, set on <date>; this
  will not change)" (D-470: always "exchange rate", never a bare "rate") — in India and abroad alike (D-469). The portal explains this in a box
  at the top of My commission.
- **Paid in (D-469, owner 4 Dec 2026, confirmed twice; Agreement 7.3 / 7.4).**
  Every associate is paid in **rupees** — the commission fixed at the exchange
  rate of the buyer's payment. India by NEFT / RTGS / IMPS; abroad by SWIFT: we
  send the fixed rupees and his bank converts them into his currency at its own
  exchange rate. All charges until the money reaches his bank are ours; his own
  bank's charges for receiving and converting it are his (D-470). The "Paid in" field shows INR for everyone.
- **Bank charges** are never deducted. NexaCrest always pays the transfer
  as **OUR** (D-470: the SHA choice was removed). An associate abroad is paid once the amount due in a
  run reaches the **minimum payout abroad** (default USD 100); smaller amounts
  carry to the next run with a note.
- **Exchange rate before money arrives (D-377, 14 Nov 2026).** Until the buyer's
  money is received (or the PI fixes a rate), the commission estimate, the level
  fixed at the PI, a fixed USD amount and the USD 100 check use the pricing rate
  in use (Admin › Pricing: Automatic = market less the cushion, or Manual). The
  payout itself always uses the rupees the bank actually credited.

### The agreement: from generating to signed by both (D-475, 4 Dec 2026)

On his page, **Commission & agreement → Agreement**:

1. **Generate agreement** (the D-451 choices). The copy is kept on his page — he does not see it yet.
   There is no step 4 "Then" any more (D-517, 6 Dec 2026): Generate always keeps the copy on the
   associate's page and downloads it. After Generate the page comes back with the new copy in
   **All copies** and the file downloads by itself; every copy in the list also has a **Download** link.
   The list keeps the **ACTIVE** copy on top and every other copy newest first, so the new copy is
   the second row (owner, 5 Dec 2026).
   Every copy carries the company's Final watermark (Settings › Watermarks), like every approved
   document; the payment advice carries it too (D-501).
   Use its **Download** link to check it before he sees anything (D-477).
2. Once his start items are accepted (ID proof, address proof, his address and, in India, his PAN number —
   D-504), press **Make available to the associate** on the copy they should sign. He gets a
   portal notice and an e-mail.
3. He downloads it, **signs every page** and the signature box with date and place, and uploads it.
   You get a notice and an e-mail; the box shows **Waiting for you**. From now on he no longer sees
   the unsigned copy.
4. Check his copy. If something is wrong, **Send back to the associate** with a reason (in KYC & documents) —
   he sees the copy to sign again. Otherwise sign every page for NexaCrest, seal it, scan or photograph it and
   **Upload copy signed by both** — a PDF, a photo (JPG / PNG) or a Word file (D-477). "Send back" is
   only for his copy, before NexaCrest signs; the copy signed by both is shown to him at once (D-478) —
   a wrong one is corrected with "Replace copy signed by both". That accepts his copy, he is e-mailed, and — with KYC complete —
   he becomes **Active** by himself (his code and links start working).
5. He now sees only the copy signed by both. You see every copy in **All copies**, with the
   **ACTIVE** one marked. Nothing is ever deleted.

**Replace a wrong copy signed by both (D-476, MD / ED):** "Replace copy signed by both…" in the
Agreement box — upload the new file and say why. The old copy stays in the list as "Replaced";
he sees only the new one and is told.

**A later agreement — an Addendum or a renewal (D-476):** generate it and press "Make available to
him" as above. He stays Active and is paid as usual; his portal shows the new copy to sign and a link
to his current agreement. When you upload the new copy signed by both, it becomes his current copy
and the earlier one is listed as "Earlier agreement".

"Accept" is not offered for his signed agreement — only the copy signed by both accepts it.
The **"Other agreements (e.g. NDA)"** card further down the page (D-476) is the company agreements
register (D-228) for other agreements with him, for example an NDA, with a reminder before it
expires; the associate agreement itself lives in this box.

## Paying (Accounts)

On **Incentive Payouts** (chapter 20), an associate's line can be paid only
into a **verified bank account past its waiting days**; otherwise it is
refused ("This associate has no verified bank account usable on …") and
**Mark all paid** skips it and says how many were skipped. Record the date,
"bank transfer" and the **UTR**; the app fills in the TDS and the net amount
(below). The associate is e-mailed the gross, the TDS (section and rate) and
the net paid, with the bank reference.

**What the payment cost (D-264, D-469).** Add our bank charges if any (optional —
paid by NexaCrest, not deducted); for an associate **abroad**, all charges until the money
reaches his bank (D-470; Agreement clause 7.4, D-474). Since D-469 the fixed rupees are what is sent, also abroad, so there is
no "rupees debited" to enter and no exchange difference. The charges are shown
under **Associate payout costs** on Incentive Payouts and in its CSV, with their
description, e.g. "Associate commission payout — NC-EXP-0142 — Demo Associate —
₹1,04,312.50 paid, SWIFT ref FT2612050001; transfer charges ₹1,850.00" (payments
sent abroad in USD before D-469 keep their old wording with the exchange
difference). The order keeps the fixed commission, and since **D-470** the transfer charges
are also added to the order's costs automatically (Order Financials, "Bank
charges": "Associate commission — transfer charges (SWIFT ref … / UTR …) —
<associate>"), so the order profit and CAFIN C3 include them. When one transfer
pays several orders, the charges are split by each order's commission. This
line cannot be deleted by hand and is not sent to Zoho from the order. It goes to Zoho Books at the next sync as one journal
(*Associate payout costs* debited, the bank credited; a saving the other way
round), once the MD has entered the Zoho account under Associates › Commission › Commission settings and ladder → *Zoho account for associate payout costs*; until then the payouts
page and the Sync Log say it is waiting.

**Commission Payment Advice abroad (D-469).** In rupees, like India; "Paid via:
Bank transfer (SWIFT)"; the headline ends "Your bank converts it into your
currency." Advices made before D-469 stay as they were. Section 4 (D-470) says
how the commission was fixed "at the exchange rate of the buyer's payment"; India
ends "We pay all bank charges."; abroad ends with the charges sentence above.

### TDS on associate commission (owner decision 2 Nov 2026, D-235)

The app works out the TDS on each associate payment, so Accounts never has
to guess. Every value is in **Settings › Lists › Associate TDS rules** (Manage company
settings; every change needs a reason and is audited) and can be changed on
the CA's advice — payments already recorded keep the TDS they were paid with.

- **Associates in India — section 194H, 2 %.** No TDS while the associate's
  commission in the financial year (1 April – 31 March) stays within the
  threshold (₹20,000). The payment that takes the year past it carries TDS
  on itself **and** on the commission paid earlier that year without TDS
  (the *catch-up*); every later payment that year carries TDS on its full
  amount. A new financial year starts again below the threshold.
  *Example:* ₹12,000 paid in October (no TDS — "below threshold — FY
  2026-27 total ₹12,000.00 of ₹20,000.00"); ₹10,000 due in November → TDS
  2 % of (10,000 + 12,000) = ₹440, net paid ₹9,560 ("194H 2% — includes
  catch-up on ₹12,000.00 paid earlier this FY 2026-27 without TDS");
  ₹5,000 in December → TDS ₹100, net ₹4,900.
- **No PAN, or the PAN card not accepted on the Documents tab → 20 %
  (section 206AA).** TDS is rounded to the nearest rupee.
- **Associates abroad — no TDS** (setting "Deduct TDS for associates abroad"
  off), but only once the **Tax Residency Certificate, Form 10F and the
  no-PE declaration** are on file and **accepted** on the associate's
  Documents tab. Each payment also needs its **Form 15CA** (and **15CB**,
  setting on by default) — attach them in the payment row itself. Without
  them the payment is refused with the list of what is missing, and **Mark
  all paid** skips it.
- **The payment row** shows "Gross ₹… · TDS ₹… (reason) · Net to pay ₹…",
  with the net amount and the TDS filled in. To record a different TDS (e.g.
  a lower-deduction certificate u/s 197 or the CA's advice) give the reason
  (10+ characters); it is kept on the payment ("changed by hand: … (worked
  out: …)") and audited (ASSOCIATE_TDS_OVERRIDDEN). Paid + TDS can never be
  more than the commission.
- **The order's cost** is the gross commission (TDS included).
- **Deposit and returns.** Deposit each month's TDS by the **7th of the next
  month** (challan 281) and enter the challan no. and date in **Associates ›
  TDS register** (`/associates/tds`, by financial-year quarter, CSV). File
  **Form 26Q** after each quarter (by 31 Jul, 31 Oct, 31 Jan, 31 May) and
  upload each associate's **Form 16A** on their Documents tab — they see it
  in the portal under "TDS certificates (Form 16A) and remittance forms".
  The daily alert job reminds holders of *Pay incentives* on the 1st–7th
  (TDS not yet deposited) and from the 20th of the 26Q month.
- The register is open to holders of Manage incentives, Pay incentives or
  the CA module.

**Zoho Books** (owner decision AS-12): when an order's commission is fully
paid, the next sync sends it as the **associate's own bill** (the associate
a vendor; the bill numbered with their invoice, account Commission Expense,
the gross commission) and a **vendor payment** from the bank with the UTR,
applied to it. Wording (rule D-212):
- Bill: "Associate commission — <associate> — for order <ref> (<buyer>),
  2% on the invoiced FOB of the goods (basis USD 4500.00) · associate
  invoice <no.> · TDS 160.00 deducted · GST 1440.00 on the associate's tax invoice (input credit)" (the GST part only for a GST-registered associate)
- Payment (D-235): "Associate commission for <associate> — order <ref> —
  gross ₹25,000.00, TDS u/s 194H ₹500.00 (2%), net paid ₹24,500.00 · UTR
  <UTR> · against bill <no.>"

With a **Zoho Books TDS tax id** in Settings › Lists › Associate TDS rules, the bill
carries the TDS through Zoho's TDS feature and the payment is the net. Left
blank (the default), the bill is the gross, the payment the net, and the
TDS stays open on the bill for the CA to book against TDS payable — the
Sync Log says so ("TDS INR … left on the bill for the CA to book"). Turning
on TDS in Zoho Books is a change the CA makes in Zoho (and logs in the Zoho
change log); then its tax id goes into the setting. A take-back is not sent to Zoho automatically: the CA books the
recovery (vendor credit) from the associate's statement.

### Commission Payment Advice (D-410, 24 Nov 2026)

When Accounts marks associate payouts **paid**, the app makes one
**Commission Payment Advice** for each bank transfer: the payouts of one
associate paid on the same day with the same bank reference (UTR / SWIFT).

- **Number:** `NC/SC/CPA/A0119/26/001` — A + the 4-digit associate number,
  the year the financial year starts (1 April), and a running number for
  that associate in that year.
- **What it shows:** paid by (company details from Admin — no TAN), paid
  to (associate, PAN, bank account ending, bank reference), each order with
  the value of the goods, the %, the commission before tax, TDS and the
  amount paid, the total paid, how the commission is worked out, and the
  TDS note. Never costs, margins or supplier prices. Same design as the
  Quotation / PI / CI; PDF and Word.
- **Made once.** What it shows is kept as it was; later edits to the
  payouts do not change it. Payouts of the same transfer marked paid one
  by one (always so for associates abroad) stay one advice: each one added
  makes "Rev n" of the transfer's advice ("Another order paid in the same
  bank transfer was added").
- **Corrections (MD, ED, Manage associate rules):** associate page › Payment advices › reason ›
  **Make Rev**. A new advice "Rev 1" with the same number and the reason
  is made; the old one is kept and marked superseded.
- **Where:** the associate sees it under Commission › **Payments to you**
  (one line per bank transfer, PDF / Word). Staff with Manage associates
  see it on the associate page; Accounts sees **Bank transfers made this
  run** on Incentive Payouts.

## Bank details (the associate confirms, one person verifies, a wait)

Owner decisions 11 Nov 2026 (D-293). Flow: **entered → the associate
confirms → staff verify → wait**.

- The associate adds or changes bank details in the portal (account number
  twice, IFSC or SWIFT, bank address abroad, a cancelled cheque or bank
  letter). Accounts can also enter them from the associate's signed form.
- A change is a **request**: payments keep going to the verified account.
- **The associate confirms first** — even when they asked for it themselves.
  They get the "your bank details changed" e-mail and a bar on every portal
  page ("New bank details are waiting for your confirmation … Review now").
  The confirm page shows the current and the new account side by side; they
  re-type the **last 4 characters of the new account** (letters or digits — an IBAN may end in letters), click **E-mail me a
  code**, enter the **6-digit code** sent to their **registered e-mail**
  (valid 10 minutes) and tick "These are my bank details and I want my
  commission paid to them" → **Confirm new bank details**.
- **"This is not me — cancel it"** cancels the change at once and alerts
  the MD and Finance (in the app and by e-mail) — treat it as possible
  fraud: find out who entered the details.
- **No answer in 7 days**: the change is cancelled by itself and the old
  account stays. Staff see "Waiting for the associate — ends <date>" and a
  **Remind associate** button (the e-mail again).
- **Verify only after the confirmation.** One person (default setting), who
  is **not** the person who entered the details, ticks **at least two** of
  "How did you check it?": matches the bank proof on file / called the
  associate on their registered phone and they confirmed the last 4 digits /
  test payment of ₹1 / USD 1 received in the right name (with its bank
  reference). A note is optional. With the setting **Two people**: a first
  check (with the ticks), then Verify by a different person.
- **MD and ED may verify details they entered themselves**, with a reason
  (Users & roles › Self-approval rules › Bank details). Everyone else sees "Someone
  else must verify details you entered."
- Then the account is used after the waiting days: a **first** account at
  once (0 days), a **changed** account after 15 days (both settings 0–90).
  Until then payments go to the old account. The associate is e-mailed at
  each step. **Reject** with a reason. The e-mails say where payments go meanwhile (QA Round 8,
  R8-N01): "Payments keep going to your verified account (••••1234)." when
  a verified account is in use, otherwise "No payment can be made until
  new bank details are verified." The reason is shown with one full stop,
  e.g. "Your new bank details (HDFC Bank ••••3333) were not accepted:
  Account holder name does not match the PAN. No payment can be made until
  new bank details are verified."
- The number is stored encrypted and shown ••••1234; **Show full number**
  is Finance / MD only and recorded in the audit log.

## The associate's page (staff)

**Layout (D-468, 4 Dec 2026).** At the top: name, number, status and the buttons (All associates, Edit
details, View their portal, **Change status**, Price access). For an Invited associate, **Next step to make
the associate Active** lists each KYC item and the signed agreement with ✓ / ✗ — "check it" and "send it to his
portal" are links to the place to act; "waiting for the associate" is not. Then five key facts (Commission, KYC,
Agreement, Bank details, Clients · orders), each opening its tab; a gold border means something waits for
you. Below, tabs: **Overview** (profile, change status, and "Waiting for you": documents to check, bank
details to verify, an unanswered message, an agreement ready to send) · **KYC & documents** · **Commission &
agreement** · **Clients & links** · **Orders & payouts** · **Bank** · **Portal & access** · **Messages &
history**. A red number on a tab counts what waits there. A link to a part of the page (e.g. after a save,
`/associates/12#documents`) opens its tab.

Profile and agreement · Change status · Portal and personal code (send /
resend access, switch off, set a new code) · **View their portal
(read-only)** — staff see exactly what the associate sees; nothing can be
submitted · Clients introduced · Invitation links · Orders and commission ·
Payouts (due date, payout run, GST; hold with reason, release, take back for fraud or breach) · Bank details · Documents ·
Messages (the associate writes to their relationship manager; replies are
e-mailed) · History (nobody can edit it).

## Brands for divisions (owner decision 25–26 Nov 2026, D-431)

A **brand** is the name of one of our divisions as associates see it — the
name only (no logo), with the line under it, e.g. "a division of NexaCrest
International Private Limited". It is for **associates only**. Buyers never
see a brand: their form, e-mails, documents and portal always say NexaCrest,
because every sale is made by NexaCrest International Private Limited.

**Admin › Brands** (`/admin/brands`):

1. The MD or Admin (permission "Manage divisions") adds a brand: name, the
   line under it, the **login address code** (e.g. `stone` gives the login
   page `/associate/login/stone`), products, website, e-mail shown to
   associates, status (Active / Planned / Not used).
2. Open the brand › **Rules**. The MD or ED ("Manage associate rules")
   either clicks **Copy all company settings** and then changes only what
   this brand needs, or fills in only the rules that differ. An **empty**
   rule follows the company setting (Associates › Settings and Admin ›
   Pricing), also when that changes later. A copied value is a fixed copy.
   **Clear all (follow company)** empties every rule. Every change needs a
   reason (10–300 characters), kept in the Audit Log.
   Rules a brand can set: minimum order value that earns and counts as a
   step, same-client days, commission in the client's price (and its fixed
   %), price requests per day, how long a price stays valid.
3. **Ladder**: empty = the company ladder; or set the brand's own steps
   (with a reason). "Use the company ladder" goes back.
4. Always the same for every brand (set only in Associates › Settings):
   payout run and day, cut-off day, waiting days, Sunday/holiday rule, TDS,
   KYC and video KYC, bank checks, payout abroad.

Which rule applies to an associate: **their own** value (set on the
associate page) first, then their **brand's**, then the **company's**. A
changed rule applies to new orders; an order keeps the rules it had at its
Proforma Invoice.

**One associate = one brand.** A registration link can be made for a brand
(Associates › Registrations › "Brand the applicant joins"); the person
accepted from it gets that brand. Only the MD / Admin ("Manage divisions")
can move an associate to another brand: associate page › Profile › Brand ›
**Change brand**, with a reason. No brand = NexaCrest, exactly as before.
The Associates list and board show a **Brand** column / line and a Brand
filter; the Associates report and Incentive Payouts can be filtered by
brand.

**What a branded associate sees:** the login page with the brand name
(through the brand's login address, remembered by their browser), the
brand name and its line at the top of every portal page, and at the bottom
"… is a division of NexaCrest International Private Limited. Your agreement
and your payments are with NexaCrest International Private Limited." Their
e-mails carry the brand name and end with the same line. Agreements,
payment advices and personal codes (NXA-…) stay NexaCrest.

**Every associate** (with or without a brand) sees on Home and My clients:
"When you talk to buyers, introduce NexaCrest International. Prices and
documents always come from NexaCrest. Never tell a buyer about your
commission."

**Brand managers (owner decision 26 Nov 2026, D-432).** A staff member can
look after one brand only — for example a StoneCrest manager. The MD or
Admin opens **Admin › Users › (the person) › Brand** and chooses the brand
(empty = all brands, as before). From then on that person:

- sees only their brand's associates (list, board, associate pages,
  registrations, price requests, Associates report, and their brand's
  lines in Incentive Payouts), and only their brand in Admin › Brands;
- sees only their brand's associates in the Incentive & Commission
  Register, a person's statement and the owed / to-pay reports, and only
  their brand's associate agreements in the Agreements register (another
  brand's associate opened by link shows "Not found.") — QA Round 11;
- can change their brand's rules and ladder and their associates' own
  rules if they have "Manage associate rules" — always with a reason;
- gets their brand automatically on associates and registration links
  they create;
- can never see another brand, change brand details, add a brand, move an
  associate to another brand, or change a company-wide setting
  (Associates › Settings, access levels, commission levels and ladder,
  the client-price rule, registration settings). Those stay with the MD
  and the staff who look after all brands.

Orders, clients and buyers are not affected.

**Buyer links keep a clean address bar.** When a buyer opens the
associate's link (`/quotation-details?code=…` or `?inv=…`), the form opens
at plain `/quotation-details`; the associate stays attached behind the
scenes. Old links keep working.

## Report

**Associates › Report** (`/reports/associates`), per financial year:
performance per associate (clients, orders, FOB value, paid, TDS, waiting),
commission waiting (ageing, with holds) and the **TDS register** (paid on,
PAN, order, paid, TDS, bank reference); each as CSV. **By quarter, with
challans →** opens `/associates/tds` (D-235).

## The associate portal (what the associate does)

1. Open the e-mailed link, set a password (10+ characters, letters and
   digits; enter it twice).
2. Log in at `/associate/login` with e-mail and password, then the 6-digit
   code e-mailed each time. Five wrong passwords lock the login for 15
   minutes.
3. **Home** (redesigned 4 Dec 2026, D-467): at the top a **To do** box —
   each item with its button: *Complete your profile and documents*, *Sign
   your agreement*, *Add your bank details* (once active, before the first
   payment), *<company> has not confirmed their e-mail yet* — and an
   **Invite a client** box with **Invite clients** (up to 10 buyers at once, D-480; D-479: no
   personal code or quotation link to share). Below: commission totals — **Earned in the last N months**, **Waiting
   to be paid**, **Paid in the last N months**, **On hold** (N is the
   "Commission period shown to associates" setting, default 12) — latest
   orders (with a small bar showing where each order is in the 9 stages) and
   the latest 5 notices (**All notices** shows the rest). Lines written for
   NexaCrest staff (e.g. "Set-password link e-mailed", "Associate registered
   by …", "Reminder sent") are not shown as notices. "Earned" counts commission by its incentive month;
   "Paid" counts what was paid out (after TDS) by the payment date; "Waiting"
   and "On hold" are everything still unpaid, whatever its month. The portal
   never shows a count or total of orders or of business (owner rule, D-263).
   On an order sold below its normal price, the order page shows **This order's price and your
   commission**: the normal and the agreed price per line and his commission at each (D-441).
4. **My clients** (D-467: tiles *Your clients*, *Waiting for the buyer*,
   *Registration ends soon*, then four tabs — **My clients** (the stuck
   requests first, with their buttons, then the registered clients; each
   order number opens the order), **Invite a client**, **Links and
   requests**): create a buyer registration link for each buyer (D-479: no
   "My code" tab, no quotation link), registered clients with how they came ("came via"),
   their orders (only when the level shows orders), protection and
   certificate, links and codes used.
5. **Catalogue and price requests** (D-255, 5 Nov 2026 — replaces the P3
   "Your price range" page and its acknowledgement): the catalogue lists the
   products in the categories and forms NexaCrest opened to the associate —
   name, description, forms and finishes, with **no prices, supplier names or
   quarry locations**. **Get price** on a product shows only that product's
   options (grade, thickness, finish, size, edge, quantity, packing, treatment,
   calibration). The answer comes at once: request number **PR-YY-DD-NNNN**,
   the **quote price** and the **lowest price they may agree** at their own
   commission level, in the right unit (per CBM from 50 mm, with an ≈ per-SQM
   figure for comparison), what each option did to the price, separate
   charges (edge work per running metre, A-frame per container), and the date
   it is **valid until** (30 days, the same as the Quotation, D-437; setting). At most **10 automatic requests a
   day** (setting; the MD can give one associate another limit). Ticking
   **The buyer needs something not listed here** (with a note of at least 10
   characters), an unlisted thickness of 50 mm or more, or a product without
   a price set yet (not configured) sends the request to our team: priced within **24 hours**,
   not counted toward the daily limit; the associate is told in the portal and
   by e-mail when it is priced. Prices are shown on screen only (no download
   or export) and every request is logged. Cost is never shown. The answer
   also lists their own quote and lowest price **per CBM, per SQM and per
   SQFT** at the requested thickness — their level only (D-339).

   Staff side: **Associates › Price requests** (MD, ED — view the price
   build-up or manage pricing) lists every request, manual ones waiting first
   with their due time; **Price it** (MD — manage pricing) enters the quote,
   lowest price, unit and a note. Below it, **Requests and orders — last 90
   days** per associate, with a red badge when 20 or more prices were asked
   and no order came. This page is a work queue (like Registrations), so it
   has no Kanban board. **Associates › an associate › Price access** (MD) sets
   the categories and forms they may price, and their own daily limit and
   validity (empty = the global value). On an order for that associate's
   buyer, staff can type the **price request number** in "Add a product line":
   the line takes the request's product, options, price and unit, the order
   check uses the request's prices, and the request shows "Became an order".
6. **Orders** (with the per-order commission statement), **Commission** (the
   last N months plus anything still unpaid; statement, invoice upload per payout, tax
   certificates), **Messages**, **My profile** (D-467: a **Getting started**
   checklist — 1 Your details, 2 ID and address proof, 3 Video KYC, 4 Sign the
   agreement, 5 Bank details, "N of 5 done" — while anything is open; then the
   tabs **My details** (contact and tax details), **Documents** (each document
   row says what it is and how to give it, with its own **Upload** /
   **Record or upload video** button that picks the document in the upload
   form), **Agreement**, **Bank details** and **How commission works**). A
   red number on a tab counts what is still open there. A link such as
   `/associate/profile#kyc` opens that tab. The menu marks the page you are on.

## A buyer never sees an error from a link (owner decision 4 Nov 2026, A6)

When a buyer opens the quotation form with an associate link that cannot be
used, the form simply opens as for any direct buyer — no message, no hint.
This covers an unknown, expired or already-used link, and an associate who
is suspended or whose agreement has ended. The buyer registers as a direct
buyer. (D-479: an associate code in an address is simply ignored.)

On **Quotation Intake Review** the request then carries a warning line such
as "Invitation link … given but not applied: the link expired or was already
used". Decide as usual: accept as a direct client, or — if the associate should
get the client — link the client to the associate afterwards from the
associate's page (Link a client already on file).

## Names used for the links (owner decision 4 Nov 2026, D-250)

To end the "portal link" confusion the screens, e-mails and messages use:

- **Set-password link** — the associate's own one-use link (72 hours) to set
  the password of their portal (staff button: *Send set-password link*; the
  link is also shown with **Copy**, D-282). The **login page** itself is
  always `/associate/login` (shown with Copy on the associate page); there
  the associate can use **Forgot password?** to get a new link by e-mail.
- **Buyer registration link** — `…/invite/<token>`, made by the associate for
  one buyer (one registration, 30 days).
- **Associate registration link** — `…/associate-register/<token>`, made by
  NexaCrest for a person who wants to become an associate (D-253).

## Documents, numbers and KYC (owner decisions 4 Nov 2026, D-251 and D-252)

Every associate document has a **document number / reference**, checked by
kind in the browser and on the server: PAN `ABCDE1234F`; **Aadhaar card —
only the last 4 digits are kept, shown as "XXXX XXXX 1234"; a full Aadhaar
number is refused**; an **ID document**: first choose its type — Passport,
National ID card, Residence permit or Driving licence — then its number,
up to 40 characters — letters, digits, spaces and signs such as - / . # ( )
(not < or >) (D-502, 5 Dec 2026; was 5–30 under D-290); GSTIN 15 characters;
anything else up to 50 characters. A number may be left empty: when the
document is on file without its number (or with "NOT-AVAILABLE"), the
agreement prints "<document> — copy provided, number not available"
(ID document, Aadhaar, PAN card, GST certificate). Only a missing document
stops the agreement (D-502).

The **KYC checklist** on the associate's page (staff) and in the portal
(My profile): India — PAN card, **ID proof** (Aadhaar card, passport or
another ID document), **Address proof**, bank proof (cancelled cheque or
statement), and the GST certificate when they have a GSTIN; abroad — **ID
proof** (passport, national ID card, residence permit or driving licence),
**Address proof** — and video KYC in both. The signed agreement is **not**
part of KYC (D-459, below), nor are bank proof and bank details (D-462): he may
give those later, but no payout is made until his bank proof is accepted and
his bank details are confirmed and verified.
**ID proof and address proof are separate items, each checked on its own**
(D-290). If one document shows both (e.g. a passport with the current
address), it is uploaded twice — once as "ID document", once as "Address
proof"; the app names the files "ID proof — <name> — <date>" and "Address
proof — <name> — <date>". There is no "use the same file" button.
Associates already accepted on 11 Nov 2026 have **60 days** to add their
address proof; after that their payouts wait until it is accepted (the date
shows on their page and in the portal).
**Live video KYC (D-417, 25 Nov 2026)** is one more item, in India and abroad.
It is not a document: a member of staff with **Manage associates** has a short
live video call with the associate, who holds up the ID proof and the address
proof so that both are clearly readable. On the associate's page, under *KYC
and documents*, staff enter the date of the call and what was seen (10–300
characters, e.g. "Passport and electricity bill shown clearly; name and
address match") and press **Record video KYC**. You may also attach the recording or screenshots of
the call (optional; MP4, MOV, WEBM, 3GP, JPG, PNG or PDF, up to 25 MB): the file
is kept with the KYC documents, only staff with Manage associates or Manage
associate bank can open it, and the associate never sees it. The item then shows *Done* with the date and who saw it; it can
be recorded again (both records are in the audit log). Associates who already
had an account on the day this was added have **60 days** before their payouts
wait for it (the date shows on their page and in the portal); new associates
need it before their first payout.

**Light start — what is needed when (D-504, 5 Dec 2026; changes D-459).**
*To start* (at registration, before his agreement): his phone, his address,
in India his PAN (and GSTIN if registered), his **ID proof** and his
**address proof**. A new (Invited) associate who logs in first sees
**Finish your registration**: one page for his details and the two proofs
(a tick box "My ID proof also shows my address" uses the ID file for both),
then **Send for checking**; "Save and finish later" and "Look around first"
let him come back. Staff may instead enter his details and upload his two
proofs on his page — the registration page then does not show. Once you
accept the two proofs, his agreement can be generated and made available;
when it is signed by both he is **Active** and can invite buyers.
*Before his first payout*: **bank proof**, **video KYC**, and in India his
**PAN card** and **GST certificate** (if registered). Payouts are held until
these are accepted; his commission is recorded from his first order. Both
groups show as two headings in the checklist, on his page and in his portal.
On **Add associate**, the old "Agreement signed on / ends on / signed copy"
fields sit in a closed fold "Already signed a paper agreement before the
app?" — only for an associate who already has a paper agreement.

**From KYC to Active — the signed agreement (D-459, 4 Dec 2026).**
1. The associate registers and uploads his KYC (no agreement yet).
2. You accept every KYC item (bank details may come later, D-462). His page then says
   *KYC complete — set his commission and send him the agreement to sign*.
3. The MD / ED sets his commission and, under **Generate agreement**, chooses
   wet ink or the seal and signature images and PDF or Word (the document is
   the Agreement; "Make an Addendum instead" for an Option 1 associate who
   signed the earlier agreement, D-518), and
   presses **Generate** (the copy is kept and downloads; since D-517 there is
   no step 4 "Then"), then **Make available to the associate** on it (offered
   only once KYC is complete). He is told by e-mail and in the portal.
4. In his portal (*My profile → My agreement*) he downloads it, signs
   every page (D-475, D-500), scans it into one PDF and uploads it as **Signed
   agreement**.
5. You accept the signed copy in *All documents*. With KYC complete he becomes
   **Active by himself** (Audit Log, e-mail to
   him); only then can he invite buyers (buyer registration links). Before that, a link a buyer uses is not applied
   ("the associate is not active yet" on Quotation Intake Review) and the
   buyer sees no error. **Change status → Active** by hand is refused for an
   Invited associate until all of this is done (the message lists what is
   missing).
Associates already Active stay Active; payouts still wait for an accepted
signed agreement, as before (a signed agreement NexaCrest put on the record
counts). *Signed agreement:* on his page shows where it stands.

**Quotation requests from an associate's buyer (D-463, 4 Dec 2026).** The
buyer only fills in the form — no code. The request appears at once in
*Clients › Quotation requests* and you are notified. If the buyer has not
clicked the confirm link in our e-mail, you can still accept: call or e-mail
the buyer, tick **"I confirmed this buyer by phone / e-mail reply"**, say how
(e.g. "Called +44 20 …, spoke to the buyer") and accept. If the associate
corrected the buyer's e-mail, always confirm the buyer yourself first. When two
associates bring the same company, the request sent first counts.
In his portal the associate sees each client's status and can resend the
confirmation e-mail, correct the buyer's e-mail, send a new link, or **ask
NexaCrest** — that arrives as a Message (a reminder is marked URGENT); please
answer it in Messages.

**Required details (D-461, 4 Dec 2026).** The registration form asks for the
associate's full address (required). When you add or edit an associate,
Country, E-mail and Phone are required. The Address is optional when you add
him — type it only if you know it; he gives it himself at registration, and
his agreement cannot be generated until it is there. Once an address is
saved it cannot be cleared on Edit (D-505, 5 Dec 2026). In his portal he cannot save
his profile without his phone and address. These are the details his
agreement needs.

**The associate may upload without the number (D-464, 4 Dec 2026).** The
number / reference is optional when he uploads, also for an ID document. If it
is missing, read it from the uploaded document and add it as below — the
agreement needs the ID number.

**Correcting a document's number (4 Dec 2026).** If the associate uploaded a
document without its number, or with a wrong one, open *KYC and documents →
All documents* on his page and press **Add number** (or **Edit**) beside it:
enter the number (for an ID document also choose its type) and **Save**. The
same checks apply as for an upload (Aadhaar: last 4 digits only), the Audit
Log keeps the old and new value, and the agreement uses the new number at
once. Bank proof, commission invoices, Form 16A / 15CA / 15CB and the video
cannot be changed here. His other details (address, phone, country, PAN,
GSTIN, Tax ID …) are corrected with **Edit associate**; bank details only
through the bank details flow.

**Removing a wrong upload (D-458, 4 Dec 2026).** In his portal the associate
sees a **Remove** button next to a document he uploaded that NexaCrest has not
yet accepted or rejected (not a commission invoice); after "Are you sure?" it
is no longer listed on his page or yours and cannot be accepted. The file is
kept and the Audit Log shows the removal (`ASSOCIATE_DOCUMENT_REMOVED`). Once
you have accepted or rejected a document, or when NexaCrest uploaded it, it
stays — he uploads a new one instead.

**Video KYC recorded by the associate (D-456, 4 Dec 2026).** The associate
normally records the video himself — no call needed. In his portal (*My
profile → My documents*) he chooses **Video KYC (recorded video)** in the
Document list; the portal then shows his **one-time code** (4 digits, valid
7 days) and the steps: sit in good light facing the camera; say "My name is
…, today is …, my code is …, I am an associate of NexaCrest"; hold the ID
document next to his face and then close to the camera (3 seconds); hold the
address proof close to the camera (3 seconds); say "I confirm the documents I
uploaded are mine and true"; upload the video (MP4, MOV or WebM, up to
50 MB). A code that has run out is refused, and a new code is made after
each upload. The video appears in *All documents* on his page as **Video KYC
(recorded video)**, from Associate, with "Code …" as its reference. Before
choosing **Accept**, check: his face matches the photo on the ID proof; the
name and number match the uploaded ID proof; the address proof matches; he
says the code and the date; it is one continuous recording. Accepting it
completes the Video KYC item (shown *Done*); **Reject** needs a reason, which
he sees, and he records again with a new code. A live call (above) stays
possible at any time, and an associate whose call is already recorded stays
*Done* — he may still upload a recorded video so that a file is kept.

The associate's **bank details** form in the portal says why we ask (D-418):
so the commission goes into the right account in their own name, so nobody
can redirect their money, and because tax and foreign-payment rules require
it; only the accounts team sees the details; the account number is stored
encrypted and shown elsewhere only as its last 4 digits.

Each item is *Not uploaded yet*, *Pending*, *Accepted* or *Rejected* (with the
reason). Staff with **Manage associates** accept or reject each document
(a reason of at least 10 characters is needed to reject; the associate is
told and uploads it again). Staff are notified of every upload. Every review
is in the audit log.

**Commission cannot be marked paid until every KYC item is accepted** — the
payout shows "The associate's KYC is not complete — still to be accepted: …".
Activation of the associate stays as before.

## Associate self-registration (owner decision 4 Nov 2026, D-253)

1. **Associates › Registrations → Create link** (Manage associates). The
   associate registration link is valid for 7 days (setting on the same
   page) and for one registration. Copy it and send it.
2. The person fills in a short form: name, e-mail (their future login),
   phone, based in India or abroad, country, city, and a consent tick. An
   expired, used or cancelled link shows "This link is no longer open" —
   never an error code. Too many tries from one connection are slowed down.
3. Staff are notified; the registration waits under **Registrations**.
   **Accept** creates the associate (status *Invited*, INR for India, USD
   abroad) and e-mails the set-password link (always sent — a MUST e-mail;
   valid 72 hours, works once; the e-mail also gives the permanent login
   page). The screen says whether the e-mail really went out and shows the
   link with **Copy**, so you can also send it by WhatsApp. **Reject** needs
   a reason (10–300 characters), which is e-mailed to the person (the screen
   says if it was not).
4. After the first login the associate completes the profile (address, PAN,
   GSTIN), bank details and KYC documents; the portal home reminds them
   until everything is in and accepted.

## Personal code (D-254 changed by D-479, 4 Dec 2026)

The code is no longer changed — by him or by staff — because it no longer
registers buyers: it is only his reference on the agreement. To give him a
client already on file, use **Link a client already on file** (Clients &
links, with a reason).

## TDS never more than the payout (QA batch 4, MON-1 — 5 Nov 2026)

When a payout takes the associate's year past the TDS threshold, the
catch-up TDS on the earlier payments can be larger than the payout itself
(for example 20% without a verified PAN). The app now keeps back at most the
whole payout — the payout can be recorded with **net ₹0, settled by TDS** —
and carries the rest of the TDS to the associate's **next payout in the same
financial year**. The payout's TDS note says how much was carried
("capped at the payout; ₹X TDS carried to the next payout"), and the next
payout's TDS includes it ("includes ₹X TDS carried from an earlier payout").
If Accounts changes the TDS by hand (with a reason), nothing is carried.

## Access levels — what each associate sees (owner decision 6 Nov 2026, D-261)

A new associate does not get the whole portal at once. The MD decides how much each associate sees, and opens more as their track record grows.

**The levels**
- **Starter** — the level every associate added from now on starts on. They see their profile, bank and agreement; their clients; those clients' orders and the stage each is at; their commission per order (the amount only, not the %); registration links and their personal code; messages; TDS certificates. No prices, no catalogue and no quoting.
- **Quoting** — Starter plus the catalogue and **Get price** (only for the categories opened on Price access), price requests ("Other"), the order value (FOB), the commission % and the commission statement download.
- **Full** — the whole portal, including order amounts in notices and e-mails. Every associate who was set up before 6 Nov 2026 is on Full, so nothing changed for them.
- **Custom** — the MD ticks features one by one for this associate only.

**Changing an associate's level (MD, ED, Manage associate rules)** — open the associate, go to **Portal access**, choose the level (or Custom and the ticks), give the reason (at least 10 characters) and save. The history under the card shows who changed what, when and why. Other staff see the card greyed out.

**Changing what a level shows (MD, ED, Manage associate rules)** — **Associates › Access levels** has one row per feature and a tick for Starter, Quoting and Full. A change applies to every associate on that level at once; an associate on Custom keeps their own ticks. A reason is needed, every change is logged, and **Restore recommended defaults** puts the starting ticks back (the browser asks "Put the recommended defaults back for all three levels?" first; Cancel changes nothing). "Show FOB order value" is off for Starter by default.

**When to open more** — the associate page has a **Track record** panel: clients brought in, orders, order value, and orders completed and fully paid. After **3** completed, fully paid orders (a setting) "Ready for the Quoting level?" shows on the associate page and on the dashboard of everyone with **Manage associates** (D-263). Nothing upgrades by itself: change the level, or click **Not yet** and you are asked again after their next completed, fully paid order.

**What the associate sees when something is hidden** — the menu does not show it, and if they open it anyway (for example an old bookmark) they get "This page is not open for your account" — please contact NexaCrest. The order value and the % are taken out on the server, not just hidden on the screen, and amounts (and the %) are blanked in their notices and e-mails where their level does not show them.

**Never shown to an associate, at any level (owner rule, D-263, 6 Nov 2026)** — a count or total of their orders or of their business; the running number of their counting orders and the ₹ threshold behind the ladder; the name of a commission level or its band (only the rate, and only with "Show commission %"); the FOB in a "commission earned" notice unless "Show FOB order value" is on. The number of clients they brought in is shown.

Cost, margin, supplier prices and CAFIN are never shown to an associate at any level.
