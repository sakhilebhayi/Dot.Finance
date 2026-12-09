<?php

namespace Dot\Connect\Contracts;

use Dot\Connect\Jwt\Pass;
use Dot\Connect\Work\WorkOrder;
use Dot\Connect\Work\WorkReceipt;
use Dot\Connect\Work\WorkRefused;

/**
 * Implemented by a platform that takes work from InfoDot (contract 0.4, knowledge to execution): a step of a business's
 * process becomes one record here (a task, a checklist, a form) and this platform reports back when it is done. Bind it in
 * a service provider; until then POST /api/connect/v1/work answers 501.
 */
interface WorkReceiver
{
    /**
     * Make the work, in the name of the person the pass is for and with that person's own permissions here. Called again
     * with the same source, return what was made the first time: never a second record.
     *
     * @throws WorkRefused when the person may not do this here, or the work cannot be made as asked
     */
    public function create(WorkOrder $order, Pass $pass): WorkReceipt;

    /**
     * Where the work made for these sources stands now, for InfoDot to catch up on anything it missed. A source this
     * platform never made work for, or holds for another company, is left out.
     *
     * @param  list<string>  $sources
     * @return array<string, WorkReceipt> keyed by source
     */
    public function status(string $companyUuid, array $sources): array;
}
