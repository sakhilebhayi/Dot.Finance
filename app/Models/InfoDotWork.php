<?php

namespace App\Models;

use App\Enums\Capability;
use App\Models\Purchases\Bill;
use App\Models\Purchases\ExpenseClaim;
use App\Models\Purchases\PurchaseOrder;
use App\Models\Sales\SalesDocument;
use App\Services\InfoDot\FinanceWorkReceiver;
use App\Support\Ledger\LedgerAccess;
use App\Support\Ledger\LedgerContext;
use Dot\Connect\Work\WorkUpdates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A step of a business process in InfoDot that is done here (work contract 0.4): it asks the person it is given to for an
 * expense claim, a sales invoice, a supplier bill or a purchase request, and the document they save from the step's link is tied to it. Read
 * by the work receiver, the step's link and the document forms, each of which checks the team itself, so this
 * model carries no ledger scope.
 *
 * @property int $id
 * @property string $uuid
 * @property int $team_id
 * @property string $source
 * @property string $kind
 * @property string $title
 * @property int $assignee_id
 * @property int|null $requested_by
 * @property int|null $document_id
 * @property Carbon|null $due_on
 * @property string|null $link
 * @property string|null $context
 * @property-read Team $team
 */
class InfoDotWork extends Model
{
    /** Each kind of record a step can ask for: the document's model, the right it needs here, and where it is made. */
    public const KINDS = [
        'expense_claim' => ['model' => ExpenseClaim::class, 'capability' => Capability::ClaimOwnExpenses, 'create' => 'purchases.claims.create', 'show' => 'purchases.claims.show', 'words' => 'an expense claim'],
        'invoice' => ['model' => SalesDocument::class, 'capability' => Capability::IssueInvoice, 'create' => 'sales.invoices.create', 'show' => 'sales.documents.show', 'words' => 'a sales invoice'],
        'bill' => ['model' => Bill::class, 'capability' => Capability::EnterBill, 'create' => 'purchases.bills.create', 'show' => 'purchases.bills.show', 'words' => 'a supplier bill'],
        'purchase_request' => ['model' => PurchaseOrder::class, 'capability' => Capability::RequestPurchase, 'create' => 'purchases.orders.create', 'show' => 'purchases.orders.show', 'words' => 'a purchase request'],
    ];

    /** Kinds that anyone in the books may make for themselves, and the right that lets someone act on a colleague's step. */
    public const OWN_ONLY_WITHOUT = ['expense_claim' => Capability::RecordEntries, 'purchase_request' => Capability::EnterBill];

    protected $table = 'infodot_work';

    protected $guarded = ['id'];

    protected $casts = ['due_on' => 'date'];

    /**
     * Where InfoDot explains this step: only a step InfoDot sent, on the site its own link leads to. InfoDot decides there who
     * may read it; nothing about the work goes along.
     */
    public function stepHelpUrl(): ?string
    {
        if (preg_match('/^infodot:process-step:([0-9a-f-]{36})$/', (string) $this->source, $step) !== 1) {
            return null;
        }

        $site = parse_url((string) $this->link);

        return is_array($site) && ($site['scheme'] ?? null) === 'https' && isset($site['host']) ? 'https://'.$site['host'].'/steps/'.$step[1].'/help' : null;
    }

    /** The kind a document model stands for, or null for any other model. */
    public static function kindOf(Model $document): ?string
    {
        foreach (self::KINDS as $kind => $spec) {
            if ($document instanceof $spec['model']) {
                return $kind;
            }
        }

        return null;
    }

    /** Can a step ask for this kind here now? Purchase requests have their own switch. */
    public static function takes(?string $kind): bool
    {
        return $kind !== null && array_key_exists($kind, self::KINDS) && ($kind !== 'purchase_request' || PurchaseOrder::enabled());
    }

    /** The document tied to this step, read inside the business's own ledger, whatever ledger the caller has open. */
    public function document(): ?Model
    {
        if ($this->document_id === null) {
            return null;
        }

        /** @var class-string<Model> $model */
        $model = self::KINDS[$this->kind]['model'];

        return LedgerContext::run(LedgerContext::company($this->team_id), fn () => $model::query()->whereKey($this->document_id)->first());
    }

    /**
     * May this person answer the step here? They need the right to make that kind of document, and someone who may only claim their own
     * expenses, or only ask for things themselves, answers only a step given to them.
     */
    public function isOpenTo(User $person): bool
    {
        $access = LedgerAccess::for($person, LedgerContext::company($this->team_id));

        return ($access?->can(self::KINDS[$this->kind]['capability']) ?? false)
            && (! isset(self::OWN_ONLY_WITHOUT[$this->kind]) || $access->can(self::OWN_ONLY_WITHOUT[$this->kind]) || $this->assignee_id === $person->id);
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Tell InfoDot where the step behind this document stands, straight after the response. A failure is left for
     * InfoDot's own check, which asks again within a minute.
     */
    public static function reportFor(Model $document): void
    {
        $kind = self::kindOf($document);

        if ($kind === null || ! self::where('kind', $kind)->where('document_id', $document->getKey())->exists()) {
            return;
        }

        $id = (int) $document->getKey();

        dispatch(function () use ($kind, $id) {
            self::where('kind', $kind)->where('document_id', $id)->get()
                ->each(fn (self $work) => app(WorkUpdates::class)->tryReport($work->source, FinanceWorkReceiver::receipt($work)));
        })->afterResponse();
    }
}
