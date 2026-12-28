<?php

namespace App\Models\Intelligence;

use App\Models\Concerns\HasLedgerContext;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Whether one person wants one kind of notification in one ledger, and where. No row means the defaults. */
class NotificationPreference extends Model
{
    use HasLedgerContext;

    /** The kinds emailed to a person who has never chosen: the ones with a date or another person waiting. The rest are theirs to switch on. */
    public const EMAILED_BY_DEFAULT = ['approval_waiting', 'tax_deadline'];

    /**
     * What a person gets when they have never chosen: everything in the app, two kinds by e-mail, nothing forwarded to Dot.Notify.
     *
     * @return array{in_app: bool, email: bool, notify: bool}
     */
    public static function defaults(string $kind): array
    {
        return ['in_app' => true, 'email' => in_array($kind, self::EMAILED_BY_DEFAULT, true), 'notify' => false];
    }

    protected $fillable = ['user_id', 'team_id', 'member_user_id', 'kind', 'in_app', 'email', 'notify'];

    protected $casts = ['in_app' => 'boolean', 'email' => 'boolean', 'notify' => 'boolean'];

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_user_id');
    }
}
