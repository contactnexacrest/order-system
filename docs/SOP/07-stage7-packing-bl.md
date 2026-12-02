# Stage 7 — Packing & BL Instruction

## What this stage is for

Recording exactly what was physically packed and shipped (crate-by-crate),
capturing the vessel/shipping details, and confirming the Bill of Lading
(BL) once the vessel actually departs — the point at which the goods are
formally handed to the carrier.

This is the stage where **FOB and CFR/CIF orders converge again** — whichever
path an order took through Stage 5/6, they arrive here identically.

## The system does this automatically

- **The shortfall tolerance check runs automatically.** The moment staff
  open this section, the system already knows the ordered quantity (from
  the order's product lines) and the tolerance percentage — the one kept
  with the order when its PI was approved (owner decision D-262), or the
  configured setting for an order whose PI is not approved yet — and
  computes the shortfall live as staff enter the actual quantity packed —
  staff never calculate this by hand:

  ![Packing section — ordered quantity and tolerance shown automatically](./images/s7_packing_before.png)

- If the shortfall comes out **within tolerance**, nothing further is
  required. If it's **over tolerance**, the system blocks proceeding until
  the buyer's written approval of that shortfall is uploaded as evidence —
  this is a hard rule, not a warning.

## What staff do

On the order page this is **Step 10 · Packing & BL Instruction** (section
**C · Shipment & Balance**). It opens with the **Compliance — before
shipment** card (Fumigation, Phytosanitary, Pre-Shipment Inspection by
default — see [Stage 9](./09-stage9-despatch-closure.md#compliance-checklist)),
which runs alongside and never locks anything. Then:

- **10a · Supplier Balance Paid** — paying the supplier's balance before
  packing; covered in [Chapter 5](./05-stage5-supplier-po.md).
- **10b · Save Packing & Crates**, **10c · Generate Packing List**,
  **10d · Save Shipping Details**, **10e · Generate BL Instruction Sheet**
  and **10f · Confirm BL Issued** — described below.

1. **Save Packing & Crates** (10b) — actual quantity packed (with its own unit,
   defaulting to the order's own product unit when the order has one
   comparable unit across its lines), crate count, weights, CBM, packing
   date, and a crate-by-crate breakdown (marks & numbers, dimensions,
   pieces, weight, HS code per crate). Each crate's **Product** is picked
   from this order's own product lines, and its **HS Code** comes from
   that product's record — it is shown read-only and can't be typed (the
   server sets it again on save, whatever the form sends). Once saved, **Generate Packing
   List** (10c) produces the PL document, which prints the quantity with its
   unit. On an order with the detailed product table (every order created
   since 12 Nov 2026, D-339) the PL prints that table without prices, its
   last column **Crates / Packages** listing the crates whose product is the
   line's. The PL prints the same annexure as the Commercial Invoice — the
   one chosen in Step 11a, or until then the default (Annexure B when it is
   included and filled in, otherwise Annexure A) (D-336, see
   [Chapter 8](./08-stage8-ci-balance.md)).
2. **Save Shipping Details** (10d) — shipping line, vessel name, voyage number,
   ETD/ETA, number of containers, container number(s), and seal number.
   Number of Containers is a simple count distinct from Container No. —
   it covers multi-container shipments (e.g. one product split across 2
   containers) without needing a structured per-product-line assignment;
   staff still record the actual container number(s) as free text:

   ![Shipping / Vessel Details form](./images/s7_shipping_bl_before.png)

   Right below this form, its own labeled **"BL Instruction Sheet"**
   section explains what the sheet covers and where each field on it comes
   from (shipper/consignee/notify party, shipment and container details
   from above, cargo description from the order's products, and the
   mandatory BL-type instruction from Settings) before offering **Generate
   BL Instruction Sheet** (10e), which produces the instruction document sent to
   the shipping line/forwarder telling them exactly how to issue the Bill
   of Lading. Anything left blank in Shipping/Packing above shows as "To Be
   Confirmed" on the generated sheet.

   Since owner decision D-380 (18 Nov 2026, confirmed twice) the sheet asks
   for the **ORIGINAL NEGOTIABLE BILL OF LADING — FULL SET**: No. of Original
   Copies reads "Full set as issued by the shipping line (the number is
   stated on the BL)", and the release line says "CHA to hand the full set of
   originals to NexaCrest only — never to the buyer or anyone else." It still
   says DO NOT ISSUE SEA WAYBILL OR EXPRESS BL, with 3 non-negotiable copies.

   The BL Type and BL Consignee Instruction rows only appear when the
   order's payment preset has **"Include BL Type / BL Consignee
   Instruction"** checked (Payment presets, under Settings › Lists) — some
   payment terms (e.g. balance paid before shipment) don't need NexaCrest
   to retain the BL as leverage, so that preset can have the checkbox
   unchecked and the sheet simply omits both rows for every order on it.
   Both seeded presets ship with it checked (unchanged behavior).
3. **CHA Draft BL Review** (at the top of 10f) — after the BL Instruction Sheet and packing
   list go out to the CHA, the draft Bill of Lading they send back for
   checking goes through its own review loop here, before the real BL is
   ever confirmed:

   - **Log Draft BL for Review** — upload the CHA's draft (PDF, Word, Excel, an image, an email or a zip — any common format). This
     starts a new, numbered round.
   - For that round, staff decide **Approve** or **Request Revision**
     (with notes explaining what needs to change). A revision request
     doesn't end the loop — the CHA's corrected draft gets logged as the
     *next* round, same as the first, and the cycle repeats until a
     round is actually approved.
   - **At most one round can be awaiting a decision at a time** — the
     upload form for a new round only appears once the current round has
     been approved or sent back for revision, so there's never ambiguity
     about which draft is the one actually under review.

   Every round stays on record (who uploaded it, when, its decision, and
   any revision notes), so the back-and-forth with the CHA over a
   tricky BL is never lost once it's resolved. This review loop is
   purely a staff/CHA back-and-forth with no gate of its own — it never
   blocks or is required for **Confirm BL Issued** below; it exists so
   mistakes get caught on a draft rather than on the BL the shipping
   line actually issues.
4. **Confirm BL Issued (unlocks Stage 8)** (10f) — once the shipping line
   actually issues the BL, staff type its **BL Number** and **BL Date**
   here, with an optional scanned-copy upload on the same form. **This is
   the action that passes Stage 7's gate.** It is refused until the
   Packing List is approved (buyer e-mails held) or sent (buyer e-mails sent), and the BL Instruction Sheet is approved — the message names
   whichever is outstanding. If the scanned copy isn't in hand yet,
   confirm with just the number and attach the copy afterward (**Attach
   Scanned BL Copy**, same step) once it arrives.
   **Destination as on the BL (D-441, 2 Dec 2026):** the same form asks for the **Country of discharge**,
   **Port of discharge** and **Consignee country** exactly as printed on the BL. If the country differs
   from the order's country of destination, the app shows a **warning only** — the BL is recorded, Stage 8
   unlocks and the associate's commission is paid as usual. The MD / ED are told; on the order page they may
   click **Keep the quoted price** (optional note) or re-price through a Products & prices amendment.

   **What the BL waits for (gap list G-1 / G-3, owner 1 Nov 2026).** The
   step also refuses, and says so above the form, while:
   - the order's balance is due **before shipment** (presets "Standard —
     New Buyer" and "Extended Terms — Before Shipment") and is not yet
     recorded and cleared — record and clear it in Steps 11c/11d, which
     open for these orders from Step 9 on, against the PI;
   - the order has a **Pre-Shipment Inspection** (its Compliance Checklist
     line is not marked not applicable) that is not recorded as
     **Passed** in Step 8a.

   A manager with **Override shipment gates** (MD, ED, Admin) sees a
   **Reason** box and can release the step with a written reason (at
   least 10 characters); the release is kept in the audit log and shown
   under the recorded BL ("Bill of Lading step released by … Reason: …").
   Post-BL and Letter of Credit orders do not wait for the balance.

   ![Confirm BL Issued form](./images/s7_bl_confirm_before.png)

Once confirmed:

![BL recorded](./images/s7_bl_recorded.png)

5. **Shipping Bill** (CA advice, 2026-10-29) — in the same step, below
   the BL: the customs **shipping bill number**, its **date** and the
   **customs exchange rate** printed on it (₹ for 1 unit of the order
   currency), then **Save Shipping Bill**. The Commercial Invoice and the Debit Note go to Zoho Books
   at this rate, so the GST return matches the shipping bill — they wait
   in the Zoho sync until it is recorded. It can be corrected later
   (**Update Shipping Bill**); an invoice already in Zoho Books keeps the
   rate it was sent at. Needs the shipping permission.

## What the client does (or doesn't)

Nothing at this stage — packing, vessel booking, and BL issuance are all
internal/carrier-side activities with no client-portal screen or action
involved. The buyer finds out what shipped and how only once the relevant
documents (Packing List, and later the scanned BL copy in Stage 8) are sent
to them.

## What happens next

Confirming the BL number passes Stage 7's gate and unlocks Stage 8:

![Stage tracker — Stage 7 passed, Stage 8 now in progress](./images/s7_stage_tracker_after.png)

See [Chapter 8](./08-stage8-ci-balance.md) for Commercial Invoice & Balance
Payment.
