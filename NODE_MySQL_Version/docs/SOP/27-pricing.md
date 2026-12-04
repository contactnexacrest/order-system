# 27 — Pricing: supplier prices, the price build-up and commission levels

**Who this is for:** the Managing Director (who sets the rules), the Executive Director
(who can look), Procurement (who records supplier prices) and Sales (who quotes).
Owner decision D-245 (4 Nov 2026), phase P1. **Confidential — never shown to clients
or associates beyond their own two prices.**

## How a price is built (FOB, per unit, in USD)

| Step | Rule | Example |
|---|---|---|
| Cost | the product's **configured base price** (₹, set on **Configure** — D-361) + CHA and transport, ÷ pricing exchange rate, + other costs to FOB | ₹80,000 ÷ 82.00 = USD 975.61 + 2.5% = **USD 1,000.00** |
| Minimum price | cost ÷ (1 − margin %) — *margin on the price, not markup* | ÷ 0.80 = **USD 1,250.00** — nobody goes below this |
| Team incentive reserve | % of (minimum price − cost), or a USD amount; 0 when the incentive program is off | 15% of 250 = USD 37.50 |
| Staff floor (shown to staff as **Staff lowest**, D-305) | minimum price + reserve | **USD 1,287.50** |
| Associate floor (shown as **Associate lowest**) | staff floor ÷ (1 − commission %), or + a fixed USD amount; with "A fixed %" or "Starting rate": staff floor ÷ (1 − included %), **the same at every level** (D-440) | at 5%: **USD 1,355.26** |
| Quote price | floor × (1 + buffer %) | staff **USD 1,326.13**; associate at 5% **USD 1,395.92** |

Every % or amount has a **global value** (Products › **Global pricing settings**). Margin, other costs and
buffer can be changed for a whole category (**Category price rules**) and for one product (**Configure**); an
empty field means "use the value of the level above" — product, else category, else global (D-359, D-361).

## Who sees and changes what

| Permission | Default roles | What it allows |
|---|---|---|
| Record supplier / market prices | Procurement Executive, Manager, Director; MD | Product → **Market prices** and **Edit price**: add a supplier price (dated, valid until, notes), correct one, copy a supplier quote from Procurement; on Procurement & suppliers › Suppliers switch an **offer** on or off and **+ Add product** (with *Manage suppliers*). No selling prices, margins or floors. |
| Manage product catalogue | MD, ED (Admin) | **Configure** a product (its base price and its own margin, costs, buffer and physical values), switch it **Active**, **Duplicate** it, **Link a supplier**. |
| See the full price build-up | MD, ED | The build-up on the product page, every associate level's floor and quote price, the extra columns on the product list, the pricing settings. |
| Manage pricing | MD only | Change the pricing settings and a product's own settings. |
| Manage associate rules (D-411) | MD, ED (and any role or person given it) | Change the commission levels and ladder, what the client's price includes for associates (its own Save button on Global pricing settings), and each associate's commission rule. |

Sales staff (anyone who may see selling prices) see only **Quote price** and **Your
lowest price** on the product page and list. Supplier prices and cost components on the
product page are shown only to people who may see purchase prices.

## Global pricing settings (MD), commission levels and ladder (MD, ED — D-411)

1. **Global pricing settings** (the link on the Products screen): minimum margin (% of price), other costs to FOB (%), pricing
   exchange rate (₹ per USD — keep it a little below the market rate), negotiating buffer
   (%), team incentive reserve (% of profit or USD per unit), and after how many days a
   supplier price is "stale", and the default physical values (D-361). Every change is logged (who, when, before → after). New
   quotes use the new values; orders whose first Quotation is approved keep their prices (D-342).
2. **Commission levels** (Products › Pricing › **Commission — Option 1 and 2**, tab **Option 1 — ladder levels**; the tab **Option 2 — rate cards** shows every level of Option 2 in one place — the company card, each brand's card, and each associate on Option 2 with his current and next agreement and the clients at each rate, with links to where each is changed, D-494): add, edit, deactivate or delete (2%, 5%, 7%, 10%, or a fixed USD
   amount per unit). A level used by an associate or the ladder can only be deactivated.
   A fixed USD amount is always in US dollars: on an order in another currency it is
   converted at the pricing exchange rate (e.g. USD 1.00 × 2,000 units = ₹1,67,000 at
   ₹83.50, whatever the buyer's currency). The same holds for a team incentive reserve in
   USD per unit.
3. **Ladder:** steps by counting-order number (1–5, 6–10, 11–20, 21 onward), each pointing
   to a level. Steps start at 1, run on without gaps, and the last runs "onward".
4. **Associate → Edit → Commission level:** **Ladder** or **Fixed level** (choose the level).

## Procurement → Market prices

Open a product and click **Market prices** (or go to `/products/<id>/market-prices`).
Record a quote from a new supplier with **Add a price from another supplier**, and a new
price from a supplier already listed with **Edit price** or **+ Add / update a price** on its
card, so the history stays. **Use for pricing** on a row marks the supplier offer whose
CHA + transport, packing and dates go with the product's price. Since D-361 (13 Nov 2026) none
of this moves the selling price: that comes from the product's **configured base price**, and a
changed supplier price only shows "Supplier prices changed: highest is now ₹X — **Use ₹X**" on
Configure (see "Products, Configure and the base price" below). A price older than the stale
setting is marked **stale**; one past its "valid until" date is **expired** — update it before
Sales quotes.

## Prices on order lines (phase P2)

**Goods lines must be picked from Products** (Products › Global pricing settings, MD only; **on** by default).
While it is on, a **goods** line on a **USD** order must be picked from Products: a goods
line typed by hand is refused, with the message beside the picker in the browser ("Pick
this goods line from Products — on a USD order goods lines cannot be typed by hand (service
and charge lines can).") and again on saving (New Order form, add and edit line). Service
and charge lines can still be typed, and orders in other currencies are not affected.
Switched off, goods lines may be typed by hand again — and are then not price-checked.
Every change is in the audit log (PRICING_SETTING_CHANGED).

**Pick from Products** on an order line (New Order form, and the order page's add and edit
line forms) fills the description, HS code (since D-385 from the line's **Sold as** — see
"Forms of stone, Specifications (HS) and Sold as" below), selling unit and — on a **USD** order, for
people who may see selling prices — the **quote price of whoever sells the order**:

- the **staff quote** when the order's client has no associate (or the order is not one the
  associate earns on: a repeat order, or "associate: no" on the order);
- the **associate's quote at their commission level** (their fixed level, or the ladder step
  for their next order) when the client is an associate's.

The hint under the picker says "Quote price USD 1,326.13 filled in; your lowest price is
USD 1,287.50." The price stays editable — anyone may raise it.

**Below the lowest price.** As soon as the price is under the seller's floor, a red note
appears beside it: "Below your lowest price (1287.50) — saving sends this line to the MD for
approval; the Proforma Invoice waits for it." The line can still be saved; it is then sent
to the MD (in-app notification), and the order's **Price check** (inside the Products card)
lists it with **Ask MD to approve line N** (or "Sent to the MD for approval").

**A per-CBM price that was only worked out (D-338).** A line priced per CBM (50 mm and above)
also goes to the MD — even at or above the lowest price — when the supplier never quoted a
50 mm+ price and the per-CBM price was only CALCULATED from a thinner one (e.g. the 20 mm
price × 40). The Price check shows "CBM price worked out — needs MD approval" with the reason
"CBM price worked out from the supplier's 20 mm price — no 50 mm+ price quoted"; the MD sees
the same reason on the approval page and in Approvals › Prices; the Quotation and Proforma
Invoice wait for the approval. Once a 50 mm+ price is typed for that supplier (Market prices ›
+ Add / update a price), new lines need no approval.

**A line "As per annexure" (D-338).** Such a line has no piece size. If its unit needs the
size to compare the price (e.g. a product priced per SQM on a CBM line), the line is refused
with "Line 3 says "As per annexure", so its size is not known — type the price per CBM for
this line." — the same message on the Quotation and Proforma Invoice and on the MD's page.

**Product page › Suppliers (D-338).** A new supplier price there is always one typed price
(**FOB Value (₹)**). The old "add up the cost parts" way (FOB Source **Computed**: factory +
transport + packing + loading + CHA) is no longer offered for a new price. A price saved that
way earlier still shows as "Computed (adds up the cost parts)" and keeps working; its **Edit**
keeps the cost parts and offers "Direct — change to one typed price".

**Never below the minimum price.** A price below the product's minimum price is refused when
the line is saved: "This price is below what NexaCrest can accept for … — raise it." (MD and
ED also see the minimum price in the message.) Nobody can approve it, not even the MD; to
sell lower, change the product's margin (Products → pricing; logged).

**The MD's approval** (permission "Manage pricing"): **Review and approve line N** opens a
page with the asked price, the floor, the staff floor, the minimum price, the margin at the
asked price and the team incentive on the line before → after (the amount below the staff
floor comes out of the line's team incentive; on an associate's order the amount below the
associate's lowest price comes out of the **associate's commission on that line** first, never
below 0, and only the rest out of the team incentive — the page shows the commission before → after
(D-440, 26 Nov 2026; lines approved earlier earned no commission). The MD writes a reason (at least 10 characters) and
clicks **Approve** or **Refuse** (whoever asked is told). The approval holds while the line
keeps that price and the same options and unit — **any later change of the price, the
specification options or the unit voids it** and the line goes back to the MD. (Once the
first Quotation is approved a line can be changed only through a Products & prices
amendment, where a lowered price below the floor is approved by the MD with the amendment —
D-342.)
Audit: LINE_PRICE_APPROVAL_REQUESTED, LINE_PRICE_APPROVED, LINE_PRICE_APPROVAL_REFUSED,
LINE_PRICE_APPROVAL_VOIDED. Users & roles › Self-approval rules ("price discount") decide whether the
MD may approve a price they set themselves.

**The Quotation and the Proforma Invoice wait** while any line is below its lowest price,
below the minimum price, or picked from a product with **no price set** (e.g. "Not configured
yet — set the base price in Configure.") — the last needs the MD's approval too ("No price set —
needs MD approval"). Step 1 (Quotation) and Step 5c (PI) show the reason in red, e.g. "Line 1 is below
the lowest price for this order — raise it, or ask the MD to approve it, before the
Quotation (order page → Products)." Saving such a line is still allowed — it goes to the MD;
only the documents are blocked.

**Fixed when the first Quotation is approved (D-342, 12 Nov 2026).** The moment the order's
first Quotation is approved, the order keeps the exchange rate its prices were worked out at,
and each line keeps the price the buyer accepted and its price-check figures (worked out at that
rate). From then on floors and approvals use these fixed figures, never the live rate, and the
lines cannot be changed on the order page — only through a **Products & prices** amendment (SOP
10), where a price can only go down. If the Proforma Invoice is approved before any Quotation,
the first approved PI fixes them in exactly the same way, at the rate the PI keeps (owner decision
D-370, 13 Nov 2026); the order page then says "fixed by the approved Proforma Invoice of <date>".
Generating the PI also stores each checked line's figures
(cost, minimum, floor, quote, level, settings used) on the line ("fixed at PI"); later changes to
the pricing settings or a supplier price do not move that order's check.

**Who sees what on the order page.** Sales staff see "Quote … · lowest …" and a badge per
line (✓ OK / ✗ Below your lowest price / Approved by the MD); MD and ED also see the minimum
price. Departments without selling prices see none of it. Nothing of it is on a document or
in the client portal.

**Not checked:** goods lines typed by hand (only possible while the setting above is off),
service and charge lines, lines without a price yet (To Be Confirmed), and orders in a
currency other than USD — the badge says so.

The D-240 reference selling price, its note settings and its order-level discount approval
are gone; a product keeps only its **selling unit** (Products → edit). Zoho items now go with
rate 0.

## Prices by destination market (D-441, 2 Dec 2026)

The same product sells at different prices in different countries. Why the bands were chosen: **Pricing ›
Destination markets › Why these %** (the research report).

1. **Markets** (Pricing › Destination markets, MD / ED; changing needs "Manage pricing" and a reason):
   **Premium +10 %**, **Standard 0**, **Gulf −5 %**, **Value −10 %**. Each market may have **its own
   margin** (empty = the Standard margin, never below the **lowest margin allowed**, 5 %). A review moves a
   market by at most 5 points. Click **How price % and margin % work together** for a worked example and a
   small calculator.
2. **Category and product.** A main category (its **Destination markets** tab) and a product (its **Price
   build-up & markets** tab) may set their own % and margin per market, with a reason; empty = the level above
   (company → category → product). A sub-category follows its main category. The product's tab shows its
   prices in every market.
   In that table **Minimum margin** is the floor (nobody goes below it); **Margin at staff quote / lowest** is what
   we actually earn at those prices. At approval, the box shows the margin at the asked price and, in a market above
   Standard, how much of that market's uplift the asked price gives up (D-493).
   **To see everything set differently at once:** Pricing › Destination markets › **Where the markets are set
   differently** lists every category and product with its own %, the value it replaces, who changed it, when,
   the reason, and an **Open** link to its tab (All / Categories / Products) (D-492).
3. **Countries** (Pricing › Destination markets › Countries): each of the 220 countries is in one market
   (World Bank income group + the owner's lists). The MD / ED may move a country, with a reason.
4. **Country of destination** is chosen from the list: required on the client, and each order may have its
   own (e.g. a buyer in Pakistan shipping to the USA). The order's country decides the market of its prices;
   an approved Quotation fixes them.
5. **Order lines** show the price check for that market. With **Offer a market choice on quotations** on
   (off by default), each line has a **Market** drop-down (empty = from the country).
6. **At approval** (MD / ED): when a cheaper market's range holds the asked price, the page offers
   **Switch line N to the <market> market** (default) — the line is then priced from that market and needs
   no approval; make sure the line's specification states the grade / selection actually shipped. The box
   **If you approve this price** shows the associate commission, team-incentive reserve, company profit and
   purchase limit at the normal and at the asked price.
7. **What a lower price costs you.** Staff see their own team-incentive share on the order (Products card);
   the associate sees his commission at the normal and at the agreed price on the portal order page.
8. **Purchase limit** — see [Chapter 22](./22-procurement.md) §4. **Bill of Lading check** — see
   [Stage 7](./07-stage7-packing-bl.md) (a warning only; the order goes on).
9. **Margins and secure terms (D-443).** Gulf margin 12 %, Value margin 8 %. For countries ticked **"Value only on
   secure terms"** (Pakistan, Sri Lanka, Egypt, Nigeria, Ethiopia, Kenya, Bangladesh to start) Value prices apply only when the
   order is paid by LC or the balance is paid before shipment; otherwise the order page says so and the order is priced
   as Standard. Change the payment terms (a second person approves them, D-216) to use Value prices.
10. **Monthly review**: Reports › **Prices by destination market** (MD / ED): quotes, won / lost, win rate,
   lines at the minimum, switches and destination changes per market, and Gulf / Value orders per
   associate. Full reset every July with the new World Bank list.

## Prices in other units (D-339, 12 Nov 2026)

The product page has a read-only card **Prices in other units**: for each
thickness the product offers, the price per CBM, per SQM and per SQFT, worked
out from the product's prices (1 CBM = 1,000 ÷ thickness in mm SQM; 1 SQM = 10.7639 SQFT).
Nothing is saved. You see the sets your permissions allow: the **supplier
price** (people who may see purchase prices), the **staff quote and floor**
(people who see selling prices) and **every associate level** (MD and ED). A
thickness with its own typed supplier price shows "typed price wins (D-335)".
Per piece needs a size, so it is shown on the order line, not here.

On an order line the quote is filled in the line's unit and a typed price is
never replaced; the floor is shown in the line's unit (SOP 01, "Number of
pieces and the detailed product table").

**Associates** see, on their price request (the result of **Get price**), their
own quote and lowest price per CBM, per SQM and per SQFT for the thickness they
asked for — their level only.

## Settings to check on go-live day (owner decision, 5 Nov 2026)

The installed values below are the owner's chosen starting values (a fresh installation since D-347, 12 Nov 2026: other costs 5.5 %, margin 15 %, team incentive program on, and e-mail Testing mode on — switch Testing mode off on go-live day in Settings › E-mail). Since 11 Nov 2026 the exchange rate is fetched every day (D-301); only other costs to FOB may need adjusting by hand on the day the site goes live (Products › Global pricing settings):

| Setting | Value | Where |
|---|---|---|
| Pricing exchange rate | **Automatic**: today's market ₹ per USD (Frankfurter / European Central Bank, fetched at 07:05 IST) minus the **2 %** cushion (0–5 %, one decimal); press **Fetch now** on go-live day; a daily change over 2 % waits for the MD | Products › Global pricing settings › Exchange Rate |
| Other costs to FOB | 5.5% until worked out from the last 3–5 shipments (packing, inland freight, CHA, inspection, bank); override heavy products such as blocks | Products › Global pricing settings, and per product |
| Minimum margin | 15% of the price (raise per category on Category price rules, or per product on Configure, where the market allows) | Products › Global pricing settings |
| Negotiating buffer | 3% | Products › Global pricing settings |
| Team incentive | program on; 15% of profit (review after 6 months) | Products › Global pricing settings |
| Supplier price stale after | 60 days | Products › Global pricing settings |
| Commission paid | Cleared by the 20th → that month's run (last day); after the 20th → next month's run; 0 waiting days (D-421); held while a buyer claim is open | Associates › Commission › Commission settings and ladder |
| Payout day | monthly, on the **last day of the month**; a Sunday or holiday moves to the working day before (D-292) | Associates › Commission › Commission settings and ladder |
| Counting order | invoiced FOB of ₹5,00,000 or more | Associates › Commission › Commission settings and ladder |
| Buyer registration valid | 6 months | Associates › Commission › Commission settings and ladder |
| GST on commission | 18% (associates with a GSTIN and a tax invoice) | Associates › Commission › Commission settings and ladder |
| Associate registration link | 7 days | Associates › Commission › Commission settings and ladder |
| Personal code changes | 3 a year | Associates › Commission › Commission settings and ladder |

Commission levels and the ladder (P1/P3) and the team incentive (P4) are in use; see SOP 20
and SOP 24.

## Specifications that change the price (D-255, 5 Nov 2026)

**Products › Pricing › Specifications** (MD — manage pricing; MD and ED can view) lists, per
category, the specifications and their options. The Natural Stone category starts
with: Grade / quality, Thickness, Surface finish, Size / format, Edge work,
Quantity, Packing, Treatment, Calibration. The first (base) option of each changes
nothing; every other option changes the **cost**. (Since D-306 the same list is the
**Options and their price effect** tab of Products › Categories › <category>.) Size /
format includes **Monument (cut to size)** at 0 % for thick pieces cut to an exact size —
headstones, bases, kerbs, sold per CBM — so a monument is not priced as a "Cutter slab"
(−10 %) (D-347, 12 Nov 2026):

- a **%** — multiplies the cost (e.g. Standard −8%, 30 mm +35%);
- **USD per SQM** — added to the cost (e.g. Leather +USD 4.00/SQM);
- **USD per running metre** — in the unit price only for products sold per running
  metre; otherwise shown to the associate as a separate charge;
- **USD per container** — always a separate charge (e.g. A-frame);
- **Quantity** % — applied last (e.g. 2–4 containers −2%).

Margin, team incentive, associate commission and buffer are then added as usual, so
every option keeps the margin. Worked example (₹3,280 per SQM, ₹82 = USD 1, other
costs 0%, margin 20%, incentive 15% on, buffer 3%, Level 2 = 5%): Standard · 30 mm ·
Leather · 2–4 containers → quote **USD 73.43**, lowest **USD 71.30** per SQM.

**Surface finish — names come from Settings (D-357, 12 Nov 2026).** The finish
names, their order and on/off are set in **Settings › Lists › surface_finish**, the
one list of finish names. Here you set only each finish's price change: the name is
shown greyed with a link **Rename in Settings › Lists**, and there is no Deactivate,
Remove or "+ Add option" for a finish. A finish added in Settings appears here at
once with no price change (marked "no price change yet") — set its price here; a
finish switched off in Settings disappears from Pick from Products. A product's own
finish option must be one of the Settings names.

**Thick stone — per CBM.** From **50 mm** (setting "Price per CBM from (mm)"; a
product can set its own) the price is per CBM and starts from the product's
**price for 50 mm and above** (per CBM — the "50 mm and above" row of the supplier's
price card on Market prices; older rows show "CBM — thick stone"). Thickness % options no longer apply;
per-SQM amounts are converted ×1000 ÷ thickness. Example at 80 mm with ₹53,300 per CBM:
quote **USD 904.56**, lowest **USD 878.21** per CBM (≈ USD 72.36 per SQM). No per-CBM
supplier price goes to a manual price; "Other, 50 mm or more" on an order line uses
the line's own thickness (e.g. 13 cm), so it needs no manual price. Since owner
decision D-270 (11 Nov 2026) an order line may be in **any unit** of its category —
PCS, SQM, SQFT, RMT, Ton or CBM: the line price is converted to the product's
reference unit with the piece size (one piece = L × W × T; 1 SQM = 10.7639 SQFT;
Ton by the weight per CBM, stone 2.7 t) for every check — the save, the badge, Price
check, the MD's approval and the Quotation / PI hold. See
[Stage 1 — Quoting in any unit](./01-stage1-enquiry-quotation.md#quoting-in-any-unit--piece-size-owner-decision-d-270-11-nov-2026).

**A product's own specifications** — Products › a product › **Price options
(specifications)**. Needs the role permission **Manage a product's
specifications** (Admin and MD to start). A product follows its category; it can
set its category and "CBM from" (the old fixed **Forms** ticks are replaced by **Sold as** since D-384 — see
"Forms of stone, Specifications (HS) and Sold as" below); untick an option (not offered), type its
own value (empty = follow the category, so later category changes flow through),
hide a whole specification, add options or whole specifications for itself only,
and reset one specification or the whole product. Badges show *From category*,
*Changed for this product*, *This product only* and *Hidden for this product*. An
option or specification already used on an order line or price request can only be
deactivated. Every change is in the audit log; prices already issued do not change.

**Order lines.** Picking a product on an order line shows its options; the quote and
the floor follow them (fetched from the server — cost never reaches the browser),
per the line's own unit and piece size (D-270). The options go into the line's
existing fields (description, dimensions, finish, unit); documents are unchanged.
**Thickness** and **Size / format** start on "Choose…" and must be chosen before the
price is filled or the line can be saved (D-348, 12 Nov 2026) — they change the price
most; typing the Thickness (cm) chooses the Thickness option for you (13 cm → "Other,
50 mm or more") unless you chose it yourself. The other options start on their base.

| Setting | Default | Where |
|---|---|---|
| Price per CBM from (mm) | 50 | Products › Global pricing settings |
| Associate price requests per day | 10 | Products › Global pricing settings (per associate: Associates › Price access) |
| An associate's price stays valid for (days) | 7 | Products › Global pricing settings (per associate: Associates › Price access) |

## Pricing a new product in 5 steps (D-256, 5 Nov 2026)

The product page shows **Pricing ready?** (MD, ED and Procurement) — a checklist of what
the product still needs before it can be priced. Since D-365 each line is **✔** (done),
**✘** (to fix — with a button that opens the form to fix it) or **ℹ** (information only,
never counted). The product list shows a red **Pricing: N to fix** badge on any product
with a ✘ line.

1. **Configured base price set** — Products › the product › **Configure** (the line shows the
   price, e.g. "₹2,000 / SQM, 20 mm"). **At least one active supplier** — the suppliers'
   names; ✘ with **Add a supplier price** when none is active; ℹ for a "No supplier yet"
   product (from before the Suppliers directory: it keeps working — **Link a supplier**).
2. **A price for 50 mm and above (per CBM)** (only when the product is sold at 50 mm or
   more) — ✘ shows **Add a 50 mm+ price** (opens Edit price at "50 mm and above" for a price
   for every thickness, otherwise Market prices › Add a price set to 50 mm and above / per
   CBM) and **Not sold at 50 mm+** (opens the product's Thickness specification, where you
   untick "offered" for the 50 mm and above options).
3. **Specifications** — check the product's options (Products › the product › Price options);
   most products simply follow their category.
4. **Prices current** — both prices quoted within the stale setting (60 days) and not past
   their "valid until" date.
5. **Open to associates** — Associates › an associate › Price access: tick the product's
   category and forms. While there is **no active associate at all** this line is ℹ
   ("Not open to associates yet — no associate in the system", link Associates › Access
   levels) and does not count; once one associate is active it is ✘ again for a product
   they cannot price (**Give price access**).

Until every ✘ line is fixed staff can still quote, but an associate's **Get price** for the missing
part goes to staff for a manual price. Procurement sees only the supplier-price lines; Sales
and associates never see the checklist.

**An option worth 0** now reads **"Included in base price"** everywhere (the option lists,
Try a price, the associate's price breakdown) instead of "+0%" or "+USD 0.00".

## Try a price (D-256)

Beside the checklist, **Try a price** (MD and ED — anyone who may see the build-up) lets you
pick any combination of the product's options and click **Work it out**. Nothing is saved.
It shows the supplier price used, the options, the cost, minimum price, staff floor, staff
quote and every associate level's floor and quote — worked out on the server by the same
engine as an associate's **Get price** and the order page, so the figures always agree.

The **Thickness** choice starts on **"Supplier's base price (…)"** — the thickness the supplier's
base price is for (e.g. 50 mm and above, per CBM) — so the first figure equals the product list and
the build-up (D-335). Pick a thickness to price that thickness instead; the option shown is always
the one priced.

Example (₹3,200 per SQM, ₹82 = USD 1, other costs 2.5%, margin 20%, incentive 15% on,
buffer 3%): ₹3,200 ÷ 82 + 2.5% = **USD 40.00**; Standard · 30 mm · Leather · 2–4 containers →
staff quote **USD 69.76**; associate Level 2 (5%) floor **USD 71.30**, quote **USD 73.43**.

## Exact supplier prices for a specific combination (D-256)

Sometimes a supplier quotes one figure for a particular combination (e.g. "30 mm leather,
₹4,900 per SQM") rather than a base price plus changes. Record it in **Market prices** ›
Add a price › **Price for: A specific combination (exact price)**, then under "For a
specific combination" choose the option for each specification the price fixes and leave the
rest as **any**. A supplier quote from Procurement can be copied in with **Copy for a
specific combination**.

- The price is used **as it is** for the options it names; the options it does not name
  still apply as usual (e.g. Standard −8%, 2–4 containers −2%).
- When several exact prices match, the one naming **the most options** wins; on a tie, the
  **most recently quoted**. A **stale** or **expired** exact price is ignored (the ordinary
  price is used) until it is renewed — Pricing ready? flags it.
- It is per unit, or per CBM when a named thickness is 50 mm or more; a per-unit exact price
  is never used for a per-CBM request.
- **Stop using** turns one off without deleting it; **Use for pricing** turns it back on.
- The associate sees only "Exact price for 30 mm · Leather — used" in their breakdown, never
  the supplier or the cost.

Example: exact ₹4,900 for "30 mm · Leather"; Premium · 30 mm · Leather · 2–4 containers →
cost ₹4,900 ÷ 82 + 2.5% − 2% = **USD 60.03** (60.025); staff floor **USD 77.28**, staff
quote **USD 79.60**; associate Level 2 floor **USD 81.35**, quote **USD 83.79**.

## Help beside every setting (D-256)

Every pricing setting (Global pricing settings, Category price rules, Configure), option type, the CBM
threshold, every commission setting and every price-request setting has a short line beneath it with a worked example (e.g. "Example: cost
USD 1,000 at 20% → minimum price USD 1,250 (1,000 ÷ 0.80). Nobody can sell below it.").

## Product categories: units, HS code, packing, quality documents (D-257 Phase 0B, 5 Nov 2026)

So the system can sell products other than stone (for example engineering goods), each
product category now has its own **settings**. Open **Products › Categories**, then
**Settings: <category>** (needs *Manage product catalogue*):

| Setting | What it does | Example |
|---|---|---|
| Default unit | A new order line of this category starts with this unit. | PCS |
| Allowed units | Tick the only units its lines may use; none ticked = any unit. A line with another unit is refused, in the browser and on save. | PCS, NOS, SET |
| Default HS code | A goods line of this category starts with this HS code (from the HS Code master list). A code typed on the line always wins. | 730791 |
| Packing type | From the Package Types list. | Wooden Crates |
| Quality documents | One per line, at most 10. Each order with a line of this category gets a **Quality documents** checklist on the order page. | Mill test certificate 3.1, Drawing approval |
| T&C clause set | Which terms the documents of this category print (since Phase 1, see below). | Engineering goods clauses |

**Natural Stone keeps today's behaviour:** any unit, HS 680293, Wooden Crates, the
natural-stone clauses and no extra quality documents. Its Dimensions and Finish stay
locked; its settings can be edited but never change a stone order line or document
(changing a stone document needs before/after samples and your double confirmation).

**Order lines.** When you choose a category on the order line, its default HS code and
unit are filled in (the HS code only if the field is empty). If you leave them empty, the
category's values are used on save. Supplier purchase orders and purchase requirements
take the HS code and unit from the order line, as before.

**Prices per piece, per kg, per set.** A specification option can now change the price by
*USD per piece*, *USD per kg* or *USD per set*. It is added to the cost only when the
product's selling unit matches (PCS/NOS for a piece, KG for kg, SET for a set); otherwise
the price build-up shows it as "charged separately". As for every option, the margin,
incentive and buffer are added on top. Example: supplier ₹1,230 ÷ 82 = USD 15.00 + 2.5 %
other costs = 15.375; "Machined" +USD 4.50 per piece → 19.875; ÷ (1 − 20 %) = minimum
USD 24.84; + 3 % buffer = quote USD 25.59.

**Quality documents card (order page).** Shown only when a line's category asks for
documents. For each document: the status (Pending → Received → Approved), the file and a
note (e.g. heat number). Received or Approved needs the file attached. Only people who can
manage orders or purchasing can update it; it is internal and never shown to the client.
It sits inside the **Products** card, which opens by itself while a document is still
awaited. A deleted line no longer asks for its category's documents.

**New list values.** Units MTR, LTR, HOUR and DAY (PCS, SET, KG and MT were already there);
supplier types Manufacturer, Machine Shop and Forging / Casting Unit (Trader was already
there). Settings › Lists › Dropdown lists can rename or hide them.

## Documents follow the category (D-257 Phase 1, 5 Nov 2026)

The quotation, proforma invoice, order confirmation, commercial invoice, packing list,
BL instruction, COO preparation sheet and supplier purchase order now take these from the
categories of the order's goods lines, in PDF and in Word:

| On the document | Natural Stone order | Order of another category |
|---|---|---|
| Product lines | Dimensions, Finish and HS Code, as today | The category's own attributes (e.g. Material, Size) and the line's HS code |
| Packages | "12 Wooden Crates", "Crate No.", "CRATE-LEVEL BREAKDOWN", "Net Weight (stone only)" | The category's packing type (e.g. "8 Wooden Boxes"), "Package No.", "PACKAGE-LEVEL BREAKDOWN", "Net Weight (goods only)". Two categories with different packing: "Packages". |
| Documents to be provided | The 5 standard documents | The same 5, then each quality document the category needs, numbered on (e.g. "6. Mill Test Certificate 3.1 — required for Engineering Products") |
| Supplier PO, section 3 | "Material / Stone Type", tolerance ±2 mm / ±0.5 mm | "Material / Product Type", tolerance "As per the approved drawing / specification", plus "Quality Documents Required" |
| Terms & conditions | Today's clauses | The clauses of the category's clause set (below) |

**Clause sets.** Most clauses print on every order. A few belong to a set and print only
when one of the order's categories uses that set (Settings › Admin overrides shows it as
"only for: …" beside the clause; the wording is edited there as before):

| Set | Clauses (starting wording) |
|---|---|
| Natural stone clauses | Natural Stone Characteristics; Quantity Tolerance; on the supplier PO, Grade A Only and Colour Consistency |
| General goods clauses | Product Characteristics; Quantity Tolerance (Goods); on the supplier PO, Conformity to Specification |
| Engineering goods clauses | Specification & Drawings; Quantity Tolerance (Goods); Quality Documents; on the supplier PO, Conformity to Specification and Traceability & Test Certificates |

The general-goods and engineering wording is a starting text: **have the lawyer review it
before the first non-stone sale.** An order with lines of two categories prints both sets.

**Natural Stone never changes.** The system category Natural Stone always prints exactly
today's documents, whatever its settings say. Tests compare every stone document (PDF and
Word, FOB and CIF) with copies captured before this change.

Not changed in Phase 1: the Certificate of Origin issuer printed on the documents
(CAPEXIL) and the fumigation certificate line stay as today for every category.

## Thickness prices, CHA + transport and price rules (D-300, 11 Nov 2026)

**Recording a supplier price (Procurement).** Products › a product › Market prices › Add a price.

1. **Supplier** — type a few letters and pick from the list (it is the Suppliers directory). Not there yet?
   Use **+ Add a new supplier (quick)**: name, location, phone, type. It is added as *Details pending*;
   GSTIN, bank and contacts follow later. The **Location** list shows the supplier's factory / quarry addresses.
2. **Thickness, Price and the tick boxes** (D-335) — choose the thickness the supplier quoted and type its
   price, e.g. 20 mm = ₹1,600 per SQM (per CBM for 50 mm and above). Under "Also work out from this 20 mm
   price" each other thickness shows what it would be and how: 30 mm → ₹2,160.00 (= 1,600 + 35 %),
   50 mm and above → ₹64,000.00 per CBM (= 20 mm price ₹1,600 per SQM × 40). Leave ticked the ones you want
   worked out; untick the others (they stay "no price"). The price you type becomes the **base** of this
   supplier's price.
3. **Price includes packing and loading** — leave ticked unless the supplier's price is without them.
4. **CHA + transport per container (₹)** — e.g. ₹60,000. The screen shows it per CBM (₹7,500 with 8 CBM)
   and per SQM for each thickness (₹150 at 20 mm). Empty = the supplier's figure (Edit Supplier, D-381), else the
   product's default — the box says which ("Empty = supplier's ₹45,000.00 (Mundra)").
5. **Price for** — keep "Every thickness". Choose "A special combination" only for one exact price such as
   "30 mm · Leather".
6. **Save price**. (Tick **Use this price for pricing** only to make this supplier's CHA + transport,
   packing and dates go with the product's price; the selling price itself stays the configured base
   price — D-361.)

**The one rule (D-335, 12 Nov 2026).**
1. **A price you typed always wins** — no rule ever changes it.
2. **The base price you chose (◉)** is what the product's price, order lines with no thickness and lines
   of 50 mm and above use.
3. **The rules (−20 %, +35 %, × 40 …) are only a calculator** — used when you tick a thickness to work it
   out while adding a price. The result is marked CALCULATED ("from 20 mm") and you can type over it later.
   Nothing is ever recalculated in the background.

**The price card.** Market prices shows one card per supplier: every thickness with its price, unit, how it
was set (**TYPED**, **CALCULATED** from 20 mm …, or *no price*), since when, the FOB cost including CHA and
transport (per SQM, or per CBM for 50 mm and above) and which one is the **BASE**. Below it: "Product price
(from the base)". *Example (product sold per CBM):* 50 mm and above typed ₹1,80,000 per CBM and made the base,
CHA + transport ₹80,000 per container of 8.2 CBM (₹9,756.10 per CBM): FOB cost ₹1,89,756.10 per CBM. At a rate of
₹95, 8 % margin and 3 % buffer: USD 1,997.43, minimum USD 2,171.12, quote about USD 2,236.

**Later prices: + Add / update a price** on the card. Example: the supplier now quotes 20 mm at ₹4,600 per SQM.
Choose 20 mm, type 4,600 and the date. The tick boxes show 15 mm → ₹3,680.00 (= 4,600 − 20 %), 18 mm →
₹4,370.00, 30 mm → ₹6,210.00, 40 mm → ₹7,820.00 — ticked, because they have no typed price — and 50 mm
and above → ₹1,84,000.00 per CBM **not ticked**, with "you typed ₹1,80,000.00 on 11 Nov — kept unless you
tick this". Base for orders: keep 50 mm and above, or make this 20 mm price the base. **Save price**. After
saving: 20 mm is TYPED (₹4,600 + CHA 195.12 = ₹4,795.12 per SQM), 15/18/30/40 mm are CALCULATED from 20 mm,
the CBM price is unchanged and still the base. A thickness you leave unticked keeps its price (or stays "no
price" — an order line for it goes to the MD, as today). "○ make base" on a row changes the base without a
new price. Every change is in the **History** (who, when, old → new).

Prices recorded before 12 Nov 2026 still work out the missing thicknesses each time (marked "worked out each
time — older price") until someone adds a price with **+ Add / update a price**; from then on only what is on
the card is used. Market prices › **Edit** changes the supplier, dates, packing and loading, CHA + transport and
notes; the thickness prices are changed on the card.

**Category price rules (MD).** Products › Category price rules (or Categories › <category> › Category price rules): the thickness %s,
the "× 40" for 50 mm and above, **+ Add a thickness** (e.g. 18 mm −5 %), what one container holds (8 CBM,
max 27 t) and the stone weight (2.7 t per CBM). The example column changes as you type. Give a reason and
**Save rules**; it is in the Audit Log. New prices use the rules at once; quotes already sent keep theirs.
A product can have its own × K or container (Edit product, MD only) — it shows an **own rule** badge.

**Product page (D-335).** Edit product has two sections:
- **Costs to FOB** — CHA + transport per container (₹; the screen shows "÷ 8.2 CBM per container = ₹9,756.10
  per CBM") and Packing + loading per unit (₹; added only when a supplier price does NOT include packing and
  loading). The old Default factory / transportation / CHA cost fields are gone: the supplier's price is typed
  on Market prices, and CHA + transport is here (the product default), on the supplier (D-381, below) or on one
  supplier price.

**CHA + transport per supplier (D-381, 18 Nov 2026).** CHA + transport depends on how far the supplier's factory is
from the port, so a supplier can carry its own figure: Procurement & suppliers › Suppliers › the supplier › **Edit** ›
**CHA + transport per container, factory → port (₹)** (e.g. 45000) and **Port this figure is for** (optional, e.g.
Mundra); a **Reason** is required when either changes (e.g. "New transporter rate from the quarry to Mundra, Nov
2026"). Only people who see purchase prices or logistics costs see this box. Which figure a price uses: the price's
own figure → its supplier's figure → the product default → none. The price build-up shows where it came from as a
small tag: **this price**, **supplier · Mundra** or **product default**. An older price that already has the CHA inside
never gets it added again — it shows "CHA already inside this older price". Every change is in the Audit Log.
- **Price rules in effect for this product** — every rule with "category" or "own rule". The MD can switch on
  **Use own rules for this product** to change × K and the container for this product only; switched off, the
  category's rules apply. The rules are only a calculator: they never change a typed price or the base. Since
  D-361 / D-363 a product's own values are changed more simply on **Configure** (the three levels and **Thickness
  rules**); this section links there.

## Edit price — change one supplier's price in one form (D-359, 13 Nov 2026)

**Where.** Products › a product › **Market prices** › **Edit price** on the supplier's row, Procurement & suppliers ›
Suppliers › **Edit price** on the product's row under the supplier (D-360), or Procurement & suppliers ›
Suppliers › the supplier › **Prices given for products** › **Edit price** on the product's row. You need the right to
record supplier prices (Procurement, MD).

**Steps.**
1. Type the **New price (₹)**. For a price for every thickness choose the **Thickness** it is for — it starts on the
   supplier's base thickness (marked "(base)"); the unit (per SQM, or per CBM for 50 mm and above) follows.
2. Under the price you see "Was ₹… → now ₹… (−₹…, −… %)". On the right, **Other thicknesses — worked out for you**
   shows each thickness's new price next to what it was. To keep a different price for one thickness, click **Type it
   yourself** on its row and type it — that row is then saved as you typed it.
3. Enter **Quoted on** (the date the supplier gave the price; not in the future) and, if the supplier said so,
   **Valid until**. **More (optional)** holds CHA + transport per container (empty = the supplier's figure, else the
   product's default — the box names it, e.g. "Empty = supplier's ₹45,000.00 (Mundra)"), "Price
   includes packing and loading" and Notes.
4. The MD and ED also see **Selling price after saving** (minimum and quote, and what they were) when this supplier's
   price is the one the selling price comes from. Since D-361 a configured product's selling price does not move when
   you save — the product manager sees "Supplier prices changed … **Use ₹X**" on Configure and decides.
   The unit can be **SQM**, **SQFT** or **CBM** (D-364, below). A **block priced per CBM** also offers **Priced per \***
   **Tonne** (D-382): type the supplier's per-tonne price, e.g. ₹30,000 — it is saved as the per-CBM price (× the
   product's weight per CBM) and shown as "Typed as ₹30,000.00 per tonne = ₹87,000.00 per CBM at 2.9 t/CBM". Without
   a weight per CBM the tonne price is refused — set the weight first.
5. Click **Save**. You stay on the page with a green message ("Saved. … ₹old → ₹new …"), **Undo** and **See price
   history**. Undo puts the price back exactly as it was before your save; both the save and the undo are in the price
   history. Quotations and orders already issued never change.

**Suppliers and offers that are switched off.** A price from a supplier marked inactive is never used for pricing.
If the supplier price behind the product is switched off, the product shows "The supplier price behind this product is
switched off (inactive supplier or offer) — choose another supplier price in Configure." until another price is used or
the supplier is active again.

**Where pricing values come from (D-359).** Margin, other costs and buffer: the product's own value, else its
category's, else Global pricing settings. Weight per CBM, container size, container weight and the thickness factor: the
product's, else the category's, else the global defaults (2.70 t per CBM, 27 t, 8 CBM, × 40). Nothing changed in the
prices on the day this came in.

## Supplier offers on the Suppliers pages (D-360, 13 Nov 2026)

Each supplier's price for a product is an **offer**. On Procurement & suppliers › **Suppliers** every supplier shows
its offers (base price quoted, quoted on · valid until), an **Offer active** switch, **Edit price** and **+ Add
product**; the supplier's page has the same in **Prices given for products**. See
[Procurement — Suppliers: the products they offer](./22-procurement.md) for the steps.

- **Switching an offer off** stops its price being used (for matching and for the lowest / highest supplier price).
  When the last active supplier of a configured product is switched off the product shows **No active supplier** and
  is not offered on new orders until one is switched on again; if the price behind the product is switched off it
  says "The supplier price behind this product is switched off (inactive supplier or offer) — choose another supplier
  price in Configure." Issued quotations and orders never change.
- **+ Add product** records the supplier's price at one thickness (per SQM, SQFT or CBM — D-364); the other
  thicknesses are worked out by the category's price rules, exactly as on Market prices. It never changes a configured
  product's base price (D-361).
- A **new product** created from a supplier starts Inactive and not configured — configure it on Products (D-361, below).

## Products, Configure and the base price (D-361, 13 Nov 2026)

**The base price never changes by itself.** Each product has a **configured base price** (₹ per SQM at the base
thickness, per CBM for 50 mm and above, or per unit). Every selling price is worked out from it. On 13 Nov 2026 every
product was fixed at exactly the price it used that day — no selling price changed. When a supplier's price changes
later, the product's **Configure / Edit** screen says **"Supplier prices changed: highest is now ₹X"** with a **Use ₹X**
button; nothing changes until you click it. Quotations and Proforma Invoices already issued never change.

**Products list.** Products › **All products** shows for each product its **Suppliers** (how many are active, how many
paused), the **supplier prices** lowest – highest (click either figure to open that supplier's **Edit price**), the
**Base price** (configured), the USD prices and where the product stands (the columns as they are today: see "Products
list: the short view" under D-365 below):

- **Configured** — it has a base price and at least one active supplier: it can be Active and quoted.
- **Not configured** — created from a supplier, no base price yet: click **Configure**. It is not offered on orders.
- **No active supplier** — configured, but every supplier is switched off or inactive: not offered on orders until
  Procurement switches a supplier on.
- **No supplier yet** (red) — a product from before suppliers were linked: it stays active and quotable with its price;
  click **Link a supplier** to give it one. From then on the normal rule applies.

Use the filters **Active · Inactive · All · Not configured · No active supplier · No supplier yet**. The search also
finds a supplier's name. New products are added from **Procurement › Suppliers › + Add product** (the old "+ Add
Product" and "Link suppliers" buttons are gone); **Go to Suppliers** takes you there.

**Configure / Edit a product (product managers — Manage product catalogue).**
1. Products › the product's **Configure** (or **Edit**) button.
2. **Base price** — filled with the highest active supplier price; change it if you want. Below the lowest supplier price
   you see "Below the lowest supplier price — no supplier sells at this price." **See all supplier prices** lists every
   supplier's price with **Edit price**.
3. **The three levels** — Margin %, Other costs, Buffer %, Weight t / CBM, Container CBM, Container max tonnes,
   Thickness factor: the Global value, the Category value and **This product**. "Comes from" says which one is used.
   Type a value to set it for this product only; **reset** puts back the category (or global) value.
   **Reset all to category values** and **Reset all to global values** first show a box listing what changes
   (e.g. "Margin % 20% → 15%") — click **Reset** to do it or **Cancel**.
4. Tick **Active** to offer the product on orders (only possible when it is configured and has an active supplier).
5. **Save.** A green message confirms the base price.

**Link a supplier** (for a "No supplier yet" product): Supplier (or **+ new supplier**), their price, the thickness or
unit, quoted on, valid until — **Save**. The product's base price stays as it is.

**Link these prices (N)** appears on the Products page while supplier prices typed before the Suppliers directory still
have no supplier record (the 13 Nov update linked exact names itself). Pick the supplier in each row and click **Link**;
add a supplier quickly if it is missing. The prices do not change.

**Global pricing settings** has a block **Default physical values for every category and product**: weight (tonnes per CBM),
container max tonnes, container CBM and the thickness factor. **Category price rules** (per category) now also has **Margin %,
Other costs % and Buffer %** — empty means "use the global value" (shown in the empty box); **reset to global** beside
any value empties it (then give the reason and **Save rules**).

**Pick from Products** on an order offers only products that can be quoted. A product that is not configured, or has no
active supplier, is shown greyed under "Not offered yet" with the reason — ask the product manager or Procurement.

## Exchange rate (D-301, 11 Nov 2026)

The USD rate is fetched every morning (Frankfurter, European Central Bank; backup open.er-api.com).
**Pricing rate = market rate − 2 %** on purpose: it keeps our prices safe if the rupee gets stronger before
the buyer pays. *Example:* we quote USD 1,000 at a market rate of ₹88.40. The buyer pays 60 days later at
₹86.63; USD 1,000 now brings ₹86,630, not ₹88,400 — because prices were worked out at ₹86.63, the cost is
still covered.

Products › Global pricing settings › **Exchange Rate (USD → INR)** starts with the box **RATE USED FOR
PRICES RIGHT NOW** (D-340, 12 Nov 2026): the rate in big type and a badge — *Automatic · fetched today*,
*Automatic · rate of <date>*, *Manual fall-back* (nothing fetched yet) or *Manual* — then the market rate,
when it was fetched, the source and the cushion ("2.0% → ₹88.40 × 0.98"), and any warning. **Green** = the
fetched rate is in use and all is well; **orange** = something needs a look (no rate fetched yet, today's fetch
failed, a big move waiting); **blue** = Manual. In Manual the box compares your rate with the last market rate
("your rate is 5.2% above the market" — above the market means prices in USD come out lower than intended).
Beside the fields a badge says which one is in use: the manual rate shows **not used now — fall-back only**
while a fetched rate is in use, **in use now** otherwise; the cushion shows **not used in Manual**. The badges
change as soon as you change the Automatic / Manual drop-down (save to apply). **History (last 30 fetches)**
opens the list of fetches below the fields.

The MD can set Automatic / Manual and the cushion (0–5 %, one decimal), and **Fetch today's rate now**
(in the box). If the fetch fails, yesterday's rate stays (a warning shows). If the rate moves more than 2 % in a
day it waits: the MD reads the figures in the box, gives a reason and chooses **Use this rate** or **Keep the
rate in use**. Quotations and Proforma Invoices already issued never change, and an order whose first Quotation is
approved keeps the rate of that day (D-342).

On an order (MD and ED only), the Products card shows above Price check which rate the prices were worked out
at: before the first Quotation is approved "Prices worked out at ₹86.63 per USD (Automatic, 12 Nov 2026) — live:
follows today's rate."; once it is approved (D-342) "Prices worked out at ₹86.63 per USD — fixed by the approved
Quotation of 12 Nov 2026." (and, if today's rate is different, "; today's rate ₹86.40 does not change them."). An
older order fixed only at its Proforma Invoice says "… — fixed on the Proforma Invoice of <date> at ₹… per USD".
Nobody else sees this line, and it is never on a document.

## One master for HS codes and suppliers (D-302, D-303)

- A product's HS code is picked from the HS Code Master List (pre-filled with the category's default).
  People who manage HS codes see **+ Add a new HS code**. Order lines accept only master-list codes.
  Since D-384 / D-385 (18 Nov 2026) the product's code is its **HS Code (fallback)**: an order line with a **Sold as**
  takes the specification's HS code (Products › Specifications (HS)), and only the MD / ED can change it, with a reason.
- One-time clean-up: Products › HS codes › **Fix HS codes on products** (choose the right code for each product listed) and
  Products › **Link these prices (N)** (D-361: shown while some supplier prices still need a supplier record; pick or quick-add the supplier in each row).
- A supplier's page lists **Prices given for products**; untick **Details pending** once GSTIN, bank and
  contacts are complete.

## Forms of stone, Specifications (HS) and Sold as (owner decisions D-382 – D-385, D-389; 18 Nov 2026)

What a product is **sold as** — raw block, gangsaw slab, monument, tile … — now decides the HS code of an order line,
the units the line may use and the finishes it may have. Three lists, set up once, then one tick list per product.

**1. Forms of stone** — Products › Pricing › **Forms of stone** (`/pricing/forms`; change: MD — manage pricing; view:
MD and ED). Each form has a **Name \***, **Sold in (units) \*** (ticks of CBM, SQM, SQFT, PCS, TON, RMT, KG),
**Starts on \*** (the unit an order line switches to when its selected unit is not one the form offers), **Group \*** (which category specifications apply —
Blocks use "Size / format", Slabs also "Thickness"), **Default finish**, **Order \*** and **Active**, with a **Reason \***.
Starting list:

| Form | Sold in | Starts on | Default finish |
|---|---|---|---|
| Monument slab | PCS, SQM, SQFT, CBM | PCS | Natural Polish |
| Gangsaw slab | SQM, SQFT, CBM | SQM | Natural Polish |
| Cut-to-size slab | SQM, SQFT, CBM, PCS | SQM | Natural Polish |
| Raw block | CBM, TON | CBM | Roughly trimmed |
| Sawn block | CBM, TON | CBM | Sawn |
| Tile | SQM, SQFT, PCS | SQM | Natural Polish |
| Paving stone | SQM, SQFT, PCS | SQM | Flamed |
| Kerbs, setts, cobbles | PCS, SQM, RMT | PCS | Flamed |

A form that a specification uses is **switched off** (untick Active), never deleted. The owner chose the wording
**Product Form** — it is what the documents print (Stage 1 SOP, "Documents from 18 Nov 2026").

**2. Specifications (HS)** — Products › **Specifications (HS)** (`/products/hs-specifications`; same rights). Each
specification has a **Name \***, **Form \*** ("Choose…"), **Usual finish**, **HS code \*** (an active code of the HS Code
Master, 6 or 8 digits, no dots), **When to use**, **Order \***, **Active** and a **Reason \***. Starting list:

| Specification | Form | HS code | When to use |
|---|---|---|---|
| Raw block | Raw block | 25161100 | As it comes from the quarry |
| Sawn block | Sawn block | 25161200 | Sawn / cut to size on all sides |
| Gangsaw slab | Gangsaw slab | 68022310 | |
| Random slab — irregular | Gangsaw slab | 68022390 | |
| Cut-to-size slab | Cut-to-size slab | 68022310 | |
| Tile | Tile | 68022310 | |
| Monument slab | Monument slab | 68029300 | |
| Monument — complete set / tombstone | Monument slab | 68029300 | |
| Paving stone | Paving stone | 68010000 | |
| Kerbs, setts, cobbles | Kerbs, setts, cobbles | 68010000 | |

Slabs and tiles start on 68022310; whether the CA prefers 68029300 is still open — the rows are editable, so change
the HS code here once the CA confirms (owner, 18 Nov 2026: no marking needed). Example: customs ask for 68022390 on
random slabs → open **Random slab — irregular**, check the code, give the reason "Customs asked for 68022390 on random
slabs", **Save specification**. Lines already saved keep their HS code.

**3. Finishes per form** — Settings › Lists › **surface_finish**, column **Offered for forms** (see SOP 15). **Blocks are
never polished**: "Roughly trimmed" is offered only for Raw block and "Sawn" only for Sawn block; every other finish
for every form that is not a block. A form with nothing ticked offers every finish.

**4. The product's Sold as** — Products › a product › **Specifications** › section **Sold as** (Admin and MD — manage a
product's specifications). Tick every specification the product is sold as (each shows its HS code), give a reason
(e.g. "This granite is also sold as raw blocks") and **Save Sold as**. At least one tick. Products ticked before
18 Nov 2026 were mapped once from the old Forms ticks (Blocks → Raw block + Sawn block; Slabs → Gangsaw slab,
Cut-to-size slab, Monument slab; Tiles → Tile; Kerbs / Steps / Cobbles → Kerbs, setts, cobbles); a product with nothing
ticked offers every specification. **Products › All products** shows "Sold as: …" under each name. The product's own
HS code is now labelled **HS Code (fallback)** — it is used only on an order line without a Sold as.

**5. On the order line** — step 1 of the line panel and each New Order row have **Sold as \*** (the product's ticked
specifications) with the HS code shown read-only from it. See Stage 1 SOP, "Sold as — the form and the HS code of a
line". Only the MD and the ED (permission "Change a line's HS code from its specification, with a reason") can
change a line's HS code, with a reason; it is in the Audit Log.

**6. Option order (D-389)** — Products › Pricing › **Specifications** (a category's Options tab) and a product's own
options: each option has an **Order** box (lowest first on order lines and price requests); change the number and
**Save** that option (a Surface finish's order is set in Settings › Lists). "Monument (cut to size)" is now first in
every Size / format.

Everything here needs a reason and is in the Audit Log. Quotations and orders already issued do not change.

## Catalogue labels and who sees which price (D-304, D-305)

- Column headers say the currency and unit, e.g. "Cost USD / CBM", "Supplier price ₹ / CBM" (with
  "≈ USD" for people who edit products). "Staff lowest" and "Associate lowest" are the lowest prices.
- Sales staff see only **Quote price** and **Your lowest**. On an order from a client who came through an
  associate they see **Quote and lowest for this order** and the note "This client came through an
  associate, so this order's prices are higher" — no associate name, level or %.
- Associates see no prices in the catalogue; **Get price** gives their own quote and lowest (as before).

## Brand catalogue: categories, sub-categories, brand pricing and new-product approval (D-435, 26 Nov 2026)

Each brand has its own catalogue: **brand → main category → sub-category → product**. Example: StoneCrest → Natural Stones → Granite.

**Add categories (Products › Categories).**
1. "Add a main category": name, attributes and the **Brand** (empty = company-wide, for every brand). A brand manager's main categories are always their brand's.
2. "Add a sub-category": choose the main category, give the name. Attributes may stay empty — then it uses the main category's.
3. Open a sub-category to set anything of its own. An empty field uses the main category's value; the box shows it ("As Natural Stones: Size"), and "Now in use" lists what applies.

**Brand pricing (Admin › Brands › the brand › Pricing).** Margin, other costs and buffer for the brand. Order of use: the product's own value → its sub-category → its main category → the brand → the company setting (Admin › Pricing). "Copy all company settings" fills today's company values; "Clear all" follows the company again. A reason is needed and kept in the Audit Log. Changed by staff with "Manage pricing" who look after all brands; a brand manager sees it.

**New products need approval.** When a brand manager adds a product (Add product, Duplicate, or "+ Add product" on a supplier), it shows **Waiting for approval**. Until approved it cannot be quoted or picked on an order line, and associates do not see it.
1. The MD, ED or anyone given "Approve new products" opens **Approvals › New products** and clicks Review product.
2. On the product: **Approve product**, or **Do not approve** with the reason (10–300 characters).
3. Not approved: the brand manager sees the reason, corrects the product and clicks **Send for approval again**.
Nobody approves a product they added. Settings › Products and brands › "New products added by brand managers need approval" switches this off (then products are live at once).

**Brand managers.** They see their brand's categories and products and the company-wide ones; they change only their brand's. Another brand's pages answer "Not found." They put products only into their brand's categories.

**Move products to another category.** On the Products list, tick the products, choose the category under the table and click **Move to category**. Within the same brand it is free. **To another brand** (D-495): only staff who see all brands (a brand manager never moves a product out of their brand); a warning says what changes (prices from the new brand's margin, other costs and buffer; which associates may quote it; quotes already sent keep their prices) and a **reason** is needed (Audit Log). The same rule applies on the product's **Edit details** and **Specifications** pages.

**Associates** see only approved products of their brand and the company-wide ones in Catalogue and Get price.

**Documents.** Only the values change (HS code, packing, quality documents, clause set from the product's category). The layout is the same and category or brand names never print.

## One page per category (D-306)

Products › Categories › <category>: **General** (name, units, HS code, packing, documents) · **Options and
their price effect** (was the separate Specifications page under Pricing) · **Category price rules** · **Products in this
category**. On a product's options page, "edit for all products in <category>" opens the category's
options; **Change for this product only** changes just that product.

## Inactive products: find, reactivate or delete (owner, 12 Nov 2026)

Products › All products shows **Active (n) · Inactive (n) · All (n)** above the list (also on a search); Active is
the default. A deactivated product is hidden from the order-line picker but is never lost: open **Inactive** to find it.
Each inactive product shows **Used on** (e.g. "3 orders · 1 price request", or "not used anywhere"). People who manage
the product catalogue can **Reactivate** it, or **Delete…** it — only when it is inactive and not used anywhere (its
supplier prices, images and price history go with it). A used product cannot be deleted, so its orders stay complete.
On an active product's page the button is **Deactivate**, not Delete. Every deactivation, reactivation and delete is in
the audit log.

Since 13 Nov 2026 (D-362) a tab with no products opens **Active** instead (or **All** when Active is empty too). After
you reactivate the last product on the **Inactive** tab, the list opens **Active** with the green message and the
product in it; the same the other way round after a deactivation from the list.

## Marine insurance on CIF orders (D-402, 21 Nov 2026)

**Admin › Global pricing settings › Marine Insurance (CIF orders)** (MD):

| Setting | Default | What it does |
|---|---|---|
| Cover (% of CIF value) | 110 | Incoterms 2020 minimum; LC banks expect 110 %. |
| Default premium rate (%) | 0.20 | ICC (A) all risks — for categories without their own rate. |
| Default cover wording | ICC (A) all risks | Printed on the Quotation / PI when the category has none. |
| Minimum premium per shipment | empty (none) | In USD. Only if you buy a separate policy per shipment. Used on USD orders only — an order in EUR, GBP or another currency has no minimum (owner decision 2 Dec 2026, D-447). |
| Rounding | up to the next whole unit | Or 2 decimals. |
| GST on the premium | not added | NexaCrest's own cost (input tax credit); or add 18 %. |

**Products › Categories › <category>** — *Insurance rate incl. breakage (%)*
and *Cover wording on documents*. Natural Stone: **0.30 %**, "ICC (A) incl.
breakage". Empty = the default. An order with products from more than one
category uses the **highest** rate (insurers rate a container by its most
fragile cargo).

The calculation: premium = rate × cover × (FOB + freight) ÷ (1 − rate ×
cover), so the sum insured is a true 110 % of FOB + freight + insurance.
Example: FOB 4,500 + freight 950 at 0.30 % = 18.04 → **19.00**. Use your
insurer's real rate here once they confirm it; the actual premium is always
billed to the buyer by Debit Note.

**D-405 (22 Nov 2026):** when an order's products or freight change, its
insurance is recalculated — even a figure staff typed — until the actual
premium is entered at the Freight Debit Note step. Every recalculation is in
the audit log (old and new figure).

## Global pricing settings and Category price rules (D-362, 13 Nov 2026)

- **Global pricing settings** (`/pricing/settings`) — *applies to every product unless a category or product changes it.*
- **Category price rules** (one page per category) — *applies to every product in the category unless the product changes it.*

Both open only from the link bar on the **Products** screen: **Categories · Category price rules · Global pricing
settings · Fix HS codes · Go to Suppliers**. They are no longer in the left menu or the Products menu bar (the
**Pricing** drop-down keeps Commission levels and ladder, and Specifications); the exchange-rate history is on Global
pricing settings › Exchange rate. On a supplier's page, the Suppliers list and Configure, **Edit price** and **Open
product** are small buttons side by side.

## Products list buttons, categories, "Also work out" and Thickness rules (D-363, 13 Nov 2026)

- **Products list:** each row ends with small buttons on one line — **Edit** (or **Configure** when the product is not
  configured yet) filled, **View** and **Duplicate** outlined; **Link a supplier**, **Reactivate** and **Delete…** appear
  in the same row where they apply. On a phone the buttons wrap neatly. (Since the D-365 follow-up the buttons stack
  in the Actions column so the list fits the page.)
- **Add a category** (Products › Categories) and a category's **Name and attributes**: the name on the first row, then
  the six attribute boxes two per row (1 | 2, 3 | 4, 5 | 6), with examples Size, Grade, Colour, Finish, Thickness, Packing.
  Attribute 1 is required; at most 6.
- **+ Add / update a price › Also work out from this … price:** each thickness on one line — tick box, thickness, the
  price worked out as soon as you type the price ("type the price to see it" until then), and its % rule with a badge:
  **category** (from Category price rules) or **this product** (changed for this product only). A thickness you typed a
  price for is highlighted — "you typed ₹X on <date> — kept unless you tick". To change a %, click **Change the % rules
  for this product** under the list.
- **Configure › Thickness rules** (people who may change product specifications): for each thickness the category's % and
  this product's %, and where it comes from. Type a new % (e.g. 30 for 30 mm) and click **Save** — the green message says
  "Saved for <product> only — other products keep the category's values." The category and other products do not change.
  **reset** on a row puts back the category's % (then Save); **Reset all to category** shows what goes back and asks
  before it saves. The 50 mm and above factor is the **Thickness factor** row of the table above. The category's own %
  are changed on **Category price rules** — *applies to every product in the category unless the product changes it.*

## Supplier prices per SQFT, and the unit names SQM · SQFT · CBM (D-364, 13 Nov 2026)

- **Typing a supplier price per SQFT.** On **+ Add product** (a supplier's page), **Edit price** and **Link a supplier**,
  the **per \*** list offers **SQM**, **SQFT** and **CBM**. Choose **SQFT** when the supplier quoted per square foot,
  e.g. ₹185. Under the fields the app shows straight away: "₹185 / SQFT = **₹1,991.32 / SQM** (× 10.7639) — saved as
  the SQM price". Click **Save**: the price is stored as ₹1,991.32 per SQM, exactly as if you had typed it per SQM, so
  the other thicknesses, the selling price and every order unit work as before.
- **What you typed is kept:** the price's notes read "typed ₹185 / SQFT = ₹1,991.32 / SQM (× 10.7639)" and the price
  history (**See price history**) has a row **Price typed per SQFT**. Your own notes stay; the next save typed per SQM
  removes the old "typed … / SQFT" line.
- **CBM** is for "50 mm and above" (or a product priced per CBM): choose that thickness and the unit turns to CBM by
  itself; choose SQM or SQFT and the thickness goes back to a slab thickness. Pieces, Ton and running metre are not in
  this list — they need the piece size or the weight and are chosen on the order line.
- **Unit names:** every screen now says **SQM**, **SQFT** and **CBM** (as the documents already do) — e.g. "₹1,991.32 /
  SQM", "15 mm → ₹3,700 / SQM", "USD 50.00 / SQM", "per CBM · per SQM · per SQFT". The documents, e-mails and Zoho are
  not changed.
- **Order lines** keep SQM / SQFT / CBM / PCS / TON. A price in another unit is compared with the product's price per
  SQM: per SQFT ÷ 10.7639, per CBM ÷ the thickness (20 mm: × 50), per piece × the piece area (60 × 40 cm = 0.24 SQM),
  per Ton = per CBM ÷ 2.70.

## Products list: the short view and "Pricing ready?" (D-365, 13 Nov 2026)

- **Products › All products** now shows the short view: **Name** (a link; under it in grey the HS code · origin ·
  "per <unit>"; the **Pricing: N to fix** and override badges stay beside it), **Suppliers** ("2 active"), **Supplier
  prices (₹)** — lowest – highest, each a link to that supplier's Edit price, with the unit and thickness, e.g.
  "₹160,000 – ₹190,000 / CBM (50 mm+)" or "₹2,000 / SQM (20 mm)", **Base price** ("₹180,000 / CBM"), **Cost (USD)** — our
  real cost, and **Min price (USD)** — never quote below it (both highlighted), **Staff lowest (USD)**, **Staff quote
  (USD)** ("2,740.60", with "/ CBM" on a small line under it), **Status** and **Actions**. No figure wraps. On a
  normal office screen (1440 px wide) the whole table fits the page, so Staff lowest, Staff quote, Status and the row
  buttons (stacked) are visible without scrolling.
- Tick **Show all columns** (top right) to add **Associate lowest (USD)** and **Latest supplier quote** (shaded). The app
  remembers your choice in this browser; untick to go back. The **Name** column stays in place while you scroll the
  table sideways, also on a phone.
- **Pricing ready?** on the product page: "Supplier price per unit … used for pricing" is gone — **Configured base price
  set** replaces it; **At least one active supplier** is new; every ✘ line has a button that opens the form to fix it;
  ℹ lines are information only (see "Pricing a new product in 5 steps" above). No price changes.

## Duplicate a product (D-358, 13 Nov 2026)

To start a new product from one that is almost the same (another colour, another finish), people who manage the
product catalogue click **Duplicate** — next to **View** on the product's row in Products › All products, or next to
**Edit** on the product's page.

1. The confirm screen shows **Name of the new product \*** filled in as "<name> (copy)". Change it now or later; two
   products cannot have the same name (capitals do not count), so a name that is already used is refused beside the
   field.
2. **Copied exactly** lists what the copy gets, with the real numbers: category, HS code, origin, unit and the
   specifications text; weight, container figures, thickness factor and costs to FOB; pricing overrides; the
   product's own specifications and options with their price changes (and hidden or changed category options);
   supplier links with their prices and dates; thickness prices; misc charges and images.
3. **Not copied:** the Zoho item link (the copy gets its own Zoho item when it is synced) and orders, quotations,
   price requests and the supplier price history — the copy has none yet.
4. Click **Create the copy**. The new product opens. It is **Inactive**, so it cannot be picked on an order yet. A
   blue note says "Copied from <product> on <date> by <role>. Check the details, update the supplier price, then
   switch it to Active."
5. Check the details (**Edit**), update the supplier price (**Edit price** / **Market prices**) and the base price
   (**Configure**), then click **Reactivate** (or tick **Active** on Configure) to make it Active — possible only when
   it is configured and has an active supplier (D-361). The copy is in the audit log as PRODUCT_DUPLICATED with the
   product it came from.
