# 21 — Departments, "Log in as" and who sees what

NexaCrest is organised in **departments** (Sales & Export, Procurement,
Logistics, Accounts & Finance, Company Management, Audit & Compliance,
Administration). Each department has its own ladder of **designations** —
Executive, Manager, Director — and each designation is its own **role**:
the set of things that person may see and do.

Day to day, nobody edits permissions. To give someone access, add them to
a department. To take it away, end that membership.

## Logging in as a department

- Someone in **one** department goes straight in, working as that
  department.
- Someone in **more than one** department sees **Log in as** after the
  password (and 2FA) step, and picks one. Tick **Start here next time** to
  skip the question from then on.
- The menu always shows **Logged in as** with the designation and the
  department, in the department's colour.
- **Switch department** (under it) changes department without logging
  out. The app reloads with that department's menus and data.
- Someone who is in no department yet works with their own role (the one
  on their user page), exactly as before.

Every change a person makes is recorded in the Audit Log with the
department they were working as at the time.

## Users & roles › Departments

**Users & roles › Departments** shows every department with its Executive,
Manager and Director, how many people hold each designation today, and
the role behind it. From this page Admin can:

- **Add a department** — name, a short code (e.g. QUALITY) and a colour.
- **Add a designation** — department, title, level, and its role: either
  a new role with the same name (then set its permissions with the role
  link) or an existing role.
- **Edit** a department (name, colour, active, sees the whole company) or
  a designation (title, level, active, approval limit in rupees).
- **Approval limits are MD/ED only** (QA Round 8, R8-N10). A designation's
  approval limit and its level (making it 'director', which means no limit)
  change only for holders of **Manage approval limits** (seed: Managing
  Director, Executive Director; Super Admins as usual) — and never on a
  designation the person holds themselves (main role or membership).
  Everyone else with Admin rights sees the level and limit read-only with
  the note "Only the MD or ED changes approval limits." (on their own
  designation: "Your own designation — another MD/ED changes it.") and can
  still change the title and active switch. A refused change says
  "Only the MD or ED can change an approval limit or make a designation
  'director'." or "You cannot change the approval limit of a designation you
  hold yourself." Every change is in the audit log as APPROVAL_LIMIT_CHANGED
  with the old and new level and limit.
- **Preview the app as this** — see the app exactly as that designation
  sees it. Admin's own extra rights are off during a preview. A yellow
  banner stays at the top; **Exit preview** returns to Admin.
  **A preview is look-only (6 Nov 2026, D-258):** nothing can be saved,
  approved or sent while previewing — every save is refused except
  **Exit preview** and log out.

A department or designation switched off can no longer be chosen at
"Log in as"; people in it fall back to their other departments.

## A person's departments (Users & roles › Users › Edit)

The **Departments** section on the user page lists the person's
memberships, current and past.

- **+ Add membership** — choose the department and designation and the
  date it starts.
- **End** — give the last day. The membership stays on record; from the
  next day it can no longer be chosen, and if the person is working as it
  at that moment, it stops at once.

Founder accounts cannot be changed through the application.

## Nobody raises their own rights

Owner decision 1 Nov 2026. Whoever manages users and permissions:

- **cannot give a permission they do not hold themselves** — not on a
  role, not as a personal exception, not by giving someone a role or a
  department membership that carries it;
- **cannot change their own rights** — not the permissions of a role they
  work under, not their own role, not a personal exception or membership
  for themselves. Another administrator does it.

Removing a permission is always allowed. So the System Administrator
(users, settings, templates, lists — no business money) cannot tick money
permissions onto any role, and has no full data export. The Operations
Manager, like the Order Coordinator, sees no money (confirmed 1 Nov 2026).

## Personal exceptions

Rarely, one person needs one extra right outside their department (for
example, covering for a colleague). **Users & roles › Roles and permissions → Grant an extra
permission** takes a reason and, now, an optional **Until** date. From the
day after that date the exception no longer applies; the list shows it as
"ended".

## Which reports a role sees (D-379)

Besides permissions, each role has a **Reports** tab (Off / Own / Department / All per report) — see
SOP 14. Department means the person's current departments here. A person in several departments gets the
highest level of their roles; an extra on Edit user can raise one report for one person.

## Who sees which money

Each designation's role says which money its people may see. The default
set-up (all editable in **Users & roles › Roles and permissions**):

| Money | Sales & Export | Procurement | Logistics | Accounts & Finance, MD/ED, auditors, CA |
|---|---|---|---|---|
| Selling prices — unit prices, FOB, order values; the QT, PI, OC, amendment and COO preparation documents | ✅ | – | – | ✅ |
| Buyer invoices (D-496) — the Commercial Invoice and the Final Debit Note | – | – | ✅ | ✅ |
| Buyer payments (D-497) — amounts received and due, remittances, payment screenshots | – | – | – | ✅ |
| Purchase prices — Supplier PO values, supplier bills and their scans, the factory cost in the catalogue, the Supplier PO document | – | ✅ | – | ✅ |
| Logistics costs — CHA, transport and packing costs in the catalogue, logistics bills and their scans, the BL Instruction, the freight-cost report | – | – | ✅ | ✅ |

**Buyer payments — Finance only, two people (D-497, owner 4 Dec 2026).**
Sales does not see or record the buyer's payments. Accounts / Finance
records each receipt; a **different** person clears (confirms) the payment —
a second Accounts / Finance person, or the MD or ED. Whoever recorded it
and tries to clear it sees: *"You recorded this payment yourself — another
person must clear it: a second Accounts / Finance person, or the MD or ED
(D-076)."* The MD and ED may clear what they recorded themselves (Admin ›
Self-approval rules › `payment_clear`, which Admin can change). A short
payment still goes through Approvals (`short_payment`).

**Logistics bills — maker and checker (owner, 2 Nov 2026).** Logistics
(Executive, Manager, Director) adds the CHA, transport and freight-forwarder
bills (**Add logistics partner bills**) and sees their status; only
**Manage supplier payments** holders (Accounts, Finance, management) record
the payment. Export Compliance and Procurement do not add logistics bills.

Where money is hidden, the page still shows the **status**: for example
Logistics sees "Remittance recorded on 3 Jun" without the amount, and Sales
sees "Supplier advance: paid on 12 Jun" without the bill.

Downloads follow the same rule. A document, a bill scan or a payment
screenshot downloads only for someone who may see the money it carries
**and** who can open the order. The order dossier ZIP leaves out the files
a person may not see. The order page shows such a file as plain text
("Screenshot received", the file's label) instead of a link that would be
refused.

**Every copy follows the rule, not only the current one (2 Nov 2026).**
A document's draft copy, an earlier approved copy that a newer revision
replaced, and every older CAFIN copy carry the same money as the current
one, so they download (and appear in the dossier ZIP and All Documents)
only for the same people. The All Documents panel and the document counts
list only what the person may open.

**Audit trails and reports hide amounts too.** In the Audit Log, an
order's audit log, the Full Audit Trail of an order report (and their CSV
files) and the dashboard's Recent Activity, an entry about money the person
may not see shows its action, date and person, with the amounts replaced by
"— hidden (no permission to see these amounts)". Reports that show selling
prices or buyer payments (client, aggregate, trends, products, performance,
amendments, payments, today's payments, ageing) open only for someone who
may see that money; the others get "You do not have permission to see the
amounts in this report." Product list prices need selling-price rights.

**How this is checked.** An automatic test (`e2e/tests/12-money-matrix.spec.js`)
signs in as one person of every role, opens about 75 screens, reports and
CSV files, tries every file of a sample order and lists the dossier ZIP,
and fails if any amount appears for a role that may not see it.

**Procurement sees the order number, not the client.** Anyone working as
a Procurement designation sees orders by their number only: the client's
name is left off the order page, the orders list and the Kanban board.

Who does which money step:

- **Supplier PO and production** (Steps 7a–7d, production status) —
  Procurement ("Supplier PO and production" permission). Someone in Sales
  who also handles suppliers needs a Procurement membership.
- **Freight remittance** (Step 9c) — whoever records buyer payments
  (Sales / Accounts); **freight cleared** (Step 9d) — Accounts ("Clear
  payments").
- **Mark fully settled** (Step 13) — Accounts & Finance ("Mark an order
  fully settled").

Steps added 1 Nov 2026 (gap list):

- **Pre-shipment inspection result** (Step 8a) — whoever handles shipping
  ("Manage shipping & freight", usually Logistics); a **Failed** result
  alerts everyone with "Override shipment gates".
- **Release the Bill of Lading step** (10f) when the before-shipment
  balance or the inspection is not cleared — MD, ED, Admin ("Override
  shipment gates"), with a written reason.
- **Clear a short buyer payment** — MD, ED, Admin, Finance Director
  ("Approve short payment"), with a written reason.

Associates (outside agents, [Chapter 24](./24-associates.md)) are not
staff and have no department: they sign in to their own portal. Staff
see them through "Manage associates" (MD, ED, Admin), "View associates"
(Sales — who introduced which client, no amounts) and "Associate bank &
tax details" (Finance, MD, Admin).

The Commercial Invoice carries selling prices, so Logistics does not
download it. Sales sends the CI and packing list to the CHA. If one
logistics person must download it, Admin gives that person the "See
selling prices" permission as a personal exception, with a reason and an
end date.
