# Department mailboxes — set-up steps (owner decision D-496, 4 Dec 2026)

The app now sends each e-mail from its department's mailbox, with Reply-To that mailbox and a copy only to it
(Quotation / PI / OC → Sales; Commercial Invoice / Debit Note / payments → Accounts; supplier links and POs → Purchase;
shipment readiness / BL → Logistics). Until a mailbox is set, that department's e-mails go from the main address as
before. Addresses below are placeholders — use your own domain.

Every change made in Zoho gets a row in `docs/zoho/zoho-change-log.csv` at the time it is made (standing rule).

## 1. In Zoho Mail Admin Console — create one group per department

For each of `sales@`, `accounts@`, `purchase@`, `logistics@` (your domain):

1. Zoho Mail Admin Console › **Groups** › **Create**.
2. Name: Sales (Accounts, Purchase, Logistics). E-mail address: `sales@yourdomain`.
3. **Members:** only the people of that department (e.g. Sales: the sales executives and sales manager; Accounts: the
   accountants and finance manager). Add the MD / ED only if they want every reply.
4. **Who can send to the group:** Everyone (buyers and suppliers must be able to reply).
5. **Group settings:** turn on **Shared mailbox / Streams** (so replies are kept in one place the members can see), and
   **do not** add a forward to any outside or company-wide address.
6. Save. Log the change in the Zoho change log.

## 2. Let the app send as these addresses

The app sends through the SMTP account in its `.env` (`SMTP_FROM_ADDRESS`). Sending "from" another address of the same
domain works when the domain's SPF record already allows that mail server — it does, since the main address is sent the
same way. If the mail server refuses a department address, the app re-sends from the main address with the department
Reply-To (the e-mail is never lost) and writes a line in the error log; in that case allow "send as" for the group in the
mail server (Zoho: Admin Console › Groups › the group › **Send mail as group** for the SMTP user).

## 3. Enter the addresses in the app

Settings › **Mail** › Sales mailbox, Accounts mailbox, Purchase mailbox, Logistics mailbox (full addresses). On a fresh
install, the README's install SQL (part F) sets them.

## 4. Check

Send one Quotation and one Commercial Invoice from a test order (testing mode off for a test buyer address you own):
the Quotation must come from `sales@` and reply to `sales@`; the invoice from and to `accounts@`; each copy only in its
own group. Then remove the old company-wide copy addresses from Settings › Mail › "Copy every e-mail to" if they include a
shared or Sales address — department e-mails no longer use that list, but other notices still do.
