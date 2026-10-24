<?php

namespace App\Modules\Customers\Notifications;

use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Orders\Messaging\NoticeLedger;
use App\Modules\Orders\Messaging\NoticeState;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * P-439: the boundary around a letter that a visitor's action sends to an account. The form answers the same
 * whatever happened to the letter; if it could throw for a known address (a link that cannot be built, a template,
 * the mail server) and not for an unknown one, the answer would tell which addresses have an account.
 *
 * The boundary takes EVERYTHING from the building of the letter to its handing over, not only the transport: the
 * measure that opened the card caught a missing route, not SMTP. Nothing is swallowed silently: a failure is a
 * `failed` row of the ledger of telling ({@see NoticeLedger::failAccountLetter()}) and a line in the log, both with
 * the CLASS of the exception only - the message of a transport failure may carry the address or the credentials.
 */
final class AccountLetter
{
    /** The moments, as the ledger's `moment` codes (varchar 16). */
    public const RESET = 'acc-reset';

    public const VERIFY = 'acc-verify';

    public const EXISTS = 'acc-exists';

    /** @return bool true when the call did not throw; the answer to the visitor does not depend on it */
    public static function attempt(?CustomerAccount $account, string $moment, callable $send): bool
    {
        try {
            $send();

            return true;
        } catch (Throwable $e) {
            Log::warning('P-439: the letter "'.$moment.'" to account '.($account?->getKey() ?? '-').' was not sent: '.class_basename($e));

            try {
                if ($account !== null) {
                    NoticeLedger::failAccountLetter($account, $moment, class_basename($e));
                }
            } catch (Throwable $ledger) {
                Log::error('P-439: the failure of the letter "'.$moment.'" was not recorded: '.class_basename($ledger));
            }

            return false;
        }
    }
}
