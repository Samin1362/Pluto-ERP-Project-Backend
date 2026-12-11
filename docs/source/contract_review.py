"""Contract review of 18 Oct 2026: what changed in the API and why. Rendered into 05 section 12."""
import api as A, pages as PG

BASELINE = {"endpoints": 280, "schemas": 191, "pages": 155, "actions": 448}

REASONS = {
    "R-03": "No correction path for a posted return, note, LC payment, LC charge, landed-cost allocation or cash-count adjustment (13 R-03)",
    "R-07": "Sidebar list screens had no list endpoint; sales users could not see receipts without accounting.view (13 R-07)",
    "R-08": "Advances and open credits could never be applied later, and a wrong allocation could not be undone (13 R-08)",
    "R-27": "The voucher forms show a live double-entry and balance; DEC-09 makes the server authoritative (13 R-27)",
    "C-01": "Documents that are printed or e-mailed need a server PDF (quotation, PO, notes, receipts, payments, statement, LC summary)",
    "C-02": "BR-025 lets drafts be deleted, but only invoices, bills, vouchers and stock documents had a delete endpoint",
    "C-03": "The approval drawer (L4) shows one request with its facts; only a list existed",
    "C-04": "B1/C1 'Mark inactive (bulk)' had no endpoint",
    "C-05": "D1 'Import' had no endpoint",
}

REMOVED = [
    ("GET", "/products/{id}/movements", "Redundant: identical to `GET /stock-movements?product_id=` (same table, same schema, same permission)."),
    ("POST", "/sales-invoices/{id}/duplicate", "Redundant and inconsistent: vouchers are duplicated on the client; duplicating now opens E3 prefilled, so no draft or number is created until the user saves."),
    ("PATCH", "/me", "No designed screen edits the user's own name or phone (K14 has none of these fields). Re-add with the screen."),
    ("POST", "/payment-terms", "No designed screen adds payment terms; the six terms are seeded and chosen in K3, B2 and C2."),
    ("PATCH", "/units/{id}", "Units are seeded and added inline in D2; no screen edits a unit."),
    ("DELETE", "/units/{id}", "As above; no screen deletes a unit."),
]
RENAMED = [
    ("GET /incexp/overview", "GET /income-expenses/overview", "Consistent resource naming (no abbreviations)"),
    ("GET /lc/dashboard", "GET /lc/overview", "Same `…/overview` pattern as the other modules"),
]
CHANGED = [
    ("POST /auth/refresh, POST /auth/logout", "Security is the refresh cookie (`refreshCookie`); logout no longer needs a valid access token (R-36)."),
    ("POST /auth/login", "A locked account answers 401 `invalid_credentials` and throttling 429 with Retry-After, instead of 423 (R-12, API part)."),
    ("POST/PUT /vouchers, /vouchers/{id}/post, /submit, /calculate", "Contextual permission: journals need accounting.*, cash vouchers banking.* or accounting.* (R-09)."),
    ("POST /approvals/{id}/approve, /reject", "Contextual: the request's required_permission, never the submitter (R-09, BR-008)."),
    ("GET /audit-logs, attachments", "Contextual: the module permission of the record they belong to (R-09)."),
    ("GET /ledgers", "`purpose` parameter; without accounting.view only ledgers for that purpose are returned (R-26)."),
    ("POST /sales-invoices/{id}/post", "Optional `receipt` posts a cash sale's receipt in the same transaction (R-28)."),
    ("POST /customer-receipts", "No approval step (receipts are outside BR-007); approval_requests removed (R-22)."),
    ("POST /purchase-returns/{id}/post, POST /debit-notes/{id}/post", "The return's entry is the debit note's entry; posting a return-based note separately is refused with `created_from_return` (R-04)."),
    ("POST/PUT /purchase-bills, /purchase-bills/{id}/post, /calculate", "Lines linked to an order line may take at most what it still expects (plus the LC's tolerance when the LC is raised against that order): 422 `order_qty_exceeded`; calculate warns `ORDER_QTY_EXCEEDED` (BR-056). GET /letters-of-credit adds `purchase_order_id`, `purchase_order_number`, `quantity`, `quantity_unit`."),
    ("Stock adjustment, transfer and movement endpoints", "BR-052 cost masking declared; value fields omitted without inventory.view_costs (R-24)."),
    ("POST /invitations, accept", "Branch restriction stored in `user_invitation_branches` (R-18)."),
    ("Reports with `format`", "200 returns the xlsx/pdf/csv file directly; 202 + ExportJob above 5,000 rows."),
    ("All PUT/PATCH with If-Match", "Missing If-Match is 428 `if_match_required` (RFC 6585) instead of 412; a stale version stays 409 `version_conflict` (BR-049)."),
    ("All request bodies", "Strict: unknown properties are rejected (`additionalProperties: false`)."),
    ("Party schema", "Adds `port_of_loading` and `default_purchase_ledger_id`, which PartyInput accepts but the response did not return (found by the slice-1 contract test, 19 Oct 2026). Additive."),
    ("POST /party-groups", "Idempotent (Idempotency-Key, like every other create) and audited; a name already used for that party type is a 422 on `name` (P2.1-BE-02, 22 Oct 2026). Additive."),
    ("GET /parties", "Adds the `country_code` filter so C1 can list international suppliers (P2.1-BE-01, 22 Oct 2026). Additive."),
    ("POST /me/two-factor, POST /me/two-factor/confirm", "Declare 409 `invalid_transition` (set-up while 2-step is already on, or confirm without a set-up) and 429 `rate_limited` on confirm; found while implementing 2-step in slice 1 (19 Oct 2026). Additive."),
    ("All company-scoped endpoints", "May return 503 `company_maintenance` with Retry-After while that company is restored from a backup (11 §8); previously promised in operations but missing from the contract."),
    ("GET /backups/{id}/download", "Permission `settings.restore` (Owner) instead of `settings.backup`; an Owner-only action on K15, no longer a page load (R-11)."),
    ("Database operations (second pass)", "Corrected derived writes: bulk post now posts like the single post; 13 system-entry postings lock number_sequences for the SJ number (R-06); voucher post updates rather than inserts its lines; landed cost updates stock_balances (R-02); allocations create no journal lines; quote/PO convert create the draft document. Rule A23 now enforces these invariants."),
    ("AccountGroup schema", "Adds `used_in_cash_vouchers` and `sort_order` (accepted by AccountGroupInput but not returned, so H3 could not prefill its edit form) and `balance_side` (the balance is an amount, like AccountNode); `children` are AccountNode items (P7.1-BE-01, 25 Oct 2026). Additive."),
    ("POST /supplier-payments", "Declares 422 `backdated_confirmation_required` (BR-053; the payment voucher asks for confirmation like any voucher) (P8.1-BE-01, 26 Oct 2026). Additive."),
    ("Financial reports (DEC-13 / R-25)", "TB, P&L, balance sheet, cash flow, general ledger and the aging reports need the new `reports.financial` (Owner, Finance manager, Accountant; owner decision 25 Oct 2026); Sales staff and Viewer keep `reports.view` for operational reports. H1 and J1 no longer list them as loads (H1 loads `/accounting/overview`; J1 only links to the reports) (P9.0-SETUP-01, 27 Oct 2026). Dashboard money widgets follow in P14."),
    ("GET /reports/trial-balance", "Adds the `branch_id` filter, like the P&L (P9.1-BE-01, 27 Oct 2026). Additive."),
    ("Quotation endpoints", "New 409 `already_converted` (TC-SAL-014) on convert; 409 `invalid_transition` declared on PUT, send, status and convert; 422 `inactive_reference` on create/PUT/convert (P10.1-BE-01, 28 Oct 2026). Additive."),
    ("Quotation schema, PartyInput", "Quotation returns what E10 edits (warehouse_id, payment_term_id, notes, internal_note, sent_at) and converted_invoice_number; PartyInput takes `status` active|prospect on create so E10 can quote a prospect, who becomes active when converted (P10.1-BE-01, 28 Oct 2026). Additive."),
    ("Purchase order endpoints", "PurchaseOrder returns warehouse_id, payment_term_id, exchange_rate, source_note, notes, internal_note, sent_at and the bills made from it; 409 `invalid_transition` declared on PUT, send, status and convert (P10.2-BE-01, 28 Oct 2026). Additive."),
    ("Returns and notes", "Return adds warehouse_id, notes, usage, apply_to_document_id, posted_at, cancel_reason, note_status and audit fields; Note adds its source invoice/bill and return, apply_to_document_id, refund, allocations, posted_at, cancel_reason and amount in words; not_draft / foreign_document / insufficient_stock / invalid_transition declared where they occur (P10.3-BE, 28 Oct 2026). Additive."),
    ("Purchase returns and debit notes", "not_draft / foreign_document / return_qty_exceeds / insufficient_stock / invalid_transition declared where they occur; descriptions state how lines are valued and how manual debit notes post (P10.4-BE, 28 Oct 2026). Additive."),
    ("Stock adjustments and transfers", "StockAdjustment returns warehouse_name, notes, line_count, posted_at and audit fields; StockTransfer returns both warehouse names, vehicle, driver, notes, line_count, transit_loss_value (costs only), its entries and audit fields, so D10/D11 can show and edit what they saved (P11.1-BE-02/03, 31 Oct 2026). Additive."),
    ("Cash counts and reconciliation", "CashCount returns the account name, denominations and its adjustment's number, status and approval request (G2 shows where an adjustment stands); Reconciliation returns the account name, unhandled_count and book_entries (posted book lines not yet matched, G10's right pane); POST …/lines/pair with one line marks it ignored (P12.1-BE-03/05, 31 Oct 2026). Additive."),
    ("Attachments and income/expense (P13)", "GET /attachments lists one record's files (Attachments tabs); AttachmentUpload.attachable_id is optional for a voucher still being written (pending file linked by POST /ie-entries attachment_ids, I6 Remove attachment); RecurringTemplate returns ends_after_count, ends_on, description and last_entry_id; GET /recurring-templates takes page, per_page, kind, active; GET /ie-entries meta adds total_amount. Additive (P13.1, 31 Oct 2026)."),
    ("Line units (P10.7)", "Items may have extra units with a factor (product_units; ProductInput/Product `units`, Product `unit_id`); trade document lines take an optional `unit_id` (base unit when omitted) and return `unit_id` and `unit_factor`; stock, average cost and cost of sales move quantity x factor in the base unit (BR-069). Owner decision 3 Nov 2026 (PEP-464). Additive."),
    ("LC finance (P16 extension)", "New: bank facilities with live utilisation and LC/loan limits (warn or block), PAD/LTR loans created by a financed LC payment (LcPaymentInput financed_by + loan terms; LcPayment financed_by, lc_loan_id), interest quote, repayments, PAD to LTR conversion and reversal, period-end FX revaluation with automatic next-day reversal, LC reports loans and exposure. Warnings LC_LIMIT_EXCEEDED, LOAN_LIMIT_EXCEEDED, LOAN_DUE; errors lc_limit_exceeded, loan_limit_exceeded, repayment_exceeds_outstanding, nothing_to_revalue. Owner decisions 2 Nov 2026 (both own funds and bank finance; import only). Additive."),
    ("Indexes for 1 M journal lines (P17)", "journal_lines (company_id, ledger_id, is_posted, entry_date) gains debit and credit so ledger balances, the trial balance and P&L read the index only; journal_entries adds (company_id, entry_date) so the voucher list orders by date and id without sorting every voucher, and (company_id, entry_date, status) becomes (company_id, status, entry_date) so the drafts beside the trial balance read only drafts. Found by the k6 run on 1 M lines (TC-NFR-001/002; P17.1-BE-02); hand-written migration 2026_11_06_000001 converts existing databases. No API change."),
    ("Signed file downloads documented (P17)", "GET /attachments/{id}/file, /company/{id}/logo/file, /backups/{id}/file and /export-jobs/{id}/file were implemented with their signed-link endpoints but missing from the contract; now listed as public operations reached by the signed link (expires, signature). Found by the route-coverage test TC-NFR-008 (P17.1-BE-04). Additive, no behaviour change."),
    ("LC charges and import settlement (P16)", "LcChargeInput/LcCharge add tax_rule_id: a recoverable import tax (VAT/AT) charge posts to that rule's ledger instead of landed cost (owner decision 1 Nov 2026, pending tax adviser); LcCharge adds posting_status (reversed charges). Warning codes add LC_EXPIRING, LC_DOCUMENTS_MISSING, LC_UNPAID_CHARGES (LC flags) and NOTHING_TO_ALLOCATE (landed-cost preview); bill_allocations keep foreign_amount and fx_amount so LC payments settle import bills by foreign amount with the FX difference to 6603 (06 §12.5). Additive (P16.0-SETUP-01)."),
    ("Settings, users and security (P15)", "GET /invitations lists the open invitations for K8 (they are not members yet, so GET /users cannot carry them); notification_preferences.send_at keeps the daily summary time of K12. Additive (P15.0-SETUP-01, 1 Nov 2026)."),
    ("Dashboards and exports (P14)", "DashboardSummary adds widget_errors (a widget that failed, ERR-8); ExportJobCreate.kind adds report (one report by operationId); ExportJob adds source, format, file_name and created_at for the download list; LensData adds period (as DashboardSummary); Kpi adds trend_pct (sparkline positions 0–100, so the SPA never scales money) and link (the page the tile opens); lens permissions spelled out per DEC-13 (profit and balance lenses need reports.financial). Additive (P14.0-SETUP-01, 1 Nov 2026)."),
    ("Dashboard Today feed (UI redesign A+)", "DashboardSummary adds today: { date, count, items } — the vouchers posted since midnight in Dhaka (time, type, voucher number, party, amount, who posted it, link), newest first, for the A1 Today feed. Same permission and rows as recent_transactions (accounting.view). PEP-478, 12 Nov 2026. Additive."),
    ("Checks before posting (UI redesign A+)", "DocumentCalculation adds checks: [PostingCheck { key, status pass|warn|block, label, line_no }] for sales invoices and purchase bills — the period is open, stock, credit limit, overdue invoices, back-dating, purchase-order quantities — so E3/F3 show what passed as well as what needs attention. Built from the same warnings and PeriodGuard the post uses. PEP-480, 12 Nov 2026. Additive."),
    ("Platform console (PEP-483)", "New /platform/companies endpoints (list, create with an Owner invitation, suspend, reactivate) for platform admins: e-mails in PLUTO_PLATFORM_ADMINS with 2-step sign-in, never a company role, so selling Pluto to many companies needs no shared membership. Me adds platform_admin (shows the console link; PEP-484). Schemas PlatformCompany, PlatformCompanyCreate; errors platform_admin_only, platform_two_factor_required. Owner request 12-13 Nov 2026. Additive."),
    ("Read-only support access (PEP-485)", "POST/DELETE /platform/companies/{id}/support-access: a platform admin opens a company read-only for 15-240 minutes with a reason (table support_access_grants); its owners get a notification and the audit log keeps the start and end; any change answers 403 support_read_only; Me adds support_access while the current company is such a view. Additive."),
    ("Usage overview (PEP-512)", "PlatformCompany adds usage: last sign-in of the company's own people, active people in 30 days, this month's sales invoices, purchase bills and vouchers, and quiet (no activity for 7+ days). Read-only, worked out from existing tables. Owner request 15 Nov 2026. Additive."),
    ("Festival bonus (PEP-524)", "PayrollRunCreate adds kind, bonus_percent, bonus_amount, min_service_months, notes; bonus sheets are payroll_runs kind bonus (lines: basic for reference, other_earnings = bonus), one per month, approve posts Dr festival_bonus_expense (new ledger 6002 Festival bonus) / Cr salaries_payable, paid through /payroll-runs/{id}/payments. Owner 16 Nov 2026 (epic PEP-519). Additive."),
    ("Staff advances (PEP-523)", "staff_advances + staff_advance_recoveries; mapping staff_advances (new ledger 1406 Staff advances). GET/POST /staff-advances, POST /staff-advances/{id}/reverse (only before anything was recovered, 409 advance_recovered). New salary sheets fill advance_recovery from open advances (instalment, capped by balance and pay); PayrollLineChange adds advance_recovery; approving credits staff_advances; cancelling undoes recoveries. Employee adds advance_balance. Owner 16 Nov 2026. Additive."),
    ("Pay salaries (PEP-522)", "payroll_payments + payroll_payment_lines. POST /payroll-runs/{id}/payments (payroll.approve; all unpaid lines in full, or chosen lines and amounts; BR-031 funds), GET /payroll-runs/{id}/payments, POST /payroll-payments/{id}/reverse. PayrollRun adds total_paid and payment_status. Owner 16 Nov 2026. Additive."),
    ("Salary sheet (PEP-521)", "payroll_runs + payroll_lines; account mappings salaries_expense (6001) and salaries_payable (2201). GET/POST /payroll-runs, GET/PUT/DELETE /payroll-runs/{id} (draft; PUT and DELETE need payroll.create), POST /payroll-runs/{id}/approve and /cancel (payroll.approve). Part months prorated by days; posts entry_type journal with source payroll_runs. Owner 16 Nov 2026. Additive."),
    ("Payroll setup and employees (PEP-520)", "Payroll module: permissions payroll.view/create/edit/approve (Owner all; Finance VCEA; Accountant VC; others none, salaries are private); plan module payroll (module_not_in_plan). employees table; GET/POST /employees, GET/PATCH /employees/{id}; Employee.gross_salary from the server. Owner 16 Nov 2026. Additive."),
    ("Selling price optional on create", "ProductInput.selling_price is optional on POST /products: left out (or null) the item is saved at 0.00 and priced later with PATCH; labels leave a 0.00 price off. No schema change. Owner 10 Dec 2026. Additive (a required field becomes optional)."),
    ("SKU and barcodes", "products.code is the SKU and the value of its Code 128 barcode. Auto codes join the parent and sub-category prefixes (ELE-MOB-00001, 5 digits for a new series; an existing series keeps its width); every create locks the company row, so codes stay unique under parallel saves. A PATCH may not change the code (422 on errors.code). GET /products/code-preview (ProductCodePreview, Barcode) and GET /products/{id}/labels/pdf (copies, layout roll|a4, show_price). Barcode images by picqer/php-barcode-generator. Additive (the PATCH rule tightens one field)."),
    ("Recurring sales invoices (PEP-517)", "recurring_invoices (party, frequency, next_run_on, ends, payload = draft body without dates, last_invoice_id). POST /sales-invoices/{id}/repeat (sales.create, RecurringInvoiceCreate) → RecurringInvoice; GET /recurring-invoices (sales.view); PATCH /recurring-invoices/{id} (sales.edit, RecurringTemplateInput, If-Match). The 06:00 pluto:recurring:run also writes the due draft invoices (never posted). Owner 16 Nov 2026. Additive."),
    ("Payment reminders (PEP-516)", "payment_reminders log; company_settings adds reminders_auto, reminder_days_after_due (CompanySettings/Update). POST /parties/{id}/payment-reminder (parties.view) e-mails the customer's overdue invoices with the statement PDF; 422 party_has_no_email / no_overdue_invoices, 409 reminder_sent_recently (one a week). GET /parties/{id}/payment-reminders. Daily job pluto:reminders:send when reminders_auto is on. Owner 16 Nov 2026. Additive."),
    ("Announcements (PEP-513)", "announcements (platform-wide: title, body, tone, starts_at, ends_at, is_active) and announcement_dismissals. Platform console: GET/POST /platform/announcements, PUT/DELETE /platform/announcements/{id}. Everyone: GET /announcements (active, current, not closed by them) and POST /announcements/{id}/dismiss. Owner request 15 Nov 2026. Additive."),
    ("Setup checklist (PEP-511)", "GET /setup-checklist (dashboard.view): profile, logo, tax, money, warehouse, items, customers, first_invoice, team, each done from the company's own data; POST /setup-checklist/hide (settings.edit) stores company_settings.setup_hidden_at. The dashboard shows it until every step is done or an Owner hides it. Owner request 15 Nov 2026. Additive."),
    ("Terms and privacy acceptance (PEP-502)", "AcceptInvitationRequest adds accept_terms: a new account must accept the Terms of service and Privacy policy (422 on accept_terms otherwise); users adds terms_version and terms_accepted_at (the version in config pluto.terms_version). The texts are public pages of the web app (/terms, /privacy), a draft for the owner's lawyer. Owner request 15 Nov 2026 (roadmap A5). Additive."),
    ("Subscription tracking (PEP-503)", "companies adds billing_price, paid_until, grace_days, billing_suspended; new subscription_payments. POST /platform/companies/{id}/billing, GET/POST /platform/companies/{id}/payments. PlatformCompany adds billing (price, paid_until, grace_days, status, days_left). Daily pluto:subscriptions:check reminds Owners 7 days before and on the day, e-mails the platform admins a summary, and suspends a company grace_days after paid_until (billing_suspended); a payment reopens it. Owner request 15 Nov 2026 (roadmap A7). Additive."),
    ("Export all my data (PEP-501)", "POST /export-jobs accepts kind company_data (format csv): an Owner downloads everything the company owns as a ZIP (one CSV per table with only its rows, the company profile, members without secrets, attachments, a README) through the usual 24-hour signed link; export_jobs.kind adds company_data. Owner decision 15 Nov 2026 (roadmap A6). Additive."),
    ("Plan on create, delete a plan (PEP-499)", "PlatformCompanyCreate requires plan_id (the plan the customer bought), so a new company never gets Import Pro by accident. DELETE /platform/plans/{id} removes a plan no company is on (409 plan_in_use otherwise). Owner request 15 Nov 2026."),
    ("Plans and limits per company (PEP-498)", "plans table (platform-wide: slug, name, max_users, max_branches NULL = unlimited, modules JSON, is_active) and companies.plan_id + plan_overrides. GET/POST /platform/plans, PUT /platform/plans/{id}, PUT /platform/companies/{id}/plan. PlatformCompany adds plan, plan_overrides, effective, users_used, branches_used; Company adds plan_name, modules, max_branches (seat_limit shows the effective user limit); Me adds plan_name and modules. LC routes need module lc_management and LC finance routes lc_finance (403 module_not_in_plan); a new branch beyond the limit is 409 branch_limit_reached. Existing companies move to import_pro. Owner decision 14 Nov 2026. Additive."),
    ("Company brand colour (PEP-497)", "companies adds brand_color (#rrggbb, NULL = Pluto default). CompanyUpdate accepts brand_color (null resets); a colour that cannot reach WCAG AA contrast is refused with 422 on brand_color. Company and Me (for the current company) add brand: BrandPalette { color, light, dark } of BrandTokens { brand, brand_hover, on_brand, brand_ink, brand_soft, focus }, worked out by the server so the app sets its CSS variables without colour maths; the company's PDFs use the colour for headings and rules. Owner request 14 Nov 2026. Additive."),
    ("Owner access for the software owner (PEP-496)", "POST/DELETE /platform/companies/{id}/owner-access: a platform admin joins a customer company as a real member with its Owner role (reason required, idempotent; its owners get a notification, the audit log keeps platform_owner_access_started / _ended) and leaves again (409 last_owner while the only active Owner). company_users adds joined_via (member | platform_admin): such a membership uses no seat. PlatformCompany adds owner_access; Member adds platform_admin (the Members list shows who is Pluto support). The read-only support view (PEP-485) is unchanged. Owner decision 14 Nov 2026. Additive."),
    ("Items on a letter of credit (PEP-487)", "LetterOfCreditInput adds lines [LcLineInput { product_id, quantity, unit_id, unit_cost, description }] and warehouse_id: the items are kept in a purchase order created and linked in the same transaction (LC currency, planning rate, marked sent), so an import bill fills from what is still to come and BR-056 with the LC tolerance applies; lines and purchase_order_id together are refused. LetterOfCredit adds items_source (entered | purchase_order | none), lines [LcLine], lines_total and warehouse_id, read from that order. New POST /letters-of-credit/{id}/items (LcItemsInput) adds the items once to an LC that has none. LcAmendmentInput adds lines [LcAmendmentLineInput { action add|change|remove, purchase_order_line_id, product_id, unit_id, quantity, unit_cost }] and LcAmendment returns them; an accepted amendment applies them to the order's lines, never below what bills have taken (table lc_amendment_lines; column letters_of_credit.items_entered, hand-written migration 2026_11_13_000001). A bill from an LC with items may contain only those items. Owner request 13 Nov 2026. Additive."),
    ("GET /reports/income, GET /reports/expenses", "Need reports.financial instead of reports.view: they are profit-and-loss figures, which owner decision DEC-13 / C7 keeps from Sales staff and Viewer (P13.1-BE-05)."),
    ("Dashboard lenses A2–A8", "Load only `GET /dashboard/lenses/{lens}`; the overlapping report and list endpoints were removed from their page lists."),
]
KEPT_OVERLAPS = [
    ("GET /parties/{id}/ledger", "GET /ledgers/{id}/entries", "Same lines, different permission (parties.view vs accounting.view); sales users must see a customer ledger without the chart of accounts."),
    ("GET /money-accounts/{id}/book", "GET /ledgers/{id}/entries", "Same reason with banking.view."),
    ("GET /parties/outstanding", "GET /reports/receivables-aging, payables-aging", "Outstanding screens (parties.view, with actions) vs aging reports (reports.view, exportable). One query service serves both."),
    ("GET /ie-entries, GET /money-transactions", "GET /vouchers", "Filtered, permission-scoped views (banking.view) of journal lines; vouchers need accounting.view."),
    ("GET /customer-receipts, GET /supplier-payments", "GET /vouchers?entry_type=", "Same reason with sales.view and purchases.view."),
]
OPEN = [
    ("DEC-02", "Access token in memory + refresh cookie (assumed throughout the contract). If tokens move to a BFF/session cookie, `bearerAuth` changes and CSRF headers are added."),
    ("R-02 / R-13", "Per-warehouse average cost and cash-credit accounts are reflected in the schema the API reads; reverting either changes response fields, not endpoints."),
    ("R-24", "Store keeper: confirm that goods are received by purchasing (no purchases.create for the role)."),
    ("Design sign-off", "Seven NEW list/recurring screens and the NEW actions listed in 12.6 need design approval before the frontend builds them."),
]


def render(md, link):
    n_act = sum(len(p["actions"]) for p in PG.P)
    from schemas import S
    o = []
    o.append("### 12.1 Size\n")
    o.append("| | Before review | Contract |\n|---|---|---|")
    o.append(f"| Endpoints | {BASELINE['endpoints']} | {len(A.EP)} |")
    o.append(f"| Schemas | {BASELINE['schemas']} | {len(S)} |")
    o.append(f"| Pages | {BASELINE['pages']} | {len(PG.P)} |")
    o.append(f"| Page actions mapped to API or client behaviour | 0 of {BASELINE['actions']} | {n_act} of {n_act} |\n")
    added = [e for e in A.EP if e["added"]]
    o.append(f"### 12.2 Missing endpoints, now added ({len(added)})\n")
    o.append("| Endpoint | Ref | Why it was missing |\n|---|---|---|")
    for e in added:
        o.append(f"| {link(e['method'], e['path'])} | {e['added']} | {md(REASONS.get(e['added'], ''))} |")
    o.append(f"\n### 12.3 Redundant or unused endpoints, removed ({len(REMOVED)})\n")
    o.append("| Endpoint | Reason |\n|---|---|")
    for m, p, why in REMOVED:
        o.append(f"| `{m} {p}` | {md(why)} |")
    o.append("\n**Renamed:**\n")
    o.append("| Before | After | Reason |\n|---|---|---|")
    for a, b, why in RENAMED:
        o.append(f"| `{a}` | `{b}` | {why} |")
    o.append("\n### 12.4 Changed behaviour\n")
    o.append("| Endpoint(s) | Change |\n|---|---|")
    for a, b in CHANGED:
        o.append(f"| {md(a)} | {md(b)} |")
    o.append("\n### 12.5 Overlaps kept on purpose\n")
    o.append("Each pair returns similar data but serves a different permission audience. Removing either would force a broader permission on a role (07 §6). One query service backs both.\n")
    o.append("| Endpoint | Overlaps with | Why both exist |\n|---|---|---|")
    for a, b, why in KEPT_OVERLAPS:
        o.append(f"| `{a}` | `{b}` | {md(why)} |")
    o.append("\n### 12.6 UI additions that need design sign-off\n")
    new_pages = [p for p in PG.P if p["note"] in ("GAP-24", "GAP-25")]
    o.append("**New screens** (List template, no new components): " + ", ".join(f"{p['code']} {md(p['name'])}" for p in new_pages) + ".\n")
    o.append("**Actions added to designed screens** (each one needed by an endpoint that no designed control triggered):\n")
    o.append("| Page | Action | Kind |\n|---|---|---|")
    for code, acts in PG.DESIGN_ACTIONS.items():
        for a in acts:
            o.append(f"| {code} | {md(a)} | shown in the component's design description, missing from the inventory |")
    for code, acts in PG.ADDED_ACTIONS.items():
        for a in acts:
            o.append(f"| {code} | {md(a)} | NEW |")
    o.append("\n### 12.7 Open decisions that affect the contract\n")
    o.append("| Decision | Effect on the API |\n|---|---|")
    for a, b in OPEN:
        o.append(f"| {a} | {md(b)} |")
    return "\n".join(o)
