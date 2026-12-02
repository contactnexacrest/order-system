# Research report: market price bands by country of destination

> **Owner decision D-441** (27 Nov 2026, amended 2 Dec 2026) adopted this report's recommendation:
> **Premium +10% / Standard 0 / Gulf −5% / Value −10%**, each market with its own margin, never below the minimum price.
> Kept here so everyone can see why and how the bands were chosen.
>
> *Rebuilt on 2 Dec 2026 from the four research summaries of 27 Nov (the original file and its notes were lost when the
> working machine was reset before they were pushed). The findings, figures and sources are the same; figures that came
> from search extracts are marked "(extract)" and should be re-checked at the July review.*

## 1. The answer in short

Indian stone and tile sell at clearly different prices in different destination markets. The cleanest like-for-like
evidence (Indian ceramic tiles) shows premium markets paying about **15–20% above the Indian export average** and
price-sensitive markets about **20–25% below** it. Granite statistics show much bigger gaps, but much of that comes from
different products going to different places (thick countertop slabs in exotic colours to the West; tiles and
commercial colours to the Gulf and South Asia). The product price already covers colour, grade and thickness, so the
market % only has to cover the gap for the **same** slab: start at about **half** the like-for-like spread —
**+10 / 0 / −5 / −10** — and widen it only when the company's own won / lost records show where it loses or leaves
money on the table.

## 2. Evidence: prices by destination

**Indian ceramic tiles, 2023–24 average export prices** (Ceramic World Review / MECS data, extract):
Africa about €2.8–2.9/m²; North America and EU about €4.4–4.5/m²; non-EU Europe about €5.3–5.4/m²; national average
€3.8/m²; the cheapest African countries about €2/m². Around the average: premium about +15–20%, price-sensitive about
−25%, the cheapest about −45–50%. Indian porcelain tile to the UAE sold for about €4–5/m², close to US/EU levels.

**Indian polished / worked granite (HS 6802.93), India-reported exports 2024, USD per tonne** (WITS / UN Comtrade
extracts; unit value = value ÷ net weight): Australia 1,009 · UK 875 · Germany 665 · Canada 618 · USA 555 ·
Malaysia 457 · Kenya 376 · China 346 · Turkey 339 · Saudi Arabia ~374 · Qatar ~319 · UAE ~285 · Oman ~210 ·
Bangladesh 292 · Nepal 169 · Viet Nam 284 (re-processing — not a guide for a band). All destinations, 2023: about USD
400/t. US-reported imports from India (2023) work out to about USD 798/t (Brazil USD 724/t). In Kuwait (2023), Indian
stone (about USD 320/t) competed head-on with Chinese stone (about USD 302/t), while Italian stone fetched about USD
1,600–1,700/t. Chinese processed granite fell to about USD 496/t in 2025 (StoneTrades, extract).

**Other stone:** Turkish marble 2024 — Australia USD 592/t against Israel USD 302/t. Worked marble (HS 6802.91) from
India 2023 — USA USD 4,244/t against a USD 1,662/t average; UAE USD 883/t.

**What drives the gap:** buyer income and retail prices; the competing producer in each market (China, Turkey, Brazil,
Italy); quality expectations; payment risk (better handled through payment terms than the band); freight and duty
(under FOB the buyer pays them, but they lower what a market can pay). Academic work on Chinese and Indian exporters
(Manova & Zhang 2012; USITC 2016) finds that the same firm charges different prices by destination.

## 3. How exporters set and review bands

The concept is the **international price corridor** (Simon-Kucher): each market has its own price, inside a set
corridor, so that grey trade from cheap to dear markets does not pull every price down. No published source gives a
corridor width for stone. Practitioner advice: 3–5 tiers around a reference price, with floors and ceilings and an
approval step for any price outside the band; review exceptions monthly (prices actually achieved, won / lost by how
the price compared); re-set the tiers every 6–12 months, or sooner after a currency, duty, credit or competitor shock.

## 4. Grouping countries

The World Bank income list is the only one that covers every economy (218) in four tiers and is updated every 1 July.
The current list is **FY2027** (1 July 2026; thresholds: low ≤ USD 1,175; lower-middle to 4,635; upper-middle to
14,375; high above). This year Jordan, Micronesia, the Philippines, Sri Lanka and Viet Nam moved to upper-middle and
Togo to lower-middle; nobody moved down. The snapshot the app uses is in
`docs/research/destination-markets/world-bank-income-fy2027.json` (api.worldbank.org, fetched 2 Dec 2026).

| Market | Rule | Named exceptions |
|---|---|---|
| **Premium** | Established rich buyers: USA, Canada, UK, Ireland, Germany, France, Belgium, Netherlands, Luxembourg, Austria, Switzerland, the Nordics, Australia, New Zealand, Japan, Korea, Singapore, Hong Kong, Taiwan, Israel | — |
| **Standard** | Every other high-income and every upper-middle-income country | Price-led high-income countries (Eastern EU, Greece, Cyprus, Malta, Russia, Chile, Uruguay, Panama, small territories); stone-producing rivals (Italy, Spain, Portugal, China, Türkiye, Brazil, Iran) |
| **Gulf** | Exactly the six GCC states (all high income): Saudi Arabia, UAE, Qatar, Kuwait, Oman, Bahrain | Jordan, Iraq and Egypt follow their income group |
| **Value** | Lower-middle and low income | Sri Lanka and Viet Nam stay Value despite moving up in FY2027 |

The Gulf sits below Standard although it is rich: Indian and Chinese stone compete there head-on at low prices, while
Saudi giga-projects also buy premium white and beige marble — so −5%, not Value's −10%.

## 5. Risks and controls

- **US trade remedies on engineered quartz:** anti-dumping (A-533-889) and countervailing (C-533-890) orders since 2020,
  continued in January 2026; a US safeguard on quartz from 15 Aug 2026 (tariff-rate quota, +25% within, +50% above).
  +10% Premium on quartz to the USA may not hold — a category may set its own %. No current measures were found on
  Indian natural granite or marble in the US, EU or Gulf (the EU and GCC have measures on Indian ceramic tiles).
- **Dumping exposure:** different prices by destination are not dumping in themselves; the risk is a price below the
  Indian domestic price or below full cost plus profit. The minimum price (cost ÷ (1 − margin), D-245) and the lowest
  margin allowed for any market protect against that.
- **Indian rules:** nothing bars different prices to different countries; each shipping bill and invoice must state
  the true price, the full value must come back within nine months (RBI), and there must be no side payments or
  rebates after shipment. A written band table, with the market recorded on each order line, is the company's defence.
- **Resale into dearer markets / an associate naming a cheaper country:** take the market from the country of
  destination and check it against the Bill of Lading (port of discharge, consignee country); a difference is flagged
  to the MD / ED (D-441: a warning — the order goes on) and counted in the monthly report.
- **EU competition law:** price differences between EU countries are allowed; never forbid an EU buyer to resell into
  another EU country.

## 6. Recommended starting table (adopted, D-441)

| Market | Price % | Margin | Why |
|---|---|---|---|
| Premium | **+10%** | Standard margin | like-for-like premium about +16%; start at about half |
| Standard | **0** | the global margin | the market the current quote already wins in |
| Gulf | **−5%** | its own margin if needed | head-on competition with Chinese stone at about USD 300/t |
| Value | **−10%** | its own margin if needed | like-for-like about −26%; the minimum price limits it anyway |

Each market's minimum price is cost ÷ (1 − its margin): without a lower margin, a negative % often stops at the
Standard minimum (see the "How price % and margin % work together" pop-up in the app).

## 7. Review

Monthly: MD / ED check Reports › Prices by destination market (quotes, won / lost, win rate, lines at the minimum,
lines switched to another market, destination changes, each associate's share of Gulf / Value orders). Every July:
full reset with the new World Bank list and the last 12 months of the company's own FOB prices. At once after a duty,
tariff, currency, credit-rating or Chinese-price shock.

## Sources (as found on 27 Nov 2026; several read from search extracts)

World Bank country classifications (blogs.worldbank.org, datahelpdesk.worldbank.org, api.worldbank.org); WITS / UN
Comtrade product pages for HS 680293 / 680223 / 251611 / 680291; Ceramic World Review (Indian tile exports 2023);
StoneTrades (China stone market 2025); Arab News (Saudi projects); Simon-Kucher (international price corridors);
European Central Bank (2023, price differences between euro countries); Manova & Zhang (2012); USITC (2016); US ITA /
USITC / Federal Register (quartz AD/CVD orders and the 2026 safeguard); EU trade defence pages; RBI Master Direction on
export of goods and services; CBIC export valuation rules; CMS on the EU vertical block exemption (2022/720);
Consten & Grundig (1966).
