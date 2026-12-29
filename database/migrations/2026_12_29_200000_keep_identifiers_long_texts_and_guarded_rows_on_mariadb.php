<?php

use App\Support\Database\Guards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Only on MariaDB; SQLite and PostgreSQL already work this way, so nothing changes there.
 *
 *  - Addresses, codes, keys and references are compared letter for letter. MariaDB's own rule treats INV-1 and inv-1, or jose@ and josé@, as one.
 *    (Not the currencies: their code is three capital letters by rule, and MariaDB does not let a column change that other tables point at.)
 *  - A long text may be longer than the 64 KB MariaDB gives a `text` column.
 *  - When a person, an account or a repeating invoice is removed, the database removes or empties what points at it. On SQLite the rules of those
 *    rows (issued documents, matched transactions, evidence) then still say no. MariaDB does that work without asking any rule, so the same question
 *    is asked before the removal itself, with the same words.
 *
 * It can run more than once.
 */
return new class extends Migration
{
    private const LETTER_FOR_LETTER = [
        'ai_insights' => ['iso_week'], 'approval_requests' => ['approvable_type'], 'attachments' => ['disk', 'path'], 'bank_matches' => ['ref'],
        'bank_statement_lines' => ['fingerprint'], 'bank_statements' => ['file_sha256'], 'billing_account_admins' => ['infodot_user_uuid'],
        'billing_accounts' => ['infodot_company_uuid', 'uuid'], 'billing_audit' => ['entry_hash'], 'billing_events_out' => ['event_id'],
        'billing_idempotency_keys' => ['idempotency_key'], 'billing_invoices' => ['number', 'uuid'], 'billing_payments' => ['paystack_reference'],
        'billing_platform_credentials' => ['key_id'], 'billing_platforms' => ['code'], 'billing_prices' => ['interval'], 'billing_products' => ['code'],
        'billing_refunds' => ['paystack_refund_id', 'uuid'], 'billing_subscriptions' => ['paystack_reference', 'paystack_subscription_code', 'uuid'],
        'bills' => ['client_token', 'recurring_period'], 'cache' => ['key'], 'cache_locks' => ['key'], 'dimensions' => ['ref'],
        'document_sequences' => ['doc_type'], 'dotconnect_events' => ['event_id'], 'dotsso_claims' => ['claim_id'], 'emall_sale_lines' => ['order_item_id'],
        'expense_claims' => ['client_token'], 'failed_jobs' => ['uuid'], 'finance_insights' => ['kind', 'period_key', 'subject_key'],
        'finance_notifications' => ['dedupe_key'], 'gig_escrow_charges' => ['gig_ref', 'paystack_reference'],
        'gig_escrow_movements' => ['idempotency_key', 'kind', 'paystack_reference'], 'gig_escrow_outbox' => ['dedupe_key', 'event_id'],
        'gig_escrow_recipients' => ['account_fingerprint', 'earner_ref'], 'gl_accounts' => ['code', 'system_key'], 'import_sources' => ['import_batch_id'],
        'infodot_work' => ['source', 'uuid'], 'integration_inbound_events' => ['external_id', 'source'], 'job_batches' => ['id'],
        'journal_entries' => ['source_id', 'source_type'], 'licence_batches' => ['batch_uuid', 'paystack_reference'], 'licence_credit_notes' => ['refund_id'],
        'licence_outbox' => ['event_id'], 'licence_payments' => ['paystack_reference'], 'notification_preferences' => ['kind'],
        'parties' => ['external_ref', 'tax_number'], 'password_reset_tokens' => ['email'], 'payment_run_items' => ['allocatable_type'],
        'payment_runs' => ['idempotency_key'], 'payments' => ['idempotency_key'], 'paystack_plans' => ['currency', 'interval', 'plan_code', 'product'],
        'paystack_webhook_events' => ['event_key'], 'personal_access_tokens' => ['token'], 'plan_scenarios' => ['name'],
        'purchase_order_lines' => ['equipment_uuid'], 'purchase_orders' => ['client_token', 'number'], 'purchase_receipts' => ['client_token'],
        'report_exports' => ['idempotency_key'], 'report_presets' => ['name', 'report_key'],
        'sales_documents' => ['client_token', 'number', 'number_series', 'recurring_period'], 'sales_reminders' => ['stage'],
        'sales_share_links' => ['token_hash'], 'sessions' => ['id'], 'spend_limits' => ['currency', 'period'], 'stock_items' => ['client_token', 'code', 'name'],
        'stock_movements' => ['client_token', 'kind'], 'tax_checklist_ticks' => ['item_key'], 'tax_codes' => ['code', 'jurisdiction'],
        'tax_deadlines' => ['obligation'], 'tax_holidays' => ['jurisdiction'], 'tax_payroll_lines' => ['employee_ref'], 'tax_payroll_runs' => ['hr_run_id'],
        'tax_rates' => ['jurisdiction', 'rate_key'], 'tax_reminders' => ['kind'], 'tax_returns' => ['kind'], 'tax_review_resolutions' => ['issue_code'],
        'tax_rules' => ['jurisdiction', 'qualifier', 'rule_key'], 'team_invitations' => ['email'], 'teams' => ['infodot_team_uuid'],
        'transactions' => ['client_token', 'import_fingerprint'], 'users' => ['email', 'infodot_user_uuid'],
    ];

    private const MATCHED = 'a transaction matched to a bank statement line cannot be changed or deleted';

    private const ISSUED = 'an issued sales document cannot be changed or deleted: void it or issue a credit note';

    /** What may not be removed while guarded rows depend on it: [the rows, the words their own rule uses]. */
    private const HELD_BY = [
        'users' => [
            ['transactions where user_id = old.id and (bank_match_id is not null or reconciliation_id is not null)', self::MATCHED],
            ['sales_documents where user_id = old.id and sealed_at is not null', self::ISSUED],
            ['sales_documents where created_by = old.id and sealed_at is not null', self::ISSUED],
            ['sales_documents where issued_by = old.id and sealed_at is not null', self::ISSUED],
            ['sales_document_events where user_id = old.id', 'the document trail is append-only'],
            ['sales_document_events where actor_user_id = old.id', 'the document trail is append-only'],
            ['approval_decisions where decided_by = old.id and not (user_id <=> old.id)', 'approval_decisions rows are evidence and cannot be updated'],
            ['access_reviews where reviewed_by = old.id and not (user_id <=> old.id)', 'access_reviews rows are evidence and cannot be updated'],
            ['bank_reconciliation_events where actor_id = old.id', 'bank history is append-only'],
            ['bank_adjustments where created_by = old.id', 'bank history is append-only'],
        ],
        'accounts' => [
            ['transactions where account_id = old.id and (bank_match_id is not null or reconciliation_id is not null)', self::MATCHED],
        ],
        'sales_recurring_templates' => [
            ['sales_documents where recurring_template_id = old.id and sealed_at is not null', self::ISSUED],
        ],
    ];

    public function up(): void
    {
        if (! Guards::onMariaDb()) {
            return;
        }

        $columns = DB::select('select table_name as t, column_name as c, column_type as type, is_nullable as empty_allowed, column_default as standard from information_schema.columns where table_schema = database() order by table_name, ordinal_position');

        foreach ($columns as $column) {
            if ($column->type === 'text') {
                $this->modify($column, 'mediumtext');
            } elseif (in_array($column->c, self::LETTER_FOR_LETTER[$column->t] ?? [], true)) {
                $this->modify($column, $column->type.' character set utf8mb4 collate utf8mb4_bin');
            }
        }

        foreach (self::HELD_BY as $table => $rows) {
            $body = implode(' ', array_map(fn (array $held): string => "if exists (select 1 from {$held[0]}) then signal sqlstate '23000' set message_text = '{$held[1]}'; end if;", $rows));
            DB::unprepared("drop trigger if exists {$table}_keep_guarded_rows");
            DB::unprepared("create trigger {$table}_keep_guarded_rows before delete on {$table} for each row begin {$body} end");
        }
    }

    public function down(): void
    {
        if (! Guards::onMariaDb()) {
            return;
        }

        // The columns hold what they held before; only the rules go.
        foreach (array_keys(self::HELD_BY) as $table) {
            DB::unprepared("drop trigger if exists {$table}_keep_guarded_rows");
        }
    }

    private function modify(object $column, string $type): void
    {
        // The database gives the default back as it must be written.
        $standard = $column->standard === null || strtolower($column->standard) === 'null' ? '' : ' default '.$column->standard;

        DB::statement("alter table `{$column->t}` modify `{$column->c}` {$type}".($column->empty_allowed === 'YES' ? ' null' : ' not null').$standard);
    }
};
