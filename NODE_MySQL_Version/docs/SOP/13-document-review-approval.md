# Document Review & Approval

## What this module is for

Every generated document goes through the same lifecycle regardless of
which stage created it: **draft → in review → approved → sent** — and, if a
newer revision later gets approved, **superseded**. This chapter covers
that lifecycle in full — referenced from nearly every stage chapter earlier
in this document rather than repeated in each one.

The one rule stated in the [introduction](./00-introduction.md) is worth
repeating here: **a stage is complete only once its own document is
finished** (owner decision 2026-10-25). While document e-mails to buyers are held (Settings › E-mail: Testing mode, or the buyer *Documents* switch off), "finished" means **approved** — approval then counts as
sent, and staff send the PDF to the buyer themselves. While they are sent (the default), it means **sent** to the buyer through the app. Internal documents
(Supplier PO, BL Instruction Sheet) only need approval. So a document left
in draft or review holds up its own stage's gating action — the refusal
message names it.

On the order page, the **Document Review & Approval** section opens on
its own whenever the order has documents (and stays collapsed while it
has none). Its heading shows **"N need(s) action"** when a document is
waiting on someone — generated but no reviewer assigned yet, waiting for
approval, or (with buyer e-mails sent) approved but not yet sent to the
buyer — and each one is listed at the top of the section. Every
**Generate** button also says when that document already exists
("⚠ Already generated: REF Rev.N (status)"), so a duplicate isn't
created by accident.

## The system does this automatically

- A document is created as a **draft** the instant it's generated — nothing
  else needs to happen first.
- The moment every assigned reviewer has approved (and none have rejected),
  the system **automatically finalizes** the document: swaps the
  draft-watermarked PDF for the final one and flips its status to
  **approved** — there's no separate "finalize" button.
- **Only an approved (or already-sent) document can ever be sent to the
  buyer** — the send screen refuses anything still in draft or review.
- **The client only ever receives the final watermarked PDF** — never the
  DOCX, never a draft-watermarked copy, regardless of what's requested.
  This is enforced structurally in the send logic itself, not just hidden
  in the UI.
- **Only the latest revision of a document can ever be approved.** If a
  newer revision of the same document type was generated while an older
  one still had a reviewer assigned, that older review is refused outright
  — the message says a newer revision exists and points the reviewer at
  it. This closes the gap where a slow reviewer could approve a copy that
  was already out of date.
- **Approving a revision automatically invalidates every other revision of
  the same document, whatever that other revision's own status is.** The
  moment one revision finishes approval, every sibling revision of that
  same document type for that same order — approved, sent, still in draft,
  or still sitting with a reviewer who never got to it — flips to
  **superseded**. One already approved or sent is re-rendered with a
  bright red **"INVALID DOCUMENT — SUPERSEDED"** watermark in place of its
  old final one; a draft or still-under-review sibling is superseded the
  lighter way (status only, since nobody outside the company ever saw a
  "valid" copy of it to begin with) and simply disappears from its
  reviewer's **My Review Queue** — there's nothing left for them to act
  on, so it no longer sits there looking actionable when it isn't. Only
  one revision of a document type can ever be the valid one at a time; a
  superseded copy is never deleted (same soft-delete-only rule as every
  other generated file) but is unmistakable the moment anyone opens it.
  **The superseded and final copies show what was really issued (6 Nov
  2026, D-258):** they are drawn again from the data stored when that
  revision was made, with only the watermark changed — never from today's
  order data. (Revisions made before 6 Nov keep the older behaviour.)
- **A sent or superseded document cannot go back to review** (no new
  reviewers, no reject back to draft). An approved but unsent one still can.
- **The Word copy matches the PDF:** the same client revision label, the
  file name `… Rev.<client revision> (internal).docx`, and the same
  payment wording.
- **A buyer-facing document past its first issue is stamped with its own
  revision number.** From the second time a document type is actually sent
  to a buyer onward, its watermark carries "— REVISION 02" (etc.) alongside
  the draft/final text, so a printed or forwarded copy is never ambiguous
  about which revision it is even away from the system. The very first
  issue of a document carries no revision stamp — there's nothing yet to
  distinguish it from.


**Copies the app keeps (2 Nov 2026).** Each revision keeps its draft
(DRAFT watermark), its approved copy and, once a newer revision is
approved, a copy stamped "INVALID DOCUMENT — SUPERSEDED". The exact PDF the
buyer received is now marked *sent to client* — when it is e-mailed, when
approval counts as sent while e-mail is off, or when the buyer downloads it
from the client portal. Draft and never-sent copies can be removed after a
chosen number of days in **Settings › Document clean-up** (on by default since 11 Nov 2026, D-313: drafts 90 days after approval); anything sent to the client, the
current copy of every document and uploaded files are never removed. See
[Admin & Settings](./15-admin-settings.md).

## What staff do

### Everything waiting for you: the Approvals page (owner, 11 Nov 2026, D-310)

The menu shows **Approvals (n)** for everyone who approves something. It
opens one list of everything waiting for **you**, oldest first, with tabs:
**All · Prices · Payment terms · Documents · E-mails · Bank details · Other**
(amendments, cancellation requests, purchase approvals, short payments,
associate registrations, associate price requests, field-protection and
reorder requests). The Prices tab also shows the day's exchange rate when it
moved more than 2 % and waits for the MD's OK. Each row shows since when it waits, what it is, the order
or person, the details, and a button that opens the **exact place where it
is approved** — the approval itself is done there, as before.

- You see only what you may approve: the same permissions and Users & roles › Self-approval rules as the approval screen. Something you asked for
  yourself appears for someone else.
- Kanban users see the same rows as a board, one column per tab.
- The Dashboard's **My Approvals** shows *Prices waiting for my approval*,
  *Payment terms*, *Bank details to verify* and *Other approvals*, and the
  button **Open my approvals (n)**.
- On an order, a yellow bar at the very top says what on **this** order waits
  for you ("Waiting for your approval: line 2 — USD 320.00 / PCS is below the
  lowest price … ") with a button straight to it. Whoever asked sees "Line 2 —
  sent to the MD for approval on 11 Nov, 10:42 — waiting."
- Every approval e-mail ends with a link to the Approvals page.
- A payment that came in short: when you try to clear it without the
  *Approve short payment* right, it now goes to the managers' Approvals
  ("It now waits in Approvals for them."). It leaves the list once a manager
  clears it short with a reason, or the rest of the money is received.
- My Reviews and Email Approvals still work; Documents and E-mails on the
  Approvals page show the same items.

### Generating and tracking documents

Each document is generated from its own step on the order page (for
example Step 1a for the Quotation, Step 5c for the PI) — PDF always, plus
DOCX when that box is ticked. The **All Documents** table inside **Document
Review & Approval** (pinned above the order's sections) lists every
document generated so far with its own status:

![Documents table — multiple documents in various statuses](./images/review_documents_table.png)

A **draft** can be deleted (**Delete Draft**) if it was generated by
mistake — this only removes the draft; it never touches an approved or sent
document.

A document showing **INVALID — SUPERSEDED** (a red badge in this table, and
the same wording spelled out under Step 2 of that document's own review
panel below) has been automatically replaced by a newer approved revision
— it can no longer be sent, and its PDF now carries the INVALID DOCUMENT
watermark. Work from whichever revision of that type is still showing
**approved** or **sent** instead.

**Regenerating an earlier-stage document warns about downstream drift.**
Every document type's data is always a live read of the order at the
moment it's generated — nothing propagates automatically from an
earlier-stage document to a later one beyond a plain cross-reference
number (the PI cites the QT's reference, the OC cites the PI's). So if,
say, the Quotation (Stage 1) is regenerated after the Commercial Invoice
(Stage 8) already exists, the CI's already-rendered PDF still reflects
whatever was live when it was made — it does not silently pick up
whatever just changed on the QT. Nothing technically breaks, but the two
documents can now quietly disagree if a reviewer or the buyer compares
them. To flag this, regenerating (not first-generating) a document type
while a later-stage type already exists for the same order shows a
warning banner naming which later document(s) were built from the
older data, so staff know to check whether they need regenerating too.
This only fires on an actual revision — the first-ever generation of a
type, normal forward progress through the stages, never triggers it.

### Assigning reviewers

From the order page, staff assign one or more reviewers to a generated
document — this moves it from draft to **in review**. The person who
generated the document is left out of the reviewer list — a second pair
of eyes is the point of the review — unless **Users & roles › Self-approval rules** let their role review a document they generated (by default the
Managing Director and Executive Director). Then their name is in the list
with **(generated it — self-review)** after it (owner decisions 1 Nov
2026, D-221; QA Round 8). Each assigned
reviewer sees it in **My Review Queue** (`/reviews`):

**The CAFIN needs no review (owner decision 2 Dec 2026, D-449).** The CAFIN
is an internal document — it never goes to the client — so it is not listed
as waiting on someone, the order page shows a note instead of the Assign
Reviewers form, and assigning a reviewer to it is refused ("The CAFIN is an
internal document — it never goes to the client and needs no review").

![My Review Queue — a document pending this reviewer's decision](./images/review_queue.png)

**Approve** (with an optional comment) or **Reject** (a reason is
mandatory) — a reject sends the document back to **draft**, and the
original creator has to regenerate a fresh revision rather than edit the
rejected one in place.

### Sending to the buyer — a two-level approval

This applies while document e-mails to buyers are **sent** (Settings › E-mail). Once approved, **Send to Buyer
(deferred, 2-level approval)** — in the document's own review panel, under
**Send to Buyer** — opens a compose/preview screen. When the
document being sent has an obvious matching template (the normal case —
e.g. Order Confirmation matches the "Order Confirmation" template), that
template is pre-selected and its **exact** merged subject and body are
shown immediately, with no extra click needed:

![Send compose screen — exact preview of subject, body, and recipient](./images/review_send_compose.png)

**Send to Buyer is available for every customer-facing document type** —
Quotation, Proforma Invoice, Order Confirmation, Buyer PO Acceptance,
Commercial Invoice, Freight Debit Note, Packing List, Annexure A, and BL
Endorsement — driven by the document type's own category, not a
hand-maintained list, so a new document type added later is automatically
included (or excluded, for an internal/procurement type that must never
reach a buyer) with no extra configuration step. If a document type's
template hasn't been set up yet, the compose screen falls back to the
ordinary manual template picker below the preview instead of a pre-filled
one — staff can still select any existing template or ask an admin to add
a dedicated one from Email Templates in Settings.

**Submit for Level-2 Approval** doesn't send anything yet — it's Level 1.
A separate approver (anyone with the `approve_email_send` permission) has
to clear it from the **Email Send Approvals** queue (left menu **Approvals › E-mails**) before it goes out.
The person who requested the send can never approve it themselves, whatever
their role (owner decision 1 Nov 2026) — an e-mail to a buyer cannot be
called back.
That queue is the **E-mails** tab of the left menu's **Approvals** page (next to **Documents**, your document reviews), carrying a live count badge whenever something is
waiting — same pattern as Quotation Intake Review/PI Intake Review's own
badges, counting everything still in the deferred window (awaiting
approval, or already approved but not yet dispatched) so the number always
matches what's on the screen behind it. No badge means the queue is
genuinely empty; staff don't need to open the screen just to check. A
notification telling an approver a send is waiting links straight there. The screen shows each pending send as its
own card with the **exact** subject and body text that will go out
(`email_log.body_snapshot`, captured at Level 1 — never re-composed at
send time) plus a **View attachment** link that opens the real,
already-approved PDF the send will carry — the same file
`dispatch()` itself attaches, not a placeholder. An approver is never
asked to clear a send blind:

![Email Send Approvals — Level 2, with full preview + attachment link and Approve/Reject/Cancel actions](./images/review_email_approvals.png)

Even after Level-2 approval, the send can still be **cancelled** right up
until it actually goes out — this whole span (submitted → approved →
dispatched) is the "deferred send" window, giving staff a chance to catch a
mistake before it reaches the buyer. Once it's actually dispatched, nothing
here can pull it back.

Approving a send never makes it go out immediately by itself — it still
waits for its own `scheduled_at` time (or the next run of the dispatch
cron/background job, if scheduled for "now"). An already-approved row
still waiting in that window carries its own **Send Now** button, for
when staff genuinely want it out right away rather than waiting for
`scheduled_at` or the next job tick — it skips only the remaining TIME,
never the Level-2 approval step itself (a still-`pending_approval` row
has no Send Now button; it must be approved first). The queue itself
lists everything most-recently-requested first, so a fresh submission
never gets buried below older rows still waiting out their own schedule.

### Admin-configurable: turning sending off, or skipping Level 2

Two independent switches:

- **Testing mode / the "Documents" switch** (Settings › E-mail,
  D-280; replaced `mail_sending_enabled`) — testing mode holds every
  buyer and supplier e-mail (login codes and password links are never
  affected); the "Documents … — Buyer" switch holds document e-mails only.
  Testing mode is **on** in a fresh installation (owner decision D-347,
  12 Nov 2026) — switch it off on go-live day. While buyer document
  e-mails are held there is **no Send to Buyer**
  at all: a buyer-facing document counts as **sent the moment it is
  approved** (its panel says "Counted as sent on approval (document e-mails to the buyer are held) — send the PDF to the buyer yourself"), the OC acknowledgement clock
  starts at approval, and staff send the PDF themselves outside the app.
  Switch Testing mode off (with the Documents switch on) only once the SMTP server in `.env` works (use **Send Test Email** on Settings › Company).
  **What the switches cover (D-258, D-280):** every business e-mail — document mails, the buyer link mails, notifications, alerts and digests, portal invitations and supplier mails — goes through the one sender that obeys Settings › E-mail, Test Mode and the redirect. Testing mode holds only buyer and supplier e-mails; staff and associate e-mails follow their own switches; MUST e-mails (login codes, set-password and forgot-password links, the security alerts, the quotation verification code) are never held.
  The screen now says honestly whether an e-mail really went; while sending
  is off, the e-mail log keeps the full text so staff can send it
  themselves. A document already sent can be sent again without
  restarting the OC clock, and a missing attachment stops the send instead
  of sending without it.
- **`mail_approval_queue_enabled`** — on by default, preserving the two-level
  flow above exactly. Turned **off**, Level 1's submit button sends the
  email immediately instead of queuing it for a second approver — useful
  for a small team, or while testing, where waiting for a second person
  isn't practical. The email log still records the attempt either way, and
  a failed immediate attempt (e.g. SMTP still not configured) shows up as
  an error right away rather than silently sitting in the queue forever.

### Which settings a document prints (owner decision D-262, 6 Nov 2026)

Until an order's first PI is approved, its documents print today's settings (clauses,
tolerance, validity days, company details, category). From the moment the PI is approved,
every document of that order — including re-renders at approval, superseded copies,
amendments (AMD), the BL endorsement (BLE) and the CA internal annexure (CAFIN, which never
reaches the client) — prints the values kept with the order, so a later change in Admin
never changes a document of an order already agreed with the buyer. See
[Stage 3](./03-stage3-pi-advance.md) for what is kept and for the MD's
"Refresh company details on this order".

Domestic Trade, Import and Merchant Trade records keep the company details they were made
with in the same way: a Domestic Trade sale when its tax invoice number is fixed, an Import
shipment when its PO is generated, a Merchant Trade deal when its PO or sale invoice is
first generated. A Merchant Trade deal also keeps the RBI limits, the USD rate and the AD
bank's document checklist from the day it was created.

### Rebuilding a final or superseded copy (owner decision D-267, 7 Nov 2026)

The PDF and Word file of every document stay on the server as the original.
When a FINAL or SUPERSEDED copy has to be produced again, the app rebuilds it
from what was kept at the time — including the **exact** seal, signature,
logo and watermark images that were printed on it, which are kept once in a
permanent store that nobody can change or delete. Each image is checked
before use. If an image is missing or has changed, the rebuild **stops**
with a message naming the document and the image — it never prints a
different or newer seal or signature. If you see that message, do not try
again: tell the Admin (the original file of the document is still there).

### Prices on the documents after the Quotation (owner decision D-342, 12 Nov 2026)

The PI, Order Confirmation, Buyer PO and Commercial Invoice print the prices
fixed by the approved Quotation (or by an activated Products & prices
amendment). If a line's price is ever higher than that, the document is not
generated: "Line 2: USD 2,000.00 is higher than USD 1,950.00, the price the
buyer accepted in the approved Quotation — the Proforma Invoice cannot be
generated. Prices change only through an Amendment (Order page › Amendments ›
Products & prices)." After a Products & prices amendment the order page lists
which documents to generate again (SOP 10).

## Additional Documents (free-form attachments)

Separate from everything above — these are staff-uploaded extras that don't
fit any fixed document type and aren't part of the order progress chat
either. Both the order detail page and the client detail page carry their
own **Additional Documents** section (its own step-card on the order
page, Step 14, in section **E · After-Sales & Records**): a title
(required), optional notes, and a file. Typical use:
a buyer-supplied certificate template, a special packing instruction sheet,
a standing NDA on a client's own page. There's no approval workflow here —
whoever can edit the order/client (`manage_orders`) can add or remove one;
removing one only hides it (the file itself is never deleted from disk,
same as everywhere else in this app). Viewing and downloading the list
follows whatever permission already let you open that order/client page in
the first place — a read-only Viewer/Auditor can see and download these
too, just not add or remove them.

## What the client does (or doesn't)

Nothing in this workflow involves the buyer directly — they simply receive
the email once it clears both levels of approval and is actually sent (or, while buyer e-mails are held, the PDF staff send them themselves).
There's no visibility into drafts, review status, or pending approvals from
their side; they only ever see the final result in their portal's Documents
list (see [Client Portal](./12-client-portal.md)).

## What happens next

A finished document (approved, or sent while buyer e-mails are sent) lets
its own stage's gating action go through — see the "one rule" note above.
It also makes sure a document only reaches the buyer in a form that
reflects real, reviewed figures, which is the entire point of keeping
generation, review, and sending as three separate steps rather than one.
