# What the requirements ask for that is not built

Checked on 2026-12-22: Docs 01 to 21 of the requirements PDF against the code (backend `3c5e128`, frontend `d55c44d`). This is a list of differences, not a plan. What has been built since is taken out.

**How it was checked:** every section was read and compared with the server and the screens, by reading the code. The app was not clicked through.

- ✓ = looked up a second time in the code and confirmed.
- No mark = found in the first reading, not checked a second time.
- (optional) = the document itself says optional, "can", "may" or "where permitted".

## 1. Broken, or against a rule in the documents

Fixed on 2026-12-22 and out of this list: e-mailing a sales order, deleting a customer who paid an advance, opening old records of Sales, Purchases and Expenses once they are off, an advance's link in an account's history, and the logo and signature of issued documents.

- ✓ **Point of Sale, unconfirmed payments:** a sale whose card or mobile payment still waits to be confirmed is completed, invoiced and counted as a sale at once. The document says not until it is confirmed. Waiting at all is a tick box on each payment method, off to start (18.10, 18.16, 18.38).
- ✓ **Other apps turned off:** the records of Point of Sale, eCommerce, CRM and Subscriptions do not open to read once their app is off. A POS return or an online order is still listed in Documents (Doc 01 §8).
- ✓ **Item categories and brands** in use can be deleted; there is no way to only switch them off (Doc 11 §18).
- ✓ **Missing permissions:** recording an exact duplicate purchase or expense, changing a transaction's exchange rate, and changing its tax each need a permission of their own. None has one (Doc 09 §11, 10 §11, 11 §7, §11).
- ✓ **Online store, settings that do nothing:** its own domain, its languages and its currencies can be set, but the store opens only at `/store/{code}`, in English, in one currency (19.4, 19.5).
- ✓ **Admin portal, feature flags:** they can be made and scheduled, but nothing in the app checks one (15.12).
- ✓ **Locations:** a location's time zone must be entered, but nothing uses it (Doc 12 §16, §17).

## 2. Missing or half built, by document

What is in part 1 is not repeated.

### Doc 01, Product Foundation

- ✓ The screens are in English only (§14).
- A country cannot require taxes or legal tax details (§12) (optional).

### Doc 02, Dashboard

- ✓ Recent Transactions shows only together with the chart, so some limited roles get no list (§9).
- ✓ Amount Received, and the Payments Received report, leave out customer advances (§11, Doc 05 §20).
- Account balances are not also shown in the base currency (§8) (optional).

### Doc 03, Contacts

- Tax Treatment choices do not follow the country (§8).
- A country cannot override a contact's or an item's tax defaults (§8, Doc 04 §10).
- ✓ Export is CSV only, with no file format to choose (§15).

### Doc 04, Items

- The country cannot decide whether a combo's tax is on the combo or its parts (§14).
- ✓ An invoice shows a warranty's length only, not its terms or when it starts (§15).
- A warranty can start on a "Manual Activation Date", but there is nowhere to enter that date (§15).

### Doc 05, Payment Accounts

- ✓ No fee on a transfer (§13) (optional).
- The exchange rate of a transfer cannot be typed; it is worked out (§13) (optional).
- ✓ No responsible user on a cash account (§7.1) (optional).
- An expense for a fee is not linked to its transfer or payment (§15) (optional).
- ✓ Activating or deactivating an account has no permission of its own (§18).

### Doc 06, Documents

- ✓ A document's language can only be English (§14, §15, Doc 11 §20).
- ✓ One template for each document type on every plan; no several templates or advanced branding on higher plans (§14).
- Credit notes' payment statuses are not in the filter (§4).
- ✓ View Payment History is missing from the row menu of purchases and expenses (§9).

### Doc 07, Basic Reports

- ✓ No report can be filtered by document status (§3).

### Doc 08, Sales Lite

- ✓ No permission of its own for exporting sales data, and no Export button on the sales lists (§23, 16.27).
- ✓ A revised quotation's or proforma's PDF does not show the revision number or date (§12).
- ✓ Changing the currency of a converted draft does not ask first (§18).
- Listed as "requiring full Sales" (§25), not asked for again in Doc 16, and not built: commissions, automatic reminders for ordinary invoices, quotation templates, and a customer portal for customers without a subscription.

### Doc 09, Purchases Lite

- ✓ The list has no Amount Paid column (§8).
- ✓ The list has no Supplier filter (§8).
- A file cannot be attached while recording a payment, only afterwards; expenses the same (§12, Doc 10 §12) (optional).
- The same cost entered as a purchase and as an expense is not noticed (§3, Doc 10 §2).

### Doc 10, Expenses Lite

- ✓ The receipt cannot be added while recording an expense, only after saving it (§5).
- ✓ The list has no Payee filter (§8).
- Tax that can be claimed back is not told apart on an expense's page or PDF (§6, §14).

### Doc 11, Business Setup and Settings

- The business's language changes nothing except marketing e-mails (§4, §5).
- ✓ No Default Email Language to choose (§22).
- ✓ No reminder in Settings to set up taxes after "Decide later" (§8).
- ✓ No Tax Calculation Method (§9). The document does not say what its choices are.
- A draft with an expired tax rate is refused; it does not offer to work the tax out again (§10).
- ✓ Showing the year or month in a number and restarting the numbers are one choice, not two (§21).
- The decimal and thousands separators come with the number format and are not chosen separately (§5).
- The base currency cannot be changed at all after the first transactions; the document asks for a controlled way (§7).

### Doc 12, Users, Roles and Locations

- The users list has no Default Location column, and cannot be searched by location (§5).
- A user or a location has no View, only Edit (§8, §18).
- A person's own language is saved, but the screens stay in English (§22).
- Two notices cannot be switched off (§22).
- A payment account is for one location or for all, not for several (§21).
- An advance without an order, and a transfer between accounts, have no location (§21).
- Deleting a location does not check online orders, advances or marketing journeys (§19).
- Users and locations over the limit are chosen after a downgrade, not before (§25). Doc 13.14 describes it the way it is built.
- Apps bring no role templates of their own (§11) (optional).

### Doc 13, Apps Center and Billing

- ✓ No Configure button on an app (13.5, 13.6).
- No "Setup Required" status, list of what an app needs, or short setup (13.6, 13.7).
- ✓ Dashboard sections are named only for Sales, Purchases and Expenses, and the newer apps add no quick actions (13.6, 13.7, 13.8, 13.20).
- ✓ Before an app is turned off, unfinished work is counted for Sales, Purchases, Expenses and Subscriptions only, not for registers, held sales, online orders or CRM (13.8).
- What will stop is said for Subscriptions, Marketing and Loyalty only, and abandoned carts are still marked while eCommerce is off (13.8).
- Full Sales, CRM, full Purchases, full Expenses and Inventory have a one-line description and no list of features (13.6).
- ✓ No notice when the business itself downgrades or schedules a cancellation (13.19).
- Suspended, Downgraded and Cancelled are not shown to the business as statuses of its plan (13.12).
- Trials are set by plan only, not by country or promotion (13.12).
- Not shown on an app: "Trial Available", "Suspended", what data it uses, and the countries it is offered in (13.6).
- User and location limits are not checked before an app is turned on (13.7).
- No extra charges are shown, and extra storage cannot be bought (13.6, 13.7, 13.17) (optional).
- App names, descriptions and categories cannot be translated (13.22).
- A plan's report and support levels are only words on its card (13.2, 15.8).
- The billing currency follows the business's base currency, not its country or payment provider (13.16).
- Analytics, Data Import, Migration and External Sync are not listed, even as coming soon (13.4).

### Doc 14, Shared Platform Services

- ✓ The search at the top finds contacts, items, sales documents, purchases, expenses and payments only. It misses online orders, POS receipts and returns, subscriptions, leads, opportunities, deliveries, returns and advances (14.16).
- ✓ Attached files cannot be previewed, only downloaded (14.12).
- ✓ Comments exist only on sales documents, purchases, expenses, leads and opportunities (14.14).
- On newer records (subscriptions, campaigns, loyalty, online products, price lists, deliveries, settings) two people editing at once are not warned: the last save wins (14.22).
- The location chosen at the top does not narrow the lists of transactions or the apps' overviews (14.3).
- Handing the business over to another owner notifies no one (14.15).
- Notices are in English only (14.15) (optional).
- Allowed file types and sizes can be set for attachments only (14.12).
- "Today" on a new form is the day on the person's device, not the business's (14.2).
- The Activity Log does not say which part of the system did something by itself (14.14).
- PDFs, exports and reports are made while the person waits, not in the background (14.20).
- Payments, advances and transfers do not keep the date and source of their exchange rate (14.9).
- Tax rates, payment terms, expense categories, roles, pipelines, shipping and POS payment methods do not keep who made or changed them (14.5).
- Internal events exist for turning apps on and off only (14.19).
- Some messages say "Deactivate it instead" where the screen says Archive (14.23).

### Doc 15, System Administration Portal

- ✓ Packages can be edited but not created (15.8).
- No prices by country or region, tax treatment, included usage or price for extra usage (15.9). Customer type and setup fee (optional).
- ✓ The Super Administrator role cannot be given (15.25).
- An administrator cannot suspend many businesses at once, change a business's owner, or permanently delete a business (15.25).
- No second administrator's approval for high-risk actions (15.3, 15.14, 15.25).
- No editable texts for subscription confirmation, renewal, suspension, package changes, usage limits, announcements, maintenance and most security alerts (15.20).
- ✓ Countries have no regions, tax templates, document terminology or legal rules (15.19).
- Subscription tax has no customer type, tax-inclusive prices, required tax number, exemptions or disclosures (15.16).
- Usage covers users, locations, storage and apps only (15.18).
- Much of an app's record, and how Lite and full versions relate, is fixed in the code (15.10, 15.11).
- Payment providers have no currencies, methods, webhook status or settlement details (15.15) (optional).
- Data-retention rules can be read but not changed, apart from how long exports are kept (15.24).
- A business's page shows no security alerts (15.5).
- Subscriptions have no Downgraded status, original start date or true cancellation date (15.13).
- Restricting or suspending a business takes effect at once, with no date to set (15.6).

### Doc 16, Sales

- ✓ No shipping charge on invoices (16.12).
- ✓ A return cannot be made from an invoice, only from a sales order or its delivery (16.17).
- A return's Refund, Credit Note, Replacement or Repair is only a label; nothing is made from it (16.17).
- ✓ A price list cannot be chosen on a document; the app picks it (16.6, 16.7, 16.9).
- The Overview has no status filter and does not count returns (16.5).
- Missing statuses: Accepted for proformas, Viewed for quotations and proformas, Credited and Cancelled for invoices, and Partially Delivered, Partially Returned and Returned for deliveries (16.7, 16.8, 16.10, 16.12).
- When staff mark a quotation accepted, how it was accepted is not asked (16.7).
- An invoice is not linked to its delivery, and does not show its price list once saved (16.12).
- A price rule's own dates cannot be entered on the screen (16.19).
- A deposit invoice starts without tax, whatever the country (16.14).
- A deposit invoice cannot be made straight from a proforma (16.8).
- Accepting or rejecting for a customer, and viewing sales reports, have no permission of their own (16.27).
- Partial deliveries cannot be turned off (16.23).
- Notification texts cannot be edited, and returns and advances have no printable document (16.23).
- An order's progress does not show the quoted quantity (16.28).

### Doc 17, CRM

- ✓ Two leads cannot be merged; contacts can (17.21).
- ✓ A lead's files stay behind on the lead when it is converted (17.11).
- ✓ CRM data cannot be exported from its lists, and there is no permission for it (17.30).
- No settings for lead statuses, duplicate rules or conversion rules (17.26).
- A sales team has no locations, pipeline, countries or assignment method (17.24).
- A call that already took place cannot simply be logged (17.15).
- An existing sales document cannot be linked to an opportunity later (17.2).
- Leads are not matched by tax number or external reference (17.11, 17.21).
- Marking an opportunity won does not record its sales document (17.16).
- Managing pipelines and stages has no permission of its own (17.30).
- (optional) Participants on an activity (17.17), sales returns on a contact's page (17.20), separate source details (17.8), abandoned carts reaching CRM (17.27), a rule that qualifies leads by score (17.22).

### Doc 18, Point of Sale

- ✓ Offline mode (18.29). The document says "where enabled".
- ✓ Printing, e-mailing or downloading a receipt, and making a formal invoice, work only for the session's last sale (18.18, 18.19).
- ✓ Orders have no statuses such as Returned, Partially Returned or Refunded, and no status column or filter (18.10).
- ✓ The cashier cannot add a new customer while selling (18.11).
- ✓ A sale without a customer needs a Walk-in Customer set first (18.11).
- A named customer cannot be required above an amount (18.11).
- ✓ No salesperson can be set on a sale, so the Sales by Salesperson report is empty of names (18.9, 18.36).
- ✓ Selling on credit needs the full Sales app (18.17).
- ✓ POS data cannot be exported from its lists, and there is no permission for it (18.37).
- ✓ No receipt template for each register (18.4, 18.5, 18.32).
- No settings for credit sales, returns and refunds, or notifications (18.32).
- A digital product's download, link or licence is not given at the till (18.8).
- X and Z reports show refunds paid in cash only (18.28).
- No unit to choose, and no rule for which items may be sold in decimals (18.7, 18.8).
- ✓ A session cannot be suspended (18.6).
- No provider or terminal on a payment method, and no numbering by year (18.15, 18.20).
- ✓ Return without a receipt (18.23) (optional).
- (optional) Notes and files on a return (18.23), price list, reference, delivery and tags on an order (18.9), opening a cash drawer and a customer display (18.30), signing in again for sensitive actions (18.31), links to Customers and Items (18.3).

### Doc 19, eCommerce

- ✓ Unpaid orders never expire (19.22).
- ✓ The cart shows no discounts or estimated shipping (19.14).
- ✓ Search results cannot be ordered by relevance (19.12).
- Customers cannot download a payment or refund receipt (19.16).
- No Order Tracking page by order number (19.6).
- No payment link for an ordinary sales invoice (19.23).
- No alternative text for pictures (19.36).
- The store's e-mails can be added to, but not rewritten (19.37).
- Staff cannot give one product a special price on an order (19.13).
- Orders are not held for failed verification or a restricted country (19.24).
- No preorder rules, and no catalog visibility in Settings (19.37).
- (optional) Paying with customer credit (19.22), shipping zones by distance (19.26).

### Doc 20, Customer Subscriptions

- ✓ In the customer portal, customers cannot ask for a plan change, update their billing address, or pause (optional). They also do not see their usage or receipts (20.28).
- The online store gives no way into the customer portal (20.34).
- ✓ A cancelled subscription cannot be made active again (20.22).
- No Payment Failures page (20.3).
- The Overview filters by date only, and does not show failed payments or upcoming invoices (20.4).
- A subscription's page does not show the total owed or the last payment (20.9).
- No grace period, and customers are not warned before a suspension (20.5, 20.27, 20.33).
- No cancellation policy on a plan or subscription (20.5, 20.9, 20.33).
- No settings for billing anchor rules or revenue figures, and the trial, renewal, suspension, failed-payment and portal e-mails cannot be edited (20.33).
- No permissions of their own for payment failures, reminder rules and portal settings (20.37).
- Reports only partly there: Dunning Activity, Payment Success and Failure, Cancelled and Expired, Scheduled Cancellations, Plan Performance (20.36).
- The confirmation is drawn again from the customer's present details; no issued copy is kept (20.29).
- Items do not hold recurring or usage prices; only plans do (20.34).
- (optional) Cancellation confirmation and subscription agreement (20.29), follow-up tasks for staff (20.27), a plan's minimum commitment, end date, price list, countries and who may take it (20.5), trials ending, renewals, upcoming invoices and failed payments on the Dashboard (20.35).

### Doc 21, Marketing and Loyalty

- ✓ In the online store, a customer's account does not show their points, tier, history or rewards, and they cannot join there (21.32).
- ✓ Audiences cannot be filtered by loyalty tier, coupon use, or who opened or clicked (21.8) (optional).
- Contacts cannot be imported into a fixed audience, only picked one at a time (21.8).
- ✓ The page a campaign is sent from has no preview (21.13).
- ✓ Who opened or clicked is not shown, only totals (21.15).
- ✓ Sales invoices and POS sales do not keep the campaign they came from (21.2, 21.32, 21.33).
- ✓ No sending in the recipient's time zone (21.11).
- ✓ No journey for a failed payment or for winning customers back (21.32).
- ✓ A contact's page does not show the campaign and journey e-mails they were sent (21.32).
- ✓ The texts for a tier change, a referral reward and a gift card cannot be edited (21.31).
- Only one sender for the business, and none to choose on a campaign (21.11, 21.31).
- No business-wide coupon settings or referral rules (21.31).
- Rules by region are only a list of countries not sent to (21.6).
- (optional) Crediting sales to a campaign by coupon, tracking parameter, referral code or form (21.16, 21.17), messages inside the store or app (21.10), automatic expiry of sold gift cards and unclaimed value (21.27), a campaign's budget, source, tracking parameters and own frequency limit (21.11), quiet hours in the recipient's time zone (21.18).
- ✓ Old words on a screen: the loyalty programme's form still says redeeming points "comes later". It is built.

## 3. Cannot be finished in the code alone

- **A payment gateway:** customers paying online by card, payment links that take the money, and collecting subscriptions automatically.
- **Message providers:** SMS, WhatsApp and push messages, and what depends on them.
- **The mail service's own reports:** delivered, bounced and complained, and sending from a business's own e-mail domain.
- **Other services and devices:** delivery carriers, website certificates, fraud checks, licence keys, virus scanning, exchange rates, card terminals, scales and fiscal printers.
- **Documents not written yet (22 to 52):** Inventory, full Purchases and Expenses, Accounting, Banking, Tax Management, Projects, Helpdesk, Field Service, Approvals, Electronic Signatures, OCR, Analytics, AI, API and webhooks, and languages and country rules. Inventory, full Purchases and full Expenses can already be turned on, but their own pages only say they are on the way.

## 4. Seen on the public website, not in the documents

- ✓ The home page's figures are typed in, not real data: "50k+ Active Businesses", "$2.4B+ Volume Processed", "99.99% System Uptime SLA", "150+ Supported Countries". The About page says "Onboarded 5,000+ businesses".
- ✓ The home page's "Build Your Custom Solution" box shows fixed prices for Inventory, CRM, Point of Sale, Accounting and HR & Payroll. No plan charges them, and Accounting and HR are not built. Doc 13.2 says prices must not be hardcoded.
