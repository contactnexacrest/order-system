# Questions for the lawyer

**From:** the Managing Director, NexaCrest International Private Limited. **Prepared:** 6 Nov 2026.

NexaCrest exports natural stone and will soon sell other goods (for example engineering products). Our order system issues the quotation, proforma invoice, order confirmation, commercial invoice and supplier purchase order, each with our terms and conditions, and it pays commission to independent associates who bring us buyers. The system already follows the rules below. The agreements and the printed terms must say the same thing, so please review and draft as asked. The detailed change notes are in `docs/legal/D-245-lawyer-notes.md`; this pack lists what we need back from you.

For each question: **Today** is what the system does now; **Where** is what we change after your answer.

---

## A. Agreements (needed before the Export go-live)

**1. Associate agreement.** Please redraft the Associate agreement to match the change notes, sections 1, 2 and 2a: commission on the invoiced FOB of goods only; price requests instead of a price list; commission only after full payment; payment timing set by NexaCrest by written notice; no take-back after payment except fraud or breach; commission levels and the optional ladder; GST and TDS; 6-month buyer registration; the non-circumvention and price-confidentiality clause (24 months).
- Today: the system already calculates and pays this way.
- **Update 26 Nov 2026 (D-438):** we have now drafted it ourselves. Please **review** rather than redraft: Reference Library › "Associate Agreement — Commission Structure (Template)" (file `reference_templates/contract/NexaCrest_Associate_Agreement.docx`). Yellow [placeholders] are filled in per associate. Please check in particular: the strict rule that the associate never takes money, orders or documents from a buyer (3.4); the 30-day dispute window and "no take-back" (7.7, 7.8); 24-month non-circumvention (9); liquidated damages, the higher of ₹5,00,000 or 10% of the FOB value (14.3); arbitration seated in Bengaluru (17); one agreement for associates in India and abroad; no stamp-duty clause, as it will not be registered (is this safe?); and that NexaCrest signs with a printed seal and signature while the associate signs by hand (18.6).
- **Update 2 Dec 2026 (D-445):** the template now also has (please review): 5.3 — a price below the lowest price, when the MD approves it, reduces the commission on that line by the difference (never below zero); 5.4 — prices depend on the country of destination and the associate must state the true destination; 6.3 / Schedule A — the associate's own ladder and a Highest Commission Rate (10%); **6.3A — keeping the top rate: a yearly new-client target, one step down for a short year, the lowest step for a year with none, and the agreement ends after a year with none while at the lowest step** (is this enforceable as an automatic end, and is the Portal notice enough?); 13.3A; Minimum Order Value ₹13,00,000. There is also a one-page **Addendum** (Reference Library › "Associate Agreement — Addendum (D-440 / D-441 / D-442) (Template)") for associates who signed the earlier template: is a signed addendum enough, or should they sign the whole new agreement?
- **Update 3 Dec 2026 (D-450 … D-454):** please also review (a) the **Option 2** agreement ("per-client rate card": Reference Library › "Associate Agreement — Option 2, per-client rate card (Template)") — 1.1(k) Earning Period and Rate Card, 4.4, 6.1, 6.3, 6.5, 6.6(d), 6.8 (rate changes apply only to clients registered later; an existing client's rates change only for a breach, with written reasons), 12.2, 13.1 (12-month Agreement Period renewing automatically on the same Rate Card unless NexaCrest gives a new one or a Party ends it under 13.2), 13.4 (after expiry or non-renewal clients keep earning until their Earning Period ends; nothing after termination for cause); (b) for **both options** the new definition 1.1(o) "Commission-Eligible Order" and the 6.1 sentence that commission is earned and payable only on Full Payment; the removal of the "Highest Commission Rate"; (c) the **wet-ink** version (no printed seal or signature; clause 18.6 "NexaCrest signs by its authorised signatory's ink signature and affixes its company seal"). Is an automatic renewal with the same rates, and rates kept per client after the agreement ends, enforceable as written?
- Answer / draft attached: ____________________________________________

**2. Liquidated damages.** For a breach of non-circumvention, are liquidated damages enforceable in India against an associate abroad? What would be a reasonable amount?
- Answer: ____________________________________________

**3. Sales Manager — Schedule A.** Please replace the 10% override and personal commission with the team incentive wording in section 3 of the change notes. We have also added: the MD may mark a person as **not eligible** for the team incentive and may set a **cap** per order or per month; anything not paid stays with the company. Should Schedule A mention this?
- Today: eligibility and caps are built (decision D-259); a share not paid is kept by the company and nobody else's share rises.
- Answer: ____________________________________________

**4. Associate access levels.** New associates will start with limited portal access and get more after a track record:
- **Starter:** their profile, bank and agreement; their clients and those clients' orders and stage; their own commission; registration links for new buyers. No prices, no quoting.
- **Quoting:** adds the catalogue and price requests for the categories we allow.
- **Full:** the whole associate portal.

The MD decides each move (the system suggests it after 3 completed, fully paid orders). Should the agreement describe these levels, or only say that NexaCrest decides what the associate can access in the portal?
- Answer: ____________________________________________

## B. Terms and conditions for goods other than natural stone (needed before the first non-stone sale)

**5. Please review these clauses.** They print on the quotation, proforma invoice, order confirmation and commercial invoice for non-stone orders (clauses 5a–5d), and on the supplier purchase order (5e–5f). We wrote them ourselves; they have not been reviewed. Natural stone clauses are unchanged. `{tolerance}` is filled in by the system with the order's tolerance %.

**5a. Product Characteristics**
> Product Characteristics: Goods are supplied to the specification agreed in this document. Minor variation within the manufacturer's stated tolerances is not a defect. Products will conform to the agreed specification.

**5b. Specification & Drawings**
> Specification & Drawings: Goods are made to the buyer-approved drawing and the specification in this document. Dimensions and tolerances are as per the approved drawing. Any change after approval needs the written agreement of both parties and may change the price and the delivery date.

**5c. Quantity Tolerance (Goods)**
> Quantity Tolerance: Actual quantity shipped will not exceed the ordered quantity. A shortfall of up to {tolerance}% may occur due to production yield and will be invoiced at actual quantity shipped. Buyer will be notified in writing before shipment of any shortfall exceeding {tolerance}%, and shipment will require buyer's written approval.

**5d. Quality Documents**
> Quality Documents: The quality documents listed in this document (for example a Mill Test Certificate EN 10204 3.1) are supplied with the shipment, and each item can be traced to them by its heat or serial number.

**5e. Conformity to Specification** (supplier purchase order)
> All items must conform exactly to the specification and drawing given in Section 3. No substitution of material or grade without NexaCrest's written approval.

**5f. Traceability & Test Certificates** (supplier purchase order)
> Each item must be traceable by its heat or serial number to the quality documents supplied with it (for example a Mill Test Certificate EN 10204 3.1). Goods without the required documents will not be accepted.

- Where: Settings › Admin overrides (the wording can be changed without a code change).
- Answer (approved / changes): ____________________________________________

**6. Missing clauses.** For engineering goods, should we add clauses we do not have yet (for example warranty period, inspection and acceptance at the buyer's site, liability for consequential loss, intellectual property in drawings)?
- Answer: ____________________________________________

## C. New divisions (only before switching them on)

**7. Domestic Trade and Merchant Trade terms.** Our domestic sale documents (quotation, order confirmation, GST tax invoice, delivery challan) and merchant trade documents (purchase order, sale invoice) currently carry no T&C clauses. Should they, and which?
- Answer: ____________________________________________

---
Thank you. Please return this file with your answers and drafts, or reply by e-mail quoting the question numbers.
