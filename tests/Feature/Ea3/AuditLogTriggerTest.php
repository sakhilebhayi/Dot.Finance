<?php

namespace Tests\Feature\Ea3;

use App\Models\Account;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsCompanyLedgers;
use Tests\TestCase;

/** EA-3 (D-03): the database itself refuses to change or delete an audit row, with the person-deletion keys still working. */
class AuditLogTriggerTest extends TestCase
{
    use BuildsCompanyLedgers;
    use RefreshDatabase;

    private function personalRow(): array
    {
        $user = User::factory()->withPersonalTeam()->create();
        Account::factory()->for($user)->create();
        $id = DB::table('finance_audit_log')->where('user_id', $user->id)->value('id');
        $this->assertNotNull($id, 'creating an account wrote an audit row');

        return [$user, $id];
    }

    /** The refusal message; the attempt runs in a savepoint so PostgreSQL's aborted-transaction state does not leak into the test. */
    private function refusal(callable $attempt): string
    {
        try {
            DB::transaction($attempt);
        } catch (QueryException $e) {
            return $e->getMessage();
        }

        $this->fail('the database allowed it');
    }

    public function test_the_database_refuses_an_update_of_any_column(): void
    {
        [$user, $id] = $this->personalRow();

        foreach (['action' => 'tampered', 'subject_label' => 'x', 'changes' => '{}', 'actor' => 'system'] as $column => $value) {
            $this->assertStringContainsString('cannot be updated', $this->refusal(fn () => DB::table('finance_audit_log')->where('id', $id)->update([$column => $value])), $column);
        }

        $this->assertNotSame('tampered', DB::table('finance_audit_log')->where('id', $id)->value('action'));
    }

    public function test_the_database_refuses_a_delete_while_the_person_exists_and_for_company_rows(): void
    {
        [$user, $id] = $this->personalRow();

        $this->assertStringContainsString('cannot be deleted', $this->refusal(fn () => DB::table('finance_audit_log')->where('id', $id)->delete()));

        $company = $this->company($this->user());
        $this->companyAccount($company);
        $this->assertGreaterThan(0, DB::table('finance_audit_log')->where('team_id', $company->id)->count());

        $this->assertStringContainsString('cannot be deleted', $this->refusal(fn () => DB::table('finance_audit_log')->where('team_id', $company->id)->delete()));
    }

    public function test_deleting_a_person_still_clears_their_actor_marks_and_removes_their_own_personal_rows(): void
    {
        $owner = $this->user();
        $company = $this->company($owner);
        $editor = User::factory()->create();   // no personal ledger rows of their own
        $this->companyAccount($company);
        DB::table('finance_audit_log')->where('team_id', $company->id)->orderBy('id')->limit(1)->get()->each(
            fn ($row) => DB::table('finance_audit_log')->insert(['team_id' => $company->id, 'user_id' => null, 'action' => 'created', 'actor' => 'user', 'subject_type' => 'account', 'subject_id' => 1, 'actor_user_id' => $editor->id, 'created_at' => now()])
        );
        $before = DB::table('finance_audit_log')->where('actor_user_id', $editor->id)->first();
        $this->assertNotNull($before);

        DB::table('users')->where('id', $editor->id)->delete();

        $after = DB::table('finance_audit_log')->where('id', $before->id)->first();
        $this->assertNotNull($after, 'the company row stays');
        $this->assertNull($after->actor_user_id, 'only the actor mark was cleared');
        $this->assertSame($before->action, $after->action);
        $this->assertSame($before->subject_type, $after->subject_type);

        [$person, $rowId] = $this->personalRow();
        DB::table('teams')->where('user_id', $person->id)->update(['user_id' => $owner->id]); // free the person from team ownership so the delete is only about the log
        DB::table('users')->where('id', $person->id)->delete();
        $this->assertSame(0, DB::table('finance_audit_log')->where('id', $rowId)->count(), 'a deleted person takes their own personal rows with them, as before');
    }
}
