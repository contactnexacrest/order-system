# Stage 6 — Freight Payment

## What this stage is for

Collecting the freight and insurance charges from the buyer on **CFR and
CIF orders only** — where NexaCrest arranges and pays the shipping line,
then recovers that cost from the buyer via a separate Debit Note. On an
FOB order this whole stage is irrelevant, since the buyer books and pays
for their own freight directly.

**Insurance is CIF only** (owner decision, QA Round 5, Q-R5-2). Under
Incoterms 2020 a CFR seller pays freight only and the buyer insures the
cargo. So on a CFR order the Insurance Amount box is not shown, the Debit
Note and its payment link ask for freight only, the Quotation and
Proforma Invoice print insurance as "NIL — buyer arranges insurance
(CFR)" and "Buyer's responsibility", and the Commercial Invoice says
"Freight" instead of "Freight & Insurance". An insurance figure stored on
a CFR order before this rule is ignored everywhere.

Two more texts follow the same rule (C-16, owner confirmed twice,
1 Nov 2026): the **Shipment Booking (CFR/CIF)** clause on the Quotation,
PI and OC asks for "full freight payment (and, for CIF orders, the
insurance premium)" before booking; and the **Buyer PO**'s Payment Terms
row (PDF and Word) ends "Freight & Insurance: invoiced separately by Debit
Note before shipment." on CIF, "Freight: invoiced separately by Debit Note
before shipment (insurance arranged by the buyer)." on CFR, and nothing on
FOB. Documents generated before the change keep their old text.

The internal code for this document type stays **FDN** (the reference
number's old `SC/FDN/…` pattern pre-dating this change, and some of this
chapter's own wording below, still say "Freight Debit Note"); the button
on the order page and the printed document's own title both say plain
**"Debit Note"**, since it's a buyer-facing paper and
"Freight" in the name was confusing it with a line item rather than the
document itself. New reference numbers generated after the rename use
`SC/DN/{YY}/{DDMM}{NNN}` instead of `SC/FDN/…`; a Debit Note generated
before the rename keeps its original `SC/FDN/…` reference — it is never
retroactively renumbered.

> This chapter uses a **second example order** (a CIF order to a Norwegian
> buyer) rather than the main running example — SC/ORD/2026/001-2 is on FOB
> terms, so Stage 6 auto-skips for it entirely (see the end of
> [Chapter 5](./05-stage5-supplier-po.md)). Everything else about this
> second order's journey through Stages 1–5 is identical to what the
> earlier chapters already covered.

## The system does this automatically

- **The FOB/CFR/CIF branch is decided automatically**, the instant Stage
  5's gate passes — staff never choose whether to skip this stage; the
  order's own Incoterm decides it. See [Chapter 5](./05-stage5-supplier-po.md)
  for the FOB skip path.
- Nothing else progresses without a staff action — there's no client
  involvement at this stage in either direction.

## What staff do

On a CFR/CIF order, Stage 6 unlocks as a normal stage once Stage 5 passes:

![Stage 6 section — unlocked, no freight terms recorded yet](./images/s6_before_terms.png)

On the order page this is **Step 9 · Freight Payment** (section **C ·
Shipment & Balance**), with four sub-steps: **9a** Save Freight Terms,
**9b** Generate Debit Note, **9c** Record Freight Remittance, **9d** Mark
Freight Cleared. On an FOB order Step 9 is shown greyed out as "Not
applicable — FOB".

**Save Freight Terms** (9a) records the rate NexaCrest actually agreed with the
shipping line/forwarder (confirmed freight rate, insurance amount on CIF
orders — the box is shown on CIF orders only) and the **Freight Forwarder**, chosen from the **Logistics
Partners** directory like the supplier in Step 7a comes from the
Suppliers directory (owner request 2026-10-27). The directory has a
**Freight Forwarder** service type for them (alongside CHA and
Transportation) — add one at Logistics Partners → Add Partner. Their name
and contact are copied onto the order when the terms are saved. The
drop-down starts on the partner already used on this order (owner request
2026-11-02): the forwarder already saved, else the one partner whose bills
are on the order (Logistics Partner Bills card), else — when several have
billed — the only one listed as a Freight Forwarder; the note
"Pre-selected: …" says so, and you can still pick another. This
is internal record-keeping only and doesn't pass any gate. **Generate
Debit Note** (9b) then produces the FDN — the actual invoice sent to the
buyer for these charges. Take it through [Document Review &
Approval](./13-document-review-approval.md): 9d is refused until the Debit
Note is approved (buyer e-mails held) or sent (buyer e-mails sent).

**Insurance on a CIF order is required at 9a (QA Round 11, 2 Dec 2026).**
The box starts with the order's calculated insurance (D-402) — change it to
the premium the insurer actually charged. It cannot be saved empty on a CIF
order ("Enter the insurance amount for this CIF order (0 if there is no
insurance) — the Freight Debit Note bills it to the buyer"). Type 0 if there
really is no insurance: a typed 0 is kept as 0 and a later freight change no
longer recalculates it (D-405), on both versions of the app.

**What the Debit Note says (D-406, 22 Nov 2026).** Order Reference shows
the **Freight Forwarder** you picked. The Insurance row's remark names the
cover on a CIF order (e.g. *ICC (A) incl. breakage, 110% of CIF value —
actual premium*), or *Buyer arranges insurance (CFR)*. Under the total, a
box **How this Debit Note fits your order** tells the buyer it is for
freight (and insurance on CIF) under the PI, and that the Commercial
Invoice will show it as paid — the invoice balance is for the goods (FOB
value) only. The Commercial Invoice names this Debit Note's number and
date by itself.

The Debit Note itself states payment is due within **3 Calendar Days**
of its own date (previously "3 working days" — every buyer payment
obligation across the system now counts in Calendar Days, not Working
Days, for consistency). The "by [date]" it prints is that date plus 3
calendar days, and the overdue-freight alert to MD/Admin fires the day
after it (it now really fires and shows on the dashboard panel — it finds
the latest issued Debit Note itself, counted from the date printed on it;
locked, cancelled and lost orders are left out; D-258, 6 Nov 2026) (owner decision 2026-10-28 — both used to count working days, so
the printed date could fall later than the 3 Calendar Days stated beside
it). Its GST/IGST line always reads "NIL — Freight
recovery is a pure cost reimbursement, not a taxable service supply." This
is a fixed, non-configurable statement, not a per-order choice — freight
recovery is never treated as a taxable service supply, so there is no
Freight Terms setting for it to depend on, and no internal CA guidance
text ever reaches a document the buyer actually sees.

Recording and clearing the payment itself follows the exact same
two-step pattern as the advance payment in Stage 3:

1. **Record Freight Remittance** (9c) — the amount, the date, the **INR
   credited by the bank (₹)** (the rate is worked out from it; optional
   **Bank's rate on the advice** with the ₹1 check, or **INR not known yet
   — enter the rate**; owner decision D-244, 4 Nov 2026 — see Stage 3) and
   the **Bank reference** (SWIFT / UTR; rule D-212) once the buyer's
   payment notification comes in, exactly as for the advance. Does not
   pass the gate yet:
   Above it the form shows, read-only, **Buyer to pay now** with the
   working (e.g. *Buyer to pay now: USD 8,500.00 (freight due USD 12,500.00
   − already received USD 4,000.00)*; owner request 3 Nov 2026).
   When the amount differs from what is still due, choose a reason under
   **"Why is it different?"** from the drop-down Admin keeps (or "Other —
   type the reason") — each reason is treated as bank charges deducted by
   the banks (counted as received in full; the charges become an order
   cost and go to Zoho Books with the payment at the next sync), buyer paid less, or buyer
   paid more — exactly as for the advance (Stage 3 SOP, Step 5d).
   The optional **Our bank's charges on this credit** field (our own bank's
   inward-remittance fee in rupees, incl. GST) is booked at once as an
   order cost "Bank Charges" — not sent to Zoho Books (the CA books bank
   charges from the bank statement).

   ![Stage 6 section — freight recorded, awaiting clearance](./images/s6_recorded_awaiting_clear.png)

2. **Mark Freight Cleared (unlocks Stage 7)** (9d) — only once the funds are
   verified against the actual bank statement, same caution as every other
   payment-clearing action in this system. **This is the action that passes
   Stage 6's gate.**

   ![Stage 6 section — freight payment cleared](./images/s6_cleared.png)

## Paying the logistics partners (CHA, transport, forwarder)

The **Logistics Partner Bills & Payments** card (in section C, alongside
Steps 9–11 — it never locks them) records what NexaCrest pays its own
logistics partners, as opposed to the freight the buyer pays NexaCrest.
It is shown to staff who may see logistics costs (**See logistics costs**)
or hold **Manage supplier payments** / **Order Financials**.

**Who does what (owner decision, 2 Nov 2026 — maker / checker):**

| | Logistics Executive / Manager / Director | Accounts / Finance / management |
|---|---|---|
| Add a bill (CHA, transport, forwarder — number, date, taxable, GST, the scan, proforma / tax invoice) | ✅ (**Add logistics partner bills**) | ✅ |
| Remove a bill that has no payment on it | ✅ | ✅ |
| See every bill and its status (paid / due / not a cost yet) | ✅ | ✅ |
| **Record the payment** (amount paid, UTR) | ❌ — the row says *"Accounts records the payment."* | ✅ (**Manage supplier payments**) |

Logistics gets the partner's bill first, so Logistics enters it; the person
who books a bill is not the one who pays it. Supplier (quarry / factory)
bills stay with Procurement and Finance as before. CHA/logistics payments
are made in India.

**+ Add a bill** — one row per bill from the partner (a partner doing both
CHA and transport can send one combined bill or separate bills):

- **Logistics partner** (from the Logistics Partners directory) and
  **For** — CHA charges, Transport, CHA + Transport (one bill), Ocean
  freight or Other;
- **Payment** — **Advance** (paid before the service) or **Final**
  (against the completed service) (owner decision 2026-10-27). Since
  3 Nov 2026 (D-243) the payment decides the bill type: **Advance** is
  always a **Proforma / advance request** and **Final** always the **Tax
  invoice / final bill** — the form picks the matching type as you choose
  (the other is greyed out), and a mismatch sent anyway is refused;
- **Bill type** (owner decision 2026-10-28, Option B) — **Proforma /
  advance request** (asks for money now — not a cost; enter the full
  charges and, in **Amount asked now**, the part asked for now) or **Tax
  invoice / final bill** (the cost). A tax invoice can be linked to an
  earlier proforma from the same partner, so what was paid on the
  proforma counts towards it and the proforma stops counting;
- bill number, bill date, taxable value, **GST rate (%)** — GST (₹) and
  the bill total fill in by themselves — the bill file and a note.
- **GST on this bill** (Transport bills only, CA advice 2026-10-29) —
  **Charged on the bill** (the usual case) or **Reverse charge — no GST on the bill**, for a road transporter whose bill
  shows no GST: then pick GST rate **0 %**. We pay the 5 % to the
  government ourselves and claim it back; Zoho Books books it that way
  (see CA-03). The bill shows "Reverse charge" in the list.

Each bill then gets the green **₹ Mark Paid** button (amount, date, mode,
UTR), exactly like the supplier bills in Steps 7e / 10a: prefilled with
what is still due, never more, and a bill can be paid in parts (**₹ Record
another payment**). Above the amount the form shows, read-only, **To pay
now** and how the app worked it out (owner request 3 Nov 2026), e.g.
*To pay now: ₹458,884.30 (bill total ₹655,549.00 − advance paid on proforma
CHA-PI ₹196,664.70)* — check it against what the partner asks for.

**When a bill can be paid:**

| Order | Advance bill | Final bill |
|---|---|---|
| CFR / CIF | any time | only after the buyer's Debit Note payment has cleared (**Step 9d**) |
| FOB | any time | any time |

Until 9d, a Final bill shows no Mark Paid and the card explains why;
Advance bills stay payable. Bills recorded before this choice existed
count as Final, and as tax invoices. The table tags each row **Advance**
or **Final** and **Proforma** or **Tax invoice**, and totals the cost
(tax invoices, plus what is paid on a proforma until its tax invoice
arrives), what is paid and what is still due — **Paid** counts every
payment towards the listed bills, including what was paid on a proforma
a tax invoice replaced, once (fixed 3 Nov 2026), and the row says
**Nothing due** when it is all paid. Every logistics bill flows into the
order's financials (Step 12) as logistics cost. When the Zoho Books
integration is on, each tax invoice also goes to Zoho Books as a bill and
each payment as a vendor payment (see [Zoho Books
Sync](./ca-03-zoho-sync.md#bills-vendor-payments-and-order-expenses-in-zoho-books-2026-10-29)).

### Step-by-step guide with screenshots

The **[Supplier & logistics partner payments — step by step](/help/supplier-logistics-payments#guide-c)**
page (linked as "How to fill this" on the Logistics Partner Bills card)
shows, with real screenshots: the CHA & transport advance proforma and its
payment, the final tax invoice that replaces it, the Step 9d rule for Final
bills on CFR/CIF orders, and the freight forwarder's ocean freight bill.
Owner request, 2 Nov 2026.

## What the client does (or doesn't)

The buyer pays the freight charge by wire transfer against the Debit Note.
The Debit Note email carries the **Payment Action Link** (see
[Chapter 3](./03-stage3-pi-advance.md#the-payment-action-link-owner-request-2026-10-27)),
where the buyer downloads the Debit Note and sends the payment screenshot
and transaction details; staff can also send the link from Step 9c. Staff
still verify against the bank statement and record it themselves.

## What happens next

Clearing the freight payment passes Stage 6's gate and unlocks Stage 7:

![Stage tracker — Stage 6 passed on this CIF order, Stage 7 now in progress](./images/s6_stage_tracker_after.png)

This is the same place the FOB path from Chapter 5 also arrives at — from
here on, FOB and CFR/CIF orders follow an identical process. See
[Chapter 7](./07-stage7-packing-bl.md) for Packing & BL Instruction.

## Paid in parts or short (gap list G-5, 1 Nov 2026)

If the buyer pays in more than one wire, record each one at Step 9c
(**Record Another … Receipt**); the card shows each receipt and **Due ·
received so far · still owed**. A payment cannot be cleared while money is
still owed, except by a manager with **Approve short payment**, who writes
the reason; the shortfall is then recorded as written off and shown on the
order. When it is written off, the manager also says **what the short is** — an agreed discount, a settled buyer claim, or not paid by the buyer (D-245 P3); this decides an associate's commission (chapter 24). See chapter 03, "Paid in parts", for the details.

To print or share it, the full **Supplier & Logistics Payments Guide** ([PDF](./guides/Supplier_and_Logistics_Payments_Guide.pdf) · [Word](./guides/Supplier_and_Logistics_Payments_Guide.docx)) is also in the app's Reference Library.
