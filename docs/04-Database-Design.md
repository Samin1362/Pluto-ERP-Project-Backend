# 04 · Database design

> Status: **Draft for Laravel + Eloquent + MySQL 8.0.** ORM approved 18 Oct 2026 ([00 §6](00-Discovery-and-Decisions.md#6-orm-compatibility-evaluation--decided-eloquent)). Laravel migrations own the schema.
>
> **Generated file.** Sections 5–9 come from `docs/source/schema.py` via `python3 docs/source/build_db.py`. Change the schema there and regenerate; don't hand-edit those sections.

## 1. Scope

The schema covers every entity the designed screens need (see [02-UI-Inventory](02-UI-Inventory.md)): tenancy and access, the chart of accounts and journal, parties, inventory, sales, purchases, cash and bank, income and expenses, and LC management. Shipments are part of the LC model (`lc_shipments`), so there is no separate shipment-management module (CF-22).

Engine: **MySQL 8.0.16+** (CHECK constraints are enforced from 8.0.16), InnoDB, `utf8mb4` / `utf8mb4_0900_ai_ci`, `sql_mode` including `STRICT_ALL_TABLES`, server time zone UTC.

## 2. Conventions

| Topic | Rule |
|---|---|
| Names | `snake_case`; tables plural (`sales_invoices`); FKs `<singular>_id`; booleans `is_`/`has_`/verb (`track_stock`) |
| Keys | `id BIGINT UNSIGNED AUTO_INCREMENT` surrogate PK. Exceptions: `currencies.code` (natural ISO key) and pure junctions (composite PK). Public identifiers in URLs are the numeric id. Human document numbers (`INV-2026-0588`) are unique business keys, never PKs |
| Tenancy | Every business table has `company_id NOT NULL` → `companies(id) ON DELETE RESTRICT`. Business unique keys always include `company_id` (e.g. `UNIQUE(company_id, number)`). Child "line" tables inherit tenancy from their header and carry no `company_id`; they are only accessible through the header |
| Money | Base currency (BDT) amounts `DECIMAL(18,2)`; foreign amounts `DECIMAL(18,2)` + currency code; FX rates `DECIMAL(18,6)`; unit costs `DECIMAL(18,4)`; quantities `DECIMAL(18,3)`; percentages `DECIMAL(7,4)`. **No FLOAT/DOUBLE anywhere** (checked by the build script). PHP uses `brick/math` BigDecimal; JSON carries amounts as strings |
| Enums | `VARCHAR(30)` + `CHECK (col IN (...))` mirrored by PHP 8.1 backed enums. Adding a value is an additive migration; MySQL `ENUM` is avoided because reordering or removing values rewrites the table |
| Time | `DATETIME` in UTC for events (not `TIMESTAMP`, whose range ends 19 Jan 2038; Laravel `timezone` = UTC); `DATE` for business dates (invoice date, voucher date), which are interpreted in the company time zone (Asia/Dhaka) |
| Audit columns | `created_by`, `updated_by` → `users` `ON DELETE SET NULL`; `created_at`, `updated_at` |
| Concurrency | Editable aggregates carry `lock_version INT`; the API exposes it as an `ETag` and requires `If-Match` on update (CF-27) |
| Deletion | Financial rows (journal, documents once posted, stock movements, audit) are **never deleted**. Master data with history is **deactivated**; master data without history may be soft-deleted (`deleted_at`) or hard-deleted |
| FK actions | Default `ON DELETE RESTRICT, ON UPDATE RESTRICT` (surrogate keys never change; MySQL 8.0 also forbids CHECK constraints and stored generated columns on columns used by a cascading action). `CASCADE` only from a draft header to its lines and to pure dependants (template items, denominations, user-owned rows); `SET NULL` only for optional references between master-data rows. Never `SET NULL` on posted financial rows or append-only tables. Users are never hard-deleted (deactivated), so actor columns (`created_by`, `posted_by`, …) are RESTRICT |

## 3. Candidate entities: included, merged or excluded

| Candidate (from the brief) | Decision | Justification |
|---|---|---|
| Companies | **Included** `companies`, `company_settings` | Company switcher, K1–K7 (CF-02) |
| Branches and warehouses | **Included** `branches`, `warehouses` | K1 Locations; D7/D8; report branch filters |
| Users, roles, permissions, assignments | **Included** `users`, `roles`, `permissions`, `role_permissions`, `company_users`, `company_user_branches` | K8–K11; one role per membership |
| Products, categories, units, stock movements | **Included** `products`, `product_categories`, `units`, `stock_groups`, `stock_movements`, `stock_balances` (also holds value and average cost per warehouse, R-02), `product_warehouse_settings` | D1–D14 |
| Customers and suppliers | **Merged** into `parties` (+ `party_groups`, `party_bank_accounts`) | Identical layouts and fields (B/C); one ledger per party. ⚑ DEC-04 |
| Purchase orders and lines | **Included** | F8; LC links to a PO |
| Sales orders and lines | **Excluded** | No sales-order screen exists. Quotation → invoice covers the flow (E10). Can be added later |
| Inventory receipts and issues | **Merged** into documents | A purchase bill is the receipt (F3) and a posted invoice is the issue; both write `stock_movements`. A separate GRN/issue note has no screen (AS-08) |
| Accounts and account groups | **Included** `account_groups`, `ledgers` | H2–H7 |
| Journal entries and lines | **Included** `journal_entries`, `journal_lines` | The single posting store every report reads |
| Vouchers and voucher sequences | **Merged**: vouchers are `journal_entries` with `entry_type` journal/payment/receipt/contra; sequences are `number_sequences` | H8–H13 show vouchers as journal entries with a type |
| Payments and receipts | **Included** as `journal_entries` + `payment_details` + `bill_allocations` | One model serves E7, F5, G6, G7, H10, H11 and I3/I6 |
| Tax configuration | **Included** `tax_rules` | K6 (user-defined only) |
| Bank accounts and bank transactions | **Included** `money_accounts`, `bank_statement_imports`, `bank_statement_lines`, `bank_reconciliations`, `cash_counts` | G1–G13. "Bank transactions" are journal lines on bank ledgers |
| Audit logs | **Included** `audit_logs` | Activity timelines everywhere, H13 audit trail |
| LC applications, amendments, bank charges, import expenses | **Included** `letters_of_credit`, `lc_amendments`, `lc_amendment_changes`, `lc_charges`, `lc_payments`, `lc_documents`, `lc_document_templates(_items)`, `lc_shipments`, `landed_cost_allocations(_lines)` | M1–M8 |
| Cost centres, batches/expiry, cheque books, price lists, UoM conversion | **Excluded (deferred)** | Not designed (GAP-11, GAP-21, AS-05, AS-06, AS-12) |

## 4. Key design patterns

### 4.1 Documents post to one journal
Every business document that affects the books holds a nullable, **unique** `journal_entry_id`, which is filled at posting. The journal entry points back with `source_type` + `source_id`, used for navigation only. Integrity is enforced from the document side, because the document → journal FK is a real foreign key. Reports read only `journal_lines` with `is_posted = 1`; `entry_date` and `is_posted` are copied onto the lines at posting so ledger queries use one index: `(company_id, ledger_id, is_posted, entry_date)`.

### 4.2 Balanced and immutable
A CHECK makes each line either a debit or a credit, never both. The posting service asserts `SUM(debit) = SUM(credit)` and writes the totals to the header; a header CHECK rejects `status='posted'` with unequal totals. Posted entries and lines are never updated (except to set `status='reversed'` on the original) or deleted. A database trigger blocks `UPDATE/DELETE` on posted `journal_lines` as a second line of defence (see 06 §15).

### 4.3 Parties, banks and warehouses own ledgers
Creating a customer creates a ledger under the mapped *Sundry debtors* group (CF-10), with `parties.ledger_id` UNIQUE (1:1). The same applies to `money_accounts.ledger_id`, `warehouses.inventory_ledger_id` and `ie_categories.ledger_id`.

### 4.4 Settlement
`bill_allocations` links the party-ledger line of a receipt, payment, credit note, debit note or advance to the invoice or bill it settles. `sales_invoices.amount_settled` and `balance_due` are a denormalized cache, updated in the same transaction under a row lock; a nightly job compares them with `SUM(bill_allocations)`.

### 4.5 Stock
`stock_movements` is the append-only stock ledger. `stock_balances` (quantity, value and moving average per product and warehouse; AS-03 as revised by R-02) is a cache maintained only by the stock service, inside the posting transaction and under `SELECT … FOR UPDATE`. A nightly job proves that `stock_balances.qty_on_hand` = `SUM(quantity_in − quantity_out)` and `total_value` = `SUM(value_in − value_out)` of the movements.

### 4.6 Numbering
`number_sequences` holds one row per (company, FY, document type). Numbers are taken with `SELECT … FOR UPDATE` in the same transaction as the first save; deleted draft numbers are voided and audited, never reused (DEC-06).

### 4.7 Polymorphic references
Only `attachments`, `audit_logs`, `notifications`, `approval_requests`, `journal_entries.source_*` and `stock_movements.source_*` use type + id pairs (the full list with integrity notes is in [14 §5.5](14-Physical-Schema-and-Migrations.md#55-polymorphic-references-no-fk-by-design)). That's because they attach to many tables; real FKs would mean dozens of nullable columns. The application validates them, and a nightly orphan check reports problems. Financial relationships never rely on polymorphic keys.


## 5. Entity-relationship diagrams

Diagrams are generated from the same definition as the data dictionary (section 6), so every line in a diagram corresponds to a real foreign key. To stay readable they omit three column families that exist on most tables: `company_id` (→ companies), `created_by`/`updated_by` and actor columns such as `posted_by` (→ users). Notation: `||--o{` mandatory one-to-many, `|o--o{` optional one-to-many, `||--o|` one-to-one, `|o--o|` optional one-to-one. Tables from other modules appear as stubs with only their key.

### 5.1 Core overview (entities only)

The backbone: tenancy and access on top; master data (parties, products, warehouses, ledgers) in the middle; documents post to journal entries, which hold the lines every report reads.

```mermaid
erDiagram
    account_groups |o--o{ account_groups : "parent_id"
    account_groups ||--o{ ledgers : "account_group_id"
    branches |o--o{ journal_entries : "branch_id"
    branches ||--o{ letters_of_credit : "branch_id"
    branches ||--o{ purchase_bills : "branch_id"
    branches ||--o{ sales_invoices : "branch_id"
    branches ||--o{ warehouses : "branch_id"
    journal_entries |o--o{ stock_movements : "journal_entry_id"
    journal_entries |o--o| journal_entries : "reverses_entry_id"
    journal_entries |o--o| landed_cost_allocations : "journal_entry_id"
    journal_entries |o--o| lc_charges : "journal_entry_id"
    journal_entries |o--o| lc_payments : "journal_entry_id"
    journal_entries |o--o| purchase_bills : "cancellation_entry_id"
    journal_entries |o--o| purchase_bills : "journal_entry_id"
    journal_entries |o--o| sales_invoices : "cancellation_entry_id"
    journal_entries |o--o| sales_invoices : "journal_entry_id"
    journal_entries ||--o{ journal_lines : "journal_entry_id"
    journal_entries ||--o| payment_details : "journal_entry_id"
    journal_lines ||--o{ bill_allocations : "journal_line_id"
    landed_cost_allocations |o--o{ lc_charges : "landed_cost_allocation_id"
    ledgers |o--o{ parties : "default_purchase_ledger_id"
    ledgers |o--o{ products : "expense_ledger_id"
    ledgers ||--o{ journal_lines : "ledger_id"
    ledgers ||--o{ products : "income_ledger_id"
    ledgers ||--o{ purchase_bill_lines : "debit_ledger_id"
    ledgers ||--o{ sales_invoice_lines : "income_ledger_id"
    ledgers ||--o{ warehouses : "inventory_ledger_id"
    ledgers ||--o| money_accounts : "ledger_id"
    ledgers ||--o| parties : "ledger_id"
    letters_of_credit |o--o{ journal_lines : "letter_of_credit_id"
    letters_of_credit |o--o{ purchase_bills : "letter_of_credit_id"
    letters_of_credit ||--o{ landed_cost_allocations : "letter_of_credit_id"
    letters_of_credit ||--o{ lc_charges : "letter_of_credit_id"
    letters_of_credit ||--o{ lc_payments : "letter_of_credit_id"
    money_accounts |o--o{ lc_charges : "paid_from_account_id"
    money_accounts |o--o{ letters_of_credit : "issuing_bank_account_id"
    money_accounts |o--o{ letters_of_credit : "margin_account_id"
    money_accounts |o--o{ payment_details : "counter_money_account_id"
    money_accounts ||--o{ lc_payments : "money_account_id"
    money_accounts ||--o{ payment_details : "money_account_id"
    parties |o--o{ lc_charges : "payee_party_id"
    parties |o--o{ payment_details : "party_id"
    parties |o--o{ products : "preferred_supplier_id"
    parties ||--o{ letters_of_credit : "party_id"
    parties ||--o{ purchase_bills : "party_id"
    parties ||--o{ sales_invoices : "party_id"
    permissions ||--o{ role_permissions : "permission_id"
    products ||--o{ purchase_bill_lines : "product_id"
    products ||--o{ sales_invoice_lines : "product_id"
    products ||--o{ stock_balances : "product_id"
    products ||--o{ stock_movements : "product_id"
    purchase_bills |o--o{ bill_allocations : "purchase_bill_id"
    purchase_bills |o--o{ lc_payments : "purchase_bill_id"
    purchase_bills ||--o{ landed_cost_allocations : "purchase_bill_id"
    purchase_bills ||--o{ purchase_bill_lines : "purchase_bill_id"
    roles ||--o{ company_users : "role_id"
    roles ||--o{ role_permissions : "role_id"
    sales_invoices |o--o{ bill_allocations : "sales_invoice_id"
    sales_invoices ||--o{ sales_invoice_lines : "sales_invoice_id"
    stock_movements |o--o{ stock_movements : "reverses_movement_id"
    users ||--o{ company_users : "user_id"
    warehouses |o--o{ journal_lines : "warehouse_id"
    warehouses ||--o{ purchase_bills : "warehouse_id"
    warehouses ||--o{ sales_invoices : "warehouse_id"
    warehouses ||--o{ stock_balances : "warehouse_id"
    warehouses ||--o{ stock_movements : "warehouse_id"
```

### 5.2 Platform module

```mermaid
erDiagram
    currencies {
        char code PK
        varchar name
        varchar symbol
        tinyint minor_units
    }
    users {
        bigint id PK
        varchar name
        varchar email UK
        varchar phone
        varchar password_hash
        varchar status
        datetime email_verified_at
        text two_factor_secret
        text two_factor_recovery_codes
        datetime two_factor_confirmed_at
        datetime password_changed_at
        datetime last_login_at
        varchar terms_version
        datetime terms_accepted_at
        smallint failed_login_count
        datetime locked_until
    }
    companies {
        bigint id PK
        varchar legal_name
        varchar trading_name
        varchar business_type
        varchar trade_licence_no
        varchar tax_registration_no
        date incorporated_on
        varchar registered_address
        varchar phone
        varchar email
        varchar website
        varchar logo_path
        char base_currency_code FK
        tinyint fy_start_month
        varchar timezone
        varchar status
        smallint seat_limit
        char brand_color
        bigint plan_id
        decimal billing_price
        date paid_until
        tinyint grace_days
        boolean billing_suspended
        json plan_overrides
    }
    branches {
        bigint id PK
        bigint company_id FK
        varchar code
        varchar name
        varchar kind
        varchar address
        varchar phone
        boolean is_head_office
        boolean is_active
    }
    payment_terms {
        bigint id PK
        bigint company_id FK
        varchar name
        smallint days
        boolean is_default
    }
    announcements {
        bigint id PK
        varchar title
        varchar body
        varchar tone
        datetime starts_at
        datetime ends_at
        boolean is_active
    }
    announcement_dismissals {
        bigint id PK
        bigint announcement_id FK
        bigint user_id FK
    }
    plans {
        bigint id PK
        varchar slug UK
        varchar name
        smallint max_users
        smallint max_branches
        json modules
        boolean is_active
    }
    subscription_payments {
        bigint id PK
        bigint company_id FK
        date paid_on
        decimal amount
        tinyint months
        date paid_until
        varchar method
        varchar reference
        varchar note
    }
    company_settings {
        bigint id PK
        bigint company_id FK
        bigint default_warehouse_id FK
        bigint default_payment_term_id FK
        varchar valuation_method
        varchar invoice_rounding
        boolean allow_negative_stock
        boolean require_approval
        smallint backdate_warning_days
        boolean prices_include_tax
        boolean show_tax_no_on_invoice
        varchar symbol_position
        tinyint table_decimals
        varchar negative_format
        varchar number_grouping
        varchar date_format
        varchar week_start
        varchar print_language
        varchar invoice_template
        char invoice_accent_color
        boolean invoice_show_logo
        boolean invoice_show_words
        boolean invoice_show_bank
        boolean invoice_show_signature
        varchar invoice_footer_note
        boolean require_two_factor
        smallint idle_timeout_minutes
        boolean backup_enabled
        smallint backup_retention_days
        datetime setup_hidden_at
        boolean reminders_auto
        smallint reminder_days_after_due
    }
    notification_preferences {
        bigint id PK
        bigint company_id FK
        bigint user_id FK
        varchar event_key
        boolean in_app
        boolean email
        boolean sms
        varchar send_at
    }
    notifications {
        bigint id PK
        bigint company_id FK
        bigint user_id FK
        varchar event_key
        varchar title
        varchar body
        varchar category
        varchar link_type
        bigint link_id
        json data
        datetime read_at
    }
    audit_logs {
        bigint id PK
        bigint company_id FK
        bigint user_id FK
        varchar action
        varchar auditable_type
        bigint auditable_id
        json old_values
        json new_values
        varchar ip_address
        varchar user_agent
        char request_id
    }
    attachments {
        bigint id PK
        bigint company_id FK
        varchar attachable_type
        bigint attachable_id
        varchar original_name
        varchar mime_type
        int size_bytes
        varchar storage_disk
        varchar storage_path
        char sha256
    }
    idempotency_keys {
        bigint id PK
        bigint company_id FK
        bigint user_id FK
        varchar idempotency_key
        varchar method
        varchar path
        char request_hash
        smallint response_status
        json response_body
        datetime locked_until
        datetime expires_at
        bigint scope_company_id
    }
    company_backups {
        bigint id PK
        bigint company_id FK
        varchar kind
        varchar status
        bigint size_bytes
        varchar storage_path
        char sha256
        datetime started_at
        datetime finished_at
        datetime expires_at
        varchar error
    }
    export_jobs {
        bigint id PK
        bigint company_id FK
        varchar kind
        json parameters
        varchar status
        varchar file_path
        datetime finished_at
        varchar error
    }
    warehouses {
        bigint id PK
    }
    announcements ||--o{ announcement_dismissals : "announcement_id"
    currencies ||--o{ companies : "base_currency_code"
    payment_terms |o--o{ company_settings : "default_payment_term_id"
    users |o--o{ audit_logs : "user_id"
    users ||--o{ announcement_dismissals : "user_id"
    users ||--o{ idempotency_keys : "user_id"
    users ||--o{ notification_preferences : "user_id"
    users ||--o{ notifications : "user_id"
    warehouses |o--o{ company_settings : "default_warehouse_id"
```

### 5.3 Access module

```mermaid
erDiagram
    roles {
        bigint id PK
        bigint company_id FK
        varchar name
        varchar slug
        varchar description
        boolean is_system
        decimal payment_approval_limit
        decimal journal_approval_limit
    }
    permissions {
        bigint id PK
        varchar key UK
        varchar module
        varchar action
        varchar description
    }
    role_permissions {
        bigint role_id PK, FK
        bigint permission_id PK, FK
    }
    company_users {
        bigint id PK
        bigint company_id FK
        bigint user_id FK
        bigint role_id FK
        varchar status
        datetime joined_at
        datetime deactivated_at
        bigint deactivated_by FK
        varchar joined_via
    }
    company_user_branches {
        bigint company_user_id PK, FK
        bigint branch_id PK, FK
    }
    user_invitations {
        bigint id PK
        bigint company_id FK
        varchar email
        varchar name
        bigint role_id FK
        char token_hash UK
        datetime expires_at
        datetime accepted_at
        datetime revoked_at
    }
    support_access_grants {
        bigint id PK
        bigint company_id FK
        bigint user_id FK
        varchar reason
        datetime expires_at
        datetime ended_at
    }
    user_invitation_branches {
        bigint user_invitation_id PK, FK
        bigint branch_id PK, FK
    }
    user_sessions {
        bigint id PK
        bigint user_id FK
        char refresh_token_hash UK
        char family_id
        bigint replaced_by_id FK
        varchar device_label
        varchar user_agent
        varchar ip_address
        datetime last_seen_at
        datetime expires_at
        datetime revoked_at
        varchar revoked_reason
    }
    password_reset_tokens {
        bigint id PK
        bigint user_id FK
        char token_hash UK
        datetime expires_at
        datetime used_at
    }
    user_preferences {
        bigint id PK
        bigint user_id FK
        varchar theme
        varchar density
        varchar text_size
        boolean reduce_motion
        boolean sidebar_collapsed
        bigint last_company_id FK
    }
    branches {
        bigint id PK
    }
    companies {
        bigint id PK
    }
    users {
        bigint id PK
    }
    branches ||--o{ company_user_branches : "branch_id"
    branches ||--o{ user_invitation_branches : "branch_id"
    companies |o--o{ user_preferences : "last_company_id"
    company_users ||--o{ company_user_branches : "company_user_id"
    permissions ||--o{ role_permissions : "permission_id"
    roles ||--o{ company_users : "role_id"
    roles ||--o{ role_permissions : "role_id"
    roles ||--o{ user_invitations : "role_id"
    user_invitations ||--o{ user_invitation_branches : "user_invitation_id"
    user_sessions |o--o{ user_sessions : "replaced_by_id"
    users ||--o{ company_users : "user_id"
    users ||--o{ password_reset_tokens : "user_id"
    users ||--o{ support_access_grants : "user_id"
    users ||--o{ user_sessions : "user_id"
    users ||--o| user_preferences : "user_id"
```

### 5.4 Accounting module

```mermaid
erDiagram
    fiscal_years {
        bigint id PK
        bigint company_id FK
        varchar name
        date start_date
        date end_date
        varchar status
        datetime closed_at
        bigint closed_by FK
    }
    accounting_periods {
        bigint id PK
        bigint company_id FK
        bigint fiscal_year_id FK
        varchar name
        date start_date
        date end_date
        varchar status
        datetime locked_at
        bigint locked_by FK
        varchar lock_note
    }
    account_groups {
        bigint id PK
        bigint company_id FK
        bigint parent_id FK
        varchar code
        varchar name
        varchar nature
        varchar normal_balance
        varchar report_section
        varchar cash_flow_category
        boolean is_system
        boolean used_in_cash_vouchers
        int sort_order
    }
    tax_rules {
        bigint id PK
        bigint company_id FK
        varchar name
        decimal rate
        varchar applies_to
        bigint ledger_id FK
        boolean is_recoverable
        boolean is_active
    }
    ledgers {
        bigint id PK
        bigint company_id FK
        bigint account_group_id FK
        varchar code
        varchar name
        varchar description
        varchar ledger_kind
        boolean track_bills
        boolean show_in_cash_vouchers
        boolean is_system
        boolean is_active
    }
    account_mappings {
        bigint id PK
        bigint company_id FK
        varchar mapping_key
        bigint ledger_id FK
        bigint account_group_id FK
    }
    number_sequences {
        bigint id PK
        bigint company_id FK
        bigint fiscal_year_id FK
        varchar document_type
        varchar prefix
        int next_number
        tinyint padding
        varchar reset_policy
        bigint fy_scope
    }
    approval_requests {
        bigint id PK
        bigint company_id FK
        varchar document_type
        bigint document_id
        decimal amount
        varchar required_permission
        varchar status
        bigint requested_by FK
        datetime requested_at
        bigint decided_by FK
        datetime decided_at
        varchar comment
    }
    journal_entries {
        bigint id PK
        bigint company_id FK
        bigint branch_id FK
        bigint fiscal_year_id FK
        bigint accounting_period_id FK
        varchar entry_type
        varchar voucher_number
        date entry_date
        varchar reference
        varchar narration
        varchar status
        decimal total_debit
        decimal total_credit
        varchar source_type
        bigint source_id
        bigint reverses_entry_id FK
        boolean is_system_generated
        varchar template_key
        datetime submitted_at
        bigint submitted_by FK
        datetime approved_at
        bigint approved_by FK
        datetime posted_at
        bigint posted_by FK
    }
    journal_lines {
        bigint id PK
        bigint company_id FK
        bigint journal_entry_id FK
        smallint line_no
        bigint ledger_id FK
        decimal debit
        decimal credit
        varchar line_narration
        varchar against_reference
        bigint tax_rule_id FK
        char foreign_currency_code FK
        decimal foreign_amount
        decimal exchange_rate
        bigint warehouse_id FK
        bigint letter_of_credit_id FK
        date entry_date
        boolean is_posted
    }
    bill_allocations {
        bigint id PK
        bigint company_id FK
        bigint journal_line_id FK
        bigint sales_invoice_id FK
        bigint purchase_bill_id FK
        decimal amount
        date allocated_on
        decimal foreign_amount
        decimal fx_amount
        datetime reversed_at
    }
    branches {
        bigint id PK
    }
    currencies {
        char code PK
    }
    letters_of_credit {
        bigint id PK
    }
    purchase_bills {
        bigint id PK
    }
    sales_invoices {
        bigint id PK
    }
    warehouses {
        bigint id PK
    }
    account_groups |o--o{ account_groups : "parent_id"
    account_groups |o--o{ account_mappings : "account_group_id"
    account_groups ||--o{ ledgers : "account_group_id"
    accounting_periods ||--o{ journal_entries : "accounting_period_id"
    branches |o--o{ journal_entries : "branch_id"
    currencies |o--o{ journal_lines : "foreign_currency_code"
    fiscal_years |o--o{ number_sequences : "fiscal_year_id"
    fiscal_years ||--o{ accounting_periods : "fiscal_year_id"
    fiscal_years ||--o{ journal_entries : "fiscal_year_id"
    journal_entries |o--o| journal_entries : "reverses_entry_id"
    journal_entries ||--o{ journal_lines : "journal_entry_id"
    journal_lines ||--o{ bill_allocations : "journal_line_id"
    ledgers |o--o{ account_mappings : "ledger_id"
    ledgers ||--o{ journal_lines : "ledger_id"
    ledgers ||--o{ tax_rules : "ledger_id"
    letters_of_credit |o--o{ journal_lines : "letter_of_credit_id"
    purchase_bills |o--o{ bill_allocations : "purchase_bill_id"
    sales_invoices |o--o{ bill_allocations : "sales_invoice_id"
    tax_rules |o--o{ journal_lines : "tax_rule_id"
    warehouses |o--o{ journal_lines : "warehouse_id"
```

### 5.5 Parties module

```mermaid
erDiagram
    party_groups {
        bigint id PK
        bigint company_id FK
        varchar party_type
        varchar name
    }
    parties {
        bigint id PK
        bigint company_id FK
        varchar party_type
        varchar code
        varchar name
        varchar category
        bigint party_group_id FK
        varchar contact_person
        varchar mobile
        varchar email
        varchar alt_phone
        varchar address
        varchar district
        varchar area
        char country_code
        char default_currency_code FK
        bigint payment_term_id FK
        decimal credit_limit
        varchar price_tier
        bigint default_purchase_ledger_id FK
        bigint ledger_id FK
        varchar tax_registration_no
        varchar port_of_loading
        text notes
        varchar status
    }
    payment_reminders {
        bigint id PK
        bigint company_id FK
        bigint party_id FK
        datetime sent_at
        varchar trigger
        varchar email
        smallint invoices_count
        decimal overdue_amount
        bigint sent_by FK
    }
    party_bank_accounts {
        bigint id PK
        bigint company_id FK
        bigint party_id FK
        varchar bank_name
        varchar branch
        varchar account_name
        varchar account_number
        varchar routing_number
        varchar swift_code
        boolean is_default
    }
    currencies {
        char code PK
    }
    ledgers {
        bigint id PK
    }
    payment_terms {
        bigint id PK
    }
    currencies ||--o{ parties : "default_currency_code"
    ledgers |o--o{ parties : "default_purchase_ledger_id"
    ledgers ||--o| parties : "ledger_id"
    parties ||--o{ party_bank_accounts : "party_id"
    parties ||--o{ payment_reminders : "party_id"
    party_groups |o--o{ parties : "party_group_id"
    payment_terms |o--o{ parties : "payment_term_id"
```

### 5.6 Inventory module

```mermaid
erDiagram
    units {
        bigint id PK
        bigint company_id FK
        varchar name
        tinyint decimals
    }
    stock_groups {
        bigint id PK
        bigint company_id FK
        bigint parent_id FK
        varchar name
        int sort_order
    }
    product_categories {
        bigint id PK
        bigint company_id FK
        bigint parent_id FK
        varchar name
        varchar code_prefix
        bigint default_unit_id FK
        bigint default_stock_group_id FK
        int sort_order
    }
    warehouses {
        bigint id PK
        bigint company_id FK
        bigint branch_id FK
        varchar code
        varchar name
        varchar address
        bigint manager_user_id FK
        varchar phone
        bigint inventory_ledger_id FK
        boolean is_default_for_sales
        varchar status
        date opens_on
        decimal capacity_used_pct
    }
    products {
        bigint id PK
        bigint company_id FK
        varchar item_type
        varchar code
        varchar name
        bigint category_id FK
        bigint stock_group_id FK
        bigint unit_id FK
        varchar barcode
        decimal last_purchase_cost
        decimal selling_price
        decimal wholesale_price
        bigint tax_rule_id FK
        bigint income_ledger_id FK
        bigint expense_ledger_id FK
        boolean track_stock
        bigint preferred_supplier_id FK
        boolean is_active
    }
    product_units {
        bigint id PK
        bigint company_id FK
        bigint product_id FK
        bigint unit_id FK
        decimal factor
    }
    product_warehouse_settings {
        bigint id PK
        bigint company_id FK
        bigint product_id FK
        bigint warehouse_id FK
        decimal reorder_level
        decimal reorder_qty
    }
    stock_balances {
        bigint id PK
        bigint company_id FK
        bigint product_id FK
        bigint warehouse_id FK
        decimal qty_on_hand
        decimal qty_in_transit_out
        decimal total_value
        decimal avg_unit_cost
    }
    stock_movements {
        bigint id PK
        bigint company_id FK
        bigint product_id FK
        bigint warehouse_id FK
        varchar movement_type
        date moved_on
        decimal quantity_in
        decimal quantity_out
        decimal unit_cost
        decimal value_in
        decimal value_out
        decimal qty_balance_after
        decimal avg_cost_after
        varchar source_type
        bigint source_id
        bigint source_line_id
        bigint journal_entry_id FK
        bigint reverses_movement_id FK
    }
    stock_adjustments {
        bigint id PK
        bigint company_id FK
        varchar number
        date adjustment_date
        bigint warehouse_id FK
        varchar reason
        text notes
        varchar status
        decimal net_value
        bigint journal_entry_id FK
        datetime posted_at
        bigint posted_by FK
    }
    stock_adjustment_lines {
        bigint id PK
        bigint stock_adjustment_id FK
        smallint line_no
        bigint product_id FK
        decimal system_qty
        decimal counted_qty
        decimal difference_qty
        decimal unit_cost
        decimal value
    }
    stock_transfers {
        bigint id PK
        bigint company_id FK
        varchar number
        bigint from_warehouse_id FK
        bigint to_warehouse_id FK
        date dispatch_date
        date received_date
        varchar vehicle
        varchar driver
        text notes
        varchar status
        bigint dispatch_entry_id FK
        bigint receive_entry_id FK
    }
    stock_transfer_lines {
        bigint id PK
        bigint stock_transfer_id FK
        smallint line_no
        bigint product_id FK
        decimal quantity
        decimal unit_cost
        decimal received_quantity
    }
    branches {
        bigint id PK
    }
    journal_entries {
        bigint id PK
    }
    ledgers {
        bigint id PK
    }
    parties {
        bigint id PK
    }
    tax_rules {
        bigint id PK
    }
    branches ||--o{ warehouses : "branch_id"
    journal_entries |o--o{ stock_movements : "journal_entry_id"
    journal_entries |o--o| stock_adjustments : "journal_entry_id"
    journal_entries |o--o| stock_transfers : "dispatch_entry_id"
    journal_entries |o--o| stock_transfers : "receive_entry_id"
    ledgers |o--o{ products : "expense_ledger_id"
    ledgers ||--o{ products : "income_ledger_id"
    ledgers ||--o{ warehouses : "inventory_ledger_id"
    parties |o--o{ products : "preferred_supplier_id"
    product_categories |o--o{ product_categories : "parent_id"
    product_categories |o--o{ products : "category_id"
    products ||--o{ product_units : "product_id"
    products ||--o{ product_warehouse_settings : "product_id"
    products ||--o{ stock_adjustment_lines : "product_id"
    products ||--o{ stock_balances : "product_id"
    products ||--o{ stock_movements : "product_id"
    products ||--o{ stock_transfer_lines : "product_id"
    stock_adjustments ||--o{ stock_adjustment_lines : "stock_adjustment_id"
    stock_groups |o--o{ product_categories : "default_stock_group_id"
    stock_groups |o--o{ products : "stock_group_id"
    stock_groups |o--o{ stock_groups : "parent_id"
    stock_movements |o--o{ stock_movements : "reverses_movement_id"
    stock_transfers ||--o{ stock_transfer_lines : "stock_transfer_id"
    tax_rules |o--o{ products : "tax_rule_id"
    units |o--o{ product_categories : "default_unit_id"
    units ||--o{ product_units : "unit_id"
    units ||--o{ products : "unit_id"
    warehouses ||--o{ product_warehouse_settings : "warehouse_id"
    warehouses ||--o{ stock_adjustments : "warehouse_id"
    warehouses ||--o{ stock_balances : "warehouse_id"
    warehouses ||--o{ stock_movements : "warehouse_id"
    warehouses ||--o{ stock_transfers : "from_warehouse_id"
    warehouses ||--o{ stock_transfers : "to_warehouse_id"
```

### 5.7 Money module

```mermaid
erDiagram
    money_accounts {
        bigint id PK
        bigint company_id FK
        bigint ledger_id FK
        varchar account_type
        varchar name
        decimal overdraft_limit
        varchar bank_name
        varchar branch_name
        varchar account_name
        varchar account_number
        char routing_number
        char currency_code FK
        bigint custodian_user_id FK
        boolean use_for_receipts
        boolean use_for_payments
        boolean show_on_invoices
        date last_reconciled_on
        boolean is_active
    }
    payment_details {
        bigint id PK
        bigint company_id FK
        bigint journal_entry_id FK
        varchar direction
        bigint party_id FK
        varchar payee_text
        bigint money_account_id FK
        bigint counter_money_account_id FK
        varchar method
        varchar cheque_number
        date cheque_date
        varchar drawn_on
        varchar transaction_reference
        decimal amount
        decimal bank_charge
        varchar handed_to
        decimal unapplied_amount
    }
    ie_categories {
        bigint id PK
        bigint company_id FK
        varchar kind
        varchar name
        varchar description
        bigint ledger_id FK
        decimal monthly_budget
        decimal warn_at_percent
        boolean is_active
    }
    recurring_templates {
        bigint id PK
        bigint company_id FK
        varchar kind
        varchar frequency
        date next_run_on
        varchar ends_type
        smallint ends_after_count
        date ends_on
        smallint occurrences_done
        json payload
        bigint last_entry_id FK
        boolean is_active
    }
    cash_counts {
        bigint id PK
        bigint company_id FK
        bigint money_account_id FK
        datetime counted_at
        bigint counted_by FK
        decimal book_balance
        decimal counted_total
        decimal difference
        varchar note
        varchar status
        bigint adjustment_entry_id FK
    }
    cash_count_denominations {
        bigint id PK
        bigint cash_count_id FK
        decimal denomination
        int count
        decimal value
    }
    bank_reconciliations {
        bigint id PK
        bigint company_id FK
        bigint money_account_id FK
        date statement_date
        decimal statement_balance
        decimal book_balance
        decimal difference
        varchar status
        datetime finished_at
        bigint finished_by FK
    }
    bank_statement_imports {
        bigint id PK
        bigint company_id FK
        bigint money_account_id FK
        varchar original_name
        varchar file_path
        date period_from
        date period_to
        int line_count
        char file_sha256
        varchar status
    }
    bank_statement_lines {
        bigint id PK
        bigint company_id FK
        bigint bank_statement_import_id FK
        bigint money_account_id FK
        int line_no
        date txn_date
        varchar description
        varchar bank_reference
        decimal amount
        varchar status
        bigint matched_journal_line_id FK
        bigint paired_line_id FK
        bigint bank_reconciliation_id FK
        bigint matched_by FK
        datetime matched_at
    }
    currencies {
        char code PK
    }
    journal_entries {
        bigint id PK
    }
    journal_lines {
        bigint id PK
    }
    ledgers {
        bigint id PK
    }
    parties {
        bigint id PK
    }
    bank_reconciliations |o--o{ bank_statement_lines : "bank_reconciliation_id"
    bank_statement_imports ||--o{ bank_statement_lines : "bank_statement_import_id"
    bank_statement_lines |o--o{ bank_statement_lines : "paired_line_id"
    cash_counts ||--o{ cash_count_denominations : "cash_count_id"
    currencies ||--o{ money_accounts : "currency_code"
    journal_entries |o--o{ recurring_templates : "last_entry_id"
    journal_entries |o--o| cash_counts : "adjustment_entry_id"
    journal_entries ||--o| payment_details : "journal_entry_id"
    journal_lines |o--o| bank_statement_lines : "matched_journal_line_id"
    ledgers ||--o| ie_categories : "ledger_id"
    ledgers ||--o| money_accounts : "ledger_id"
    money_accounts |o--o{ payment_details : "counter_money_account_id"
    money_accounts ||--o{ bank_reconciliations : "money_account_id"
    money_accounts ||--o{ bank_statement_imports : "money_account_id"
    money_accounts ||--o{ bank_statement_lines : "money_account_id"
    money_accounts ||--o{ cash_counts : "money_account_id"
    money_accounts ||--o{ payment_details : "money_account_id"
    parties |o--o{ payment_details : "party_id"
```

### 5.8 Sales module

```mermaid
erDiagram
    quotations {
        bigint id PK
        bigint company_id FK
        bigint branch_id FK
        varchar number
        bigint party_id FK
        json party_snapshot
        date quotation_date
        date valid_until
        bigint warehouse_id FK
        bigint payment_term_id FK
        text notes
        text internal_note
        decimal subtotal
        decimal discount_total
        decimal tax_total
        decimal rounding_adjustment
        decimal total
        varchar status
        datetime sent_at
    }
    quotation_lines {
        bigint id PK
        bigint quotation_id FK
        smallint line_no
        bigint product_id FK
        varchar product_code
        varchar product_name
        varchar unit_name
        bigint unit_id FK
        decimal unit_factor
        varchar description
        decimal quantity
        decimal unit_price
        decimal discount_pct
        decimal discount_amount
        bigint tax_rule_id FK
        decimal tax_rate
        decimal tax_amount
        decimal net_amount
        decimal line_total
    }
    sales_invoices {
        bigint id PK
        bigint company_id FK
        bigint branch_id FK
        varchar number
        bigint party_id FK
        json party_snapshot
        varchar customer_po_ref
        date invoice_date
        date due_date
        bigint payment_term_id FK
        bigint warehouse_id FK
        bigint quotation_id FK
        text notes
        text internal_note
        decimal subtotal
        decimal discount_total
        decimal tax_total
        decimal rounding_adjustment
        decimal total
        decimal amount_settled
        decimal balance_due
        varchar status
        varchar payment_status
        bigint journal_entry_id FK
        bigint cancellation_entry_id FK
        varchar cancel_reason
        datetime cancelled_at
        bigint cancelled_by FK
        varchar challan_no
        varchar vehicle_no
        datetime delivered_at
        datetime posted_at
        bigint posted_by FK
    }
    sales_invoice_lines {
        bigint id PK
        bigint sales_invoice_id FK
        smallint line_no
        bigint product_id FK
        varchar product_code
        varchar product_name
        varchar unit_name
        bigint unit_id FK
        decimal unit_factor
        varchar description
        decimal quantity
        decimal unit_price
        decimal discount_pct
        decimal discount_amount
        bigint tax_rule_id FK
        decimal tax_rate
        decimal tax_amount
        decimal net_amount
        decimal line_total
        bigint income_ledger_id FK
        decimal unit_cost
        decimal cost_amount
        decimal returned_quantity
    }
    recurring_invoices {
        bigint id PK
        bigint company_id FK
        bigint source_invoice_id FK
        bigint party_id FK
        varchar frequency
        date next_run_on
        varchar ends_type
        smallint ends_after_count
        date ends_on
        smallint occurrences_done
        json payload
        bigint last_invoice_id FK
        boolean is_active
    }
    sales_returns {
        bigint id PK
        bigint company_id FK
        bigint branch_id FK
        varchar number
        bigint party_id FK
        json party_snapshot
        bigint sales_invoice_id FK
        date return_date
        bigint warehouse_id FK
        varchar stock_action
        text notes
        decimal total
        varchar status
        bigint journal_entry_id FK
        datetime posted_at
    }
    sales_return_lines {
        bigint id PK
        bigint sales_return_id FK
        smallint line_no
        bigint sales_invoice_line_id FK
        bigint product_id FK
        decimal quantity
        decimal unit_price
        decimal value
        decimal unit_cost
        varchar reason
    }
    credit_notes {
        bigint id PK
        bigint company_id FK
        bigint branch_id FK
        varchar number
        bigint party_id FK
        json party_snapshot
        bigint sales_return_id FK
        bigint sales_invoice_id FK
        date note_date
        varchar reason
        decimal amount
        varchar usage
        varchar status
        bigint journal_entry_id FK
        datetime posted_at
    }
    branches {
        bigint id PK
    }
    journal_entries {
        bigint id PK
    }
    ledgers {
        bigint id PK
    }
    parties {
        bigint id PK
    }
    payment_terms {
        bigint id PK
    }
    products {
        bigint id PK
    }
    tax_rules {
        bigint id PK
    }
    units {
        bigint id PK
    }
    warehouses {
        bigint id PK
    }
    branches ||--o{ credit_notes : "branch_id"
    branches ||--o{ quotations : "branch_id"
    branches ||--o{ sales_invoices : "branch_id"
    branches ||--o{ sales_returns : "branch_id"
    journal_entries |o--o| credit_notes : "journal_entry_id"
    journal_entries |o--o| sales_invoices : "cancellation_entry_id"
    journal_entries |o--o| sales_invoices : "journal_entry_id"
    journal_entries |o--o| sales_returns : "journal_entry_id"
    ledgers ||--o{ sales_invoice_lines : "income_ledger_id"
    parties ||--o{ credit_notes : "party_id"
    parties ||--o{ quotations : "party_id"
    parties ||--o{ recurring_invoices : "party_id"
    parties ||--o{ sales_invoices : "party_id"
    parties ||--o{ sales_returns : "party_id"
    payment_terms |o--o{ quotations : "payment_term_id"
    payment_terms |o--o{ sales_invoices : "payment_term_id"
    products ||--o{ quotation_lines : "product_id"
    products ||--o{ sales_invoice_lines : "product_id"
    products ||--o{ sales_return_lines : "product_id"
    quotations |o--o{ sales_invoices : "quotation_id"
    quotations ||--o{ quotation_lines : "quotation_id"
    sales_invoice_lines ||--o{ sales_return_lines : "sales_invoice_line_id"
    sales_invoices |o--o{ credit_notes : "sales_invoice_id"
    sales_invoices |o--o{ recurring_invoices : "last_invoice_id"
    sales_invoices |o--o{ recurring_invoices : "source_invoice_id"
    sales_invoices ||--o{ sales_invoice_lines : "sales_invoice_id"
    sales_invoices ||--o{ sales_returns : "sales_invoice_id"
    sales_returns |o--o| credit_notes : "sales_return_id"
    sales_returns ||--o{ sales_return_lines : "sales_return_id"
    tax_rules |o--o{ quotation_lines : "tax_rule_id"
    tax_rules |o--o{ sales_invoice_lines : "tax_rule_id"
    units |o--o{ quotation_lines : "unit_id"
    units |o--o{ sales_invoice_lines : "unit_id"
    warehouses |o--o{ quotations : "warehouse_id"
    warehouses ||--o{ sales_invoices : "warehouse_id"
    warehouses ||--o{ sales_returns : "warehouse_id"
```

### 5.9 Purchases module

```mermaid
erDiagram
    purchase_orders {
        bigint id PK
        bigint company_id FK
        bigint branch_id FK
        varchar number
        bigint party_id FK
        json party_snapshot
        date order_date
        date expected_date
        bigint warehouse_id FK
        bigint payment_term_id FK
        char currency_code FK
        decimal exchange_rate
        varchar source_note
        text notes
        text internal_note
        decimal subtotal
        decimal discount_total
        decimal tax_total
        decimal rounding_adjustment
        decimal total
        decimal total_foreign
        varchar status
    }
    purchase_order_lines {
        bigint id PK
        bigint purchase_order_id FK
        smallint line_no
        bigint product_id FK
        varchar product_code
        varchar product_name
        varchar unit_name
        bigint unit_id FK
        decimal unit_factor
        varchar description
        decimal quantity
        decimal unit_cost
        decimal discount_pct
        decimal discount_amount
        bigint tax_rule_id FK
        decimal tax_rate
        decimal tax_amount
        decimal net_amount
        decimal line_total
        decimal received_quantity
    }
    purchase_bills {
        bigint id PK
        bigint company_id FK
        bigint branch_id FK
        varchar number
        bigint party_id FK
        json party_snapshot
        varchar supplier_bill_no
        date bill_date
        date due_date
        bigint payment_term_id FK
        bigint warehouse_id FK
        bigint purchase_order_id FK
        bigint letter_of_credit_id FK
        bigint lc_shipment_id FK
        char currency_code FK
        decimal exchange_rate
        text notes
        text internal_note
        bigint received_by_user_id FK
        varchar receipt_condition_note
        decimal subtotal
        decimal discount_total
        decimal tax_total
        decimal rounding_adjustment
        decimal total
        decimal total_foreign
        decimal amount_settled
        decimal balance_due
        varchar status
        varchar payment_status
        bigint journal_entry_id FK
        bigint cancellation_entry_id FK
        varchar cancel_reason
        datetime cancelled_at
        bigint cancelled_by FK
        datetime posted_at
        bigint posted_by FK
    }
    purchase_bill_lines {
        bigint id PK
        bigint purchase_bill_id FK
        smallint line_no
        bigint product_id FK
        varchar product_code
        varchar product_name
        varchar unit_name
        bigint unit_id FK
        decimal unit_factor
        varchar description
        decimal quantity
        decimal unit_cost
        decimal discount_pct
        decimal discount_amount
        bigint tax_rule_id FK
        decimal tax_rate
        decimal tax_amount
        decimal net_amount
        decimal line_total
        decimal base_net_amount
        bigint debit_ledger_id FK
        bigint purchase_order_line_id FK
        decimal landed_cost_amount
        decimal returned_quantity
    }
    purchase_returns {
        bigint id PK
        bigint company_id FK
        bigint branch_id FK
        varchar number
        bigint party_id FK
        json party_snapshot
        bigint purchase_bill_id FK
        date return_date
        bigint warehouse_id FK
        varchar stock_action
        text notes
        decimal total
        varchar status
        bigint journal_entry_id FK
        datetime posted_at
    }
    purchase_return_lines {
        bigint id PK
        bigint purchase_return_id FK
        smallint line_no
        bigint purchase_bill_line_id FK
        bigint product_id FK
        decimal quantity
        decimal unit_cost
        decimal value
        varchar reason
    }
    debit_notes {
        bigint id PK
        bigint company_id FK
        bigint branch_id FK
        varchar number
        bigint party_id FK
        json party_snapshot
        bigint purchase_return_id FK
        bigint purchase_bill_id FK
        date note_date
        varchar reason
        decimal amount
        varchar usage
        varchar status
        bigint journal_entry_id FK
        datetime posted_at
    }
    branches {
        bigint id PK
    }
    currencies {
        char code PK
    }
    journal_entries {
        bigint id PK
    }
    lc_shipments {
        bigint id PK
    }
    ledgers {
        bigint id PK
    }
    letters_of_credit {
        bigint id PK
    }
    parties {
        bigint id PK
    }
    payment_terms {
        bigint id PK
    }
    products {
        bigint id PK
    }
    tax_rules {
        bigint id PK
    }
    units {
        bigint id PK
    }
    warehouses {
        bigint id PK
    }
    branches ||--o{ debit_notes : "branch_id"
    branches ||--o{ purchase_bills : "branch_id"
    branches ||--o{ purchase_orders : "branch_id"
    branches ||--o{ purchase_returns : "branch_id"
    currencies ||--o{ purchase_bills : "currency_code"
    currencies ||--o{ purchase_orders : "currency_code"
    journal_entries |o--o| debit_notes : "journal_entry_id"
    journal_entries |o--o| purchase_bills : "cancellation_entry_id"
    journal_entries |o--o| purchase_bills : "journal_entry_id"
    journal_entries |o--o| purchase_returns : "journal_entry_id"
    lc_shipments |o--o{ purchase_bills : "lc_shipment_id"
    ledgers ||--o{ purchase_bill_lines : "debit_ledger_id"
    letters_of_credit |o--o{ purchase_bills : "letter_of_credit_id"
    parties ||--o{ debit_notes : "party_id"
    parties ||--o{ purchase_bills : "party_id"
    parties ||--o{ purchase_orders : "party_id"
    parties ||--o{ purchase_returns : "party_id"
    payment_terms |o--o{ purchase_bills : "payment_term_id"
    payment_terms |o--o{ purchase_orders : "payment_term_id"
    products ||--o{ purchase_bill_lines : "product_id"
    products ||--o{ purchase_order_lines : "product_id"
    products ||--o{ purchase_return_lines : "product_id"
    purchase_bill_lines ||--o{ purchase_return_lines : "purchase_bill_line_id"
    purchase_bills |o--o{ debit_notes : "purchase_bill_id"
    purchase_bills ||--o{ purchase_bill_lines : "purchase_bill_id"
    purchase_bills ||--o{ purchase_returns : "purchase_bill_id"
    purchase_order_lines |o--o{ purchase_bill_lines : "purchase_order_line_id"
    purchase_orders |o--o{ purchase_bills : "purchase_order_id"
    purchase_orders ||--o{ purchase_order_lines : "purchase_order_id"
    purchase_returns |o--o| debit_notes : "purchase_return_id"
    purchase_returns ||--o{ purchase_return_lines : "purchase_return_id"
    tax_rules |o--o{ purchase_bill_lines : "tax_rule_id"
    tax_rules |o--o{ purchase_order_lines : "tax_rule_id"
    units |o--o{ purchase_bill_lines : "unit_id"
    units |o--o{ purchase_order_lines : "unit_id"
    warehouses ||--o{ purchase_bills : "warehouse_id"
    warehouses ||--o{ purchase_orders : "warehouse_id"
    warehouses ||--o{ purchase_returns : "warehouse_id"
```

### 5.10 LC module

```mermaid
erDiagram
    letters_of_credit {
        bigint id PK
        bigint company_id FK
        bigint branch_id FK
        varchar lc_number
        bigint party_id FK
        bigint purchase_order_id FK
        boolean items_entered
        varchar intended_import
        varchar goods_description
        decimal quantity
        varchar quantity_unit
        varchar import_authorization_ref
        varchar lc_type
        varchar tenor
        smallint usance_days
        varchar incoterm
        char currency_code FK
        decimal amount
        decimal tolerance_pct
        decimal planning_rate
        boolean partial_shipments
        boolean transhipment
        boolean confirmation_required
        bigint issuing_bank_account_id FK
        varchar advising_bank
        decimal margin_pct
        bigint margin_account_id FK
        date application_date
        date latest_shipment_date
        date expiry_date
        smallint presentation_days
        date maturity_date
        varchar opening_status
        varchar bank_reference
        date opened_on
        varchar status
        boolean record_shipments
        varchar bank_action_note
        date closed_on
        bigint closed_by FK
    }
    lc_shipments {
        bigint id PK
        bigint company_id FK
        bigint letter_of_credit_id FK
        smallint lot_no
        varchar status
        varchar booking_ref
        varchar bl_number
        varchar vessel
        varchar port_of_loading
        varchar port_of_discharge
        varchar mode
        date etd
        date eta
        date shipped_on
        date arrived_on
        decimal quantity
        decimal value_foreign
    }
    lc_document_templates {
        bigint id PK
        bigint company_id FK
        varchar name
        boolean is_default
    }
    lc_document_template_items {
        bigint id PK
        bigint lc_document_template_id FK
        varchar name
        varchar provided_by
        tinyint copies
        varchar note
        boolean required_by_default
        int sort_order
    }
    lc_documents {
        bigint id PK
        bigint company_id FK
        bigint letter_of_credit_id FK
        bigint lc_shipment_id FK
        varchar name
        varchar provided_by
        tinyint copies
        varchar note
        boolean is_required
        varchar status
        date due_date
        date received_date
        varchar discrepancy_note
    }
    lc_amendments {
        bigint id PK
        bigint company_id FK
        bigint letter_of_credit_id FK
        smallint amendment_no
        date requested_on
        date issued_on
        date accepted_on
        varchar status
        varchar reason
        varchar other_change
        decimal bank_fee
    }
    lc_amendment_changes {
        bigint id PK
        bigint lc_amendment_id FK
        varchar field_key
        varchar old_value
        varchar new_value
    }
    lc_amendment_lines {
        bigint id PK
        bigint lc_amendment_id FK
        varchar action
        bigint purchase_order_line_id FK
        bigint product_id FK
        bigint unit_id FK
        varchar description
        decimal old_quantity
        decimal quantity
        decimal old_unit_cost
        decimal unit_cost
    }
    landed_cost_allocations {
        bigint id PK
        bigint company_id FK
        bigint letter_of_credit_id FK
        bigint purchase_bill_id FK
        date allocation_date
        varchar method
        decimal total_amount
        varchar status
        bigint journal_entry_id FK
    }
    landed_cost_allocation_lines {
        bigint id PK
        bigint landed_cost_allocation_id FK
        bigint purchase_bill_line_id FK
        bigint product_id FK
        bigint warehouse_id FK
        decimal basis_value
        decimal allocated_amount
        decimal qty_received
        decimal qty_on_hand
        decimal amount_to_inventory
        decimal amount_to_cogs
    }
    lc_charges {
        bigint id PK
        bigint company_id FK
        bigint letter_of_credit_id FK
        bigint lc_amendment_id FK
        bigint lc_shipment_id FK
        varchar charge_type
        date charge_date
        varchar paid_to
        bigint payee_party_id FK
        decimal amount
        varchar status
        varchar posting_status
        bigint paid_from_account_id FK
        boolean include_in_landed_cost
        boolean is_refundable
        varchar reference
        bigint journal_entry_id FK
        bigint landed_cost_allocation_id FK
        bigint tax_rule_id FK
    }
    lc_payments {
        bigint id PK
        bigint company_id FK
        bigint letter_of_credit_id FK
        bigint lc_shipment_id FK
        bigint purchase_bill_id FK
        varchar payment_kind
        date payment_date
        varchar description
        decimal amount_foreign
        decimal bank_rate
        decimal amount_bdt
        bigint money_account_id FK
        decimal margin_applied
        varchar bank_reference
        varchar status
        bigint journal_entry_id FK
        varchar financed_by
    }
    bank_facilities {
        bigint id PK
        bigint company_id FK
        bigint money_account_id FK
        decimal lc_limit
        decimal loan_limit
        varchar limit_action
        decimal interest_rate_pct
        varchar day_count
        smallint loan_tenor_days
        varchar notes
        boolean is_active
    }
    lc_loans {
        bigint id PK
        bigint company_id FK
        bigint letter_of_credit_id FK
        bigint lc_payment_id FK
        bigint money_account_id FK
        varchar loan_number
        varchar loan_kind
        decimal principal
        date start_date
        date due_date
        decimal interest_rate_pct
        varchar day_count
        date interest_from
        date converted_on
        varchar status
        varchar notes
    }
    lc_loan_repayments {
        bigint id PK
        bigint company_id FK
        bigint lc_loan_id FK
        date repayment_date
        decimal principal_amount
        decimal interest_amount
        decimal accrued_cleared
        date interest_from
        smallint interest_days
        bigint money_account_id FK
        varchar reference
        varchar status
        bigint journal_entry_id FK
    }
    lc_loan_accruals {
        bigint id PK
        bigint company_id FK
        bigint lc_loan_id FK
        date accrual_date
        date interest_from
        smallint days
        decimal amount
        varchar status
        bigint journal_entry_id FK
    }
    fx_revaluations {
        bigint id PK
        bigint company_id FK
        date revaluation_date
        date reversal_date
        json rates
        decimal total_difference
        varchar status
        bigint journal_entry_id FK
        bigint reversal_entry_id FK
        varchar note
    }
    fx_revaluation_lines {
        bigint id PK
        bigint fx_revaluation_id FK
        varchar source
        bigint purchase_bill_id FK
        bigint letter_of_credit_id FK
        bigint party_id FK
        char currency_code FK
        decimal foreign_outstanding
        decimal book_rate
        decimal closing_rate
        decimal difference
    }
    branches {
        bigint id PK
    }
    currencies {
        char code PK
    }
    journal_entries {
        bigint id PK
    }
    money_accounts {
        bigint id PK
    }
    parties {
        bigint id PK
    }
    products {
        bigint id PK
    }
    purchase_bill_lines {
        bigint id PK
    }
    purchase_bills {
        bigint id PK
    }
    purchase_order_lines {
        bigint id PK
    }
    purchase_orders {
        bigint id PK
    }
    tax_rules {
        bigint id PK
    }
    units {
        bigint id PK
    }
    warehouses {
        bigint id PK
    }
    branches ||--o{ letters_of_credit : "branch_id"
    currencies ||--o{ fx_revaluation_lines : "currency_code"
    currencies ||--o{ letters_of_credit : "currency_code"
    fx_revaluations ||--o{ fx_revaluation_lines : "fx_revaluation_id"
    journal_entries |o--o| fx_revaluations : "journal_entry_id"
    journal_entries |o--o| fx_revaluations : "reversal_entry_id"
    journal_entries |o--o| landed_cost_allocations : "journal_entry_id"
    journal_entries |o--o| lc_charges : "journal_entry_id"
    journal_entries |o--o| lc_loan_accruals : "journal_entry_id"
    journal_entries |o--o| lc_loan_repayments : "journal_entry_id"
    journal_entries |o--o| lc_payments : "journal_entry_id"
    landed_cost_allocations |o--o{ lc_charges : "landed_cost_allocation_id"
    landed_cost_allocations ||--o{ landed_cost_allocation_lines : "landed_cost_allocation_id"
    lc_amendments |o--o{ lc_charges : "lc_amendment_id"
    lc_amendments ||--o{ lc_amendment_changes : "lc_amendment_id"
    lc_amendments ||--o{ lc_amendment_lines : "lc_amendment_id"
    lc_document_templates ||--o{ lc_document_template_items : "lc_document_template_id"
    lc_loans ||--o{ lc_loan_accruals : "lc_loan_id"
    lc_loans ||--o{ lc_loan_repayments : "lc_loan_id"
    lc_payments ||--o| lc_loans : "lc_payment_id"
    lc_shipments |o--o{ lc_charges : "lc_shipment_id"
    lc_shipments |o--o{ lc_documents : "lc_shipment_id"
    lc_shipments |o--o{ lc_payments : "lc_shipment_id"
    letters_of_credit |o--o{ fx_revaluation_lines : "letter_of_credit_id"
    letters_of_credit ||--o{ landed_cost_allocations : "letter_of_credit_id"
    letters_of_credit ||--o{ lc_amendments : "letter_of_credit_id"
    letters_of_credit ||--o{ lc_charges : "letter_of_credit_id"
    letters_of_credit ||--o{ lc_documents : "letter_of_credit_id"
    letters_of_credit ||--o{ lc_loans : "letter_of_credit_id"
    letters_of_credit ||--o{ lc_payments : "letter_of_credit_id"
    letters_of_credit ||--o{ lc_shipments : "letter_of_credit_id"
    money_accounts |o--o{ lc_charges : "paid_from_account_id"
    money_accounts |o--o{ letters_of_credit : "issuing_bank_account_id"
    money_accounts |o--o{ letters_of_credit : "margin_account_id"
    money_accounts ||--o{ bank_facilities : "money_account_id"
    money_accounts ||--o{ lc_loan_repayments : "money_account_id"
    money_accounts ||--o{ lc_loans : "money_account_id"
    money_accounts ||--o{ lc_payments : "money_account_id"
    parties |o--o{ fx_revaluation_lines : "party_id"
    parties |o--o{ lc_charges : "payee_party_id"
    parties ||--o{ letters_of_credit : "party_id"
    products ||--o{ landed_cost_allocation_lines : "product_id"
    products ||--o{ lc_amendment_lines : "product_id"
    purchase_bill_lines ||--o{ landed_cost_allocation_lines : "purchase_bill_line_id"
    purchase_bills |o--o{ fx_revaluation_lines : "purchase_bill_id"
    purchase_bills |o--o{ lc_payments : "purchase_bill_id"
    purchase_bills ||--o{ landed_cost_allocations : "purchase_bill_id"
    purchase_order_lines |o--o{ lc_amendment_lines : "purchase_order_line_id"
    purchase_orders |o--o{ letters_of_credit : "purchase_order_id"
    tax_rules |o--o{ lc_charges : "tax_rule_id"
    units |o--o{ lc_amendment_lines : "unit_id"
    warehouses ||--o{ landed_cost_allocation_lines : "warehouse_id"
```

### 5.11 Payroll module

```mermaid
erDiagram
    employees {
        bigint id PK
        bigint company_id FK
        varchar code
        varchar name
        varchar designation
        varchar department
        varchar mobile
        varchar email
        varchar national_id
        date joining_date
        decimal basic_salary
        decimal house_rent
        decimal medical
        decimal conveyance
        varchar pay_method
        varchar bank_name
        varchar account_no
        varchar status
        date left_on
        varchar notes
    }
    payroll_runs {
        bigint id PK
        bigint company_id FK
        varchar kind
        date period_month
        date pay_date
        varchar status
        smallint employees_count
        decimal total_gross
        decimal total_deductions
        decimal total_net
        varchar notes
        bigint journal_entry_id FK
        bigint reversal_entry_id FK
        datetime approved_at
        bigint approved_by FK
        datetime cancelled_at
        varchar cancel_reason
    }
    payroll_lines {
        bigint id PK
        bigint payroll_run_id FK
        bigint employee_id FK
        varchar employee_code
        varchar employee_name
        varchar designation
        tinyint days_in_month
        tinyint days_paid
        decimal basic_salary
        decimal house_rent
        decimal medical
        decimal conveyance
        decimal overtime
        decimal other_earnings
        decimal deductions
        decimal advance_recovery
        decimal gross
        decimal net
        decimal paid_amount
        varchar note
    }
    payroll_payments {
        bigint id PK
        bigint company_id FK
        bigint payroll_run_id FK
        bigint money_account_id FK
        date paid_on
        decimal amount
        smallint employees_count
        varchar reference
        varchar status
        bigint journal_entry_id FK
        bigint reversal_entry_id FK
        datetime reversed_at
        varchar reverse_reason
    }
    payroll_payment_lines {
        bigint id PK
        bigint payroll_payment_id FK
        bigint payroll_line_id FK
        decimal amount
    }
    staff_advances {
        bigint id PK
        bigint company_id FK
        bigint employee_id FK
        bigint money_account_id FK
        date given_on
        decimal amount
        decimal instalment
        decimal recovered
        varchar status
        varchar reference
        varchar notes
        bigint journal_entry_id FK
        bigint reversal_entry_id FK
        datetime reversed_at
        varchar reverse_reason
    }
    staff_advance_recoveries {
        bigint id PK
        bigint staff_advance_id FK
        bigint payroll_line_id FK
        decimal amount
    }
    journal_entries {
        bigint id PK
    }
    money_accounts {
        bigint id PK
    }
    employees ||--o{ payroll_lines : "employee_id"
    employees ||--o{ staff_advances : "employee_id"
    journal_entries |o--o| payroll_payments : "journal_entry_id"
    journal_entries |o--o| payroll_payments : "reversal_entry_id"
    journal_entries |o--o| payroll_runs : "journal_entry_id"
    journal_entries |o--o| payroll_runs : "reversal_entry_id"
    journal_entries |o--o| staff_advances : "journal_entry_id"
    journal_entries |o--o| staff_advances : "reversal_entry_id"
    money_accounts ||--o{ payroll_payments : "money_account_id"
    money_accounts ||--o{ staff_advances : "money_account_id"
    payroll_lines ||--o{ payroll_payment_lines : "payroll_line_id"
    payroll_lines ||--o{ staff_advance_recoveries : "payroll_line_id"
    payroll_payments ||--o{ payroll_payment_lines : "payroll_payment_id"
    payroll_runs ||--o{ payroll_lines : "payroll_run_id"
    payroll_runs ||--o{ payroll_payments : "payroll_run_id"
    staff_advances ||--o{ staff_advance_recoveries : "staff_advance_id"
```

## 6. Data dictionary

Standard columns are listed in each table: `id` (PK), `company_id` (tenant), `lock_version` (optimistic locking, where editable), `created_by`/`updated_by`, `created_at`/`updated_at`. All FKs are indexed. "Default —" means a value is required on insert.


### 6.1 Platform


#### `currencies`

**Purpose:** ISO 4217 reference list (BDT base, USD/EUR/CNY for imports). Global reference data.  
**Flags:** —  
**Primary key:** (code)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `code` | CHAR(3) | no | — | PK | — | ISO 4217 code, primary key |
| `name` | VARCHAR(60) | no | — | — | — |  |
| `symbol` | VARCHAR(8) | no | — | — | — |  |
| `minor_units` | TINYINT UNSIGNED | no | 2 | — | — | Decimal places |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |



#### `users`

**Purpose:** A person who can sign in. Global; membership of companies is in company_users.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `name` | VARCHAR(120) | no | — | — | — |  |
| `email` | VARCHAR(190) | no | — | UQ | — | Login identifier, stored lower-case |
| `phone` | VARCHAR(20) | yes | NULL | — | — |  |
| `password_hash` | VARCHAR(255) | no | — | — | — | Argon2id hash; never returned by the API |
| `status` | VARCHAR(30) | no | 'invited' | — | — | enum: active \| invited \| disabled |
| `email_verified_at` | DATETIME | yes | NULL | — | — |  |
| `two_factor_secret` | TEXT | yes | NULL | — | — | TOTP secret, encrypted with APP_KEY (Laravel encrypted cast) |
| `two_factor_recovery_codes` | TEXT | yes | NULL | — | — | Encrypted JSON array of hashed recovery codes |
| `two_factor_confirmed_at` | DATETIME | yes | NULL | — | — |  |
| `password_changed_at` | DATETIME | yes | NULL | — | — |  |
| `last_login_at` | DATETIME | yes | NULL | — | — |  |
| `terms_version` | VARCHAR(20) | yes | NULL | — | — | Version of the Terms of service and Privacy policy this person accepted (PEP-502), e.g. 2026-11-15 |
| `terms_accepted_at` | DATETIME | yes | NULL | — | — | When they accepted it (PEP-502) |
| `failed_login_count` | SMALLINT UNSIGNED | no | 0 | — | — |  |
| `locked_until` | DATETIME | yes | NULL | — | — | Brute-force lockout end |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (email)
- **Check** `status IN ('active', 'invited', 'disabled')`

#### `companies`

**Purpose:** A business (tenant). All business data hangs off a company.  
**Flags:** optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `legal_name` | VARCHAR(190) | no | — | — | — |  |
| `trading_name` | VARCHAR(190) | yes | NULL | — | — |  |
| `business_type` | VARCHAR(30) | no | — | — | — | enum: private_limited \| sole_proprietorship \| partnership \| public_limited |
| `trade_licence_no` | VARCHAR(60) | yes | NULL | — | — |  |
| `tax_registration_no` | VARCHAR(40) | yes | NULL | — | — | BIN/TIN as entered; format to be confirmed |
| `incorporated_on` | DATE | yes | NULL | — | — |  |
| `registered_address` | VARCHAR(255) | yes | NULL | — | — |  |
| `phone` | VARCHAR(30) | yes | NULL | — | — |  |
| `email` | VARCHAR(190) | yes | NULL | — | — |  |
| `website` | VARCHAR(190) | yes | NULL | — | — |  |
| `logo_path` | VARCHAR(255) | yes | NULL | — | — | Storage path of logo image |
| `base_currency_code` | CHAR(3) | no | — | FK → `currencies.code` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Locked once any journal entry exists |
| `fy_start_month` | TINYINT UNSIGNED | no | 7 | — | — | 1-12; July for Bangladesh FY |
| `timezone` | VARCHAR(40) | no | 'Asia/Dhaka' | — | — |  |
| `status` | VARCHAR(30) | no | 'active' | — | — | enum: active \| suspended \| archived |
| `seat_limit` | SMALLINT UNSIGNED | no | 10 | — | — | Users allowed (K8 shows 7 of 10) |
| `brand_color` | CHAR(7) | yes | NULL | — | — | Company brand colour as #rrggbb (PEP-497); NULL = the Pluto default. The app and the PDFs of this company follow it |
| `plan_id` | BIGINT UNSIGNED | yes | NULL | — | — | Pluto plan (PEP-498; plans.id). Soft reference (plans is created after this table; the API checks the plan exists). NULL = import_pro |
| `billing_price` | DECIMAL(18,2) | yes | NULL | — | — | Monthly price in BDT the customer pays (PEP-503); NULL with paid_until NULL = not billed |
| `paid_until` | DATE | yes | NULL | — | — | Subscription paid up to this day (PEP-503); NULL = not billed, never suspended for payment |
| `grace_days` | TINYINT UNSIGNED | no | 7 | — | — | Days after paid_until before the company is suspended for payment (PEP-503) |
| `billing_suspended` | BOOLEAN | no | 0 | — | — | 1 when the company was suspended automatically for payment; a payment reopens it (PEP-503) |
| `plan_overrides` | JSON | yes | NULL | — | — | Per-company exceptions to the plan (PEP-498): {max_users?, max_branches?, modules_on?: [], modules_off?: []} |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (base_currency_code)
- Index (created_by)
- Index (updated_by)
- **Check** `business_type IN ('private_limited', 'sole_proprietorship', 'partnership', 'public_limited')`
- **Check** `status IN ('active', 'suspended', 'archived')`

**Relationships:**
- `base_currency_code` → `currencies`: one-to-many

#### `branches`

**Purpose:** A company location (head office, depot, outlet). Used for reporting filters and optional user restriction.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `code` | VARCHAR(20) | no | — | — | — |  |
| `name` | VARCHAR(120) | no | — | — | — |  |
| `kind` | VARCHAR(120) | yes | NULL | — | — | Free text, e.g. 'Office, warehouse, retail counter' |
| `address` | VARCHAR(255) | yes | NULL | — | — |  |
| `phone` | VARCHAR(30) | yes | NULL | — | — |  |
| `is_head_office` | BOOLEAN | no | 0 | — | — |  |
| `is_active` | BOOLEAN | no | 1 | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, code)
- Index (created_by)
- Index (updated_by)

#### `payment_terms`

**Purpose:** Named credit terms (Cash, Net 7, Net 14, Net 15, Net 30, Net 45).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `name` | VARCHAR(40) | no | — | — | — |  |
| `days` | SMALLINT UNSIGNED | no | — | — | — | Due date = document date + days |
| `is_default` | BOOLEAN | no | 0 | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, name)
- Index (created_by)
- Index (updated_by)

#### `announcements`

**Purpose:** Messages the software owner shows to every company (PEP-513), e.g. 'Update tonight 11 pm'. Platform-wide, not a company's data.  
**Flags:** optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `title` | VARCHAR(120) | no | — | — | — |  |
| `body` | VARCHAR(500) | yes | NULL | — | — |  |
| `tone` | VARCHAR(30) | no | 'info' | — | — | enum: info \| warning \| success |
| `starts_at` | DATETIME | yes | NULL | — | — | Shown from this moment; NULL = at once |
| `ends_at` | DATETIME | yes | NULL | — | — | Hidden after this moment; NULL = until stopped |
| `is_active` | BOOLEAN | no | 1 | — | — | 0 = stopped by the software owner |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (is_active, starts_at)
- Index (created_by)
- Index (updated_by)
- **Check** `tone IN ('info', 'warning', 'success')`

#### `announcement_dismissals`

**Purpose:** Who closed which announcement (PEP-513), so it does not come back for them.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `announcement_id` | BIGINT UNSIGNED | no | — | FK → `announcements.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `user_id` | BIGINT UNSIGNED | no | — | FK → `users.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (announcement_id, user_id)
- Index (user_id)

**Relationships:**
- `announcement_id` → `announcements`: one-to-many
- `user_id` → `users`: one-to-many

#### `plans`

**Purpose:** Pluto plans the software owner sells (PEP-498): a user limit, a branch limit (NULL = unlimited) and the modules included. Platform-wide, not a company's data; companies.plan_id points here.  
**Flags:** optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `slug` | VARCHAR(40) | no | — | UQ | — | basic, business, import_pro, or one the owner adds |
| `name` | VARCHAR(80) | no | — | — | — |  |
| `max_users` | SMALLINT UNSIGNED | no | — | — | — | Users allowed; Pluto support memberships never count |
| `max_branches` | SMALLINT UNSIGNED | yes | NULL | — | — | Active branches allowed; NULL = unlimited |
| `modules` | JSON | no | — | — | — | Module keys included, e.g. ["lc_management", "lc_finance"] |
| `is_active` | BOOLEAN | no | 1 | — | — | Inactive plans cannot be given to more companies |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (slug)
- Index (created_by)
- Index (updated_by)

#### `subscription_payments`

**Purpose:** Payments a customer company made for its Pluto subscription (PEP-503), recorded by the software owner in the platform console. Each extends companies.paid_until.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `paid_on` | DATE | no | — | — | — |  |
| `amount` | DECIMAL(18,2) | no | — | — | — | BDT received |
| `months` | TINYINT UNSIGNED | no | — | — | — | Months the payment covers |
| `paid_until` | DATE | no | — | — | — | companies.paid_until after this payment |
| `method` | VARCHAR(30) | no | — | — | — | enum: bank \| bkash \| nagad \| cash \| card \| other |
| `reference` | VARCHAR(80) | yes | NULL | — | — |  |
| `note` | VARCHAR(255) | yes | NULL | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id, paid_on)
- Index (created_by)
- Index (updated_by)
- **Check** `method IN ('bank', 'bkash', 'nagad', 'cash', 'card', 'other')`

#### `company_settings`

**Purpose:** One row per company: preferences, controls, currency display and invoice design (K3, K5, K6, K7, K14, K15).  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `default_warehouse_id` | BIGINT UNSIGNED | yes | NULL | FK → `warehouses.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `default_payment_term_id` | BIGINT UNSIGNED | yes | NULL | FK → `payment_terms.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `valuation_method` | VARCHAR(30) | no | 'weighted_average' | — | — | enum: weighted_average \| fifo. FIFO reserved for a later phase |
| `invoice_rounding` | VARCHAR(30) | no | 'nearest_1' | — | — | enum: none \| nearest_1 \| nearest_5 |
| `allow_negative_stock` | BOOLEAN | no | 0 | — | — |  |
| `require_approval` | BOOLEAN | no | 1 | — | — |  |
| `backdate_warning_days` | SMALLINT UNSIGNED | no | 7 | — | — |  |
| `prices_include_tax` | BOOLEAN | no | 0 | — | — |  |
| `show_tax_no_on_invoice` | BOOLEAN | no | 0 | — | — |  |
| `symbol_position` | VARCHAR(30) | no | 'before' | — | — | enum: before \| after |
| `table_decimals` | TINYINT UNSIGNED | no | 2 | — | — |  |
| `negative_format` | VARCHAR(30) | no | 'parentheses' | — | — | enum: parentheses \| minus |
| `number_grouping` | VARCHAR(30) | no | 'lakh' | — | — | enum: lakh \| million |
| `date_format` | VARCHAR(20) | no | 'd M Y' | — | — |  |
| `week_start` | VARCHAR(30) | no | 'saturday' | — | — | enum: saturday \| sunday \| monday |
| `print_language` | VARCHAR(30) | no | 'en' | — | — | enum: en \| bn \| both |
| `invoice_template` | VARCHAR(30) | no | 'classic' | — | — | enum: classic \| banded \| minimal |
| `invoice_accent_color` | CHAR(7) | no | '#0b6b5e' | — | — |  |
| `invoice_show_logo` | BOOLEAN | no | 1 | — | — |  |
| `invoice_show_words` | BOOLEAN | no | 1 | — | — |  |
| `invoice_show_bank` | BOOLEAN | no | 1 | — | — |  |
| `invoice_show_signature` | BOOLEAN | no | 1 | — | — |  |
| `invoice_footer_note` | VARCHAR(255) | yes | NULL | — | — |  |
| `require_two_factor` | BOOLEAN | no | 0 | — | — |  |
| `idle_timeout_minutes` | SMALLINT UNSIGNED | yes | 60 | — | — | NULL = never |
| `backup_enabled` | BOOLEAN | no | 1 | — | — |  |
| `backup_retention_days` | SMALLINT UNSIGNED | no | 90 | — | — |  |
| `setup_hidden_at` | DATETIME | yes | NULL | — | — | When an Owner hid the setup checklist on the dashboard (PEP-511); NULL = shown until every step is done |
| `reminders_auto` | BOOLEAN | no | 0 | — | — | PEP-516: e-mail customers with overdue invoices automatically (daily job) |
| `reminder_days_after_due` | SMALLINT UNSIGNED | no | 7 | — | — | PEP-516: days past the due date before the first automatic reminder |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id)
- Index (default_warehouse_id)
- Index (default_payment_term_id)
- Index (created_by)
- Index (updated_by)
- **Check** `valuation_method IN ('weighted_average', 'fifo')`
- **Check** `invoice_rounding IN ('none', 'nearest_1', 'nearest_5')`
- **Check** `symbol_position IN ('before', 'after')`
- **Check** `negative_format IN ('parentheses', 'minus')`
- **Check** `number_grouping IN ('lakh', 'million')`
- **Check** `week_start IN ('saturday', 'sunday', 'monday')`
- **Check** `print_language IN ('en', 'bn', 'both')`
- **Check** `invoice_template IN ('classic', 'banded', 'minimal')`

**Relationships:**
- `default_warehouse_id` → `warehouses`: one-to-many (optional)
- `default_payment_term_id` → `payment_terms`: one-to-many (optional)

#### `notification_preferences`

**Purpose:** Per user, company and event: in-app, e-mail and SMS switches (K12).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `user_id` | BIGINT UNSIGNED | no | — | FK → `users.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `event_key` | VARCHAR(60) | no | — | — | — |  |
| `in_app` | BOOLEAN | no | 1 | — | — |  |
| `email` | BOOLEAN | no | 0 | — | — |  |
| `sms` | BOOLEAN | no | 0 | — | — |  |
| `send_at` | VARCHAR(5) | yes | NULL | — | — | daily_summary only: HH:MM in Asia/Dhaka (07:30, 08:00 or 09:00; K12) |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, user_id, event_key)
- Index (user_id)

**Relationships:**
- `user_id` → `users`: one-to-many

#### `notifications`

**Purpose:** In-app notification feed (L3) including approval requests.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `user_id` | BIGINT UNSIGNED | no | — | FK → `users.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `event_key` | VARCHAR(60) | no | — | — | — |  |
| `title` | VARCHAR(190) | no | — | — | — |  |
| `body` | VARCHAR(500) | yes | NULL | — | — |  |
| `category` | VARCHAR(30) | no | 'info' | — | — | enum: approvals \| alerts \| info |
| `link_type` | VARCHAR(60) | yes | NULL | — | — |  |
| `link_id` | BIGINT UNSIGNED | yes | NULL | — | — |  |
| `data` | JSON | yes | NULL | — | — |  |
| `read_at` | DATETIME | yes | NULL | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id, user_id, read_at)
- Index (user_id)
- **Check** `category IN ('approvals', 'alerts', 'info')`

**Relationships:**
- `user_id` → `users`: one-to-many

#### `audit_logs`

**Purpose:** Append-only audit trail of every create/update/post/approve/reverse/cancel/delete and security event.  
**Flags:** append-only  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | yes | NULL | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | NULL for global security events |
| `user_id` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `action` | VARCHAR(40) | no | — | — | — | created, updated, posted, approved, rejected, reversed, cancelled, deleted, voided_number, login, login_failed, ... |
| `auditable_type` | VARCHAR(60) | no | — | — | — |  |
| `auditable_id` | BIGINT UNSIGNED | yes | NULL | — | — |  |
| `old_values` | JSON | yes | NULL | — | — |  |
| `new_values` | JSON | yes | NULL | — | — |  |
| `ip_address` | VARCHAR(45) | yes | NULL | — | — |  |
| `user_agent` | VARCHAR(255) | yes | NULL | — | — |  |
| `request_id` | CHAR(36) | yes | NULL | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id, auditable_type, auditable_id)
- Index (company_id, created_at)
- Index (user_id)

**Relationships:**
- `user_id` → `users`: one-to-many (optional)

#### `attachments`

**Purpose:** Uploaded file metadata (JPG/PNG/PDF up to 10 MB). Polymorphic owner; files live in private object storage.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `attachable_type` | VARCHAR(60) | no | — | — | — |  |
| `attachable_id` | BIGINT UNSIGNED | no | — | — | — |  |
| `original_name` | VARCHAR(255) | no | — | — | — |  |
| `mime_type` | VARCHAR(100) | no | — | — | — |  |
| `size_bytes` | INT UNSIGNED | no | — | — | — |  |
| `storage_disk` | VARCHAR(30) | no | — | — | — |  |
| `storage_path` | VARCHAR(255) | no | — | — | — |  |
| `sha256` | CHAR(64) | no | — | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id, attachable_type, attachable_id)
- Index (created_by)
- Index (updated_by)
- **Check** `size_bytes <= 10485760`

#### `idempotency_keys`

**Purpose:** Replay protection for POST/PUT that create or post documents (Idempotency-Key header).  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | yes | NULL | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | RESTRICT (feeds a generated column). NULL for requests without company context, e.g. POST /companies (R-21) |
| `user_id` | BIGINT UNSIGNED | no | — | FK → `users.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `idempotency_key` | VARCHAR(80) | no | — | — | — |  |
| `method` | VARCHAR(8) | no | — | — | — |  |
| `path` | VARCHAR(255) | no | — | — | — |  |
| `request_hash` | CHAR(64) | no | — | — | — |  |
| `response_status` | SMALLINT UNSIGNED | yes | NULL | — | — |  |
| `response_body` | JSON | yes | NULL | — | — |  |
| `locked_until` | DATETIME | yes | NULL | — | — |  |
| `expires_at` | DATETIME | no | — | — | — |  |
| `scope_company_id` | BIGINT UNSIGNED | no | — | — | — | Generated: 0 when there is no company |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (scope_company_id, user_id, idempotency_key)
- Index (expires_at)
- Index (company_id)
- Index (user_id)

**Relationships:**
- `user_id` → `users`: one-to-many

#### `company_backups`

**Purpose:** Per-company logical snapshot (automatic daily, manual, before restore, before period lock).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `kind` | VARCHAR(30) | no | — | — | — | enum: automatic \| manual \| pre_restore \| pre_lock |
| `status` | VARCHAR(30) | no | — | — | — | enum: running \| complete \| failed \| expired |
| `size_bytes` | BIGINT UNSIGNED | yes | NULL | — | — |  |
| `storage_path` | VARCHAR(255) | yes | NULL | — | — |  |
| `sha256` | CHAR(64) | yes | NULL | — | — |  |
| `started_at` | DATETIME | no | — | — | — |  |
| `finished_at` | DATETIME | yes | NULL | — | — |  |
| `expires_at` | DATETIME | yes | NULL | — | — |  |
| `error` | VARCHAR(500) | yes | NULL | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id, started_at)
- Index (created_by)
- Index (updated_by)
- **Check** `kind IN ('automatic', 'manual', 'pre_restore', 'pre_lock')`
- **Check** `status IN ('running', 'complete', 'failed', 'expired')`

#### `export_jobs`

**Purpose:** Asynchronous export (month-end pack, report exports).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `kind` | VARCHAR(30) | no | — | — | — | enum: export_pack \| report \| list \| company_data. company_data (PEP-501): everything the company owns, one CSV per table plus its attachments, Owner only |
| `parameters` | JSON | no | — | — | — |  |
| `status` | VARCHAR(30) | no | 'queued' | — | — | enum: queued \| running \| complete \| failed |
| `file_path` | VARCHAR(255) | yes | NULL | — | — |  |
| `finished_at` | DATETIME | yes | NULL | — | — |  |
| `error` | VARCHAR(500) | yes | NULL | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id, status)
- Index (created_by)
- Index (updated_by)
- **Check** `kind IN ('export_pack', 'report', 'list', 'company_data')`
- **Check** `status IN ('queued', 'running', 'complete', 'failed')`

### 6.2 Access


#### `roles`

**Purpose:** A named set of permissions inside one company (Owner, Finance manager, Accountant, Sales staff, Store keeper, Viewer, custom).  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `name` | VARCHAR(60) | no | — | — | — |  |
| `slug` | VARCHAR(60) | no | — | — | — |  |
| `description` | VARCHAR(255) | yes | NULL | — | — |  |
| `is_system` | BOOLEAN | no | 0 | — | — | Owner role: cannot be edited or deleted |
| `payment_approval_limit` | DECIMAL(18,2) | yes | NULL | — | — | Payments above this need approval; NULL = no limit, allowed only on the system Owner role (R-10) |
| `journal_approval_limit` | DECIMAL(18,2) | yes | NULL | — | — | Journal vouchers above this need approval; NULL = no limit, allowed only on the system Owner role (R-10) |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, slug)
- Index (created_by)
- Index (updated_by)
- **Check** `is_system = 1 OR (payment_approval_limit IS NOT NULL AND journal_approval_limit IS NOT NULL)`
- **Check** `payment_approval_limit IS NULL OR payment_approval_limit >= 0`
- **Check** `journal_approval_limit IS NULL OR journal_approval_limit >= 0`

#### `permissions`

**Purpose:** Global catalogue of permission keys, e.g. sales.create, accounting.approve, inventory.view_costs.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `key` | VARCHAR(80) | no | — | UQ | — |  |
| `module` | VARCHAR(40) | no | — | — | — |  |
| `action` | VARCHAR(30) | no | — | — | — |  |
| `description` | VARCHAR(255) | no | — | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (key)

#### `role_permissions`

**Purpose:** Junction: which permissions a role grants (many-to-many roles to permissions).  
**Flags:** junction  
**Primary key:** (role_id, permission_id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `role_id` | BIGINT UNSIGNED | no | — | PK · FK → `roles.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `permission_id` | BIGINT UNSIGNED | no | — | PK · FK → `permissions.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |

- Index (permission_id)

**Relationships:**
- `role_id` → `roles`: many-to-many (via junction)
- `permission_id` → `permissions`: many-to-many (via junction)

#### `company_users`

**Purpose:** Membership: a user belongs to a company with exactly one role (junction users to companies with payload).  
**Flags:** tenant-scoped, junction, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `user_id` | BIGINT UNSIGNED | no | — | FK → `users.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `role_id` | BIGINT UNSIGNED | no | — | FK → `roles.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `status` | VARCHAR(30) | no | 'invited' | — | — | enum: active \| invited \| deactivated |
| `joined_at` | DATETIME | yes | NULL | — | — |  |
| `deactivated_at` | DATETIME | yes | NULL | — | — |  |
| `deactivated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `joined_via` | VARCHAR(30) | no | 'member' | — | — | enum: member \| platform_admin. platform_admin: Pluto support joined as Owner from the platform console (PEP-496); shown as such to the company and never counted as a seat |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, user_id)
- Index (user_id)
- Index (role_id)
- Index (deactivated_by)
- Index (created_by)
- Index (updated_by)
- **Check** `status IN ('active', 'invited', 'deactivated')`
- **Check** `joined_via IN ('member', 'platform_admin')`

**Relationships:**
- `user_id` → `users`: many-to-many (via junction)
- `role_id` → `roles`: one-to-many
- `deactivated_by` → `users`: one-to-many (optional)

#### `company_user_branches`

**Purpose:** Optional branch restriction (many-to-many memberships to branches). No rows = all branches.  
**Flags:** junction  
**Primary key:** (company_user_id, branch_id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `company_user_id` | BIGINT UNSIGNED | no | — | PK · FK → `company_users.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `branch_id` | BIGINT UNSIGNED | no | — | PK · FK → `branches.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | RESTRICT: deleting a branch must not silently widen a restricted user to all branches |

- Index (branch_id)

**Relationships:**
- `company_user_id` → `company_users`: many-to-many (via junction)
- `branch_id` → `branches`: many-to-many (via junction)

#### `user_invitations`

**Purpose:** Pending invitation e-mail (link valid 7 days).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `email` | VARCHAR(190) | no | — | — | — |  |
| `name` | VARCHAR(120) | yes | NULL | — | — |  |
| `role_id` | BIGINT UNSIGNED | no | — | FK → `roles.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `token_hash` | CHAR(64) | no | — | UQ | — | SHA-256 of the emailed token |
| `expires_at` | DATETIME | no | — | — | — |  |
| `accepted_at` | DATETIME | yes | NULL | — | — |  |
| `revoked_at` | DATETIME | yes | NULL | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (token_hash)
- Index (company_id, email)
- Index (role_id)
- Index (created_by)
- Index (updated_by)

**Relationships:**
- `role_id` → `roles`: one-to-many

#### `support_access_grants`

**Purpose:** Read-only support access (PEP-485): a platform admin opened this company for a limited time with a reason; the company's owners are told and the start and end are in its audit log. While it lasts the admin may only read (every change is refused with support_read_only).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `user_id` | BIGINT UNSIGNED | no | — | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | The platform admin |
| `reason` | VARCHAR(255) | no | — | — | — |  |
| `expires_at` | DATETIME | no | — | — | — |  |
| `ended_at` | DATETIME | yes | NULL | — | — | Ended early by the admin |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id, user_id, expires_at)
- Index (user_id)
- Index (created_by)
- Index (updated_by)

**Relationships:**
- `user_id` → `users`: one-to-many

#### `user_invitation_branches`

**Purpose:** Branch restriction chosen on the invitation (R-18); copied to company_user_branches on accept.  
**Flags:** junction  
**Primary key:** (user_invitation_id, branch_id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `user_invitation_id` | BIGINT UNSIGNED | no | — | PK · FK → `user_invitations.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `branch_id` | BIGINT UNSIGNED | no | — | PK · FK → `branches.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |

- Index (branch_id)

**Relationships:**
- `user_invitation_id` → `user_invitations`: many-to-many (via junction)
- `branch_id` → `branches`: many-to-many (via junction)

#### `user_sessions`

**Purpose:** Refresh-token session per device. Enables 'Where you're signed in' and 'Sign out everywhere'.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `user_id` | BIGINT UNSIGNED | no | — | FK → `users.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `refresh_token_hash` | CHAR(64) | no | — | UQ | — | SHA-256 of the opaque refresh token |
| `family_id` | CHAR(36) | no | — | — | — | UUID shared by a rotation chain; reuse of an old token revokes the family |
| `replaced_by_id` | BIGINT UNSIGNED | yes | NULL | FK → `user_sessions.id` | ON DELETE SET NULL / ON UPDATE RESTRICT | Next token in the rotation chain |
| `device_label` | VARCHAR(120) | yes | NULL | — | — |  |
| `user_agent` | VARCHAR(255) | yes | NULL | — | — |  |
| `ip_address` | VARCHAR(45) | yes | NULL | — | — |  |
| `last_seen_at` | DATETIME | yes | NULL | — | — |  |
| `expires_at` | DATETIME | no | — | — | — |  |
| `revoked_at` | DATETIME | yes | NULL | — | — |  |
| `revoked_reason` | VARCHAR(60) | yes | NULL | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (refresh_token_hash)
- Index (user_id, revoked_at)
- Index (family_id)
- Index (replaced_by_id)

**Relationships:**
- `user_id` → `users`: one-to-many
- `replaced_by_id` → `user_sessions`: one-to-many (optional)

#### `password_reset_tokens`

**Purpose:** Single-use password reset tokens (60 minutes).  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `user_id` | BIGINT UNSIGNED | no | — | FK → `users.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `token_hash` | CHAR(64) | no | — | UQ | — |  |
| `expires_at` | DATETIME | no | — | — | — |  |
| `used_at` | DATETIME | yes | NULL | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (token_hash)
- Index (user_id)

**Relationships:**
- `user_id` → `users`: one-to-many

#### `user_preferences`

**Purpose:** Per-user appearance settings (K13) and last company used.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `user_id` | BIGINT UNSIGNED | no | — | FK → `users.id` · UQ | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `theme` | VARCHAR(30) | no | 'system' | — | — | enum: light \| dark \| system |
| `density` | VARCHAR(30) | no | 'default' | — | — | enum: default \| compact |
| `text_size` | VARCHAR(30) | no | 'm' | — | — | enum: s \| m \| l |
| `reduce_motion` | BOOLEAN | no | 0 | — | — |  |
| `sidebar_collapsed` | BOOLEAN | no | 0 | — | — |  |
| `last_company_id` | BIGINT UNSIGNED | yes | NULL | FK → `companies.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (user_id)
- Index (last_company_id)
- **Check** `theme IN ('light', 'dark', 'system')`
- **Check** `density IN ('default', 'compact')`
- **Check** `text_size IN ('s', 'm', 'l')`

**Relationships:**
- `user_id` → `users`: one-to-one
- `last_company_id` → `companies`: one-to-many (optional)

### 6.3 Accounting


#### `fiscal_years`

**Purpose:** Financial year (FY 2026-27 = 1 Jul 2026 - 30 Jun 2027).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `name` | VARCHAR(20) | no | — | — | — |  |
| `start_date` | DATE | no | — | — | — |  |
| `end_date` | DATE | no | — | — | — |  |
| `status` | VARCHAR(30) | no | 'open' | — | — | enum: open \| closing \| closed |
| `closed_at` | DATETIME | yes | NULL | — | — |  |
| `closed_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, start_date)
- **Unique** (company_id, name)
- Index (closed_by)
- Index (created_by)
- Index (updated_by)
- **Check** `end_date > start_date`
- **Check** `status IN ('open', 'closing', 'closed')`

**Relationships:**
- `closed_by` → `users`: one-to-many (optional)

#### `accounting_periods`

**Purpose:** Monthly posting period. Locked periods reject new, edited or reversed entries dated inside them.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `fiscal_year_id` | BIGINT UNSIGNED | no | — | FK → `fiscal_years.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `name` | VARCHAR(20) | no | — | — | — |  |
| `start_date` | DATE | no | — | — | — |  |
| `end_date` | DATE | no | — | — | — |  |
| `status` | VARCHAR(30) | no | 'future' | — | — | enum: future \| open \| locked |
| `locked_at` | DATETIME | yes | NULL | — | — |  |
| `locked_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lock_note` | VARCHAR(255) | yes | NULL | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, start_date)
- Index (company_id, status)
- Index (fiscal_year_id)
- Index (locked_by)
- Index (created_by)
- Index (updated_by)
- **Check** `end_date >= start_date`
- **Check** `status IN ('future', 'open', 'locked')`

**Relationships:**
- `fiscal_year_id` → `fiscal_years`: one-to-many
- `locked_by` → `users`: one-to-many (optional)

#### `account_groups`

**Purpose:** Hierarchical chart-of-accounts groups (Primary > Group > Sub-group). Nature drives reports.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `parent_id` | BIGINT UNSIGNED | yes | NULL | FK → `account_groups.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | NULL for the five primary groups |
| `code` | VARCHAR(20) | no | — | — | — |  |
| `name` | VARCHAR(120) | no | — | — | — |  |
| `nature` | VARCHAR(30) | no | — | — | — | enum: asset \| liability \| equity \| income \| expense |
| `normal_balance` | VARCHAR(30) | no | — | — | — | enum: debit \| credit |
| `report_section` | VARCHAR(30) | no | — | — | — | enum: balance_sheet \| profit_and_loss |
| `cash_flow_category` | VARCHAR(30) | yes | NULL | — | — | enum: operating \| investing \| financing \| cash. Used by the indirect cash flow |
| `is_system` | BOOLEAN | no | 0 | — | — | Seeded groups cannot be deleted |
| `used_in_cash_vouchers` | BOOLEAN | no | 0 | — | — |  |
| `sort_order` | INT | no | 0 | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, code)
- Index (parent_id)
- Index (created_by)
- Index (updated_by)
- **Check** `nature IN ('asset', 'liability', 'equity', 'income', 'expense')`
- **Check** `normal_balance IN ('debit', 'credit')`
- **Check** `report_section IN ('balance_sheet', 'profit_and_loss')`
- **Check** `cash_flow_category IN ('operating', 'investing', 'financing', 'cash')`

**Relationships:**
- `parent_id` → `account_groups`: one-to-many (optional)

#### `tax_rules`

**Purpose:** User-defined tax rule (K6). Pluto never assumes rates.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `name` | VARCHAR(80) | no | — | — | — |  |
| `rate` | DECIMAL(7,4) | no | — | — | — | Entered by the user, e.g. 7.5000 |
| `applies_to` | VARCHAR(30) | no | — | — | — | enum: sales \| purchases \| both |
| `ledger_id` | BIGINT UNSIGNED | no | — | FK → `ledgers.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Liability or asset ledger where the tax collects |
| `is_recoverable` | BOOLEAN | no | 1 | — | — | Purchases: recoverable input tax posts to the rule's ledger; otherwise it is added to the line cost (R-14) |
| `is_active` | BOOLEAN | no | 1 | — | — | Rules used on any line are deactivated, never deleted |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, name)
- Index (ledger_id)
- Index (created_by)
- Index (updated_by)
- **Check** `rate >= 0 AND rate <= 100`
- **Check** `applies_to IN ('sales', 'purchases', 'both')`

**Relationships:**
- `ledger_id` → `ledgers`: one-to-many

#### `ledgers`

**Purpose:** A posting account. Customers, suppliers, banks, cash and warehouse inventory each get one.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `account_group_id` | BIGINT UNSIGNED | no | — | FK → `account_groups.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `code` | VARCHAR(20) | no | — | — | — |  |
| `name` | VARCHAR(150) | no | — | — | — |  |
| `description` | VARCHAR(255) | yes | NULL | — | — |  |
| `ledger_kind` | VARCHAR(30) | no | 'general' | — | — | enum: general \| party \| bank \| cash \| inventory \| tax \| system |
| `track_bills` | BOOLEAN | no | 0 | — | — | Bill-by-bill allocation (parties) |
| `show_in_cash_vouchers` | BOOLEAN | no | 0 | — | — |  |
| `is_system` | BOOLEAN | no | 0 | — | — | Mapped system ledger: cannot be deleted or regrouped across natures |
| `is_active` | BOOLEAN | no | 1 | — | — | Ledgers with entries are deactivated, never deleted |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, code)
- Index (company_id, ledger_kind)
- Index (company_id, name)
- Index (account_group_id)
- Index (created_by)
- Index (updated_by)
- **Check** `ledger_kind IN ('general', 'party', 'bank', 'cash', 'inventory', 'tax', 'system')`

**Relationships:**
- `account_group_id` → `account_groups`: one-to-many

#### `account_mappings`

**Purpose:** Configurable posting rules: maps a posting role (e.g. cogs, sales_returns) to a ledger or group. Replaces hard-coded account IDs.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `mapping_key` | VARCHAR(60) | no | — | — | — | See 06 section 3 for the full list |
| `ledger_id` | BIGINT UNSIGNED | yes | NULL | FK → `ledgers.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `account_group_id` | BIGINT UNSIGNED | yes | NULL | FK → `account_groups.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | For group mappings such as sundry_debtors |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, mapping_key)
- Index (ledger_id)
- Index (account_group_id)
- Index (created_by)
- Index (updated_by)
- **Check** `(ledger_id IS NULL) <> (account_group_id IS NULL)`

**Relationships:**
- `ledger_id` → `ledgers`: one-to-many (optional)
- `account_group_id` → `account_groups`: one-to-many (optional)

#### `number_sequences`

**Purpose:** Document number series per company, document type and financial year (INV-2026-0588).  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `fiscal_year_id` | BIGINT UNSIGNED | yes | NULL | FK → `fiscal_years.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | NULL for never-reset series (CUS, SUP) |
| `document_type` | VARCHAR(40) | no | — | — | — |  |
| `prefix` | VARCHAR(20) | no | — | — | — |  |
| `next_number` | INT UNSIGNED | no | 1 | — | — |  |
| `padding` | TINYINT UNSIGNED | no | 4 | — | — |  |
| `reset_policy` | VARCHAR(30) | no | 'fiscal_year' | — | — | enum: fiscal_year \| never |
| `fy_scope` | BIGINT UNSIGNED | no | — | — | — | Generated: 0 for never-reset series, so the unique key also covers them (R-15) |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, fy_scope, document_type)
- Index (fiscal_year_id)
- Index (created_by)
- Index (updated_by)
- **Check** `(reset_policy = 'never') = (fiscal_year_id IS NULL)`
- **Check** `next_number >= 1`
- **Check** `reset_policy IN ('fiscal_year', 'never')`

**Relationships:**
- `fiscal_year_id` → `fiscal_years`: one-to-many (optional)

#### `approval_requests`

**Purpose:** A document waiting for approval because it is above the role limit (L4 drawer).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `document_type` | VARCHAR(40) | no | — | — | — |  |
| `document_id` | BIGINT UNSIGNED | no | — | — | — |  |
| `amount` | DECIMAL(18,2) | no | — | — | — |  |
| `required_permission` | VARCHAR(80) | no | — | — | — |  |
| `status` | VARCHAR(30) | no | 'pending' | — | — | enum: pending \| approved \| rejected \| cancelled |
| `requested_by` | BIGINT UNSIGNED | no | — | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `requested_at` | DATETIME | no | — | — | — |  |
| `decided_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `decided_at` | DATETIME | yes | NULL | — | — |  |
| `comment` | VARCHAR(500) | yes | NULL | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id, status)
- Index (company_id, document_type, document_id)
- Index (requested_by)
- Index (decided_by)
- Index (created_by)
- Index (updated_by)
- **Check** `status IN ('pending', 'approved', 'rejected', 'cancelled')`

**Relationships:**
- `requested_by` → `users`: one-to-many
- `decided_by` → `users`: one-to-many (optional)

#### `journal_entries`

**Purpose:** Voucher header for every posting: manual vouchers (JV/PV/RV/CV), income/expense entries and system entries generated by documents.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `branch_id` | BIGINT UNSIGNED | yes | NULL | FK → `branches.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `fiscal_year_id` | BIGINT UNSIGNED | no | — | FK → `fiscal_years.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `accounting_period_id` | BIGINT UNSIGNED | no | — | FK → `accounting_periods.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `entry_type` | VARCHAR(30) | no | — | — | — | enum: journal \| payment \| receipt \| contra \| expense \| income \| sales_invoice \| sales_return \| credit_note \| purchase_bill \| purchase_return \| debit_note \| stock_adjustment \| stock_transfer \| lc_charge \| lc_payment \| landed_cost \| cash_count \| opening_balance \| year_end_close \| reversal \| cancellation |
| `voucher_number` | VARCHAR(30) | no | — | — | — |  |
| `entry_date` | DATE | no | — | — | — |  |
| `reference` | VARCHAR(60) | yes | NULL | — | — |  |
| `narration` | VARCHAR(1000) | yes | NULL | — | — |  |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| submitted \| approved \| rejected \| posted \| reversed |
| `total_debit` | DECIMAL(18,2) | no | 0 | — | — |  |
| `total_credit` | DECIMAL(18,2) | no | 0 | — | — |  |
| `source_type` | VARCHAR(40) | yes | NULL | — | — | Originating document type for system entries |
| `source_id` | BIGINT UNSIGNED | yes | NULL | — | — |  |
| `reverses_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT | Set on a reversing entry |
| `is_system_generated` | BOOLEAN | no | 0 | — | — |  |
| `template_key` | VARCHAR(40) | yes | NULL | — | — |  |
| `submitted_at` | DATETIME | yes | NULL | — | — |  |
| `submitted_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `approved_at` | DATETIME | yes | NULL | — | — |  |
| `approved_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `posted_at` | DATETIME | yes | NULL | — | — |  |
| `posted_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, voucher_number)
- **Unique** (reverses_entry_id)
- Index (company_id, status, entry_date)
- Index (company_id, entry_date)
- Index (company_id, entry_type, status)
- Index (company_id, source_type, source_id)
- Index (branch_id)
- Index (fiscal_year_id)
- Index (accounting_period_id)
- Index (submitted_by)
- Index (approved_by)
- Index (posted_by)
- Index (created_by)
- Index (updated_by)
- **Check** `status NOT IN ('posted', 'reversed') OR total_debit = total_credit`
- **Check** `total_debit >= 0 AND total_credit >= 0`
- **Check** `entry_type IN ('journal', 'payment', 'receipt', 'contra', 'expense', 'income', 'sales_invoice', 'sales_return', 'credit_note', 'purchase_bill', 'purchase_return', 'debit_note', 'stock_adjustment', 'stock_transfer', 'lc_charge', 'lc_payment', 'landed_cost', 'cash_count', 'opening_balance', 'year_end_close', 'reversal', 'cancellation')`
- **Check** `status IN ('draft', 'submitted', 'approved', 'rejected', 'posted', 'reversed')`

**Relationships:**
- `branch_id` → `branches`: one-to-many (optional)
- `fiscal_year_id` → `fiscal_years`: one-to-many
- `accounting_period_id` → `accounting_periods`: one-to-many
- `reverses_entry_id` → `journal_entries`: one-to-one (optional)
- `submitted_by` → `users`: one-to-many (optional)
- `approved_by` → `users`: one-to-many (optional)
- `posted_by` → `users`: one-to-many (optional)

#### `journal_lines`

**Purpose:** Debit or credit line of a journal entry. Posted lines are immutable.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `journal_entry_id` | BIGINT UNSIGNED | no | — | FK → `journal_entries.id` | ON DELETE CASCADE / ON UPDATE RESTRICT | CASCADE only matters for drafts; posted entries are never deleted |
| `line_no` | SMALLINT UNSIGNED | no | — | — | — |  |
| `ledger_id` | BIGINT UNSIGNED | no | — | FK → `ledgers.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `debit` | DECIMAL(18,2) | no | 0 | — | — |  |
| `credit` | DECIMAL(18,2) | no | 0 | — | — |  |
| `line_narration` | VARCHAR(500) | yes | NULL | — | — |  |
| `against_reference` | VARCHAR(60) | yes | NULL | — | — |  |
| `tax_rule_id` | BIGINT UNSIGNED | yes | NULL | FK → `tax_rules.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | RESTRICT: posted lines are immutable |
| `foreign_currency_code` | CHAR(3) | yes | NULL | FK → `currencies.code` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `foreign_amount` | DECIMAL(18,2) | yes | NULL | — | — |  |
| `exchange_rate` | DECIMAL(18,6) | yes | NULL | — | — |  |
| `warehouse_id` | BIGINT UNSIGNED | yes | NULL | FK → `warehouses.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `letter_of_credit_id` | BIGINT UNSIGNED | yes | NULL | FK → `letters_of_credit.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tags LC clearing balances |
| `entry_date` | DATE | no | — | — | — | Copy of header date for ledger reports |
| `is_posted` | BOOLEAN | no | 0 | — | — | Copy of header status = posted/reversed |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (journal_entry_id, line_no)
- Index (company_id, ledger_id, is_posted, entry_date, debit, credit)
- Index (letter_of_credit_id)
- Index (ledger_id)
- Index (tax_rule_id)
- Index (foreign_currency_code)
- Index (warehouse_id)
- **Check** `debit >= 0 AND credit >= 0`
- **Check** `(debit = 0) <> (credit = 0)`

**Relationships:**
- `journal_entry_id` → `journal_entries`: one-to-many
- `ledger_id` → `ledgers`: one-to-many
- `tax_rule_id` → `tax_rules`: one-to-many (optional)
- `foreign_currency_code` → `currencies`: one-to-many (optional)
- `warehouse_id` → `warehouses`: one-to-many (optional)
- `letter_of_credit_id` → `letters_of_credit`: one-to-many (optional)

#### `bill_allocations`

**Purpose:** Applies a settlement line (receipt, payment, credit/debit note, advance) to an invoice or bill.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `journal_line_id` | BIGINT UNSIGNED | no | — | FK → `journal_lines.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | The party-ledger line that settles |
| `sales_invoice_id` | BIGINT UNSIGNED | yes | NULL | FK → `sales_invoices.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `purchase_bill_id` | BIGINT UNSIGNED | yes | NULL | FK → `purchase_bills.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `amount` | DECIMAL(18,2) | no | — | — | — |  |
| `allocated_on` | DATE | no | — | — | — |  |
| `foreign_amount` | DECIMAL(18,2) | yes | NULL | — | — | Foreign currency settled (LC payment against an import bill, BR-043) |
| `fx_amount` | DECIMAL(18,2) | no | 0 | — | — | Taka taken from the settling line beyond `amount` (+ loss, - gain); posted to fx_gain_loss (06 §12.5) |
| `reversed_at` | DATETIME | yes | NULL | — | — | Set when the settling entry is reversed or the document cancelled |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id)
- Index (sales_invoice_id)
- Index (purchase_bill_id)
- Index (journal_line_id)
- Index (created_by)
- Index (updated_by)
- **Check** `amount > 0`
- **Check** `(sales_invoice_id IS NULL) <> (purchase_bill_id IS NULL)`

**Relationships:**
- `journal_line_id` → `journal_lines`: one-to-many
- `sales_invoice_id` → `sales_invoices`: one-to-many (optional)
- `purchase_bill_id` → `purchase_bills`: one-to-many (optional)

### 6.4 Parties


#### `party_groups`

**Purpose:** Customer or supplier group used for filtering and reports (Wholesale, Edible oils, ...).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `party_type` | VARCHAR(30) | no | — | — | — | enum: customer \| supplier |
| `name` | VARCHAR(80) | no | — | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, party_type, name)
- Index (created_by)
- Index (updated_by)
- **Check** `party_type IN ('customer', 'supplier')`

#### `parties`

**Purpose:** Customer, prospect or supplier (local or international). Each has its own control-group ledger.  
**Flags:** tenant-scoped, optimistic lock, soft delete  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `party_type` | VARCHAR(30) | no | — | — | — | enum: customer \| supplier |
| `code` | VARCHAR(20) | no | — | — | — | CUS-0012 / SUP-0004, generated |
| `name` | VARCHAR(190) | no | — | — | — |  |
| `category` | VARCHAR(30) | yes | NULL | — | — | enum: business \| individual \| walk_in \| manufacturer \| distributor \| service_provider |
| `party_group_id` | BIGINT UNSIGNED | yes | NULL | FK → `party_groups.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `contact_person` | VARCHAR(120) | yes | NULL | — | — |  |
| `mobile` | VARCHAR(20) | yes | NULL | — | — | Required for local parties: 01XXXXXXXXX |
| `email` | VARCHAR(190) | yes | NULL | — | — |  |
| `alt_phone` | VARCHAR(20) | yes | NULL | — | — |  |
| `address` | VARCHAR(255) | yes | NULL | — | — |  |
| `district` | VARCHAR(60) | yes | NULL | — | — |  |
| `area` | VARCHAR(80) | yes | NULL | — | — |  |
| `country_code` | CHAR(2) | no | 'BD' | — | — |  |
| `default_currency_code` | CHAR(3) | no | — | FK → `currencies.code` | ON DELETE RESTRICT / ON UPDATE RESTRICT | BDT for local parties |
| `payment_term_id` | BIGINT UNSIGNED | yes | NULL | FK → `payment_terms.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `credit_limit` | DECIMAL(18,2) | yes | NULL | — | — | Customers only; warn before exceeding |
| `price_tier` | VARCHAR(30) | no | 'standard' | — | — | enum: standard \| wholesale |
| `default_purchase_ledger_id` | BIGINT UNSIGNED | yes | NULL | FK → `ledgers.id` | ON DELETE SET NULL / ON UPDATE RESTRICT | Suppliers: ledger for non-stock lines |
| `ledger_id` | BIGINT UNSIGNED | no | — | FK → `ledgers.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT | The party's own ledger (1:1) |
| `tax_registration_no` | VARCHAR(40) | yes | NULL | — | — |  |
| `port_of_loading` | VARCHAR(120) | yes | NULL | — | — | International suppliers |
| `notes` | TEXT | yes | NULL | — | — |  |
| `status` | VARCHAR(30) | no | 'active' | — | — | enum: active \| inactive \| prospect |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `deleted_at` | DATETIME | yes | NULL | — | — | Soft delete (master data only, never financial rows) |

- **Unique** (company_id, code)
- **Unique** (ledger_id)
- Index (company_id, party_type, status)
- Index (company_id, name)
- Index (company_id, mobile)
- Index (party_group_id)
- Index (default_currency_code)
- Index (payment_term_id)
- Index (default_purchase_ledger_id)
- Index (created_by)
- Index (updated_by)
- **Check** `credit_limit IS NULL OR credit_limit >= 0`
- **Check** `party_type IN ('customer', 'supplier')`
- **Check** `category IN ('business', 'individual', 'walk_in', 'manufacturer', 'distributor', 'service_provider')`
- **Check** `price_tier IN ('standard', 'wholesale')`
- **Check** `status IN ('active', 'inactive', 'prospect')`

**Relationships:**
- `party_group_id` → `party_groups`: one-to-many (optional)
- `default_currency_code` → `currencies`: one-to-many
- `payment_term_id` → `payment_terms`: one-to-many (optional)
- `default_purchase_ledger_id` → `ledgers`: one-to-many (optional)
- `ledger_id` → `ledgers`: one-to-one

#### `payment_reminders`

**Purpose:** Payment reminders e-mailed to a customer about overdue invoices (PEP-516): by hand or by the daily job; at most one a week per customer.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `party_id` | BIGINT UNSIGNED | no | — | FK → `parties.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `sent_at` | DATETIME | no | — | — | — |  |
| `trigger` | VARCHAR(30) | no | — | — | — | enum: manual \| auto |
| `email` | VARCHAR(190) | no | — | — | — |  |
| `invoices_count` | SMALLINT UNSIGNED | no | — | — | — |  |
| `overdue_amount` | DECIMAL(18,2) | no | — | — | — |  |
| `sent_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE SET NULL / ON UPDATE RESTRICT | NULL = the daily job |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id)
- Index (party_id)
- Index (sent_by)
- **Check** `trigger IN ('manual', 'auto')`

**Relationships:**
- `party_id` → `parties`: one-to-many
- `sent_by` → `users`: one-to-many (optional)

#### `party_bank_accounts`

**Purpose:** Bank details of a supplier (pay-to) or advising bank of an international supplier.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `party_id` | BIGINT UNSIGNED | no | — | FK → `parties.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `bank_name` | VARCHAR(120) | no | — | — | — |  |
| `branch` | VARCHAR(120) | yes | NULL | — | — |  |
| `account_name` | VARCHAR(150) | yes | NULL | — | — |  |
| `account_number` | VARCHAR(40) | no | — | — | — |  |
| `routing_number` | VARCHAR(20) | yes | NULL | — | — |  |
| `swift_code` | VARCHAR(11) | yes | NULL | — | — |  |
| `is_default` | BOOLEAN | no | 0 | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id)
- Index (party_id)
- Index (created_by)
- Index (updated_by)

**Relationships:**
- `party_id` → `parties`: one-to-many

### 6.5 Inventory


#### `units`

**Purpose:** Unit of measure (piece, pack, kg, bag, jar, bottle, case, trip).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `name` | VARCHAR(30) | no | — | — | — |  |
| `decimals` | TINYINT UNSIGNED | no | 0 | — | — | Quantity precision allowed |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, name)
- Index (created_by)
- Index (updated_by)

#### `stock_groups`

**Purpose:** Reporting hierarchy for stock valuation (D6). Does not choose the ledger (see GAP-20).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `parent_id` | BIGINT UNSIGNED | yes | NULL | FK → `stock_groups.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `name` | VARCHAR(80) | no | — | — | — |  |
| `sort_order` | INT | no | 0 | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, name)
- Index (parent_id)
- Index (created_by)
- Index (updated_by)

**Relationships:**
- `parent_id` → `stock_groups`: one-to-many (optional)

#### `product_categories`

**Purpose:** Browsing and pricing categories, two levels (D5).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `parent_id` | BIGINT UNSIGNED | yes | NULL | FK → `product_categories.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `name` | VARCHAR(80) | no | — | — | — |  |
| `code_prefix` | VARCHAR(10) | yes | NULL | — | — |  |
| `default_unit_id` | BIGINT UNSIGNED | yes | NULL | FK → `units.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `default_stock_group_id` | BIGINT UNSIGNED | yes | NULL | FK → `stock_groups.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `sort_order` | INT | no | 0 | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, name)
- Index (parent_id)
- Index (default_unit_id)
- Index (default_stock_group_id)
- Index (created_by)
- Index (updated_by)

**Relationships:**
- `parent_id` → `product_categories`: one-to-many (optional)
- `default_unit_id` → `units`: one-to-many (optional)
- `default_stock_group_id` → `stock_groups`: one-to-many (optional)

#### `warehouses`

**Purpose:** A place that holds stock (godown, depot, outlet, van). Owns its inventory ledger.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `branch_id` | BIGINT UNSIGNED | no | — | FK → `branches.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `code` | VARCHAR(20) | no | — | — | — |  |
| `name` | VARCHAR(120) | no | — | — | — |  |
| `address` | VARCHAR(255) | yes | NULL | — | — |  |
| `manager_user_id` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `phone` | VARCHAR(30) | yes | NULL | — | — |  |
| `inventory_ledger_id` | BIGINT UNSIGNED | no | — | FK → `ledgers.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Inventory ledger, e.g. 1301-01 Inventory, Tejgaon warehouse |
| `is_default_for_sales` | BOOLEAN | no | 0 | — | — |  |
| `status` | VARCHAR(30) | no | 'active' | — | — | enum: active \| planned \| inactive |
| `opens_on` | DATE | yes | NULL | — | — |  |
| `capacity_used_pct` | DECIMAL(7,4) | yes | NULL | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, code)
- Index (branch_id)
- Index (manager_user_id)
- Index (inventory_ledger_id)
- Index (created_by)
- Index (updated_by)
- **Check** `status IN ('active', 'planned', 'inactive')`

**Relationships:**
- `branch_id` → `branches`: one-to-many
- `manager_user_id` → `users`: one-to-many (optional)
- `inventory_ledger_id` → `ledgers`: one-to-many

#### `products`

**Purpose:** A physical product (stock-tracked) or a service (never stocked).  
**Flags:** tenant-scoped, optimistic lock, soft delete  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `item_type` | VARCHAR(30) | no | — | — | — | enum: product \| service |
| `code` | VARCHAR(30) | no | — | — | — |  |
| `name` | VARCHAR(190) | no | — | — | — |  |
| `category_id` | BIGINT UNSIGNED | yes | NULL | FK → `product_categories.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `stock_group_id` | BIGINT UNSIGNED | yes | NULL | FK → `stock_groups.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `unit_id` | BIGINT UNSIGNED | no | — | FK → `units.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `barcode` | VARCHAR(40) | yes | NULL | — | — |  |
| `last_purchase_cost` | DECIMAL(18,4) | yes | NULL | — | — | Informational; valuation uses stock_balances |
| `selling_price` | DECIMAL(18,2) | no | 0.00 | — | — | 0.00 = not priced yet (set later) |
| `wholesale_price` | DECIMAL(18,2) | yes | NULL | — | — |  |
| `tax_rule_id` | BIGINT UNSIGNED | yes | NULL | FK → `tax_rules.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `income_ledger_id` | BIGINT UNSIGNED | no | — | FK → `ledgers.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Sales income ledger for this item |
| `expense_ledger_id` | BIGINT UNSIGNED | yes | NULL | FK → `ledgers.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Services/non-stock purchases |
| `track_stock` | BOOLEAN | no | 1 | — | — | Always 0 for services |
| `preferred_supplier_id` | BIGINT UNSIGNED | yes | NULL | FK → `parties.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `is_active` | BOOLEAN | no | 1 | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `deleted_at` | DATETIME | yes | NULL | — | — | Soft delete (master data only, never financial rows) |

- **Unique** (company_id, code)
- **Unique** (company_id, barcode)
- Index (company_id, item_type, is_active)
- Index (company_id, name)
- Index (category_id)
- Index (stock_group_id)
- Index (unit_id)
- Index (tax_rule_id)
- Index (income_ledger_id)
- Index (expense_ledger_id)
- Index (preferred_supplier_id)
- Index (created_by)
- Index (updated_by)
- **Check** `selling_price >= 0`
- **Check** `item_type = 'product' OR track_stock = 0`
- **Check** `item_type IN ('product', 'service')`

**Relationships:**
- `category_id` → `product_categories`: one-to-many (optional)
- `stock_group_id` → `stock_groups`: one-to-many (optional)
- `unit_id` → `units`: one-to-many
- `tax_rule_id` → `tax_rules`: one-to-many (optional)
- `income_ledger_id` → `ledgers`: one-to-many
- `expense_ledger_id` → `ledgers`: one-to-many (optional)
- `preferred_supplier_id` → `parties`: one-to-many (optional)

#### `product_units`

**Purpose:** Extra units an item is bought or sold in, each worth `factor` of its base unit (products.unit_id), e.g. 1 box = 12 pcs (BR-069). Stock is always kept in the base unit.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `unit_id` | BIGINT UNSIGNED | no | — | FK → `units.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `factor` | DECIMAL(18,6) | no | — | — | — | Base units in one of this unit |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (product_id, unit_id)
- Index (company_id)
- Index (unit_id)
- Index (created_by)
- Index (updated_by)
- **Check** `factor > 0`

**Relationships:**
- `product_id` → `products`: one-to-many
- `unit_id` → `units`: one-to-many

#### `product_warehouse_settings`

**Purpose:** Per-warehouse reorder level and reorder quantity.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `warehouse_id` | BIGINT UNSIGNED | no | — | FK → `warehouses.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `reorder_level` | DECIMAL(18,3) | no | 0 | — | — |  |
| `reorder_qty` | DECIMAL(18,3) | no | 0 | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (product_id, warehouse_id)
- Index (company_id)
- Index (warehouse_id)
- Index (created_by)
- Index (updated_by)
- **Check** `reorder_level >= 0 AND reorder_qty >= 0`

**Relationships:**
- `product_id` → `products`: one-to-many
- `warehouse_id` → `warehouses`: one-to-many

#### `stock_balances`

**Purpose:** Quantity, value and moving weighted average cost per product and warehouse (R-02). Maintained only by stock posting, locked FOR UPDATE. Company valuation = SUM over warehouses.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `warehouse_id` | BIGINT UNSIGNED | no | — | FK → `warehouses.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `qty_on_hand` | DECIMAL(18,3) | no | 0 | — | — |  |
| `qty_in_transit_out` | DECIMAL(18,3) | no | 0 | — | — |  |
| `total_value` | DECIMAL(18,2) | no | 0 | — | — | Inventory value of qty_on_hand; equals the warehouse ledger's share |
| `avg_unit_cost` | DECIMAL(18,4) | no | 0 | — | — | total_value / qty_on_hand, recomputed on every stock-in (BR-017) |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (product_id, warehouse_id)
- Index (company_id, warehouse_id)
- Index (warehouse_id)
- **Check** `qty_in_transit_out >= 0`
- **Check** `avg_unit_cost >= 0`

**Relationships:**
- `product_id` → `products`: one-to-many
- `warehouse_id` → `warehouses`: one-to-many

#### `stock_movements`

**Purpose:** Immutable stock ledger: one row per quantity or value change, linked to its source document and journal.  
**Flags:** tenant-scoped, append-only  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `warehouse_id` | BIGINT UNSIGNED | no | — | FK → `warehouses.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `movement_type` | VARCHAR(30) | no | — | — | — | enum: opening \| purchase_in \| sale_out \| sales_return_in \| purchase_return_out \| adjustment_in \| adjustment_out \| transfer_out \| transfer_in \| landed_cost \| reversal |
| `moved_on` | DATE | no | — | — | — |  |
| `quantity_in` | DECIMAL(18,3) | no | 0 | — | — |  |
| `quantity_out` | DECIMAL(18,3) | no | 0 | — | — |  |
| `unit_cost` | DECIMAL(18,4) | no | — | — | — |  |
| `value_in` | DECIMAL(18,2) | no | 0 | — | — |  |
| `value_out` | DECIMAL(18,2) | no | 0 | — | — |  |
| `qty_balance_after` | DECIMAL(18,3) | no | — | — | — | Warehouse quantity after this movement |
| `avg_cost_after` | DECIMAL(18,4) | no | — | — | — | Warehouse average cost after this movement |
| `source_type` | VARCHAR(40) | no | — | — | — |  |
| `source_id` | BIGINT UNSIGNED | no | — | — | — |  |
| `source_line_id` | BIGINT UNSIGNED | yes | NULL | — | — |  |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `reverses_movement_id` | BIGINT UNSIGNED | yes | NULL | FK → `stock_movements.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id, product_id, warehouse_id, moved_on)
- Index (company_id, source_type, source_id)
- Index (product_id)
- Index (warehouse_id)
- Index (journal_entry_id)
- Index (reverses_movement_id)
- Index (created_by)
- Index (updated_by)
- **Check** `quantity_in >= 0 AND quantity_out >= 0`
- **Check** `NOT (quantity_in > 0 AND quantity_out > 0)`
- **Check** `movement_type IN ('opening', 'purchase_in', 'sale_out', 'sales_return_in', 'purchase_return_out', 'adjustment_in', 'adjustment_out', 'transfer_out', 'transfer_in', 'landed_cost', 'reversal')`

**Relationships:**
- `product_id` → `products`: one-to-many
- `warehouse_id` → `warehouses`: one-to-many
- `journal_entry_id` → `journal_entries`: one-to-many (optional)
- `reverses_movement_id` → `stock_movements`: one-to-many (optional)

#### `stock_adjustments`

**Purpose:** Count correction, damage, expiry, theft or samples (D10). Posts value difference.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `number` | VARCHAR(30) | no | — | — | — |  |
| `adjustment_date` | DATE | no | — | — | — |  |
| `warehouse_id` | BIGINT UNSIGNED | no | — | FK → `warehouses.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `reason` | VARCHAR(30) | no | — | — | — | enum: count_difference \| damaged \| expired \| theft_or_loss \| free_samples |
| `notes` | TEXT | yes | NULL | — | — |  |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| posted \| reversed |
| `net_value` | DECIMAL(18,2) | no | 0 | — | — |  |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `posted_at` | DATETIME | yes | NULL | — | — |  |
| `posted_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, number)
- **Unique** (journal_entry_id)
- Index (warehouse_id)
- Index (posted_by)
- Index (created_by)
- Index (updated_by)
- **Check** `reason IN ('count_difference', 'damaged', 'expired', 'theft_or_loss', 'free_samples')`
- **Check** `status IN ('draft', 'posted', 'reversed')`

**Relationships:**
- `warehouse_id` → `warehouses`: one-to-many
- `journal_entry_id` → `journal_entries`: one-to-one (optional)
- `posted_by` → `users`: one-to-many (optional)

#### `stock_adjustment_lines`

**Purpose:** Counted vs system quantity per product.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `stock_adjustment_id` | BIGINT UNSIGNED | no | — | FK → `stock_adjustments.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `line_no` | SMALLINT UNSIGNED | no | — | — | — |  |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `system_qty` | DECIMAL(18,3) | no | — | — | — |  |
| `counted_qty` | DECIMAL(18,3) | no | — | — | — |  |
| `difference_qty` | DECIMAL(18,3) | no | — | — | — | counted - system (signed) |
| `unit_cost` | DECIMAL(18,4) | no | — | — | — |  |
| `value` | DECIMAL(18,2) | no | — | — | — | Signed |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (stock_adjustment_id, line_no)
- Index (product_id)

**Relationships:**
- `stock_adjustment_id` → `stock_adjustments`: one-to-many
- `product_id` → `products`: one-to-many

#### `stock_transfers`

**Purpose:** Move quantity between warehouses: Draft > Dispatched > Received (D11).  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `number` | VARCHAR(30) | no | — | — | — |  |
| `from_warehouse_id` | BIGINT UNSIGNED | no | — | FK → `warehouses.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `to_warehouse_id` | BIGINT UNSIGNED | no | — | FK → `warehouses.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `dispatch_date` | DATE | yes | NULL | — | — |  |
| `received_date` | DATE | yes | NULL | — | — |  |
| `vehicle` | VARCHAR(60) | yes | NULL | — | — |  |
| `driver` | VARCHAR(120) | yes | NULL | — | — |  |
| `notes` | TEXT | yes | NULL | — | — |  |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| dispatched \| received \| cancelled |
| `dispatch_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT | Only when warehouses use different inventory ledgers |
| `receive_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, number)
- **Unique** (dispatch_entry_id)
- **Unique** (receive_entry_id)
- Index (from_warehouse_id)
- Index (to_warehouse_id)
- Index (created_by)
- Index (updated_by)
- **Check** `from_warehouse_id <> to_warehouse_id`
- **Check** `status IN ('draft', 'dispatched', 'received', 'cancelled')`

**Relationships:**
- `from_warehouse_id` → `warehouses`: one-to-many
- `to_warehouse_id` → `warehouses`: one-to-many
- `dispatch_entry_id` → `journal_entries`: one-to-one (optional)
- `receive_entry_id` → `journal_entries`: one-to-one (optional)

#### `stock_transfer_lines`

**Purpose:** Products and quantities in a transfer.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `stock_transfer_id` | BIGINT UNSIGNED | no | — | FK → `stock_transfers.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `line_no` | SMALLINT UNSIGNED | no | — | — | — |  |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `quantity` | DECIMAL(18,3) | no | — | — | — |  |
| `unit_cost` | DECIMAL(18,4) | yes | NULL | — | — | Average cost frozen at dispatch |
| `received_quantity` | DECIMAL(18,3) | yes | NULL | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (stock_transfer_id, line_no)
- Index (product_id)
- **Check** `quantity > 0`

**Relationships:**
- `stock_transfer_id` → `stock_transfers`: one-to-many
- `product_id` → `products`: one-to-many

### 6.6 Money


#### `money_accounts`

**Purpose:** Cash, bank, mobile-wallet or card account; 1:1 with its ledger.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `ledger_id` | BIGINT UNSIGNED | no | — | FK → `ledgers.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `account_type` | VARCHAR(30) | no | — | — | — | enum: cash \| bank \| wallet \| card \| cash_credit. cash_credit = bank CC/overdraft; its ledger sits under current liabilities (R-13) |
| `name` | VARCHAR(120) | no | — | — | — |  |
| `overdraft_limit` | DECIMAL(18,2) | yes | NULL | — | — | Bank or cash-credit limit; payments may take the balance down to minus this (BR-031) |
| `bank_name` | VARCHAR(120) | yes | NULL | — | — |  |
| `branch_name` | VARCHAR(120) | yes | NULL | — | — |  |
| `account_name` | VARCHAR(150) | yes | NULL | — | — |  |
| `account_number` | VARCHAR(40) | yes | NULL | — | — |  |
| `routing_number` | CHAR(9) | yes | NULL | — | — |  |
| `currency_code` | CHAR(3) | no | — | FK → `currencies.code` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `custodian_user_id` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `use_for_receipts` | BOOLEAN | no | 1 | — | — |  |
| `use_for_payments` | BOOLEAN | no | 1 | — | — |  |
| `show_on_invoices` | BOOLEAN | no | 0 | — | — |  |
| `last_reconciled_on` | DATE | yes | NULL | — | — |  |
| `is_active` | BOOLEAN | no | 1 | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (ledger_id)
- Index (company_id, account_type)
- Index (currency_code)
- Index (custodian_user_id)
- Index (created_by)
- Index (updated_by)
- **Check** `overdraft_limit IS NULL OR overdraft_limit >= 0`
- **Check** `account_type IN ('cash', 'bank', 'wallet', 'card', 'cash_credit')`

**Relationships:**
- `ledger_id` → `ledgers`: one-to-one
- `currency_code` → `currencies`: one-to-many
- `custodian_user_id` → `users`: one-to-many (optional)

#### `payment_details`

**Purpose:** Cash/bank detail of a receipt, payment, contra, income or expense entry (1:1 with journal_entries).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `journal_entry_id` | BIGINT UNSIGNED | no | — | FK → `journal_entries.id` · UQ | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `direction` | VARCHAR(30) | no | — | — | — | enum: in \| out \| transfer |
| `party_id` | BIGINT UNSIGNED | yes | NULL | FK → `parties.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `payee_text` | VARCHAR(150) | yes | NULL | — | — | Payer/payee when not a party |
| `money_account_id` | BIGINT UNSIGNED | no | — | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `counter_money_account_id` | BIGINT UNSIGNED | yes | NULL | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Transfers |
| `method` | VARCHAR(30) | no | — | — | — | enum: cash \| cheque \| bank_transfer \| beftn \| rtgs \| npsb \| bkash \| nagad \| card |
| `cheque_number` | VARCHAR(20) | yes | NULL | — | — |  |
| `cheque_date` | DATE | yes | NULL | — | — |  |
| `drawn_on` | VARCHAR(120) | yes | NULL | — | — |  |
| `transaction_reference` | VARCHAR(60) | yes | NULL | — | — |  |
| `amount` | DECIMAL(18,2) | no | — | — | — |  |
| `bank_charge` | DECIMAL(18,2) | no | 0 | — | — |  |
| `handed_to` | VARCHAR(120) | yes | NULL | — | — |  |
| `unapplied_amount` | DECIMAL(18,2) | no | 0 | — | — | Advance left on the party ledger |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (journal_entry_id)
- Index (company_id, money_account_id)
- Index (party_id)
- Index (money_account_id)
- Index (counter_money_account_id)
- Index (created_by)
- Index (updated_by)
- **Check** `amount > 0`
- **Check** `bank_charge >= 0`
- **Check** `direction IN ('in', 'out', 'transfer')`
- **Check** `method IN ('cash', 'cheque', 'bank_transfer', 'beftn', 'rtgs', 'npsb', 'bkash', 'nagad', 'card')`

**Relationships:**
- `journal_entry_id` → `journal_entries`: one-to-one
- `party_id` → `parties`: one-to-many (optional)
- `money_account_id` → `money_accounts`: one-to-many
- `counter_money_account_id` → `money_accounts`: one-to-many (optional)

#### `ie_categories`

**Purpose:** Income or expense category with its own ledger and optional monthly budget (I7).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `kind` | VARCHAR(30) | no | — | — | — | enum: income \| expense |
| `name` | VARCHAR(80) | no | — | — | — |  |
| `description` | VARCHAR(255) | yes | NULL | — | — |  |
| `ledger_id` | BIGINT UNSIGNED | no | — | FK → `ledgers.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `monthly_budget` | DECIMAL(18,2) | yes | NULL | — | — |  |
| `warn_at_percent` | DECIMAL(7,4) | no | 90 | — | — |  |
| `is_active` | BOOLEAN | no | 1 | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, kind, name)
- **Unique** (ledger_id)
- Index (created_by)
- Index (updated_by)
- **Check** `kind IN ('income', 'expense')`

**Relationships:**
- `ledger_id` → `ledgers`: one-to-one

#### `recurring_templates`

**Purpose:** Repeating expense/income/journal; each run creates a draft for confirmation (never auto-posts).  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `kind` | VARCHAR(30) | no | — | — | — | enum: expense \| income \| journal |
| `frequency` | VARCHAR(30) | no | — | — | — | enum: weekly \| monthly \| quarterly \| yearly |
| `next_run_on` | DATE | no | — | — | — |  |
| `ends_type` | VARCHAR(30) | no | — | — | — | enum: never \| after_count \| on_date |
| `ends_after_count` | SMALLINT UNSIGNED | yes | NULL | — | — |  |
| `ends_on` | DATE | yes | NULL | — | — |  |
| `occurrences_done` | SMALLINT UNSIGNED | no | 0 | — | — |  |
| `payload` | JSON | no | — | — | — | Validated draft body |
| `last_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `is_active` | BOOLEAN | no | 1 | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id, is_active, next_run_on)
- Index (last_entry_id)
- Index (created_by)
- Index (updated_by)
- **Check** `kind IN ('expense', 'income', 'journal')`
- **Check** `frequency IN ('weekly', 'monthly', 'quarterly', 'yearly')`
- **Check** `ends_type IN ('never', 'after_count', 'on_date')`

**Relationships:**
- `last_entry_id` → `journal_entries`: one-to-many (optional)

#### `cash_counts`

**Purpose:** Physical cash count by denomination (G2); a difference posts to Cash short/over.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `money_account_id` | BIGINT UNSIGNED | no | — | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `counted_at` | DATETIME | no | — | — | — |  |
| `counted_by` | BIGINT UNSIGNED | no | — | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `book_balance` | DECIMAL(18,2) | no | — | — | — |  |
| `counted_total` | DECIMAL(18,2) | no | — | — | — |  |
| `difference` | DECIMAL(18,2) | no | — | — | — | counted - book |
| `note` | VARCHAR(255) | yes | NULL | — | — |  |
| `status` | VARCHAR(30) | no | 'recorded' | — | — | enum: recorded \| adjusted \| reversed |
| `adjustment_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (adjustment_entry_id)
- Index (company_id)
- Index (money_account_id)
- Index (counted_by)
- Index (created_by)
- Index (updated_by)
- **Check** `status IN ('recorded', 'adjusted', 'reversed')`

**Relationships:**
- `money_account_id` → `money_accounts`: one-to-many
- `counted_by` → `users`: one-to-many
- `adjustment_entry_id` → `journal_entries`: one-to-one (optional)

#### `cash_count_denominations`

**Purpose:** Note/coin lines of a cash count.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `cash_count_id` | BIGINT UNSIGNED | no | — | FK → `cash_counts.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `denomination` | DECIMAL(18,2) | no | — | — | — |  |
| `count` | INT UNSIGNED | no | — | — | — |  |
| `value` | DECIMAL(18,2) | no | — | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (cash_count_id, denomination)

**Relationships:**
- `cash_count_id` → `cash_counts`: one-to-many

#### `bank_reconciliations`

**Purpose:** One reconciliation session per bank account and statement date.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `money_account_id` | BIGINT UNSIGNED | no | — | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `statement_date` | DATE | no | — | — | — |  |
| `statement_balance` | DECIMAL(18,2) | no | — | — | — |  |
| `book_balance` | DECIMAL(18,2) | no | — | — | — |  |
| `difference` | DECIMAL(18,2) | no | — | — | — |  |
| `status` | VARCHAR(30) | no | 'in_progress' | — | — | enum: in_progress \| finished |
| `finished_at` | DATETIME | yes | NULL | — | — |  |
| `finished_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (money_account_id, statement_date)
- Index (company_id)
- Index (finished_by)
- Index (created_by)
- Index (updated_by)
- **Check** `status <> 'finished' OR difference = 0`
- **Check** `status IN ('in_progress', 'finished')`

**Relationships:**
- `money_account_id` → `money_accounts`: one-to-many
- `finished_by` → `users`: one-to-many (optional)

#### `bank_statement_imports`

**Purpose:** An imported CSV/Excel statement file.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `money_account_id` | BIGINT UNSIGNED | no | — | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `original_name` | VARCHAR(255) | no | — | — | — |  |
| `file_path` | VARCHAR(255) | no | — | — | — |  |
| `period_from` | DATE | no | — | — | — |  |
| `period_to` | DATE | no | — | — | — |  |
| `line_count` | INT UNSIGNED | no | — | — | — |  |
| `file_sha256` | CHAR(64) | no | — | — | — | Rejects re-import of the same file |
| `status` | VARCHAR(30) | no | 'to_match' | — | — | enum: to_match \| reconciled |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (money_account_id, file_sha256)
- Index (company_id)
- Index (created_by)
- Index (updated_by)
- **Check** `status IN ('to_match', 'reconciled')`

**Relationships:**
- `money_account_id` → `money_accounts`: one-to-many

#### `bank_statement_lines`

**Purpose:** A statement line and how it was matched to the books.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `bank_statement_import_id` | BIGINT UNSIGNED | no | — | FK → `bank_statement_imports.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `money_account_id` | BIGINT UNSIGNED | no | — | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `line_no` | INT UNSIGNED | no | — | — | — |  |
| `txn_date` | DATE | no | — | — | — |  |
| `description` | VARCHAR(255) | no | — | — | — |  |
| `bank_reference` | VARCHAR(80) | yes | NULL | — | — |  |
| `amount` | DECIMAL(18,2) | no | — | — | — | Signed: + money in, - money out |
| `status` | VARCHAR(30) | no | 'unmatched' | — | — | enum: unmatched \| matched \| created \| paired \| ignored |
| `matched_journal_line_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_lines.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `paired_line_id` | BIGINT UNSIGNED | yes | NULL | FK → `bank_statement_lines.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `bank_reconciliation_id` | BIGINT UNSIGNED | yes | NULL | FK → `bank_reconciliations.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `matched_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `matched_at` | DATETIME | yes | NULL | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (bank_statement_import_id, line_no)
- **Unique** (matched_journal_line_id)
- Index (company_id, money_account_id, status)
- Index (money_account_id)
- Index (paired_line_id)
- Index (bank_reconciliation_id)
- Index (matched_by)
- **Check** `status IN ('unmatched', 'matched', 'created', 'paired', 'ignored')`

**Relationships:**
- `bank_statement_import_id` → `bank_statement_imports`: one-to-many
- `money_account_id` → `money_accounts`: one-to-many
- `matched_journal_line_id` → `journal_lines`: one-to-one (optional)
- `paired_line_id` → `bank_statement_lines`: one-to-many (optional)
- `bank_reconciliation_id` → `bank_reconciliations`: one-to-many (optional)
- `matched_by` → `users`: one-to-many (optional)

### 6.7 Sales


#### `quotations`

**Purpose:** Offer to a customer or prospect (E10). Never posts.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `branch_id` | BIGINT UNSIGNED | no | — | FK → `branches.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `number` | VARCHAR(30) | no | — | — | — | QT number, reserved at first save, never reused |
| `party_id` | BIGINT UNSIGNED | no | — | FK → `parties.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Customer or prospect |
| `party_snapshot` | JSON | yes | NULL | — | — | Name, address, phone, tax no. frozen at posting/sending for reprints (R-30) |
| `quotation_date` | DATE | no | — | — | — |  |
| `valid_until` | DATE | no | — | — | — |  |
| `warehouse_id` | BIGINT UNSIGNED | yes | NULL | FK → `warehouses.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `payment_term_id` | BIGINT UNSIGNED | yes | NULL | FK → `payment_terms.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `notes` | TEXT | yes | NULL | — | — |  |
| `internal_note` | TEXT | yes | NULL | — | — |  |
| `subtotal` | DECIMAL(18,2) | no | 0 | — | — | Sum of quantity x price before discount |
| `discount_total` | DECIMAL(18,2) | no | 0 | — | — |  |
| `tax_total` | DECIMAL(18,2) | no | 0 | — | — |  |
| `rounding_adjustment` | DECIMAL(18,2) | no | 0 | — | — |  |
| `total` | DECIMAL(18,2) | no | 0 | — | — | Base currency (BDT) |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| sent \| accepted \| declined \| expired \| converted |
| `sent_at` | DATETIME | yes | NULL | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, number)
- Index (company_id, status, valid_until)
- Index (branch_id)
- Index (party_id)
- Index (warehouse_id)
- Index (payment_term_id)
- Index (created_by)
- Index (updated_by)
- **Check** `status IN ('draft', 'sent', 'accepted', 'declined', 'expired', 'converted')`

**Relationships:**
- `branch_id` → `branches`: one-to-many
- `party_id` → `parties`: one-to-many
- `warehouse_id` → `warehouses`: one-to-many (optional)
- `payment_term_id` → `payment_terms`: one-to-many (optional)

#### `quotation_lines`

**Purpose:** Items quoted.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `quotation_id` | BIGINT UNSIGNED | no | — | FK → `quotations.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `line_no` | SMALLINT UNSIGNED | no | — | — | — |  |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `product_code` | VARCHAR(30) | no | — | — | — | Snapshot at save (R-30) |
| `product_name` | VARCHAR(190) | no | — | — | — | Snapshot at save |
| `unit_name` | VARCHAR(30) | no | — | — | — | Snapshot at save: the chosen unit (BR-069) |
| `unit_id` | BIGINT UNSIGNED | yes | NULL | FK → `units.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Unit the quantity and price are in; NULL on rows saved before P10.7 = the product's base unit |
| `unit_factor` | DECIMAL(18,6) | no | 1 | — | — | Base units per one line unit, snapshot at save; stock moves quantity x unit_factor (BR-069) |
| `description` | VARCHAR(255) | yes | NULL | — | — |  |
| `quantity` | DECIMAL(18,3) | no | — | — | — |  |
| `unit_price` | DECIMAL(18,2) | no | — | — | — |  |
| `discount_pct` | DECIMAL(7,4) | no | 0 | — | — |  |
| `discount_amount` | DECIMAL(18,2) | no | 0 | — | — |  |
| `tax_rule_id` | BIGINT UNSIGNED | yes | NULL | FK → `tax_rules.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | RESTRICT: posted lines are immutable |
| `tax_rate` | DECIMAL(7,4) | no | 0 | — | — | Snapshot at save |
| `tax_amount` | DECIMAL(18,2) | no | 0 | — | — |  |
| `net_amount` | DECIMAL(18,2) | no | — | — | — | qty x price - discount |
| `line_total` | DECIMAL(18,2) | no | — | — | — | net + tax |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (quotation_id, line_no)
- Index (product_id)
- Index (unit_id)
- Index (tax_rule_id)
- **Check** `quantity > 0`

**Relationships:**
- `quotation_id` → `quotations`: one-to-many
- `product_id` → `products`: one-to-many
- `unit_id` → `units`: one-to-many (optional)
- `tax_rule_id` → `tax_rules`: one-to-many (optional)

#### `sales_invoices`

**Purpose:** Sales invoice (E3-E6). Posting moves stock out and creates its journal entry.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `branch_id` | BIGINT UNSIGNED | no | — | FK → `branches.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `number` | VARCHAR(30) | no | — | — | — | INV number, reserved at first save, never reused |
| `party_id` | BIGINT UNSIGNED | no | — | FK → `parties.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Customer |
| `party_snapshot` | JSON | yes | NULL | — | — | Name, address, phone, tax no. frozen at posting/sending for reprints (R-30) |
| `customer_po_ref` | VARCHAR(60) | yes | NULL | — | — |  |
| `invoice_date` | DATE | no | — | — | — |  |
| `due_date` | DATE | no | — | — | — |  |
| `payment_term_id` | BIGINT UNSIGNED | yes | NULL | FK → `payment_terms.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `warehouse_id` | BIGINT UNSIGNED | no | — | FK → `warehouses.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Dispatch from |
| `quotation_id` | BIGINT UNSIGNED | yes | NULL | FK → `quotations.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Created from quotation |
| `notes` | TEXT | yes | NULL | — | — |  |
| `internal_note` | TEXT | yes | NULL | — | — |  |
| `subtotal` | DECIMAL(18,2) | no | 0 | — | — | Sum of quantity x price before discount |
| `discount_total` | DECIMAL(18,2) | no | 0 | — | — |  |
| `tax_total` | DECIMAL(18,2) | no | 0 | — | — |  |
| `rounding_adjustment` | DECIMAL(18,2) | no | 0 | — | — |  |
| `total` | DECIMAL(18,2) | no | 0 | — | — | Base currency (BDT) |
| `amount_settled` | DECIMAL(18,2) | no | 0 | — | — | Sum of live bill_allocations |
| `balance_due` | DECIMAL(18,2) | no | 0 | — | — |  |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| posted \| cancelled |
| `payment_status` | VARCHAR(30) | no | 'unpaid' | — | — | enum: unpaid \| part_paid \| paid |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `cancellation_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `cancel_reason` | VARCHAR(60) | yes | NULL | — | — |  |
| `cancelled_at` | DATETIME | yes | NULL | — | — |  |
| `cancelled_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `challan_no` | VARCHAR(30) | yes | NULL | — | — |  |
| `vehicle_no` | VARCHAR(40) | yes | NULL | — | — |  |
| `delivered_at` | DATETIME | yes | NULL | — | — |  |
| `posted_at` | DATETIME | yes | NULL | — | — |  |
| `posted_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, number)
- **Unique** (journal_entry_id)
- **Unique** (cancellation_entry_id)
- Index (company_id, status, due_date)
- Index (company_id, invoice_date)
- Index (party_id, payment_status)
- Index (branch_id)
- Index (payment_term_id)
- Index (warehouse_id)
- Index (quotation_id)
- Index (cancelled_by)
- Index (posted_by)
- Index (created_by)
- Index (updated_by)
- **Check** `due_date >= invoice_date`
- **Check** `balance_due >= 0`
- **Check** `total >= 0`
- **Check** `status IN ('draft', 'posted', 'cancelled')`
- **Check** `payment_status IN ('unpaid', 'part_paid', 'paid')`

**Relationships:**
- `branch_id` → `branches`: one-to-many
- `party_id` → `parties`: one-to-many
- `payment_term_id` → `payment_terms`: one-to-many (optional)
- `warehouse_id` → `warehouses`: one-to-many
- `quotation_id` → `quotations`: one-to-many (optional)
- `journal_entry_id` → `journal_entries`: one-to-one (optional)
- `cancellation_entry_id` → `journal_entries`: one-to-one (optional)
- `cancelled_by` → `users`: one-to-many (optional)
- `posted_by` → `users`: one-to-many (optional)

#### `sales_invoice_lines`

**Purpose:** Invoice line with price, discount, tax and the cost snapshot used for COGS.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `sales_invoice_id` | BIGINT UNSIGNED | no | — | FK → `sales_invoices.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `line_no` | SMALLINT UNSIGNED | no | — | — | — |  |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `product_code` | VARCHAR(30) | no | — | — | — | Snapshot at save (R-30) |
| `product_name` | VARCHAR(190) | no | — | — | — | Snapshot at save |
| `unit_name` | VARCHAR(30) | no | — | — | — | Snapshot at save: the chosen unit (BR-069) |
| `unit_id` | BIGINT UNSIGNED | yes | NULL | FK → `units.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Unit the quantity and price are in; NULL on rows saved before P10.7 = the product's base unit |
| `unit_factor` | DECIMAL(18,6) | no | 1 | — | — | Base units per one line unit, snapshot at save; stock moves quantity x unit_factor (BR-069) |
| `description` | VARCHAR(255) | yes | NULL | — | — |  |
| `quantity` | DECIMAL(18,3) | no | — | — | — |  |
| `unit_price` | DECIMAL(18,2) | no | — | — | — |  |
| `discount_pct` | DECIMAL(7,4) | no | 0 | — | — |  |
| `discount_amount` | DECIMAL(18,2) | no | 0 | — | — |  |
| `tax_rule_id` | BIGINT UNSIGNED | yes | NULL | FK → `tax_rules.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | RESTRICT: posted lines are immutable |
| `tax_rate` | DECIMAL(7,4) | no | 0 | — | — | Snapshot at save |
| `tax_amount` | DECIMAL(18,2) | no | 0 | — | — |  |
| `net_amount` | DECIMAL(18,2) | no | — | — | — | qty x price - discount |
| `line_total` | DECIMAL(18,2) | no | — | — | — | net + tax |
| `income_ledger_id` | BIGINT UNSIGNED | no | — | FK → `ledgers.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Snapshot of product income ledger |
| `unit_cost` | DECIMAL(18,4) | yes | NULL | — | — | Average cost at posting (stocked items) |
| `cost_amount` | DECIMAL(18,2) | yes | NULL | — | — |  |
| `returned_quantity` | DECIMAL(18,3) | no | 0 | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (sales_invoice_id, line_no)
- Index (product_id)
- Index (unit_id)
- Index (tax_rule_id)
- Index (income_ledger_id)
- **Check** `quantity > 0`
- **Check** `unit_price >= 0`
- **Check** `returned_quantity <= quantity`

**Relationships:**
- `sales_invoice_id` → `sales_invoices`: one-to-many
- `product_id` → `products`: one-to-many
- `unit_id` → `units`: one-to-many (optional)
- `tax_rule_id` → `tax_rules`: one-to-many (optional)
- `income_ledger_id` → `ledgers`: one-to-many

#### `recurring_invoices`

**Purpose:** A sales invoice that repeats (PEP-517: rent, service contracts, monthly supply); each run creates a draft invoice for review, never posts.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `source_invoice_id` | BIGINT UNSIGNED | yes | NULL | FK → `sales_invoices.id` | ON DELETE SET NULL / ON UPDATE RESTRICT | The invoice it was made from |
| `party_id` | BIGINT UNSIGNED | no | — | FK → `parties.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `frequency` | VARCHAR(30) | no | — | — | — | enum: weekly \| monthly \| quarterly \| yearly |
| `next_run_on` | DATE | no | — | — | — |  |
| `ends_type` | VARCHAR(30) | no | — | — | — | enum: never \| after_count \| on_date |
| `ends_after_count` | SMALLINT UNSIGNED | yes | NULL | — | — |  |
| `ends_on` | DATE | yes | NULL | — | — |  |
| `occurrences_done` | SMALLINT UNSIGNED | no | 0 | — | — |  |
| `payload` | JSON | no | — | — | — | Draft invoice body without dates (party, warehouse, branch, terms, notes, lines) |
| `last_invoice_id` | BIGINT UNSIGNED | yes | NULL | FK → `sales_invoices.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `is_active` | BOOLEAN | no | 1 | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id, is_active, next_run_on)
- Index (source_invoice_id)
- Index (party_id)
- Index (last_invoice_id)
- Index (created_by)
- Index (updated_by)
- **Check** `frequency IN ('weekly', 'monthly', 'quarterly', 'yearly')`
- **Check** `ends_type IN ('never', 'after_count', 'on_date')`

**Relationships:**
- `source_invoice_id` → `sales_invoices`: one-to-many (optional)
- `party_id` → `parties`: one-to-many
- `last_invoice_id` → `sales_invoices`: one-to-many (optional)

#### `sales_returns`

**Purpose:** Goods coming back from a customer against an invoice (E8).  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `branch_id` | BIGINT UNSIGNED | no | — | FK → `branches.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `number` | VARCHAR(30) | no | — | — | — | SR number, reserved at first save, never reused |
| `party_id` | BIGINT UNSIGNED | no | — | FK → `parties.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Customer of the original invoice |
| `party_snapshot` | JSON | yes | NULL | — | — | Name, address, phone, tax no. frozen at posting/sending for reprints (R-30) |
| `sales_invoice_id` | BIGINT UNSIGNED | no | — | FK → `sales_invoices.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `return_date` | DATE | no | — | — | — |  |
| `warehouse_id` | BIGINT UNSIGNED | no | — | FK → `warehouses.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `stock_action` | VARCHAR(30) | no | — | — | — | enum: restock \| write_off |
| `notes` | TEXT | yes | NULL | — | — |  |
| `total` | DECIMAL(18,2) | no | 0 | — | — |  |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| posted \| cancelled |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT | Stock part (restock only) |
| `posted_at` | DATETIME | yes | NULL | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, number)
- **Unique** (journal_entry_id)
- Index (branch_id)
- Index (party_id)
- Index (sales_invoice_id)
- Index (warehouse_id)
- Index (created_by)
- Index (updated_by)
- **Check** `stock_action IN ('restock', 'write_off')`
- **Check** `status IN ('draft', 'posted', 'cancelled')`

**Relationships:**
- `branch_id` → `branches`: one-to-many
- `party_id` → `parties`: one-to-many
- `sales_invoice_id` → `sales_invoices`: one-to-many
- `warehouse_id` → `warehouses`: one-to-many
- `journal_entry_id` → `journal_entries`: one-to-one (optional)

#### `sales_return_lines`

**Purpose:** Returned quantity per original invoice line.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `sales_return_id` | BIGINT UNSIGNED | no | — | FK → `sales_returns.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `line_no` | SMALLINT UNSIGNED | no | — | — | — |  |
| `sales_invoice_line_id` | BIGINT UNSIGNED | no | — | FK → `sales_invoice_lines.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `quantity` | DECIMAL(18,3) | no | — | — | — |  |
| `unit_price` | DECIMAL(18,2) | no | — | — | — |  |
| `value` | DECIMAL(18,2) | no | — | — | — |  |
| `unit_cost` | DECIMAL(18,4) | yes | NULL | — | — |  |
| `reason` | VARCHAR(30) | no | — | — | — | enum: expired \| damaged_in_transit \| leaking \| wrong_item \| not_needed |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (sales_return_id, line_no)
- Index (sales_invoice_line_id)
- Index (product_id)
- **Check** `quantity > 0`
- **Check** `reason IN ('expired', 'damaged_in_transit', 'leaking', 'wrong_item', 'not_needed')`

**Relationships:**
- `sales_return_id` → `sales_returns`: one-to-many
- `sales_invoice_line_id` → `sales_invoice_lines`: one-to-many
- `product_id` → `products`: one-to-many

#### `credit_notes`

**Purpose:** Reduces what a customer owes (E9): applied to an invoice, kept as credit, or refunded.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `branch_id` | BIGINT UNSIGNED | no | — | FK → `branches.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `number` | VARCHAR(30) | no | — | — | — | CN number, reserved at first save, never reused |
| `party_id` | BIGINT UNSIGNED | no | — | FK → `parties.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Customer |
| `party_snapshot` | JSON | yes | NULL | — | — | Name, address, phone, tax no. frozen at posting/sending for reprints (R-30) |
| `sales_return_id` | BIGINT UNSIGNED | yes | NULL | FK → `sales_returns.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `sales_invoice_id` | BIGINT UNSIGNED | yes | NULL | FK → `sales_invoices.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Invoice it was created against |
| `note_date` | DATE | no | — | — | — |  |
| `reason` | VARCHAR(30) | no | — | — | — | enum: goods_returned \| price_correction \| damaged_on_delivery \| goodwill |
| `amount` | DECIMAL(18,2) | no | — | — | — |  |
| `usage` | VARCHAR(30) | no | — | — | — | enum: apply \| credit \| refund |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| posted \| cancelled |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `posted_at` | DATETIME | yes | NULL | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, number)
- **Unique** (journal_entry_id)
- **Unique** (sales_return_id)
- Index (branch_id)
- Index (party_id)
- Index (sales_invoice_id)
- Index (created_by)
- Index (updated_by)
- **Check** `amount > 0`
- **Check** `reason IN ('goods_returned', 'price_correction', 'damaged_on_delivery', 'goodwill')`
- **Check** `usage IN ('apply', 'credit', 'refund')`
- **Check** `status IN ('draft', 'posted', 'cancelled')`

**Relationships:**
- `branch_id` → `branches`: one-to-many
- `party_id` → `parties`: one-to-many
- `sales_return_id` → `sales_returns`: one-to-one (optional)
- `sales_invoice_id` → `sales_invoices`: one-to-many (optional)
- `journal_entry_id` → `journal_entries`: one-to-one (optional)

### 6.8 Purchases


#### `purchase_orders`

**Purpose:** Order to a supplier (F8), local (BDT) or import (foreign currency). Never posts.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `branch_id` | BIGINT UNSIGNED | no | — | FK → `branches.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `number` | VARCHAR(30) | no | — | — | — | PO number, reserved at first save, never reused |
| `party_id` | BIGINT UNSIGNED | no | — | FK → `parties.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Supplier |
| `party_snapshot` | JSON | yes | NULL | — | — | Name, address, phone, tax no. frozen at posting/sending for reprints (R-30) |
| `order_date` | DATE | no | — | — | — |  |
| `expected_date` | DATE | yes | NULL | — | — |  |
| `warehouse_id` | BIGINT UNSIGNED | no | — | FK → `warehouses.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Deliver to |
| `payment_term_id` | BIGINT UNSIGNED | yes | NULL | FK → `payment_terms.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `currency_code` | CHAR(3) | no | — | FK → `currencies.code` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `exchange_rate` | DECIMAL(18,6) | no | 1 | — | — | Planning rate for foreign POs |
| `source_note` | VARCHAR(120) | yes | NULL | — | — |  |
| `notes` | TEXT | yes | NULL | — | — |  |
| `internal_note` | TEXT | yes | NULL | — | — |  |
| `subtotal` | DECIMAL(18,2) | no | 0 | — | — | Sum of quantity x price before discount |
| `discount_total` | DECIMAL(18,2) | no | 0 | — | — |  |
| `tax_total` | DECIMAL(18,2) | no | 0 | — | — |  |
| `rounding_adjustment` | DECIMAL(18,2) | no | 0 | — | — |  |
| `total` | DECIMAL(18,2) | no | 0 | — | — | Base currency (BDT) |
| `total_foreign` | DECIMAL(18,2) | yes | NULL | — | — |  |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| sent \| partly_received \| received \| closed \| cancelled |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, number)
- Index (company_id, status)
- Index (branch_id)
- Index (party_id)
- Index (warehouse_id)
- Index (payment_term_id)
- Index (currency_code)
- Index (created_by)
- Index (updated_by)
- **Check** `status IN ('draft', 'sent', 'partly_received', 'received', 'closed', 'cancelled')`

**Relationships:**
- `branch_id` → `branches`: one-to-many
- `party_id` → `parties`: one-to-many
- `warehouse_id` → `warehouses`: one-to-many
- `payment_term_id` → `payment_terms`: one-to-many (optional)
- `currency_code` → `currencies`: one-to-many

#### `purchase_order_lines`

**Purpose:** Items ordered and quantity received so far.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `purchase_order_id` | BIGINT UNSIGNED | no | — | FK → `purchase_orders.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `line_no` | SMALLINT UNSIGNED | no | — | — | — |  |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `product_code` | VARCHAR(30) | no | — | — | — | Snapshot at save (R-30) |
| `product_name` | VARCHAR(190) | no | — | — | — | Snapshot at save |
| `unit_name` | VARCHAR(30) | no | — | — | — | Snapshot at save: the chosen unit (BR-069) |
| `unit_id` | BIGINT UNSIGNED | yes | NULL | FK → `units.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Unit the quantity and price are in; NULL on rows saved before P10.7 = the product's base unit |
| `unit_factor` | DECIMAL(18,6) | no | 1 | — | — | Base units per one line unit, snapshot at save; stock moves quantity x unit_factor (BR-069) |
| `description` | VARCHAR(255) | yes | NULL | — | — |  |
| `quantity` | DECIMAL(18,3) | no | — | — | — |  |
| `unit_cost` | DECIMAL(18,4) | no | — | — | — | In PO currency |
| `discount_pct` | DECIMAL(7,4) | no | 0 | — | — |  |
| `discount_amount` | DECIMAL(18,2) | no | 0 | — | — |  |
| `tax_rule_id` | BIGINT UNSIGNED | yes | NULL | FK → `tax_rules.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | RESTRICT: posted lines are immutable |
| `tax_rate` | DECIMAL(7,4) | no | 0 | — | — | Snapshot at save |
| `tax_amount` | DECIMAL(18,2) | no | 0 | — | — |  |
| `net_amount` | DECIMAL(18,2) | no | — | — | — | qty x price - discount |
| `line_total` | DECIMAL(18,2) | no | — | — | — | net + tax |
| `received_quantity` | DECIMAL(18,3) | no | 0 | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (purchase_order_id, line_no)
- Index (product_id)
- Index (unit_id)
- Index (tax_rule_id)
- **Check** `quantity > 0`
- **Check** `received_quantity >= 0`

**Relationships:**
- `purchase_order_id` → `purchase_orders`: one-to-many
- `product_id` → `products`: one-to-many
- `unit_id` → `units`: one-to-many (optional)
- `tax_rule_id` → `tax_rules`: one-to-many (optional)

#### `purchase_bills`

**Purpose:** Supplier bill (F3/F4) = goods receipt. Import mode links an LC and lot and carries a foreign currency.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `branch_id` | BIGINT UNSIGNED | no | — | FK → `branches.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `number` | VARCHAR(30) | no | — | — | — | BILL number, reserved at first save, never reused |
| `party_id` | BIGINT UNSIGNED | no | — | FK → `parties.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Supplier |
| `party_snapshot` | JSON | yes | NULL | — | — | Name, address, phone, tax no. frozen at posting/sending for reprints (R-30) |
| `supplier_bill_no` | VARCHAR(60) | no | — | — | — | Required; unique per supplier |
| `bill_date` | DATE | no | — | — | — |  |
| `due_date` | DATE | no | — | — | — |  |
| `payment_term_id` | BIGINT UNSIGNED | yes | NULL | FK → `payment_terms.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `warehouse_id` | BIGINT UNSIGNED | no | — | FK → `warehouses.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Receive into |
| `purchase_order_id` | BIGINT UNSIGNED | yes | NULL | FK → `purchase_orders.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `letter_of_credit_id` | BIGINT UNSIGNED | yes | NULL | FK → `letters_of_credit.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lc_shipment_id` | BIGINT UNSIGNED | yes | NULL | FK → `lc_shipments.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `currency_code` | CHAR(3) | no | — | FK → `currencies.code` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `exchange_rate` | DECIMAL(18,6) | no | 1 | — | — | BDT per unit; 1 for BDT bills |
| `notes` | TEXT | yes | NULL | — | — |  |
| `internal_note` | TEXT | yes | NULL | — | — |  |
| `received_by_user_id` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `receipt_condition_note` | VARCHAR(255) | yes | NULL | — | — |  |
| `subtotal` | DECIMAL(18,2) | no | 0 | — | — | Sum of quantity x price before discount |
| `discount_total` | DECIMAL(18,2) | no | 0 | — | — |  |
| `tax_total` | DECIMAL(18,2) | no | 0 | — | — |  |
| `rounding_adjustment` | DECIMAL(18,2) | no | 0 | — | — |  |
| `total` | DECIMAL(18,2) | no | 0 | — | — | Base currency (BDT) |
| `total_foreign` | DECIMAL(18,2) | yes | NULL | — | — |  |
| `amount_settled` | DECIMAL(18,2) | no | 0 | — | — |  |
| `balance_due` | DECIMAL(18,2) | no | 0 | — | — |  |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| posted \| cancelled |
| `payment_status` | VARCHAR(30) | no | 'unpaid' | — | — | enum: unpaid \| part_paid \| paid |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `cancellation_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `cancel_reason` | VARCHAR(60) | yes | NULL | — | — |  |
| `cancelled_at` | DATETIME | yes | NULL | — | — |  |
| `cancelled_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `posted_at` | DATETIME | yes | NULL | — | — |  |
| `posted_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, number)
- **Unique** (company_id, party_id, supplier_bill_no)
- **Unique** (journal_entry_id)
- **Unique** (cancellation_entry_id)
- Index (company_id, status, due_date)
- Index (company_id, bill_date)
- Index (party_id, payment_status)
- Index (branch_id)
- Index (payment_term_id)
- Index (warehouse_id)
- Index (purchase_order_id)
- Index (letter_of_credit_id)
- Index (lc_shipment_id)
- Index (currency_code)
- Index (received_by_user_id)
- Index (cancelled_by)
- Index (posted_by)
- Index (created_by)
- Index (updated_by)
- **Check** `due_date >= bill_date`
- **Check** `exchange_rate > 0`
- **Check** `balance_due >= 0`
- **Check** `status IN ('draft', 'posted', 'cancelled')`
- **Check** `payment_status IN ('unpaid', 'part_paid', 'paid')`

**Relationships:**
- `branch_id` → `branches`: one-to-many
- `party_id` → `parties`: one-to-many
- `payment_term_id` → `payment_terms`: one-to-many (optional)
- `warehouse_id` → `warehouses`: one-to-many
- `purchase_order_id` → `purchase_orders`: one-to-many (optional)
- `letter_of_credit_id` → `letters_of_credit`: one-to-many (optional)
- `lc_shipment_id` → `lc_shipments`: one-to-many (optional)
- `currency_code` → `currencies`: one-to-many
- `received_by_user_id` → `users`: one-to-many (optional)
- `journal_entry_id` → `journal_entries`: one-to-one (optional)
- `cancellation_entry_id` → `journal_entries`: one-to-one (optional)
- `cancelled_by` → `users`: one-to-many (optional)
- `posted_by` → `users`: one-to-many (optional)

#### `purchase_bill_lines`

**Purpose:** Bill line: stocked product (debits inventory) or non-stock/service (debits expense ledger).  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `purchase_bill_id` | BIGINT UNSIGNED | no | — | FK → `purchase_bills.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `line_no` | SMALLINT UNSIGNED | no | — | — | — |  |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `product_code` | VARCHAR(30) | no | — | — | — | Snapshot at save (R-30) |
| `product_name` | VARCHAR(190) | no | — | — | — | Snapshot at save |
| `unit_name` | VARCHAR(30) | no | — | — | — | Snapshot at save: the chosen unit (BR-069) |
| `unit_id` | BIGINT UNSIGNED | yes | NULL | FK → `units.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Unit the quantity and price are in; NULL on rows saved before P10.7 = the product's base unit |
| `unit_factor` | DECIMAL(18,6) | no | 1 | — | — | Base units per one line unit, snapshot at save; stock moves quantity x unit_factor (BR-069) |
| `description` | VARCHAR(255) | yes | NULL | — | — |  |
| `quantity` | DECIMAL(18,3) | no | — | — | — |  |
| `unit_cost` | DECIMAL(18,4) | no | — | — | — | In bill currency |
| `discount_pct` | DECIMAL(7,4) | no | 0 | — | — |  |
| `discount_amount` | DECIMAL(18,2) | no | 0 | — | — |  |
| `tax_rule_id` | BIGINT UNSIGNED | yes | NULL | FK → `tax_rules.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | RESTRICT: posted lines are immutable |
| `tax_rate` | DECIMAL(7,4) | no | 0 | — | — | Snapshot at save |
| `tax_amount` | DECIMAL(18,2) | no | 0 | — | — |  |
| `net_amount` | DECIMAL(18,2) | no | — | — | — | qty x price - discount |
| `line_total` | DECIMAL(18,2) | no | — | — | — | net + tax |
| `base_net_amount` | DECIMAL(18,2) | no | — | — | — | net_amount x exchange_rate, BDT |
| `debit_ledger_id` | BIGINT UNSIGNED | no | — | FK → `ledgers.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Inventory or expense ledger snapshot |
| `purchase_order_line_id` | BIGINT UNSIGNED | yes | NULL | FK → `purchase_order_lines.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `landed_cost_amount` | DECIMAL(18,2) | no | 0 | — | — |  |
| `returned_quantity` | DECIMAL(18,3) | no | 0 | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (purchase_bill_id, line_no)
- Index (product_id)
- Index (unit_id)
- Index (tax_rule_id)
- Index (debit_ledger_id)
- Index (purchase_order_line_id)
- **Check** `quantity > 0`
- **Check** `unit_cost >= 0`
- **Check** `returned_quantity <= quantity`

**Relationships:**
- `purchase_bill_id` → `purchase_bills`: one-to-many
- `product_id` → `products`: one-to-many
- `unit_id` → `units`: one-to-many (optional)
- `tax_rule_id` → `tax_rules`: one-to-many (optional)
- `debit_ledger_id` → `ledgers`: one-to-many
- `purchase_order_line_id` → `purchase_order_lines`: one-to-many (optional)

#### `purchase_returns`

**Purpose:** Goods going back to a supplier (F6).  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `branch_id` | BIGINT UNSIGNED | no | — | FK → `branches.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `number` | VARCHAR(30) | no | — | — | — | PR number, reserved at first save, never reused |
| `party_id` | BIGINT UNSIGNED | no | — | FK → `parties.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Supplier of the original bill |
| `party_snapshot` | JSON | yes | NULL | — | — | Name, address, phone, tax no. frozen at posting/sending for reprints (R-30) |
| `purchase_bill_id` | BIGINT UNSIGNED | no | — | FK → `purchase_bills.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `return_date` | DATE | no | — | — | — |  |
| `warehouse_id` | BIGINT UNSIGNED | no | — | FK → `warehouses.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `stock_action` | VARCHAR(30) | no | — | — | — | enum: send_back \| already_disposed |
| `notes` | TEXT | yes | NULL | — | — |  |
| `total` | DECIMAL(18,2) | no | 0 | — | — |  |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| posted \| cancelled |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `posted_at` | DATETIME | yes | NULL | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, number)
- **Unique** (journal_entry_id)
- Index (branch_id)
- Index (party_id)
- Index (purchase_bill_id)
- Index (warehouse_id)
- Index (created_by)
- Index (updated_by)
- **Check** `stock_action IN ('send_back', 'already_disposed')`
- **Check** `status IN ('draft', 'posted', 'cancelled')`

**Relationships:**
- `branch_id` → `branches`: one-to-many
- `party_id` → `parties`: one-to-many
- `purchase_bill_id` → `purchase_bills`: one-to-many
- `warehouse_id` → `warehouses`: one-to-many
- `journal_entry_id` → `journal_entries`: one-to-one (optional)

#### `purchase_return_lines`

**Purpose:** Returned quantity per original bill line.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `purchase_return_id` | BIGINT UNSIGNED | no | — | FK → `purchase_returns.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `line_no` | SMALLINT UNSIGNED | no | — | — | — |  |
| `purchase_bill_line_id` | BIGINT UNSIGNED | no | — | FK → `purchase_bill_lines.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `quantity` | DECIMAL(18,3) | no | — | — | — |  |
| `unit_cost` | DECIMAL(18,4) | no | — | — | — | Original bill cost in BDT |
| `value` | DECIMAL(18,2) | no | — | — | — |  |
| `reason` | VARCHAR(30) | no | — | — | — | enum: leaking \| broken \| short_supply \| stale_stock \| torn_packs \| quality_claim |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (purchase_return_id, line_no)
- Index (purchase_bill_line_id)
- Index (product_id)
- **Check** `quantity > 0`
- **Check** `reason IN ('leaking', 'broken', 'short_supply', 'stale_stock', 'torn_packs', 'quality_claim')`

**Relationships:**
- `purchase_return_id` → `purchase_returns`: one-to-many
- `purchase_bill_line_id` → `purchase_bill_lines`: one-to-many
- `product_id` → `products`: one-to-many

#### `debit_notes`

**Purpose:** Reduces what you owe a supplier (F7).  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `branch_id` | BIGINT UNSIGNED | no | — | FK → `branches.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `number` | VARCHAR(30) | no | — | — | — | DN number, reserved at first save, never reused |
| `party_id` | BIGINT UNSIGNED | no | — | FK → `parties.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Supplier |
| `party_snapshot` | JSON | yes | NULL | — | — | Name, address, phone, tax no. frozen at posting/sending for reprints (R-30) |
| `purchase_return_id` | BIGINT UNSIGNED | yes | NULL | FK → `purchase_returns.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `purchase_bill_id` | BIGINT UNSIGNED | yes | NULL | FK → `purchase_bills.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `note_date` | DATE | no | — | — | — |  |
| `reason` | VARCHAR(30) | no | — | — | — | enum: goods_returned \| short_supply \| price_difference \| quality_claim |
| `amount` | DECIMAL(18,2) | no | — | — | — |  |
| `usage` | VARCHAR(30) | no | — | — | — | enum: apply \| credit \| refund |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| posted \| cancelled |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `posted_at` | DATETIME | yes | NULL | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, number)
- **Unique** (journal_entry_id)
- **Unique** (purchase_return_id)
- Index (branch_id)
- Index (party_id)
- Index (purchase_bill_id)
- Index (created_by)
- Index (updated_by)
- **Check** `amount > 0`
- **Check** `reason IN ('goods_returned', 'short_supply', 'price_difference', 'quality_claim')`
- **Check** `usage IN ('apply', 'credit', 'refund')`
- **Check** `status IN ('draft', 'posted', 'cancelled')`

**Relationships:**
- `branch_id` → `branches`: one-to-many
- `party_id` → `parties`: one-to-many
- `purchase_return_id` → `purchase_returns`: one-to-one (optional)
- `purchase_bill_id` → `purchase_bills`: one-to-many (optional)
- `journal_entry_id` → `journal_entries`: one-to-one (optional)

### 6.9 LC


#### `letters_of_credit`

**Purpose:** Import letter of credit (M3/M4). Shipment lots, documents, amendments, charges and payments hang off it.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `branch_id` | BIGINT UNSIGNED | no | — | FK → `branches.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lc_number` | VARCHAR(30) | no | — | — | — | Internal LC-2026-022 |
| `party_id` | BIGINT UNSIGNED | no | — | FK → `parties.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Beneficiary (supplier) |
| `purchase_order_id` | BIGINT UNSIGNED | yes | NULL | FK → `purchase_orders.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `items_entered` | BOOLEAN | no | 0 | — | — | 1 when the linked purchase order was created from the items entered on the LC (PEP-487); 0 for an existing order or none |
| `intended_import` | VARCHAR(255) | yes | NULL | — | — | When not yet linked to a PO |
| `goods_description` | VARCHAR(500) | no | — | — | — |  |
| `quantity` | DECIMAL(18,3) | yes | NULL | — | — |  |
| `quantity_unit` | VARCHAR(20) | yes | NULL | — | — |  |
| `import_authorization_ref` | VARCHAR(60) | yes | NULL | — | — |  |
| `lc_type` | VARCHAR(30) | no | 'irrevocable' | — | — | enum: irrevocable \| irrevocable_transferable \| standby |
| `tenor` | VARCHAR(30) | no | 'sight' | — | — | enum: sight \| usance |
| `usance_days` | SMALLINT UNSIGNED | yes | NULL | — | — |  |
| `incoterm` | VARCHAR(40) | no | — | — | — |  |
| `currency_code` | CHAR(3) | no | — | FK → `currencies.code` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `amount` | DECIMAL(18,2) | no | — | — | — | LC amount in LC currency |
| `tolerance_pct` | DECIMAL(7,4) | no | 0 | — | — |  |
| `planning_rate` | DECIMAL(18,6) | no | — | — | — | BDT per unit of LC currency, estimate only |
| `partial_shipments` | BOOLEAN | no | 0 | — | — |  |
| `transhipment` | BOOLEAN | no | 0 | — | — |  |
| `confirmation_required` | BOOLEAN | no | 0 | — | — |  |
| `issuing_bank_account_id` | BIGINT UNSIGNED | yes | NULL | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Our bank that issues the LC; required once submitted (BR-039) |
| `advising_bank` | VARCHAR(190) | yes | NULL | — | — |  |
| `margin_pct` | DECIMAL(7,4) | no | 0 | — | — |  |
| `margin_account_id` | BIGINT UNSIGNED | yes | NULL | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `application_date` | DATE | yes | NULL | — | — |  |
| `latest_shipment_date` | DATE | yes | NULL | — | — |  |
| `expiry_date` | DATE | yes | NULL | — | — | Required once submitted (BR-039) |
| `presentation_days` | SMALLINT UNSIGNED | no | 21 | — | — |  |
| `maturity_date` | DATE | yes | NULL | — | — | Usance LCs |
| `opening_status` | VARCHAR(30) | no | 'not_applied' | — | — | enum: not_applied \| submitted \| opened \| refused |
| `bank_reference` | VARCHAR(60) | yes | NULL | — | — | Required once opened |
| `opened_on` | DATE | yes | NULL | — | — |  |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| awaiting_bank \| opened \| partly_shipped \| documents_presented \| payment_due \| closed \| cancelled \| expired |
| `record_shipments` | BOOLEAN | no | 1 | — | — |  |
| `bank_action_note` | VARCHAR(255) | yes | NULL | — | — |  |
| `closed_on` | DATE | yes | NULL | — | — |  |
| `closed_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, lc_number)
- Index (company_id, status, expiry_date)
- Index (branch_id)
- Index (party_id)
- Index (purchase_order_id)
- Index (currency_code)
- Index (issuing_bank_account_id)
- Index (margin_account_id)
- Index (closed_by)
- Index (created_by)
- Index (updated_by)
- **Check** `amount > 0`
- **Check** `tolerance_pct >= 0`
- **Check** `tenor = 'sight' OR usance_days IS NOT NULL`
- **Check** `status = 'draft' OR (issuing_bank_account_id IS NOT NULL AND expiry_date IS NOT NULL)`
- **Check** `lc_type IN ('irrevocable', 'irrevocable_transferable', 'standby')`
- **Check** `tenor IN ('sight', 'usance')`
- **Check** `opening_status IN ('not_applied', 'submitted', 'opened', 'refused')`
- **Check** `status IN ('draft', 'awaiting_bank', 'opened', 'partly_shipped', 'documents_presented', 'payment_due', 'closed', 'cancelled', 'expired')`

**Relationships:**
- `branch_id` → `branches`: one-to-many
- `party_id` → `parties`: one-to-many
- `purchase_order_id` → `purchase_orders`: one-to-many (optional)
- `currency_code` → `currencies`: one-to-many
- `issuing_bank_account_id` → `money_accounts`: one-to-many (optional)
- `margin_account_id` → `money_accounts`: one-to-many (optional)
- `closed_by` → `users`: one-to-many (optional)

#### `lc_shipments`

**Purpose:** Shipment lot of an LC (lives inside LC Details; not a separate module).  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `letter_of_credit_id` | BIGINT UNSIGNED | no | — | FK → `letters_of_credit.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `lot_no` | SMALLINT UNSIGNED | no | — | — | — |  |
| `status` | VARCHAR(30) | no | 'not_shipped' | — | — | enum: not_shipped \| booking_confirmed \| at_sea \| arrived \| arrived_cleared \| not_shipped_expired |
| `booking_ref` | VARCHAR(60) | yes | NULL | — | — |  |
| `bl_number` | VARCHAR(60) | yes | NULL | — | — |  |
| `vessel` | VARCHAR(120) | yes | NULL | — | — |  |
| `port_of_loading` | VARCHAR(120) | yes | NULL | — | — |  |
| `port_of_discharge` | VARCHAR(120) | yes | NULL | — | — |  |
| `mode` | VARCHAR(30) | no | 'sea' | — | — | enum: sea \| air \| road |
| `etd` | DATE | yes | NULL | — | — |  |
| `eta` | DATE | yes | NULL | — | — |  |
| `shipped_on` | DATE | yes | NULL | — | — |  |
| `arrived_on` | DATE | yes | NULL | — | — |  |
| `quantity` | DECIMAL(18,3) | yes | NULL | — | — |  |
| `value_foreign` | DECIMAL(18,2) | yes | NULL | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (letter_of_credit_id, lot_no)
- Index (company_id)
- Index (created_by)
- Index (updated_by)
- **Check** `status IN ('not_shipped', 'booking_confirmed', 'at_sea', 'arrived', 'arrived_cleared', 'not_shipped_expired')`
- **Check** `mode IN ('sea', 'air', 'road')`

**Relationships:**
- `letter_of_credit_id` → `letters_of_credit`: one-to-many

#### `lc_document_templates`

**Purpose:** Named checklist template (Default import checklist, Agricultural goods, ...).  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `name` | VARCHAR(80) | no | — | — | — |  |
| `is_default` | BOOLEAN | no | 0 | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, name)
- Index (created_by)
- Index (updated_by)

#### `lc_document_template_items`

**Purpose:** Document line of a template.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `lc_document_template_id` | BIGINT UNSIGNED | no | — | FK → `lc_document_templates.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `name` | VARCHAR(120) | no | — | — | — |  |
| `provided_by` | VARCHAR(80) | no | — | — | — |  |
| `copies` | TINYINT UNSIGNED | no | 1 | — | — |  |
| `note` | VARCHAR(255) | yes | NULL | — | — |  |
| `required_by_default` | BOOLEAN | no | 1 | — | — |  |
| `sort_order` | INT | no | 0 | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (lc_document_template_id)

**Relationships:**
- `lc_document_template_id` → `lc_document_templates`: one-to-many

#### `lc_documents`

**Purpose:** Required document of one LC and its status (scans in attachments).  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `letter_of_credit_id` | BIGINT UNSIGNED | no | — | FK → `letters_of_credit.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `lc_shipment_id` | BIGINT UNSIGNED | yes | NULL | FK → `lc_shipments.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `name` | VARCHAR(120) | no | — | — | — |  |
| `provided_by` | VARCHAR(80) | no | — | — | — |  |
| `copies` | TINYINT UNSIGNED | no | 1 | — | — |  |
| `note` | VARCHAR(255) | yes | NULL | — | — |  |
| `is_required` | BOOLEAN | no | 1 | — | — |  |
| `status` | VARCHAR(30) | no | 'not_yet_due' | — | — | enum: not_yet_due \| pending \| received \| missing \| discrepant \| not_required |
| `due_date` | DATE | yes | NULL | — | — |  |
| `received_date` | DATE | yes | NULL | — | — |  |
| `discrepancy_note` | VARCHAR(500) | yes | NULL | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (company_id)
- Index (letter_of_credit_id, status)
- Index (lc_shipment_id)
- Index (created_by)
- Index (updated_by)
- **Check** `status IN ('not_yet_due', 'pending', 'received', 'missing', 'discrepant', 'not_required')`

**Relationships:**
- `letter_of_credit_id` → `letters_of_credit`: one-to-many
- `lc_shipment_id` → `lc_shipments`: one-to-many (optional)

#### `lc_amendments`

**Purpose:** Bank amendment to LC terms (requested > issued > accepted/refused).  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `letter_of_credit_id` | BIGINT UNSIGNED | no | — | FK → `letters_of_credit.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `amendment_no` | SMALLINT UNSIGNED | no | — | — | — |  |
| `requested_on` | DATE | no | — | — | — |  |
| `issued_on` | DATE | yes | NULL | — | — |  |
| `accepted_on` | DATE | yes | NULL | — | — |  |
| `status` | VARCHAR(30) | no | 'requested' | — | — | enum: requested \| issued \| accepted \| refused |
| `reason` | VARCHAR(500) | yes | NULL | — | — |  |
| `other_change` | VARCHAR(255) | yes | NULL | — | — |  |
| `bank_fee` | DECIMAL(18,2) | no | 0 | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (letter_of_credit_id, amendment_no)
- Index (company_id)
- Index (created_by)
- Index (updated_by)
- **Check** `status IN ('requested', 'issued', 'accepted', 'refused')`

**Relationships:**
- `letter_of_credit_id` → `letters_of_credit`: one-to-many

#### `lc_amendment_changes`

**Purpose:** Field-level before/after of an amendment. Accepted changes update the LC.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `lc_amendment_id` | BIGINT UNSIGNED | no | — | FK → `lc_amendments.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `field_key` | VARCHAR(30) | no | — | — | — | enum: expiry_date \| latest_shipment_date \| amount \| tolerance_pct \| other |
| `old_value` | VARCHAR(120) | yes | NULL | — | — |  |
| `new_value` | VARCHAR(120) | no | — | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (lc_amendment_id)
- **Check** `field_key IN ('expiry_date', 'latest_shipment_date', 'amount', 'tolerance_pct', 'other')`

**Relationships:**
- `lc_amendment_id` → `lc_amendments`: one-to-many

#### `lc_amendment_lines`

**Purpose:** Item change of an amendment (PEP-487): add, change or remove an item of the LC. An accepted amendment applies them to the linked purchase order's lines.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `lc_amendment_id` | BIGINT UNSIGNED | no | — | FK → `lc_amendments.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `action` | VARCHAR(30) | no | — | — | — | enum: add \| change \| remove |
| `purchase_order_line_id` | BIGINT UNSIGNED | yes | NULL | FK → `purchase_order_lines.id` | ON DELETE SET NULL / ON UPDATE RESTRICT | The LC item changed or removed; the new line once an added item is applied |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `unit_id` | BIGINT UNSIGNED | yes | NULL | FK → `units.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Unit of an added item; NULL = the product's base unit |
| `description` | VARCHAR(255) | yes | NULL | — | — |  |
| `old_quantity` | DECIMAL(18,3) | yes | NULL | — | — | Before the amendment |
| `quantity` | DECIMAL(18,3) | yes | NULL | — | — | New quantity; NULL = unchanged or removed |
| `old_unit_cost` | DECIMAL(18,4) | yes | NULL | — | — | Before the amendment, LC currency |
| `unit_cost` | DECIMAL(18,4) | yes | NULL | — | — | New unit cost in the LC currency; NULL = unchanged or removed |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (lc_amendment_id)
- Index (purchase_order_line_id)
- Index (product_id)
- Index (unit_id)
- **Check** `action IN ('add', 'change', 'remove')`

**Relationships:**
- `lc_amendment_id` → `lc_amendments`: one-to-many
- `purchase_order_line_id` → `purchase_order_lines`: one-to-many (optional)
- `product_id` → `products`: one-to-many
- `unit_id` → `units`: one-to-many (optional)

#### `landed_cost_allocations`

**Purpose:** Spreads LC charges and import expenses over the goods of an import bill.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `letter_of_credit_id` | BIGINT UNSIGNED | no | — | FK → `letters_of_credit.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `purchase_bill_id` | BIGINT UNSIGNED | no | — | FK → `purchase_bills.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `allocation_date` | DATE | no | — | — | — |  |
| `method` | VARCHAR(30) | no | 'value' | — | — | enum: value \| quantity |
| `total_amount` | DECIMAL(18,2) | no | — | — | — |  |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| posted \| reversed |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (journal_entry_id)
- Index (company_id)
- Index (letter_of_credit_id)
- Index (purchase_bill_id)
- Index (created_by)
- Index (updated_by)
- **Check** `total_amount > 0`
- **Check** `method IN ('value', 'quantity')`
- **Check** `status IN ('draft', 'posted', 'reversed')`

**Relationships:**
- `letter_of_credit_id` → `letters_of_credit`: one-to-many
- `purchase_bill_id` → `purchase_bills`: one-to-many
- `journal_entry_id` → `journal_entries`: one-to-one (optional)

#### `landed_cost_allocation_lines`

**Purpose:** Share of a landed-cost allocation per bill line; split between stock on hand and COGS.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `landed_cost_allocation_id` | BIGINT UNSIGNED | no | — | FK → `landed_cost_allocations.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `purchase_bill_line_id` | BIGINT UNSIGNED | no | — | FK → `purchase_bill_lines.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `product_id` | BIGINT UNSIGNED | no | — | FK → `products.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `warehouse_id` | BIGINT UNSIGNED | no | — | FK → `warehouses.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `basis_value` | DECIMAL(18,2) | no | — | — | — |  |
| `allocated_amount` | DECIMAL(18,2) | no | — | — | — |  |
| `qty_received` | DECIMAL(18,3) | no | — | — | — |  |
| `qty_on_hand` | DECIMAL(18,3) | no | — | — | — |  |
| `amount_to_inventory` | DECIMAL(18,2) | no | — | — | — |  |
| `amount_to_cogs` | DECIMAL(18,2) | no | — | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (landed_cost_allocation_id)
- Index (purchase_bill_line_id)
- Index (product_id)
- Index (warehouse_id)
- **Check** `amount_to_inventory + amount_to_cogs = allocated_amount`

**Relationships:**
- `landed_cost_allocation_id` → `landed_cost_allocations`: one-to-many
- `purchase_bill_line_id` → `purchase_bill_lines`: one-to-many
- `product_id` → `products`: one-to-many
- `warehouse_id` → `warehouses`: one-to-many

#### `lc_charges`

**Purpose:** Bank charge or import expense of an LC (opening commission, insurance, C&F, port, duties as assessed, margin deposit, ...).  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `letter_of_credit_id` | BIGINT UNSIGNED | no | — | FK → `letters_of_credit.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lc_amendment_id` | BIGINT UNSIGNED | yes | NULL | FK → `lc_amendments.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lc_shipment_id` | BIGINT UNSIGNED | yes | NULL | FK → `lc_shipments.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `charge_type` | VARCHAR(30) | no | — | — | — | enum: margin_deposit \| opening_commission \| amendment_fee \| swift_postage \| stamp_documentation \| acceptance_commission \| discrepancy_fee \| marine_insurance \| cf_agent_fee \| port_handling \| customs_duty_taxes \| inland_transport \| other |
| `charge_date` | DATE | no | — | — | — |  |
| `paid_to` | VARCHAR(150) | yes | NULL | — | — |  |
| `payee_party_id` | BIGINT UNSIGNED | yes | NULL | FK → `parties.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | When payable to a supplier ledger (C&F agent) |
| `amount` | DECIMAL(18,2) | no | — | — | — | BDT |
| `status` | VARCHAR(30) | no | 'unpaid' | — | — | enum: unpaid \| paid |
| `posting_status` | VARCHAR(30) | no | 'posted' | — | — | enum: draft \| posted \| reversed. Reversed through POST /lc-charges/{id}/reverse (R-03) |
| `paid_from_account_id` | BIGINT UNSIGNED | yes | NULL | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `include_in_landed_cost` | BOOLEAN | no | 1 | — | — |  |
| `is_refundable` | BOOLEAN | no | 0 | — | — | Margin deposit: asset, never landed cost |
| `reference` | VARCHAR(60) | yes | NULL | — | — |  |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `landed_cost_allocation_id` | BIGINT UNSIGNED | yes | NULL | FK → `landed_cost_allocations.id` | ON DELETE SET NULL / ON UPDATE RESTRICT |  |
| `tax_rule_id` | BIGINT UNSIGNED | yes | NULL | FK → `tax_rules.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Recoverable import tax (VAT/AT): debited to this rule's ledger instead of landed cost (owner decision, 1 Nov 2026) |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (journal_entry_id)
- Index (company_id)
- Index (letter_of_credit_id, status)
- Index (lc_amendment_id)
- Index (lc_shipment_id)
- Index (payee_party_id)
- Index (paid_from_account_id)
- Index (landed_cost_allocation_id)
- Index (tax_rule_id)
- Index (created_by)
- Index (updated_by)
- **Check** `amount > 0`
- **Check** `NOT (is_refundable = 1 AND include_in_landed_cost = 1)`
- **Check** `charge_type IN ('margin_deposit', 'opening_commission', 'amendment_fee', 'swift_postage', 'stamp_documentation', 'acceptance_commission', 'discrepancy_fee', 'marine_insurance', 'cf_agent_fee', 'port_handling', 'customs_duty_taxes', 'inland_transport', 'other')`
- **Check** `status IN ('unpaid', 'paid')`
- **Check** `posting_status IN ('draft', 'posted', 'reversed')`

**Relationships:**
- `letter_of_credit_id` → `letters_of_credit`: one-to-many
- `lc_amendment_id` → `lc_amendments`: one-to-many (optional)
- `lc_shipment_id` → `lc_shipments`: one-to-many (optional)
- `payee_party_id` → `parties`: one-to-many (optional)
- `paid_from_account_id` → `money_accounts`: one-to-many (optional)
- `journal_entry_id` → `journal_entries`: one-to-one (optional)
- `landed_cost_allocation_id` → `landed_cost_allocations`: one-to-many (optional)
- `tax_rule_id` → `tax_rules`: one-to-many (optional)

#### `lc_payments`

**Purpose:** Payment to the beneficiary through the bank, at the bank's rate (sight or usance maturity).  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `letter_of_credit_id` | BIGINT UNSIGNED | no | — | FK → `letters_of_credit.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lc_shipment_id` | BIGINT UNSIGNED | yes | NULL | FK → `lc_shipments.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `purchase_bill_id` | BIGINT UNSIGNED | yes | NULL | FK → `purchase_bills.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `payment_kind` | VARCHAR(30) | no | 'sight_payment' | — | — | enum: sight_payment \| usance_acceptance \| usance_settlement. Usance: acceptance books the bank liability, settlement pays it at maturity |
| `payment_date` | DATE | no | — | — | — |  |
| `description` | VARCHAR(150) | yes | NULL | — | — |  |
| `amount_foreign` | DECIMAL(18,2) | no | — | — | — |  |
| `bank_rate` | DECIMAL(18,6) | no | — | — | — |  |
| `amount_bdt` | DECIMAL(18,2) | no | — | — | — | amount_foreign x bank_rate, rounded |
| `money_account_id` | BIGINT UNSIGNED | no | — | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Debited from |
| `margin_applied` | DECIMAL(18,2) | no | 0 | — | — |  |
| `bank_reference` | VARCHAR(60) | yes | NULL | — | — |  |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| posted \| reversed |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `financed_by` | VARCHAR(30) | no | 'own' | — | — | enum: own \| pad \| ltr. own: from money_account_id; pad/ltr: the bank pays and an lc_loans row records the loan (P16 LC finance) |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (journal_entry_id)
- Index (company_id)
- Index (letter_of_credit_id)
- Index (lc_shipment_id)
- Index (purchase_bill_id)
- Index (money_account_id)
- Index (created_by)
- Index (updated_by)
- **Check** `amount_foreign > 0`
- **Check** `bank_rate > 0`
- **Check** `margin_applied >= 0`
- **Check** `payment_kind IN ('sight_payment', 'usance_acceptance', 'usance_settlement')`
- **Check** `status IN ('draft', 'posted', 'reversed')`
- **Check** `financed_by IN ('own', 'pad', 'ltr')`

**Relationships:**
- `letter_of_credit_id` → `letters_of_credit`: one-to-many
- `lc_shipment_id` → `lc_shipments`: one-to-many (optional)
- `purchase_bill_id` → `purchase_bills`: one-to-many (optional)
- `money_account_id` → `money_accounts`: one-to-many
- `journal_entry_id` → `journal_entries`: one-to-one (optional)

#### `bank_facilities`

**Purpose:** Credit lines a bank grants the company for imports: LC limit and loan (PAD/LTR) limit, with the default loan terms.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `money_account_id` | BIGINT UNSIGNED | no | — | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | The bank (a bank-type money account) |
| `lc_limit` | DECIMAL(18,2) | no | 0 | — | — | 0 = no LC limit set |
| `loan_limit` | DECIMAL(18,2) | no | 0 | — | — | PAD and LTR together; 0 = no limit set |
| `limit_action` | VARCHAR(30) | no | 'warn' | — | — | enum: warn \| block. What an LC submit or a financed payment over the limit does |
| `interest_rate_pct` | DECIMAL(7,4) | no | 0 | — | — | Default annual rate for new loans |
| `day_count` | VARCHAR(30) | no | '360' | — | — | enum: 360 \| 365 |
| `loan_tenor_days` | SMALLINT UNSIGNED | no | 90 | — | — |  |
| `notes` | VARCHAR(255) | yes | NULL | — | — |  |
| `is_active` | BOOLEAN | no | 1 | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, money_account_id)
- Index (money_account_id)
- Index (created_by)
- Index (updated_by)
- **Check** `lc_limit >= 0`
- **Check** `loan_limit >= 0`
- **Check** `interest_rate_pct >= 0`
- **Check** `loan_tenor_days > 0`
- **Check** `limit_action IN ('warn', 'block')`
- **Check** `day_count IN ('360', '365')`

**Relationships:**
- `money_account_id` → `money_accounts`: one-to-many

#### `lc_loans`

**Purpose:** PAD or LTR loan: the bank paid the supplier for an LC and the company repays it with interest.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `letter_of_credit_id` | BIGINT UNSIGNED | no | — | FK → `letters_of_credit.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lc_payment_id` | BIGINT UNSIGNED | no | — | FK → `lc_payments.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT | The financed payment |
| `money_account_id` | BIGINT UNSIGNED | no | — | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | The lending bank |
| `loan_number` | VARCHAR(40) | no | — | — | — | <LC number>/L<n> |
| `loan_kind` | VARCHAR(30) | no | 'pad' | — | — | enum: pad \| ltr. PAD when the bank pays against documents; converted to LTR on agreed terms |
| `principal` | DECIMAL(18,2) | no | — | — | — |  |
| `start_date` | DATE | no | — | — | — |  |
| `due_date` | DATE | no | — | — | — |  |
| `interest_rate_pct` | DECIMAL(7,4) | no | — | — | — |  |
| `day_count` | VARCHAR(30) | no | '360' | — | — | enum: 360 \| 365 |
| `interest_from` | DATE | no | — | — | — | Interest is due from this date on the outstanding principal (start, then the last repayment or accrual) |
| `converted_on` | DATE | yes | NULL | — | — |  |
| `status` | VARCHAR(30) | no | 'open' | — | — | enum: open \| repaid \| reversed |
| `notes` | VARCHAR(255) | yes | NULL | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, loan_number)
- **Unique** (lc_payment_id)
- Index (company_id, status, due_date)
- Index (letter_of_credit_id)
- Index (money_account_id)
- Index (created_by)
- Index (updated_by)
- **Check** `principal > 0`
- **Check** `interest_rate_pct >= 0`
- **Check** `due_date >= start_date`
- **Check** `loan_kind IN ('pad', 'ltr')`
- **Check** `day_count IN ('360', '365')`
- **Check** `status IN ('open', 'repaid', 'reversed')`

**Relationships:**
- `letter_of_credit_id` → `letters_of_credit`: one-to-many
- `lc_payment_id` → `lc_payments`: one-to-one
- `money_account_id` → `money_accounts`: one-to-many

#### `lc_loan_repayments`

**Purpose:** A repayment of a PAD/LTR loan: principal and the interest due to that date.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `lc_loan_id` | BIGINT UNSIGNED | no | — | FK → `lc_loans.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `repayment_date` | DATE | no | — | — | — |  |
| `principal_amount` | DECIMAL(18,2) | no | 0 | — | — |  |
| `interest_amount` | DECIMAL(18,2) | no | 0 | — | — | Interest for days since interest_from (to 6601) |
| `accrued_cleared` | DECIMAL(18,2) | no | 0 | — | — | Interest accrued at month ends and paid now (from 2304) |
| `interest_from` | DATE | no | — | — | — |  |
| `interest_days` | SMALLINT UNSIGNED | no | 0 | — | — |  |
| `money_account_id` | BIGINT UNSIGNED | no | — | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Paid from |
| `reference` | VARCHAR(60) | yes | NULL | — | — |  |
| `status` | VARCHAR(30) | no | 'posted' | — | — | enum: posted \| reversed |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (journal_entry_id)
- Index (company_id)
- Index (lc_loan_id, status)
- Index (money_account_id)
- Index (created_by)
- Index (updated_by)
- **Check** `principal_amount >= 0`
- **Check** `interest_amount >= 0`
- **Check** `accrued_cleared >= 0`
- **Check** `principal_amount + interest_amount + accrued_cleared > 0`
- **Check** `status IN ('posted', 'reversed')`

**Relationships:**
- `lc_loan_id` → `lc_loans`: one-to-many
- `money_account_id` → `money_accounts`: one-to-many
- `journal_entry_id` → `journal_entries`: one-to-one (optional)

#### `lc_loan_accruals`

**Purpose:** Month-end interest accrued on an open loan (Dr interest expense / Cr interest payable), cleared by the next repayment.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `lc_loan_id` | BIGINT UNSIGNED | no | — | FK → `lc_loans.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `accrual_date` | DATE | no | — | — | — |  |
| `interest_from` | DATE | no | — | — | — |  |
| `days` | SMALLINT UNSIGNED | no | — | — | — |  |
| `amount` | DECIMAL(18,2) | no | — | — | — |  |
| `status` | VARCHAR(30) | no | 'posted' | — | — | enum: posted \| paid \| reversed |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (lc_loan_id, accrual_date)
- **Unique** (journal_entry_id)
- Index (company_id)
- Index (created_by)
- Index (updated_by)
- **Check** `amount >= 0`
- **Check** `status IN ('posted', 'paid', 'reversed')`

**Relationships:**
- `lc_loan_id` → `lc_loans`: one-to-many
- `journal_entry_id` → `journal_entries`: one-to-one (optional)

#### `fx_revaluations`

**Purpose:** Period-end revaluation of open foreign-currency items at closing rates; reversed automatically the next day.  
**Flags:** tenant-scoped  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `revaluation_date` | DATE | no | — | — | — |  |
| `reversal_date` | DATE | no | — | — | — |  |
| `rates` | JSON | no | — | — | — | {currency: closing rate} |
| `total_difference` | DECIMAL(18,2) | no | — | — | — | Signed: + loss, - gain |
| `status` | VARCHAR(30) | no | 'posted' | — | — | enum: posted \| reversed |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `reversal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `note` | VARCHAR(255) | yes | NULL | — | — |  |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (journal_entry_id)
- **Unique** (reversal_entry_id)
- Index (company_id, revaluation_date)
- Index (created_by)
- Index (updated_by)
- **Check** `status IN ('posted', 'reversed')`

**Relationships:**
- `journal_entry_id` → `journal_entries`: one-to-one (optional)
- `reversal_entry_id` → `journal_entries`: one-to-one (optional)

#### `fx_revaluation_lines`

**Purpose:** One revalued item: an open foreign purchase bill or an open usance acceptance.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `fx_revaluation_id` | BIGINT UNSIGNED | no | — | FK → `fx_revaluations.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `source` | VARCHAR(30) | no | — | — | — | enum: purchase_bill \| lc_acceptance |
| `purchase_bill_id` | BIGINT UNSIGNED | yes | NULL | FK → `purchase_bills.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `letter_of_credit_id` | BIGINT UNSIGNED | yes | NULL | FK → `letters_of_credit.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `party_id` | BIGINT UNSIGNED | yes | NULL | FK → `parties.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `currency_code` | CHAR(3) | no | — | FK → `currencies.code` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `foreign_outstanding` | DECIMAL(18,2) | no | — | — | — |  |
| `book_rate` | DECIMAL(18,6) | no | — | — | — |  |
| `closing_rate` | DECIMAL(18,6) | no | — | — | — |  |
| `difference` | DECIMAL(18,2) | no | — | — | — | foreign_outstanding x (closing - book), signed: + loss, - gain |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- Index (fx_revaluation_id)
- Index (purchase_bill_id)
- Index (letter_of_credit_id)
- Index (party_id)
- Index (currency_code)
- **Check** `source IN ('purchase_bill', 'lc_acceptance')`

**Relationships:**
- `fx_revaluation_id` → `fx_revaluations`: one-to-many
- `purchase_bill_id` → `purchase_bills`: one-to-many (optional)
- `letter_of_credit_id` → `letters_of_credit`: one-to-many (optional)
- `party_id` → `parties`: one-to-many (optional)
- `currency_code` → `currencies`: one-to-many

### 6.10 Payroll


#### `employees`

**Purpose:** A person the company pays a salary (PEP-520). Monthly gross = basic + house rent + medical + conveyance.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `code` | VARCHAR(20) | no | — | — | — | EMP-0001, from the employee number series |
| `name` | VARCHAR(150) | no | — | — | — |  |
| `designation` | VARCHAR(80) | yes | NULL | — | — |  |
| `department` | VARCHAR(80) | yes | NULL | — | — |  |
| `mobile` | VARCHAR(20) | yes | NULL | — | — |  |
| `email` | VARCHAR(190) | yes | NULL | — | — |  |
| `national_id` | VARCHAR(30) | yes | NULL | — | — |  |
| `joining_date` | DATE | no | — | — | — |  |
| `basic_salary` | DECIMAL(18,2) | no | — | — | — |  |
| `house_rent` | DECIMAL(18,2) | no | 0 | — | — |  |
| `medical` | DECIMAL(18,2) | no | 0 | — | — |  |
| `conveyance` | DECIMAL(18,2) | no | 0 | — | — |  |
| `pay_method` | VARCHAR(30) | no | 'cash' | — | — | enum: cash \| bank \| mobile |
| `bank_name` | VARCHAR(120) | yes | NULL | — | — |  |
| `account_no` | VARCHAR(40) | yes | NULL | — | — |  |
| `status` | VARCHAR(30) | no | 'active' | — | — | enum: active \| left |
| `left_on` | DATE | yes | NULL | — | — |  |
| `notes` | VARCHAR(500) | yes | NULL | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (company_id, code)
- Index (company_id, status)
- Index (created_by)
- Index (updated_by)
- **Check** `basic_salary >= 0`
- **Check** `house_rent >= 0`
- **Check** `medical >= 0`
- **Check** `conveyance >= 0`
- **Check** `pay_method IN ('cash', 'bank', 'mobile')`
- **Check** `status IN ('active', 'left')`

#### `payroll_runs`

**Purpose:** A salary sheet for one month (PEP-521): draft while it is prepared, approved when posted (Dr salaries_expense / Cr salaries_payable), cancelled by reversal.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `kind` | VARCHAR(30) | no | 'salary' | — | — | enum: salary \| bonus. bonus: festival bonus sheets (PEP-524) |
| `period_month` | DATE | no | — | — | — | First day of the month paid |
| `pay_date` | DATE | no | — | — | — | Date of the salary entry; the month end by default |
| `status` | VARCHAR(30) | no | 'draft' | — | — | enum: draft \| approved \| cancelled |
| `employees_count` | SMALLINT UNSIGNED | no | 0 | — | — |  |
| `total_gross` | DECIMAL(18,2) | no | 0 | — | — |  |
| `total_deductions` | DECIMAL(18,2) | no | 0 | — | — |  |
| `total_net` | DECIMAL(18,2) | no | 0 | — | — |  |
| `notes` | VARCHAR(500) | yes | NULL | — | — |  |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `reversal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `approved_at` | DATETIME | yes | NULL | — | — |  |
| `approved_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `cancelled_at` | DATETIME | yes | NULL | — | — |  |
| `cancel_reason` | VARCHAR(255) | yes | NULL | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (journal_entry_id)
- **Unique** (reversal_entry_id)
- Index (company_id, kind, period_month)
- Index (company_id, status)
- Index (approved_by)
- Index (created_by)
- Index (updated_by)
- **Check** `total_gross >= 0`
- **Check** `total_net >= 0`
- **Check** `kind IN ('salary', 'bonus')`
- **Check** `status IN ('draft', 'approved', 'cancelled')`

**Relationships:**
- `journal_entry_id` → `journal_entries`: one-to-one (optional)
- `reversal_entry_id` → `journal_entries`: one-to-one (optional)
- `approved_by` → `users`: one-to-many (optional)

#### `payroll_lines`

**Purpose:** One employee on a salary sheet (PEP-521): the salary structure for the days paid, plus overtime and other earnings, less deductions and advance recovery.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `payroll_run_id` | BIGINT UNSIGNED | no | — | FK → `payroll_runs.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `employee_id` | BIGINT UNSIGNED | no | — | FK → `employees.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `employee_code` | VARCHAR(20) | no | — | — | — |  |
| `employee_name` | VARCHAR(150) | no | — | — | — |  |
| `designation` | VARCHAR(80) | yes | NULL | — | — |  |
| `days_in_month` | TINYINT UNSIGNED | no | — | — | — |  |
| `days_paid` | TINYINT UNSIGNED | no | — | — | — | Fewer when they joined or left in the month |
| `basic_salary` | DECIMAL(18,2) | no | — | — | — |  |
| `house_rent` | DECIMAL(18,2) | no | 0 | — | — |  |
| `medical` | DECIMAL(18,2) | no | 0 | — | — |  |
| `conveyance` | DECIMAL(18,2) | no | 0 | — | — |  |
| `overtime` | DECIMAL(18,2) | no | 0 | — | — |  |
| `other_earnings` | DECIMAL(18,2) | no | 0 | — | — | Commission, incentive, arrears |
| `deductions` | DECIMAL(18,2) | no | 0 | — | — | Absence, fines, other |
| `advance_recovery` | DECIMAL(18,2) | no | 0 | — | — | Staff advance taken back this month (PEP-523) |
| `gross` | DECIMAL(18,2) | no | — | — | — |  |
| `net` | DECIMAL(18,2) | no | — | — | — |  |
| `paid_amount` | DECIMAL(18,2) | no | 0 | — | — | Paid so far (PEP-522) |
| `note` | VARCHAR(255) | yes | NULL | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (payroll_run_id, employee_id)
- Index (employee_id)
- **Check** `net >= 0`
- **Check** `deductions >= 0`
- **Check** `overtime >= 0`
- **Check** `other_earnings >= 0`

**Relationships:**
- `payroll_run_id` → `payroll_runs`: one-to-many
- `employee_id` → `employees`: one-to-many

#### `payroll_payments`

**Purpose:** Salaries paid from one money account on one day against an approved sheet (PEP-522): Dr salaries_payable / Cr the account; reversed by a mirror entry.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `payroll_run_id` | BIGINT UNSIGNED | no | — | FK → `payroll_runs.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `money_account_id` | BIGINT UNSIGNED | no | — | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `paid_on` | DATE | no | — | — | — |  |
| `amount` | DECIMAL(18,2) | no | — | — | — |  |
| `employees_count` | SMALLINT UNSIGNED | no | — | — | — |  |
| `reference` | VARCHAR(60) | yes | NULL | — | — | Cheque, transfer or bKash reference |
| `status` | VARCHAR(30) | no | 'posted' | — | — | enum: posted \| reversed |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT | Set in the same transaction as the payment |
| `reversal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `reversed_at` | DATETIME | yes | NULL | — | — |  |
| `reverse_reason` | VARCHAR(255) | yes | NULL | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (journal_entry_id)
- **Unique** (reversal_entry_id)
- Index (company_id, payroll_run_id)
- Index (payroll_run_id)
- Index (money_account_id)
- Index (created_by)
- Index (updated_by)
- **Check** `amount > 0`
- **Check** `status IN ('posted', 'reversed')`

**Relationships:**
- `payroll_run_id` → `payroll_runs`: one-to-many
- `money_account_id` → `money_accounts`: one-to-many
- `journal_entry_id` → `journal_entries`: one-to-one (optional)
- `reversal_entry_id` → `journal_entries`: one-to-one (optional)

#### `payroll_payment_lines`

**Purpose:** How much of a salary payment went to each employee (PEP-522).  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `payroll_payment_id` | BIGINT UNSIGNED | no | — | FK → `payroll_payments.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `payroll_line_id` | BIGINT UNSIGNED | no | — | FK → `payroll_lines.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `amount` | DECIMAL(18,2) | no | — | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (payroll_payment_id, payroll_line_id)
- Index (payroll_line_id)
- **Check** `amount > 0`

**Relationships:**
- `payroll_payment_id` → `payroll_payments`: one-to-many
- `payroll_line_id` → `payroll_lines`: one-to-many

#### `staff_advances`

**Purpose:** Money given to an employee before payday (PEP-523): Dr staff_advances / Cr the money account; recovered from salary sheets, an instalment a month.  
**Flags:** tenant-scoped, optimistic lock  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `company_id` | BIGINT UNSIGNED | no | — | FK → `companies.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | Tenant owner. Every query is scoped by it. |
| `employee_id` | BIGINT UNSIGNED | no | — | FK → `employees.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `money_account_id` | BIGINT UNSIGNED | no | — | FK → `money_accounts.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `given_on` | DATE | no | — | — | — |  |
| `amount` | DECIMAL(18,2) | no | — | — | — |  |
| `instalment` | DECIMAL(18,2) | no | — | — | — | Taken back each month |
| `recovered` | DECIMAL(18,2) | no | 0 | — | — | Taken back by approved salary sheets so far |
| `status` | VARCHAR(30) | no | 'open' | — | — | enum: open \| settled \| reversed |
| `reference` | VARCHAR(60) | yes | NULL | — | — |  |
| `notes` | VARCHAR(255) | yes | NULL | — | — |  |
| `journal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT | Set in the same transaction as the advance |
| `reversal_entry_id` | BIGINT UNSIGNED | yes | NULL | FK → `journal_entries.id` · UQ | ON DELETE RESTRICT / ON UPDATE RESTRICT |  |
| `reversed_at` | DATETIME | yes | NULL | — | — |  |
| `reverse_reason` | VARCHAR(255) | yes | NULL | — | — |  |
| `lock_version` | INT UNSIGNED | no | 1 | — | — | Optimistic concurrency counter; incremented on every update (If-Match) |
| `created_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who created the row |
| `updated_by` | BIGINT UNSIGNED | yes | NULL | FK → `users.id` | ON DELETE RESTRICT / ON UPDATE RESTRICT | User who last changed the row |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (journal_entry_id)
- **Unique** (reversal_entry_id)
- Index (company_id, employee_id, status)
- Index (employee_id)
- Index (money_account_id)
- Index (created_by)
- Index (updated_by)
- **Check** `amount > 0`
- **Check** `instalment > 0`
- **Check** `recovered >= 0`
- **Check** `recovered <= amount`
- **Check** `status IN ('open', 'settled', 'reversed')`

**Relationships:**
- `employee_id` → `employees`: one-to-many
- `money_account_id` → `money_accounts`: one-to-many
- `journal_entry_id` → `journal_entries`: one-to-one (optional)
- `reversal_entry_id` → `journal_entries`: one-to-one (optional)

#### `staff_advance_recoveries`

**Purpose:** Which advance a salary sheet line took back, and how much (PEP-523); removed when the sheet is cancelled.  
**Flags:** —  
**Primary key:** (id)

| Column | Type | Null | Default | Keys | FK rule | Meaning / rules |
|---|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | no | — | PK | — | Primary key, auto-increment |
| `staff_advance_id` | BIGINT UNSIGNED | no | — | FK → `staff_advances.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `payroll_line_id` | BIGINT UNSIGNED | no | — | FK → `payroll_lines.id` | ON DELETE CASCADE / ON UPDATE RESTRICT |  |
| `amount` | DECIMAL(18,2) | no | — | — | — |  |
| `created_at` | DATETIME | yes | NULL | — | — | Set by Laravel |
| `updated_at` | DATETIME | yes | NULL | — | — | Set by Laravel |

- **Unique** (staff_advance_id, payroll_line_id)
- Index (payroll_line_id)
- **Check** `amount > 0`

**Relationships:**
- `staff_advance_id` → `staff_advances`: one-to-many
- `payroll_line_id` → `payroll_lines`: one-to-many

_Total: 105 application tables._


## 7. Relationship matrix

Every foreign key except the uniform `company_id`, `created_by` and `updated_by` columns (on all tenant tables: many rows to one company/user, RESTRICT and SET NULL respectively).

| # | Child table | FK column | Parent table | Cardinality (parent : child) | Required | On delete |
|---|---|---|---|---|---|---|
| 1 | `companies` | `base_currency_code` | `currencies` | one-to-many | yes | RESTRICT |
| 2 | `fiscal_years` | `closed_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 3 | `accounting_periods` | `fiscal_year_id` | `fiscal_years` | one-to-many | yes | CASCADE |
| 4 | `accounting_periods` | `locked_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 5 | `role_permissions` | `role_id` | `roles` | many-to-many (via junction) | yes | CASCADE |
| 6 | `role_permissions` | `permission_id` | `permissions` | many-to-many (via junction) | yes | CASCADE |
| 7 | `company_users` | `user_id` | `users` | many-to-many (via junction) | yes | CASCADE |
| 8 | `company_users` | `role_id` | `roles` | one-to-many | yes | RESTRICT |
| 9 | `company_users` | `deactivated_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 10 | `company_user_branches` | `company_user_id` | `company_users` | many-to-many (via junction) | yes | CASCADE |
| 11 | `company_user_branches` | `branch_id` | `branches` | many-to-many (via junction) | yes | RESTRICT |
| 12 | `user_invitations` | `role_id` | `roles` | one-to-many | yes | RESTRICT |
| 13 | `support_access_grants` | `user_id` | `users` | one-to-many | yes | RESTRICT |
| 14 | `announcement_dismissals` | `announcement_id` | `announcements` | one-to-many | yes | CASCADE |
| 15 | `announcement_dismissals` | `user_id` | `users` | one-to-many | yes | CASCADE |
| 16 | `user_invitation_branches` | `user_invitation_id` | `user_invitations` | many-to-many (via junction) | yes | CASCADE |
| 17 | `user_invitation_branches` | `branch_id` | `branches` | many-to-many (via junction) | yes | RESTRICT |
| 18 | `user_sessions` | `user_id` | `users` | one-to-many | yes | CASCADE |
| 19 | `user_sessions` | `replaced_by_id` | `user_sessions` | one-to-many (optional) | no | SET NULL |
| 20 | `password_reset_tokens` | `user_id` | `users` | one-to-many | yes | CASCADE |
| 21 | `user_preferences` | `user_id` | `users` | one-to-one | yes | CASCADE |
| 22 | `user_preferences` | `last_company_id` | `companies` | one-to-many (optional) | no | SET NULL |
| 23 | `account_groups` | `parent_id` | `account_groups` | one-to-many (optional) | no | RESTRICT |
| 24 | `tax_rules` | `ledger_id` | `ledgers` | one-to-many | yes | RESTRICT |
| 25 | `ledgers` | `account_group_id` | `account_groups` | one-to-many | yes | RESTRICT |
| 26 | `account_mappings` | `ledger_id` | `ledgers` | one-to-many (optional) | no | RESTRICT |
| 27 | `account_mappings` | `account_group_id` | `account_groups` | one-to-many (optional) | no | RESTRICT |
| 28 | `number_sequences` | `fiscal_year_id` | `fiscal_years` | one-to-many (optional) | no | RESTRICT |
| 29 | `company_settings` | `default_warehouse_id` | `warehouses` | one-to-many (optional) | no | SET NULL |
| 30 | `company_settings` | `default_payment_term_id` | `payment_terms` | one-to-many (optional) | no | SET NULL |
| 31 | `notification_preferences` | `user_id` | `users` | one-to-many | yes | CASCADE |
| 32 | `notifications` | `user_id` | `users` | one-to-many | yes | CASCADE |
| 33 | `audit_logs` | `user_id` | `users` | one-to-many (optional) | no | RESTRICT |
| 34 | `idempotency_keys` | `user_id` | `users` | one-to-many | yes | CASCADE |
| 35 | `approval_requests` | `requested_by` | `users` | one-to-many | yes | RESTRICT |
| 36 | `approval_requests` | `decided_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 37 | `parties` | `party_group_id` | `party_groups` | one-to-many (optional) | no | SET NULL |
| 38 | `parties` | `default_currency_code` | `currencies` | one-to-many | yes | RESTRICT |
| 39 | `parties` | `payment_term_id` | `payment_terms` | one-to-many (optional) | no | SET NULL |
| 40 | `parties` | `default_purchase_ledger_id` | `ledgers` | one-to-many (optional) | no | SET NULL |
| 41 | `parties` | `ledger_id` | `ledgers` | one-to-one | yes | RESTRICT |
| 42 | `payment_reminders` | `party_id` | `parties` | one-to-many | yes | CASCADE |
| 43 | `payment_reminders` | `sent_by` | `users` | one-to-many (optional) | no | SET NULL |
| 44 | `party_bank_accounts` | `party_id` | `parties` | one-to-many | yes | CASCADE |
| 45 | `stock_groups` | `parent_id` | `stock_groups` | one-to-many (optional) | no | RESTRICT |
| 46 | `product_categories` | `parent_id` | `product_categories` | one-to-many (optional) | no | RESTRICT |
| 47 | `product_categories` | `default_unit_id` | `units` | one-to-many (optional) | no | SET NULL |
| 48 | `product_categories` | `default_stock_group_id` | `stock_groups` | one-to-many (optional) | no | SET NULL |
| 49 | `warehouses` | `branch_id` | `branches` | one-to-many | yes | RESTRICT |
| 50 | `warehouses` | `manager_user_id` | `users` | one-to-many (optional) | no | RESTRICT |
| 51 | `warehouses` | `inventory_ledger_id` | `ledgers` | one-to-many | yes | RESTRICT |
| 52 | `products` | `category_id` | `product_categories` | one-to-many (optional) | no | SET NULL |
| 53 | `products` | `stock_group_id` | `stock_groups` | one-to-many (optional) | no | SET NULL |
| 54 | `products` | `unit_id` | `units` | one-to-many | yes | RESTRICT |
| 55 | `products` | `tax_rule_id` | `tax_rules` | one-to-many (optional) | no | SET NULL |
| 56 | `products` | `income_ledger_id` | `ledgers` | one-to-many | yes | RESTRICT |
| 57 | `products` | `expense_ledger_id` | `ledgers` | one-to-many (optional) | no | RESTRICT |
| 58 | `products` | `preferred_supplier_id` | `parties` | one-to-many (optional) | no | SET NULL |
| 59 | `product_units` | `product_id` | `products` | one-to-many | yes | CASCADE |
| 60 | `product_units` | `unit_id` | `units` | one-to-many | yes | RESTRICT |
| 61 | `product_warehouse_settings` | `product_id` | `products` | one-to-many | yes | CASCADE |
| 62 | `product_warehouse_settings` | `warehouse_id` | `warehouses` | one-to-many | yes | CASCADE |
| 63 | `stock_balances` | `product_id` | `products` | one-to-many | yes | RESTRICT |
| 64 | `stock_balances` | `warehouse_id` | `warehouses` | one-to-many | yes | RESTRICT |
| 65 | `stock_movements` | `product_id` | `products` | one-to-many | yes | RESTRICT |
| 66 | `stock_movements` | `warehouse_id` | `warehouses` | one-to-many | yes | RESTRICT |
| 67 | `stock_movements` | `journal_entry_id` | `journal_entries` | one-to-many (optional) | no | RESTRICT |
| 68 | `stock_movements` | `reverses_movement_id` | `stock_movements` | one-to-many (optional) | no | RESTRICT |
| 69 | `stock_adjustments` | `warehouse_id` | `warehouses` | one-to-many | yes | RESTRICT |
| 70 | `stock_adjustments` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 71 | `stock_adjustments` | `posted_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 72 | `stock_adjustment_lines` | `stock_adjustment_id` | `stock_adjustments` | one-to-many | yes | CASCADE |
| 73 | `stock_adjustment_lines` | `product_id` | `products` | one-to-many | yes | RESTRICT |
| 74 | `stock_transfers` | `from_warehouse_id` | `warehouses` | one-to-many | yes | RESTRICT |
| 75 | `stock_transfers` | `to_warehouse_id` | `warehouses` | one-to-many | yes | RESTRICT |
| 76 | `stock_transfers` | `dispatch_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 77 | `stock_transfers` | `receive_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 78 | `stock_transfer_lines` | `stock_transfer_id` | `stock_transfers` | one-to-many | yes | CASCADE |
| 79 | `stock_transfer_lines` | `product_id` | `products` | one-to-many | yes | RESTRICT |
| 80 | `journal_entries` | `branch_id` | `branches` | one-to-many (optional) | no | RESTRICT |
| 81 | `journal_entries` | `fiscal_year_id` | `fiscal_years` | one-to-many | yes | RESTRICT |
| 82 | `journal_entries` | `accounting_period_id` | `accounting_periods` | one-to-many | yes | RESTRICT |
| 83 | `journal_entries` | `reverses_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 84 | `journal_entries` | `submitted_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 85 | `journal_entries` | `approved_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 86 | `journal_entries` | `posted_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 87 | `journal_lines` | `journal_entry_id` | `journal_entries` | one-to-many | yes | CASCADE |
| 88 | `journal_lines` | `ledger_id` | `ledgers` | one-to-many | yes | RESTRICT |
| 89 | `journal_lines` | `tax_rule_id` | `tax_rules` | one-to-many (optional) | no | RESTRICT |
| 90 | `journal_lines` | `foreign_currency_code` | `currencies` | one-to-many (optional) | no | RESTRICT |
| 91 | `journal_lines` | `warehouse_id` | `warehouses` | one-to-many (optional) | no | RESTRICT |
| 92 | `journal_lines` | `letter_of_credit_id` | `letters_of_credit` | one-to-many (optional) | no | RESTRICT |
| 93 | `bill_allocations` | `journal_line_id` | `journal_lines` | one-to-many | yes | RESTRICT |
| 94 | `bill_allocations` | `sales_invoice_id` | `sales_invoices` | one-to-many (optional) | no | RESTRICT |
| 95 | `bill_allocations` | `purchase_bill_id` | `purchase_bills` | one-to-many (optional) | no | RESTRICT |
| 96 | `money_accounts` | `ledger_id` | `ledgers` | one-to-one | yes | RESTRICT |
| 97 | `money_accounts` | `currency_code` | `currencies` | one-to-many | yes | RESTRICT |
| 98 | `money_accounts` | `custodian_user_id` | `users` | one-to-many (optional) | no | RESTRICT |
| 99 | `payment_details` | `journal_entry_id` | `journal_entries` | one-to-one | yes | CASCADE |
| 100 | `payment_details` | `party_id` | `parties` | one-to-many (optional) | no | RESTRICT |
| 101 | `payment_details` | `money_account_id` | `money_accounts` | one-to-many | yes | RESTRICT |
| 102 | `payment_details` | `counter_money_account_id` | `money_accounts` | one-to-many (optional) | no | RESTRICT |
| 103 | `ie_categories` | `ledger_id` | `ledgers` | one-to-one | yes | RESTRICT |
| 104 | `recurring_templates` | `last_entry_id` | `journal_entries` | one-to-many (optional) | no | SET NULL |
| 105 | `cash_counts` | `money_account_id` | `money_accounts` | one-to-many | yes | RESTRICT |
| 106 | `cash_counts` | `counted_by` | `users` | one-to-many | yes | RESTRICT |
| 107 | `cash_counts` | `adjustment_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 108 | `cash_count_denominations` | `cash_count_id` | `cash_counts` | one-to-many | yes | CASCADE |
| 109 | `bank_reconciliations` | `money_account_id` | `money_accounts` | one-to-many | yes | RESTRICT |
| 110 | `bank_reconciliations` | `finished_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 111 | `bank_statement_imports` | `money_account_id` | `money_accounts` | one-to-many | yes | RESTRICT |
| 112 | `bank_statement_lines` | `bank_statement_import_id` | `bank_statement_imports` | one-to-many | yes | CASCADE |
| 113 | `bank_statement_lines` | `money_account_id` | `money_accounts` | one-to-many | yes | RESTRICT |
| 114 | `bank_statement_lines` | `matched_journal_line_id` | `journal_lines` | one-to-one (optional) | no | RESTRICT |
| 115 | `bank_statement_lines` | `paired_line_id` | `bank_statement_lines` | one-to-many (optional) | no | RESTRICT |
| 116 | `bank_statement_lines` | `bank_reconciliation_id` | `bank_reconciliations` | one-to-many (optional) | no | RESTRICT |
| 117 | `bank_statement_lines` | `matched_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 118 | `quotations` | `branch_id` | `branches` | one-to-many | yes | RESTRICT |
| 119 | `quotations` | `party_id` | `parties` | one-to-many | yes | RESTRICT |
| 120 | `quotations` | `warehouse_id` | `warehouses` | one-to-many (optional) | no | RESTRICT |
| 121 | `quotations` | `payment_term_id` | `payment_terms` | one-to-many (optional) | no | RESTRICT |
| 122 | `quotation_lines` | `quotation_id` | `quotations` | one-to-many | yes | CASCADE |
| 123 | `quotation_lines` | `product_id` | `products` | one-to-many | yes | RESTRICT |
| 124 | `quotation_lines` | `unit_id` | `units` | one-to-many (optional) | no | RESTRICT |
| 125 | `quotation_lines` | `tax_rule_id` | `tax_rules` | one-to-many (optional) | no | RESTRICT |
| 126 | `sales_invoices` | `branch_id` | `branches` | one-to-many | yes | RESTRICT |
| 127 | `sales_invoices` | `party_id` | `parties` | one-to-many | yes | RESTRICT |
| 128 | `sales_invoices` | `payment_term_id` | `payment_terms` | one-to-many (optional) | no | RESTRICT |
| 129 | `sales_invoices` | `warehouse_id` | `warehouses` | one-to-many | yes | RESTRICT |
| 130 | `sales_invoices` | `quotation_id` | `quotations` | one-to-many (optional) | no | RESTRICT |
| 131 | `sales_invoices` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 132 | `sales_invoices` | `cancellation_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 133 | `sales_invoices` | `cancelled_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 134 | `sales_invoices` | `posted_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 135 | `sales_invoice_lines` | `sales_invoice_id` | `sales_invoices` | one-to-many | yes | CASCADE |
| 136 | `sales_invoice_lines` | `product_id` | `products` | one-to-many | yes | RESTRICT |
| 137 | `sales_invoice_lines` | `unit_id` | `units` | one-to-many (optional) | no | RESTRICT |
| 138 | `sales_invoice_lines` | `tax_rule_id` | `tax_rules` | one-to-many (optional) | no | RESTRICT |
| 139 | `sales_invoice_lines` | `income_ledger_id` | `ledgers` | one-to-many | yes | RESTRICT |
| 140 | `recurring_invoices` | `source_invoice_id` | `sales_invoices` | one-to-many (optional) | no | SET NULL |
| 141 | `recurring_invoices` | `party_id` | `parties` | one-to-many | yes | RESTRICT |
| 142 | `recurring_invoices` | `last_invoice_id` | `sales_invoices` | one-to-many (optional) | no | SET NULL |
| 143 | `sales_returns` | `branch_id` | `branches` | one-to-many | yes | RESTRICT |
| 144 | `sales_returns` | `party_id` | `parties` | one-to-many | yes | RESTRICT |
| 145 | `sales_returns` | `sales_invoice_id` | `sales_invoices` | one-to-many | yes | RESTRICT |
| 146 | `sales_returns` | `warehouse_id` | `warehouses` | one-to-many | yes | RESTRICT |
| 147 | `sales_returns` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 148 | `sales_return_lines` | `sales_return_id` | `sales_returns` | one-to-many | yes | CASCADE |
| 149 | `sales_return_lines` | `sales_invoice_line_id` | `sales_invoice_lines` | one-to-many | yes | RESTRICT |
| 150 | `sales_return_lines` | `product_id` | `products` | one-to-many | yes | RESTRICT |
| 151 | `credit_notes` | `branch_id` | `branches` | one-to-many | yes | RESTRICT |
| 152 | `credit_notes` | `party_id` | `parties` | one-to-many | yes | RESTRICT |
| 153 | `credit_notes` | `sales_return_id` | `sales_returns` | one-to-one (optional) | no | RESTRICT |
| 154 | `credit_notes` | `sales_invoice_id` | `sales_invoices` | one-to-many (optional) | no | RESTRICT |
| 155 | `credit_notes` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 156 | `purchase_orders` | `branch_id` | `branches` | one-to-many | yes | RESTRICT |
| 157 | `purchase_orders` | `party_id` | `parties` | one-to-many | yes | RESTRICT |
| 158 | `purchase_orders` | `warehouse_id` | `warehouses` | one-to-many | yes | RESTRICT |
| 159 | `purchase_orders` | `payment_term_id` | `payment_terms` | one-to-many (optional) | no | RESTRICT |
| 160 | `purchase_orders` | `currency_code` | `currencies` | one-to-many | yes | RESTRICT |
| 161 | `purchase_order_lines` | `purchase_order_id` | `purchase_orders` | one-to-many | yes | CASCADE |
| 162 | `purchase_order_lines` | `product_id` | `products` | one-to-many | yes | RESTRICT |
| 163 | `purchase_order_lines` | `unit_id` | `units` | one-to-many (optional) | no | RESTRICT |
| 164 | `purchase_order_lines` | `tax_rule_id` | `tax_rules` | one-to-many (optional) | no | RESTRICT |
| 165 | `letters_of_credit` | `branch_id` | `branches` | one-to-many | yes | RESTRICT |
| 166 | `letters_of_credit` | `party_id` | `parties` | one-to-many | yes | RESTRICT |
| 167 | `letters_of_credit` | `purchase_order_id` | `purchase_orders` | one-to-many (optional) | no | RESTRICT |
| 168 | `letters_of_credit` | `currency_code` | `currencies` | one-to-many | yes | RESTRICT |
| 169 | `letters_of_credit` | `issuing_bank_account_id` | `money_accounts` | one-to-many (optional) | no | RESTRICT |
| 170 | `letters_of_credit` | `margin_account_id` | `money_accounts` | one-to-many (optional) | no | RESTRICT |
| 171 | `letters_of_credit` | `closed_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 172 | `lc_shipments` | `letter_of_credit_id` | `letters_of_credit` | one-to-many | yes | CASCADE |
| 173 | `purchase_bills` | `branch_id` | `branches` | one-to-many | yes | RESTRICT |
| 174 | `purchase_bills` | `party_id` | `parties` | one-to-many | yes | RESTRICT |
| 175 | `purchase_bills` | `payment_term_id` | `payment_terms` | one-to-many (optional) | no | RESTRICT |
| 176 | `purchase_bills` | `warehouse_id` | `warehouses` | one-to-many | yes | RESTRICT |
| 177 | `purchase_bills` | `purchase_order_id` | `purchase_orders` | one-to-many (optional) | no | RESTRICT |
| 178 | `purchase_bills` | `letter_of_credit_id` | `letters_of_credit` | one-to-many (optional) | no | RESTRICT |
| 179 | `purchase_bills` | `lc_shipment_id` | `lc_shipments` | one-to-many (optional) | no | RESTRICT |
| 180 | `purchase_bills` | `currency_code` | `currencies` | one-to-many | yes | RESTRICT |
| 181 | `purchase_bills` | `received_by_user_id` | `users` | one-to-many (optional) | no | RESTRICT |
| 182 | `purchase_bills` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 183 | `purchase_bills` | `cancellation_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 184 | `purchase_bills` | `cancelled_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 185 | `purchase_bills` | `posted_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 186 | `purchase_bill_lines` | `purchase_bill_id` | `purchase_bills` | one-to-many | yes | CASCADE |
| 187 | `purchase_bill_lines` | `product_id` | `products` | one-to-many | yes | RESTRICT |
| 188 | `purchase_bill_lines` | `unit_id` | `units` | one-to-many (optional) | no | RESTRICT |
| 189 | `purchase_bill_lines` | `tax_rule_id` | `tax_rules` | one-to-many (optional) | no | RESTRICT |
| 190 | `purchase_bill_lines` | `debit_ledger_id` | `ledgers` | one-to-many | yes | RESTRICT |
| 191 | `purchase_bill_lines` | `purchase_order_line_id` | `purchase_order_lines` | one-to-many (optional) | no | RESTRICT |
| 192 | `purchase_returns` | `branch_id` | `branches` | one-to-many | yes | RESTRICT |
| 193 | `purchase_returns` | `party_id` | `parties` | one-to-many | yes | RESTRICT |
| 194 | `purchase_returns` | `purchase_bill_id` | `purchase_bills` | one-to-many | yes | RESTRICT |
| 195 | `purchase_returns` | `warehouse_id` | `warehouses` | one-to-many | yes | RESTRICT |
| 196 | `purchase_returns` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 197 | `purchase_return_lines` | `purchase_return_id` | `purchase_returns` | one-to-many | yes | CASCADE |
| 198 | `purchase_return_lines` | `purchase_bill_line_id` | `purchase_bill_lines` | one-to-many | yes | RESTRICT |
| 199 | `purchase_return_lines` | `product_id` | `products` | one-to-many | yes | RESTRICT |
| 200 | `debit_notes` | `branch_id` | `branches` | one-to-many | yes | RESTRICT |
| 201 | `debit_notes` | `party_id` | `parties` | one-to-many | yes | RESTRICT |
| 202 | `debit_notes` | `purchase_return_id` | `purchase_returns` | one-to-one (optional) | no | RESTRICT |
| 203 | `debit_notes` | `purchase_bill_id` | `purchase_bills` | one-to-many (optional) | no | RESTRICT |
| 204 | `debit_notes` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 205 | `lc_document_template_items` | `lc_document_template_id` | `lc_document_templates` | one-to-many | yes | CASCADE |
| 206 | `lc_documents` | `letter_of_credit_id` | `letters_of_credit` | one-to-many | yes | CASCADE |
| 207 | `lc_documents` | `lc_shipment_id` | `lc_shipments` | one-to-many (optional) | no | SET NULL |
| 208 | `lc_amendments` | `letter_of_credit_id` | `letters_of_credit` | one-to-many | yes | CASCADE |
| 209 | `lc_amendment_changes` | `lc_amendment_id` | `lc_amendments` | one-to-many | yes | CASCADE |
| 210 | `lc_amendment_lines` | `lc_amendment_id` | `lc_amendments` | one-to-many | yes | CASCADE |
| 211 | `lc_amendment_lines` | `purchase_order_line_id` | `purchase_order_lines` | one-to-many (optional) | no | SET NULL |
| 212 | `lc_amendment_lines` | `product_id` | `products` | one-to-many | yes | RESTRICT |
| 213 | `lc_amendment_lines` | `unit_id` | `units` | one-to-many (optional) | no | RESTRICT |
| 214 | `landed_cost_allocations` | `letter_of_credit_id` | `letters_of_credit` | one-to-many | yes | RESTRICT |
| 215 | `landed_cost_allocations` | `purchase_bill_id` | `purchase_bills` | one-to-many | yes | RESTRICT |
| 216 | `landed_cost_allocations` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 217 | `landed_cost_allocation_lines` | `landed_cost_allocation_id` | `landed_cost_allocations` | one-to-many | yes | CASCADE |
| 218 | `landed_cost_allocation_lines` | `purchase_bill_line_id` | `purchase_bill_lines` | one-to-many | yes | RESTRICT |
| 219 | `landed_cost_allocation_lines` | `product_id` | `products` | one-to-many | yes | RESTRICT |
| 220 | `landed_cost_allocation_lines` | `warehouse_id` | `warehouses` | one-to-many | yes | RESTRICT |
| 221 | `lc_charges` | `letter_of_credit_id` | `letters_of_credit` | one-to-many | yes | RESTRICT |
| 222 | `lc_charges` | `lc_amendment_id` | `lc_amendments` | one-to-many (optional) | no | RESTRICT |
| 223 | `lc_charges` | `lc_shipment_id` | `lc_shipments` | one-to-many (optional) | no | RESTRICT |
| 224 | `lc_charges` | `payee_party_id` | `parties` | one-to-many (optional) | no | RESTRICT |
| 225 | `lc_charges` | `paid_from_account_id` | `money_accounts` | one-to-many (optional) | no | RESTRICT |
| 226 | `lc_charges` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 227 | `lc_charges` | `landed_cost_allocation_id` | `landed_cost_allocations` | one-to-many (optional) | no | SET NULL |
| 228 | `lc_charges` | `tax_rule_id` | `tax_rules` | one-to-many (optional) | no | RESTRICT |
| 229 | `lc_payments` | `letter_of_credit_id` | `letters_of_credit` | one-to-many | yes | RESTRICT |
| 230 | `lc_payments` | `lc_shipment_id` | `lc_shipments` | one-to-many (optional) | no | RESTRICT |
| 231 | `lc_payments` | `purchase_bill_id` | `purchase_bills` | one-to-many (optional) | no | RESTRICT |
| 232 | `lc_payments` | `money_account_id` | `money_accounts` | one-to-many | yes | RESTRICT |
| 233 | `lc_payments` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 234 | `bank_facilities` | `money_account_id` | `money_accounts` | one-to-many | yes | RESTRICT |
| 235 | `lc_loans` | `letter_of_credit_id` | `letters_of_credit` | one-to-many | yes | RESTRICT |
| 236 | `lc_loans` | `lc_payment_id` | `lc_payments` | one-to-one | yes | RESTRICT |
| 237 | `lc_loans` | `money_account_id` | `money_accounts` | one-to-many | yes | RESTRICT |
| 238 | `lc_loan_repayments` | `lc_loan_id` | `lc_loans` | one-to-many | yes | RESTRICT |
| 239 | `lc_loan_repayments` | `money_account_id` | `money_accounts` | one-to-many | yes | RESTRICT |
| 240 | `lc_loan_repayments` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 241 | `lc_loan_accruals` | `lc_loan_id` | `lc_loans` | one-to-many | yes | RESTRICT |
| 242 | `lc_loan_accruals` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 243 | `fx_revaluations` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 244 | `fx_revaluations` | `reversal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 245 | `fx_revaluation_lines` | `fx_revaluation_id` | `fx_revaluations` | one-to-many | yes | CASCADE |
| 246 | `fx_revaluation_lines` | `purchase_bill_id` | `purchase_bills` | one-to-many (optional) | no | RESTRICT |
| 247 | `fx_revaluation_lines` | `letter_of_credit_id` | `letters_of_credit` | one-to-many (optional) | no | RESTRICT |
| 248 | `fx_revaluation_lines` | `party_id` | `parties` | one-to-many (optional) | no | RESTRICT |
| 249 | `fx_revaluation_lines` | `currency_code` | `currencies` | one-to-many | yes | RESTRICT |
| 250 | `payroll_runs` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 251 | `payroll_runs` | `reversal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 252 | `payroll_runs` | `approved_by` | `users` | one-to-many (optional) | no | RESTRICT |
| 253 | `payroll_lines` | `payroll_run_id` | `payroll_runs` | one-to-many | yes | CASCADE |
| 254 | `payroll_lines` | `employee_id` | `employees` | one-to-many | yes | RESTRICT |
| 255 | `payroll_payments` | `payroll_run_id` | `payroll_runs` | one-to-many | yes | RESTRICT |
| 256 | `payroll_payments` | `money_account_id` | `money_accounts` | one-to-many | yes | RESTRICT |
| 257 | `payroll_payments` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 258 | `payroll_payments` | `reversal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 259 | `payroll_payment_lines` | `payroll_payment_id` | `payroll_payments` | one-to-many | yes | CASCADE |
| 260 | `payroll_payment_lines` | `payroll_line_id` | `payroll_lines` | one-to-many | yes | RESTRICT |
| 261 | `staff_advances` | `employee_id` | `employees` | one-to-many | yes | RESTRICT |
| 262 | `staff_advances` | `money_account_id` | `money_accounts` | one-to-many | yes | RESTRICT |
| 263 | `staff_advances` | `journal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 264 | `staff_advances` | `reversal_entry_id` | `journal_entries` | one-to-one (optional) | no | RESTRICT |
| 265 | `staff_advance_recoveries` | `staff_advance_id` | `staff_advances` | one-to-many | yes | CASCADE |
| 266 | `staff_advance_recoveries` | `payroll_line_id` | `payroll_lines` | one-to-many | yes | CASCADE |

**Many-to-many relationships** are only ever implemented through junction tables:

- `roles` ⇄ `permissions` via **`role_permissions`**
- `companies` ⇄ `users` via **`company_users`** (payload: `roles`)
- `company_users` ⇄ `branches` via **`company_user_branches`**
- `user_invitations` ⇄ `branches` via **`user_invitation_branches`**

## 8. Foreign-key dependency list

For each table, the tables it references (must exist first). Self-references are noted separately and are created in the same migration.

| Table | Depends on | Self-reference |
|---|---|---|
| `currencies` | — | — |
| `users` | — | — |
| `companies` | `currencies`, `users` | — |
| `branches` | `companies`, `users` | — |
| `payment_terms` | `companies`, `users` | — |
| `fiscal_years` | `companies`, `users` | — |
| `accounting_periods` | `companies`, `fiscal_years`, `users` | — |
| `roles` | `companies`, `users` | — |
| `permissions` | — | — |
| `role_permissions` | `permissions`, `roles` | — |
| `company_users` | `companies`, `roles`, `users` | — |
| `company_user_branches` | `branches`, `company_users` | — |
| `user_invitations` | `companies`, `roles`, `users` | — |
| `support_access_grants` | `companies`, `users` | — |
| `announcements` | `users` | — |
| `announcement_dismissals` | `announcements`, `users` | — |
| `plans` | `users` | — |
| `subscription_payments` | `companies`, `users` | — |
| `user_invitation_branches` | `branches`, `user_invitations` | — |
| `user_sessions` | `users` | replaced_by_id |
| `password_reset_tokens` | `users` | — |
| `user_preferences` | `companies`, `users` | — |
| `account_groups` | `companies`, `users` | parent_id |
| `tax_rules` | `companies`, `ledgers`, `users` | — |
| `ledgers` | `account_groups`, `companies`, `users` | — |
| `account_mappings` | `account_groups`, `companies`, `ledgers`, `users` | — |
| `number_sequences` | `companies`, `fiscal_years`, `users` | — |
| `company_settings` | `companies`, `payment_terms`, `users`, `warehouses` | — |
| `notification_preferences` | `companies`, `users` | — |
| `notifications` | `companies`, `users` | — |
| `audit_logs` | `companies`, `users` | — |
| `attachments` | `companies`, `users` | — |
| `idempotency_keys` | `companies`, `users` | — |
| `approval_requests` | `companies`, `users` | — |
| `company_backups` | `companies`, `users` | — |
| `export_jobs` | `companies`, `users` | — |
| `party_groups` | `companies`, `users` | — |
| `parties` | `companies`, `currencies`, `ledgers`, `party_groups`, `payment_terms`, `users` | — |
| `payment_reminders` | `companies`, `parties`, `users` | — |
| `party_bank_accounts` | `companies`, `parties`, `users` | — |
| `units` | `companies`, `users` | — |
| `stock_groups` | `companies`, `users` | parent_id |
| `product_categories` | `companies`, `stock_groups`, `units`, `users` | parent_id |
| `warehouses` | `branches`, `companies`, `ledgers`, `users` | — |
| `products` | `companies`, `ledgers`, `parties`, `product_categories`, `stock_groups`, `tax_rules`, `units`, `users` | — |
| `product_units` | `companies`, `products`, `units`, `users` | — |
| `product_warehouse_settings` | `companies`, `products`, `users`, `warehouses` | — |
| `stock_balances` | `companies`, `products`, `warehouses` | — |
| `stock_movements` | `companies`, `journal_entries`, `products`, `users`, `warehouses` | reverses_movement_id |
| `stock_adjustments` | `companies`, `journal_entries`, `users`, `warehouses` | — |
| `stock_adjustment_lines` | `products`, `stock_adjustments` | — |
| `stock_transfers` | `companies`, `journal_entries`, `users`, `warehouses` | — |
| `stock_transfer_lines` | `products`, `stock_transfers` | — |
| `journal_entries` | `accounting_periods`, `branches`, `companies`, `fiscal_years`, `users` | reverses_entry_id |
| `journal_lines` | `companies`, `currencies`, `journal_entries`, `ledgers`, `letters_of_credit`, `tax_rules`, `warehouses` | — |
| `bill_allocations` | `companies`, `journal_lines`, `purchase_bills`, `sales_invoices`, `users` | — |
| `money_accounts` | `companies`, `currencies`, `ledgers`, `users` | — |
| `payment_details` | `companies`, `journal_entries`, `money_accounts`, `parties`, `users` | — |
| `ie_categories` | `companies`, `ledgers`, `users` | — |
| `recurring_templates` | `companies`, `journal_entries`, `users` | — |
| `cash_counts` | `companies`, `journal_entries`, `money_accounts`, `users` | — |
| `cash_count_denominations` | `cash_counts` | — |
| `bank_reconciliations` | `companies`, `money_accounts`, `users` | — |
| `bank_statement_imports` | `companies`, `money_accounts`, `users` | — |
| `bank_statement_lines` | `bank_reconciliations`, `bank_statement_imports`, `companies`, `journal_lines`, `money_accounts`, `users` | paired_line_id |
| `quotations` | `branches`, `companies`, `parties`, `payment_terms`, `users`, `warehouses` | — |
| `quotation_lines` | `products`, `quotations`, `tax_rules`, `units` | — |
| `sales_invoices` | `branches`, `companies`, `journal_entries`, `parties`, `payment_terms`, `quotations`, `users`, `warehouses` | — |
| `sales_invoice_lines` | `ledgers`, `products`, `sales_invoices`, `tax_rules`, `units` | — |
| `recurring_invoices` | `companies`, `parties`, `sales_invoices`, `users` | — |
| `sales_returns` | `branches`, `companies`, `journal_entries`, `parties`, `sales_invoices`, `users`, `warehouses` | — |
| `sales_return_lines` | `products`, `sales_invoice_lines`, `sales_returns` | — |
| `credit_notes` | `branches`, `companies`, `journal_entries`, `parties`, `sales_invoices`, `sales_returns`, `users` | — |
| `purchase_orders` | `branches`, `companies`, `currencies`, `parties`, `payment_terms`, `users`, `warehouses` | — |
| `purchase_order_lines` | `products`, `purchase_orders`, `tax_rules`, `units` | — |
| `letters_of_credit` | `branches`, `companies`, `currencies`, `money_accounts`, `parties`, `purchase_orders`, `users` | — |
| `lc_shipments` | `companies`, `letters_of_credit`, `users` | — |
| `purchase_bills` | `branches`, `companies`, `currencies`, `journal_entries`, `lc_shipments`, `letters_of_credit`, `parties`, `payment_terms`, `purchase_orders`, `users`, `warehouses` | — |
| `purchase_bill_lines` | `ledgers`, `products`, `purchase_bills`, `purchase_order_lines`, `tax_rules`, `units` | — |
| `purchase_returns` | `branches`, `companies`, `journal_entries`, `parties`, `purchase_bills`, `users`, `warehouses` | — |
| `purchase_return_lines` | `products`, `purchase_bill_lines`, `purchase_returns` | — |
| `debit_notes` | `branches`, `companies`, `journal_entries`, `parties`, `purchase_bills`, `purchase_returns`, `users` | — |
| `lc_document_templates` | `companies`, `users` | — |
| `lc_document_template_items` | `lc_document_templates` | — |
| `lc_documents` | `companies`, `lc_shipments`, `letters_of_credit`, `users` | — |
| `lc_amendments` | `companies`, `letters_of_credit`, `users` | — |
| `lc_amendment_changes` | `lc_amendments` | — |
| `lc_amendment_lines` | `lc_amendments`, `products`, `purchase_order_lines`, `units` | — |
| `landed_cost_allocations` | `companies`, `journal_entries`, `letters_of_credit`, `purchase_bills`, `users` | — |
| `landed_cost_allocation_lines` | `landed_cost_allocations`, `products`, `purchase_bill_lines`, `warehouses` | — |
| `lc_charges` | `companies`, `journal_entries`, `landed_cost_allocations`, `lc_amendments`, `lc_shipments`, `letters_of_credit`, `money_accounts`, `parties`, `tax_rules`, `users` | — |
| `lc_payments` | `companies`, `journal_entries`, `lc_shipments`, `letters_of_credit`, `money_accounts`, `purchase_bills`, `users` | — |
| `bank_facilities` | `companies`, `money_accounts`, `users` | — |
| `lc_loans` | `companies`, `lc_payments`, `letters_of_credit`, `money_accounts`, `users` | — |
| `lc_loan_repayments` | `companies`, `journal_entries`, `lc_loans`, `money_accounts`, `users` | — |
| `lc_loan_accruals` | `companies`, `journal_entries`, `lc_loans`, `users` | — |
| `fx_revaluations` | `companies`, `journal_entries`, `users` | — |
| `fx_revaluation_lines` | `currencies`, `fx_revaluations`, `letters_of_credit`, `parties`, `purchase_bills` | — |
| `employees` | `companies`, `users` | — |
| `payroll_runs` | `companies`, `journal_entries`, `users` | — |
| `payroll_lines` | `employees`, `payroll_runs` | — |
| `payroll_payments` | `companies`, `journal_entries`, `money_accounts`, `payroll_runs`, `users` | — |
| `payroll_payment_lines` | `payroll_lines`, `payroll_payments` | — |
| `staff_advances` | `companies`, `employees`, `journal_entries`, `money_accounts`, `users` | — |
| `staff_advance_recoveries` | `payroll_lines`, `staff_advances` | — |

## 9. Migration order

Computed by topological sort of section 8, so every referenced table is created first. Tables in the same level are independent of each other. Laravel file names use a date prefix plus a level-ordered sequence, e.g. `2026_10_18_000100_create_currencies_table.php`. Each migration creates one table with all of its columns, indexes, CHECKs and FKs; no migration needs a later ALTER to close a cycle, because the graph has none. The generated files, constraint names and verification are in [14 · Physical schema and migrations](14-Physical-Schema-and-Migrations.md).


**Level 0**

1. `currencies`
2. `permissions`
3. `users`

**Level 1**

4. `announcements`
5. `companies`
6. `password_reset_tokens`
7. `plans`
8. `user_sessions`

**Level 2**

9. `account_groups`
10. `announcement_dismissals`
11. `approval_requests`
12. `attachments`
13. `audit_logs`
14. `branches`
15. `company_backups`
16. `employees`
17. `export_jobs`
18. `fiscal_years`
19. `idempotency_keys`
20. `lc_document_templates`
21. `notification_preferences`
22. `notifications`
23. `party_groups`
24. `payment_terms`
25. `roles`
26. `stock_groups`
27. `subscription_payments`
28. `support_access_grants`
29. `units`
30. `user_preferences`

**Level 3**

31. `accounting_periods`
32. `company_users`
33. `lc_document_template_items`
34. `ledgers`
35. `number_sequences`
36. `product_categories`
37. `role_permissions`
38. `user_invitations`

**Level 4**

39. `account_mappings`
40. `company_user_branches`
41. `ie_categories`
42. `journal_entries`
43. `money_accounts`
44. `parties`
45. `tax_rules`
46. `user_invitation_branches`
47. `warehouses`

**Level 5**

48. `bank_facilities`
49. `bank_reconciliations`
50. `bank_statement_imports`
51. `cash_counts`
52. `company_settings`
53. `fx_revaluations`
54. `party_bank_accounts`
55. `payment_details`
56. `payment_reminders`
57. `payroll_runs`
58. `products`
59. `purchase_orders`
60. `quotations`
61. `recurring_templates`
62. `staff_advances`
63. `stock_adjustments`
64. `stock_transfers`

**Level 6**

65. `cash_count_denominations`
66. `letters_of_credit`
67. `payroll_lines`
68. `payroll_payments`
69. `product_units`
70. `product_warehouse_settings`
71. `purchase_order_lines`
72. `quotation_lines`
73. `sales_invoices`
74. `stock_adjustment_lines`
75. `stock_balances`
76. `stock_movements`
77. `stock_transfer_lines`

**Level 7**

78. `journal_lines`
79. `lc_amendments`
80. `lc_shipments`
81. `payroll_payment_lines`
82. `recurring_invoices`
83. `sales_invoice_lines`
84. `sales_returns`
85. `staff_advance_recoveries`

**Level 8**

86. `bank_statement_lines`
87. `credit_notes`
88. `lc_amendment_changes`
89. `lc_amendment_lines`
90. `lc_documents`
91. `purchase_bills`
92. `sales_return_lines`

**Level 9**

93. `bill_allocations`
94. `fx_revaluation_lines`
95. `landed_cost_allocations`
96. `lc_payments`
97. `purchase_bill_lines`
98. `purchase_returns`

**Level 10**

99. `debit_notes`
100. `landed_cost_allocation_lines`
101. `lc_charges`
102. `lc_loans`
103. `purchase_return_lines`

**Level 11**

104. `lc_loan_accruals`
105. `lc_loan_repayments`

## 10. Index and uniqueness recommendations

The per-table indexes are listed in section 6. The reasoning behind them:

| Access path (screen) | Index | Why |
|---|---|---|
| Ledger detail, GL, trial balance, statements (H7, H15–H19) | `journal_lines (company_id, ledger_id, is_posted, entry_date, debit, credit)` | Range scan of one ledger's posted lines by date; TB = GROUP BY ledger over the same index. Debit and credit make it covering: balances never touch the table rows (measured at 1 M lines, P17.1-BE-02) |
| Voucher list, day book, drafts (H8, J1, H15) | `journal_entries (company_id, status, entry_date)`, `(company_id, entry_date)`, `(company_id, entry_type, status)` | Status first: drafts up to a date read only the drafts; `(company_id, entry_date)` (+ the implicit id) serves date ranges and the list's date-then-id order without a sort |
| Invoice/bill lists by tab (E2, F2) | `sales_invoices (company_id, status, due_date)`, `(company_id, invoice_date)` | Overdue = posted, unpaid, due_date < today |
| Party open documents (B4, E7 allocation) | `sales_invoices (party_id, payment_status)` | Oldest-first allocation list |
| Aging (A5, A6, J6, J7, B7, C7) | Same as above + `bill_allocations (sales_invoice_id)` | Balance per document |
| Stock card, movements (D4, D9) | `stock_movements (company_id, product_id, warehouse_id, moved_on)` | Running balance per product/warehouse |
| Low stock (D12, A8) | `stock_balances (product_id, warehouse_id)` UQ + `product_warehouse_settings (product_id, warehouse_id)` UQ | Join on the same pair |
| LC dashboard and expiry (M1, M8) | `letters_of_credit (company_id, status, expiry_date)` | Active LCs expiring within N days |
| Reconciliation (G10) | `bank_statement_lines (company_id, money_account_id, status)` | "To match" filter |
| Global search (L1) | `parties (company_id, name)`, `(company_id, mobile)`, `products (company_id, name)`, barcode UQ, document number UQs | Prefix search on names; exact on numbers/barcodes. MySQL FULLTEXT on `parties.name`, `products.name` is an optional later optimisation |
| Login | `users (email)` UQ | |
| Refresh rotation | `user_sessions (refresh_token_hash)` UQ, `(family_id)` | Reuse detection revokes the family |
| Idempotency | `idempotency_keys (company_id, user_id, idempotency_key)` UQ | Duplicate-submit protection |

**Business uniqueness rules** enforced in the database:
`(company_id, number)` on every document, `(company_id, voucher_number)` on journal entries, `(company_id, party_id, supplier_bill_no)` (duplicate supplier bill), `(company_id, code)` on parties, products, ledgers, groups, warehouses and branches, `(company_id, barcode)`, `ledger_id` UNIQUE on parties, money_accounts and ie_categories (1:1), `journal_entry_id` UNIQUE on each document (one posting per document, which blocks double posting), `journal_entries.reverses_entry_id` UNIQUE (an entry can be reversed only once), `bank_statement_lines.matched_journal_line_id` UNIQUE (one book line matches one statement line), `bank_statement_imports (money_account_id, file_sha256)` (no re-import), `(company_id, fy_scope, document_type)` on number sequences (`fy_scope` = 0 for never-reset series).

## 11. Seed and reference data strategy

Seeders are idempotent: they `upsert` by natural key, so they can run on every deploy. There are three layers:

### 11.1 Global reference data (`ReferenceDataSeeder`, every environment)
- `currencies`: BDT (৳, 2), USD, EUR, CNY, INR, GBP, SGD, JPY.
- `permissions`: `{module}.{action}` for modules `dashboard, sales, purchases, parties, inventory, banking, lc, accounting, reports, settings` × actions `view, create, edit, approve, delete`, plus `inventory.view_costs`, `reports.export`, `accounting.lock_period`, `accounting.close_year`, `banking.reconcile`, `settings.users`, `settings.roles`, `settings.backup`, `settings.restore`. Income and expenses fall under `banking`. LC gets its own module (the K11 matrix has no LC row; see GAP-23 in 02).

### 11.2 Company bootstrap (`CompanyProvisioner` service, run when a company is created, inside one transaction)
1. `company_settings` with defaults; `payment_terms`: Cash (0), Net 7, Net 14, Net 15 (default), Net 30, Net 45.
2. `fiscal_years` for the current FY (1 Jul – 30 Jun) and 12 `accounting_periods` (current month `open`, later months `future`).
3. Roles from templates, using the K11 matrix exactly: Owner (system, all permissions), Finance manager (payments limit ৳ 5,00,000), Accountant (journal limit ৳ 1,00,000, payment limit ৳ 50,000), Sales staff, Store keeper (no `inventory.view_costs`), Viewer.
4. The default chart of accounts below, with `account_mappings`.
5. `number_sequences` for the FY, one per document type:

| document_type | Prefix | Example | Reset |
|---|---|---|---|
| sales_invoice | INV-{FY}- | INV-2026-0588 | FY |
| quotation | QT-{FY}- | QT-2026-0044 | FY |
| sales_return | SR-{FY}- | SR-2026-0020 | FY |
| credit_note | CN-{FY}- | CN-2026-0032 | FY |
| purchase_order | PO-{FY}- | PO-2026-0121 | FY |
| purchase_bill | BILL-{FY}- | BILL-2026-0234 | FY |
| purchase_return | PR-{FY}- | PR-2026-0009 | FY |
| debit_note | DN-{FY}- | DN-2026-0010 | FY |
| receipt | RV-{FY}- | RV-2026-0922 | FY |
| payment | PV-{FY}- | PV-2026-0464 | FY |
| journal | JV-{FY}- | JV-2026-0423 | FY |
| contra | CV-{FY}- | CV-2026-0063 | FY |
| expense | EXP-{FY}- | EXP-2026-0143 | FY |
| income | INC-{FY}- | INC-2026-0088 | FY |
| stock_adjustment | ADJ-{FY}- | ADJ-2026-0042 | FY |
| stock_transfer | TRF-{FY}- | TRF-2026-0118 | FY |
| letter_of_credit | LC-{FY}- | LC-2026-022 (padding 3) | FY |
| challan | DC-{FY}- | DC-2026-0412 | FY |
| system_journal | SJ-{FY}- | SJ-2026-0001 | FY |
| customer | CUS- | CUS-0187 | never |
| supplier | SUP- | SUP-0065 | never |

`{FY}` is the calendar year in which the FY starts. Under DEC-06 a number is consumed at first save.

### 11.3 Default chart of accounts (seeded per company; editable afterwards)
It reproduces the designed H2 chart and adds the ledgers needed by posting rules that the design lacked (GAP-04, marked ✚).

| Code | Name | Type | Nature | Mapping key |
|---|---|---|---|---|
| 1 | Assets | Primary | Asset | |
| 11 | Current assets | Group | Asset | |
| 1100 | Cash and bank | Group | Asset | `cash_bank_group` |
| 1101-01 | Cash in hand | Ledger (cash) | Asset | |
| 1201 | Sundry debtors | Group | Asset | `sundry_debtors_group` |
| 1301 | Inventory | Group | Asset | `inventory_group` |
| 1301-01 | Inventory, main warehouse | Ledger (inventory) | Asset | default for first warehouse |
| 1401 | Advances and deposits | Ledger | Asset | |
| 1402 ✚ | Tax receivable | Ledger (tax) | Asset | |
| 1403 ✚ | LC margin deposits | Ledger | Asset | `lc_margin` |
| 1404 ✚ | Import goods in transit (LC) | Ledger | Asset | `goods_in_transit` |
| 1405 ✚ | Stock in transit (between warehouses) | Ledger | Asset | `stock_in_transit` |
| 1406 ✚ | Staff advances | Ledger | Asset | `staff_advances` |
| 12 | Fixed assets | Group | Asset | |
| 1501–1503 | Delivery vans; Furniture and fixtures; Office equipment | Ledger | Asset | |
| 1509 | Accumulated depreciation | Ledger | Asset (contra) | |
| 2 | Liabilities | Primary | Liability | |
| 21 | Current liabilities | Group | Liability | |
| 2101 | Sundry creditors | Group | Liability | `sundry_creditors_group` |
| 2201 | Salaries payable | Ledger | Liability | `salaries_payable` |
| 2202 | Accrued expenses | Ledger | Liability | |
| 2205 ✚ | Tax payable | Ledger (tax) | Liability | |
| 2301 | Bank cash credit | Ledger | Liability | |
| 2302 ✚ | LC acceptance liability | Ledger | Liability | `lc_acceptance` |
| 2303 ✚ | PAD/LTR loans (LC) | Ledger | Liability | `lc_loan` |
| 2304 ✚ | Interest payable | Ledger | Liability | `interest_payable` |
| 9999 ✚ | Suspense | Ledger (system) | Liability | `suspense` |
| 22 | Long-term liabilities | Group | Liability | |
| 3 | Equity | Primary | Equity | |
| 3101 | Share capital | Ledger | Equity | |
| 3201 | Retained earnings | Ledger (system) | Equity | `retained_earnings` |
| 3301 ✚ | Opening balance adjustment | Ledger (system) | Equity | `opening_balance_adjustment` |
| 4 | Income | Primary | Income | |
| 41 | Sales | Group | Income | |
| 4101 | Sales, wholesale | Ledger | Income | `sales_default` |
| 4102 | Sales, retail counter | Ledger | Income | |
| 4109 | Sales returns | Ledger | Income (contra) | `sales_returns` |
| 4110 ✚ | Discount allowed | Ledger | Income (contra) | `discount_allowed` (used only when "post discounts separately" is on) |
| 42 | Other income | Group | Income | |
| 4201 | Delivery income | Ledger | Income | |
| 4302–4304 | Interest received; Scrap and carton sales; Commission received | Ledger | Income | |
| 4305 ✚ | Discount received | Ledger | Income | `discount_received` |
| 5 | Cost of sales | Primary | Expense | |
| 5001 | Cost of goods sold | Ledger (system) | Expense | `cogs` |
| 5002 ✚ | Stock shortage, damage and gains | Ledger (system) | Expense | `stock_adjustment` |
| 5101 ✚ | Purchases, non-stock items | Ledger | Expense | `purchases_non_stock` |
| 5109 ✚ | Purchase returns, non-stock items | Ledger | Expense (contra) | `purchase_returns_non_stock` |
| 6 | Expenses | Primary | Expense | |
| 61 | Operating expenses | Group | Expense | |
| 6001 | Salaries and wages | Ledger | Expense | `salaries_expense` |
| 6101, 6105, 6110, 6199, 6201 | Rent; Transport and delivery; Electricity and utilities; Other expenses; Marketing and promotion | Ledger | Expense | linked to `ie_categories` |
| 6198 ✚ | Cash short and over | Ledger (system) | Expense | `cash_short_over` |
| 62 | Depreciation and finance | Group | Expense | |
| 6501 | Depreciation | Ledger | Expense | |
| 6601 | Interest on loans | Ledger | Expense | `interest_expense` |
| 6603 ✚ | Exchange gain or loss | Ledger (system) | Expense | `fx_gain_loss` |
| 6702 | Bank charges | Ledger (system) | Expense | `bank_charges` |
| 6799 ✚ | Rounding off | Ledger (system) | Expense | `rounding` |

Bank, customer and supplier ledgers are created when you add a money account or party, as sub-codes: 1102-NN banks, 1103-NN wallets, 1201-NNN customers, 2101-NNN suppliers. Mapping keys are documented with their posting rules in [06 §3](06-Accounting-and-Business-Rules.md#3-configurable-account-mappings).

### 11.4 Demo data (`DemoCompanySeeder`, local and staging only)
This builds the "Meghna Traders Ltd." dataset from the design (3 warehouses, about 15 products, 8 customers, 8 suppliers, 5 LCs). Demo data is created **through the domain services** (post bill → post invoice), never by inserting journal lines directly. That way it also acts as a smoke test of the posting rules. It is never run in production; the seeder refuses if `APP_ENV=production`.

## 12. Backup and migration rollback strategy

**Backups** (details in [11-Deployment-and-Operations](11-Deployment-and-Operations.md)):
- **Physical**: nightly full backup (Percona XtraBackup or a managed snapshot), plus continuous **binary logs** for point-in-time recovery. Target RPO 15 minutes, RTO 4 hours (NFR-030/031).
- **Logical, per company** (`company_backups`, K15): a consistent `REPEATABLE READ` export of one company's rows (`--single-transaction` semantics). It excludes credentials, sessions, reset tokens, idempotency keys and the audit log, and restore never rewrites `audit_logs` (R-11, 11 §8). It is used for company restore and the auditor pack. Restore runs in maintenance mode for that company only, takes a `pre_restore` snapshot first, and is Owner-only.
- Monthly restore drill into staging, with the trial balance compared against production.

**Migrations:**
1. Migrations are **forward-only in production**. Every migration still implements `down()`, which is used in development, CI and staging rehearsal.
2. Use **expand → migrate → contract** for changes to live tables. Add the nullable column or new table, deploy code that writes both, backfill in batches, then remove the old column in a later release. A destructive step never shares a release with the code change that needs it.
3. MySQL DDL is not transactional. A failed migration is rolled back by **restoring the pre-deploy snapshot**, which is taken automatically by the deploy pipeline immediately before `php artisan migrate --force`, or by a hand-written corrective migration.
4. Large-table changes (`journal_lines`, `stock_movements`, `audit_logs`) use `ALGORITHM=INPLACE, LOCK=NONE` where MySQL supports it, or gh-ost/pt-online-schema-change.
5. CI runs `migrate:fresh --seed`, then the full test suite, then `migrate:rollback` all the way down and `migrate` again, to prove `down()` works.

