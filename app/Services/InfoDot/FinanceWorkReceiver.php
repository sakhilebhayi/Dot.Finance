<?php

namespace App\Services\InfoDot;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Exceptions\ClaimRequired;
use App\Models\InfoDotWork;
use App\Models\Team;
use App\Models\User;
use App\Support\Ledger\LedgerAccess;
use App\Support\Ledger\LedgerContext;
use Dot\Connect\Contracts\WorkReceiver;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Work\WorkOrder;
use Dot\Connect\Work\WorkReceipt;
use Dot\Connect\Work\WorkRefused;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Work contract 0.4 in Dot.Finance: a process step in InfoDot asks the person it is given to for an expense claim, a
 * sales invoice, a supplier bill or a purchase request. The order's kind says which.
 *
 * Nothing is drafted on their behalf: a claim needs its receipts, an invoice its customer, a bill its supplier and a request its reason, and
 * only the person doing the step knows them. The step becomes a request here; its link opens the right form in the
 * business's ledger, and the document saved from it is tied to the step. The person who started the run in InfoDot and
 * the person the step is given to must both hold the right that form needs here (claiming expenses, issuing invoices,
 * entering bills or asking for a purchase); otherwise InfoDot shows the refusal on the step.
 *
 * The step is finished when the claim is approved, the invoice issued, the bill paid or the purchase ordered, and cancelled when the
 * document is voided or cancelled. Purchase requests are taken only while purchase orders are switched on. A draft that is deleted puts the step back to waiting, and its link opens a new form.
 */
class FinanceWorkReceiver implements WorkReceiver
{
    public function __construct(
        private PersonContext $context,
        private ProvisionUserFromInfoDot $provision,
        private FollowInfoDotContext $follow,
    ) {}

    public function create(WorkOrder $order, Pass $pass): WorkReceipt
    {
        $existing = InfoDotWork::where('source', $order->source)->first();

        if ($existing !== null) {
            return self::receipt($existing);
        }

        if ($order->kind === null || ! InfoDotWork::takes($order->kind)) {
            throw new WorkRefused(WorkRefused::KIND_UNKNOWN);
        }

        $team = Team::where('infodot_team_uuid', $order->companyUuid)->where('personal_team', false)->first();

        if ($team === null) {
            throw new WorkRefused(WorkRefused::COMPANY_NOT_HERE);
        }

        $capability = InfoDotWork::KINDS[$order->kind]['capability'];
        $ledger = LedgerContext::company($team);
        $requester = $this->person($order->requestedBy);

        if ($requester === null || ! (LedgerAccess::for($requester, $ledger)?->can($capability) ?? false)) {
            throw new WorkRefused(WorkRefused::NOT_ALLOWED);
        }

        if ($order->assigneeUuid === null) {
            throw new WorkRefused(WorkRefused::ASSIGNEE_NEEDED);
        }

        // Someone who may only claim their own expenses, or only ask for things themselves, never sends the step to a colleague.
        $forOthers = InfoDotWork::OWN_ONLY_WITHOUT[$order->kind] ?? null;

        if ($order->assigneeUuid !== $order->requestedBy && $forOthers !== null && ! LedgerAccess::for($requester, $ledger)->can($forOthers)) {
            throw new WorkRefused(WorkRefused::NOT_ALLOWED);
        }

        $assignee = $order->assigneeUuid === $order->requestedBy ? $requester : $this->person($order->assigneeUuid);
        $access = $assignee !== null ? LedgerAccess::for($assignee, $ledger) : null;

        if ($access === null) {
            throw new WorkRefused(WorkRefused::ASSIGNEE_NOT_IN_COMPANY);
        }

        if (! $access->can($capability)) {
            throw new WorkRefused(WorkRefused::ASSIGNEE_NOT_ALLOWED);
        }

        try {
            $work = InfoDotWork::create([
                'uuid' => (string) Str::uuid(),
                'team_id' => $team->id,
                'source' => $order->source,
                'kind' => $order->kind,
                'title' => Str::limit($order->title, 200, ''),
                'assignee_id' => $assignee->id,
                'requested_by' => $requester->id,
                'due_on' => $order->dueOn,
                'link' => $order->link,
                'context' => $order->context !== null ? Str::limit($order->context, 255, '') : null,
            ]);
        } catch (UniqueConstraintViolationException) {
            // The same step arrived twice at once: the other request made it.
            $work = InfoDotWork::where('source', $order->source)->firstOrFail();
        }

        return self::receipt($work);
    }

    public function status(string $companyUuid, array $sources): array
    {
        $team = Team::where('infodot_team_uuid', $companyUuid)->first();

        if ($team === null) {
            return [];
        }

        $found = [];

        InfoDotWork::where('team_id', $team->id)->whereIn('source', $sources)->get()
            ->each(function (InfoDotWork $work) use (&$found) {
                $found[$work->source] = self::receipt($work);
            });

        return $found;
    }

    /** Where the document behind a step stands, in the contract's words. */
    public static function receipt(InfoDotWork $work): WorkReceipt
    {
        $document = $work->document();

        if ($document === null) {
            return new WorkReceipt(ref: 'request-'.$work->id, status: WorkReceipt::OPEN, url: route('infodot.work.open', $work->uuid));
        }

        $status = (string) $document->getAttribute('status');
        $state = match (true) {
            in_array($status, ['void', 'cancelled'], true) => WorkReceipt::CANCELLED,
            in_array($status, self::finished($work->kind), true) => WorkReceipt::DONE,
            default => WorkReceipt::STARTED,
        };

        return new WorkReceipt(
            ref: (string) $document->getKey(),
            status: $state,
            url: route(InfoDotWork::KINDS[$work->kind]['show'], $document->getKey()),
            doneAt: $state === WorkReceipt::DONE ? $document->getAttribute('updated_at')?->toIso8601String() : null,
        );
    }

    /**
     * The statuses in which the document has done what the step asked: a claim approved (and later posted or paid back),
     * an invoice issued (and later paid or overdue), a bill paid, a purchase ordered (and later closed).
     *
     * @return list<string>
     */
    public static function finished(string $kind): array
    {
        return match ($kind) {
            'expense_claim' => ['approved', 'open', 'partially_paid', 'paid'],
            'purchase_request' => ['ordered', 'closed'],
            'invoice' => ['issued', 'partially_paid', 'paid', 'overdue'],
            default => ['paid'],
        };
    }

    /**
     * The local account for an InfoDot person, made from InfoDot's answer when this platform has not met them, and
     * joined to the businesses InfoDot lists for them.
     */
    private function person(string $uuid): ?User
    {
        $user = User::where('infodot_user_uuid', $uuid)->first();

        try {
            if ($user === null) {
                $person = $this->context->for($uuid)['person'] ?? null;

                if (! is_array($person) || ($person['status'] ?? null) !== 'active') {
                    return null;
                }

                $user = ($this->provision)(['user' => [
                    'uuid' => $uuid,
                    'email' => $person['email'] ?? null,
                    'email_verified' => ($person['email_verified'] ?? false) === true,
                    'name' => $person['name'] ?? null,
                ]]);
            }

            if ($user !== null && ($this->follow)($user) === FollowInfoDotContext::ENDED) {
                return null;
            }
        } catch (ClaimRequired) {
            // A local account with that address is waiting for its owner to prove it: nothing is linked on their behalf.
            return null;
        } catch (ConnectUnavailable) {
            // InfoDot could not be asked: go on with what is known here, and refuse if that is not enough.
        }

        return $user;
    }
}
