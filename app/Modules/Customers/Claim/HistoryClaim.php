<?php

namespace App\Modules\Customers\Claim;

use App\Modules\Customers\Etl\PhoneKey;
use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\CustomerAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * P-426 / ADR 0036: the buyer names a number once, and the rule of P-422 ({@see PhoneGroupClass::disposition()},
 * worded in {@see PhoneGroupClass::rule()}) decides which of the client rows on that number the account may now call
 * its own. NO RULE IS INVENTED HERE: every branch below is a sentence of `rule()`.
 *
 *   all      (one row on the number; one_holder; same_person)  every row that holds orders.
 *   second   (same_person_variant)  the rows whose name stands to the name the claimant gave in the same relation
 *            as inside the class: the same name, one shortened or lengthened, or a typo ({@see PhoneGroupAnalyzer::nameRelation()}).
 *            (household)  the rows with the same name, or with the e-mail the account was confirmed on.
 *            No name given: no row.
 *   manager  (different_people)  nothing. (staff_number)  nothing, except a row whose e-mail is the confirmed e-mail of
 *            the account; the staff row itself is nobody's.
 *   nothing  (no_history)  there is nothing to hand over.
 *
 * What goes beyond the classes, and why it is the cautious side: a number carried by ONE row has no class (the analyzer
 * divides only shared numbers), and its disposition is `all`, the very same as `one_holder`; but if that single row is a
 * staff row (the analyzer's own test, {@see PhoneGroupAnalyzer::STAFF_ROW_MIN_ORDERS}) it is kept back like the staff row of
 * a shared number. A row that another account already owns is kept back (UNIQUE(client_id) would refuse it anyway), and a
 * row with no orders is never taken: it holds no history, and taking it would only lock it from its own owner.
 *
 * WHAT THIS DOES NOT TOUCH: `clients` and `orders.customer_id`. The act is a row of `account_claims` and links in
 * `customer_account_client`; the orders stay where they stand, and only the answer to "whose does this account call its own"
 * changes. The act can be undone by a manager ({@see ClaimRevocation}).
 *
 * ONCE PER NUMBER: (account, number) is unique. The second request for the same number is not evaluated and writes
 * nothing, so it can neither duplicate a link nor, with another guess of the name, take what the first refused.
 *
 * NOT CLOSED, and written here so nobody reads this as proof: knowing a number is not owning it (P-422, ADR 0036). Until
 * the owner decides how the number is proved, a claim rests on the class rule alone.
 */
final class HistoryClaim
{
    public function __construct(private readonly PhoneGroupAnalyzer $analyzer = new PhoneGroupAnalyzer) {}

    public function claim(CustomerAccount $account, string $phone, ?string $name = null): ClaimResult
    {
        $key = PhoneKey::of($phone);
        if ($key === null) {
            return new ClaimResult(ClaimResult::SHORT);
        }

        $existing = AccountClaim::query()->where('customer_account_id', $account->getKey())->where('phone_key', $key)->first();
        if ($existing !== null) {
            return new ClaimResult(ClaimResult::REPEAT, $existing);
        }

        [$clients, $orders] = $this->analyzer->load($key);
        $name = trim((string) $name);
        [$class, $given, $withheld] = $this->decide($account, $clients, $orders, $name, $this->ownedElsewhere($account, array_keys($clients)));

        if ($given === [] && $withheld === []) {
            return new ClaimResult(ClaimResult::NOTHING);
        }

        try {
            return DB::transaction(fn (): ClaimResult => $this->record($account, $key, $class, $name, $orders, $given, $withheld));
        } catch (UniqueConstraintViolationException) {
            // Two requests of one account at once: the other one wrote the act. Show it, write nothing.
            return new ClaimResult(ClaimResult::REPEAT, AccountClaim::query()->where('customer_account_id', $account->getKey())->where('phone_key', $key)->firstOrFail());
        }
    }

    /**
     * P-432, READ ONLY: the rows the rule of P-422 would hand to this account on this number now, for putting a claim back.
     *
     * @return list<int>
     */
    public function given(CustomerAccount $account, string $key, ?string $name): array
    {
        [$clients, $orders] = $this->analyzer->load($key);
        [, $given] = $this->decide($account, $clients, $orders, trim((string) $name), $this->ownedElsewhere($account, array_keys($clients)));

        return $given;
    }

    /**
     * READ ONLY. What the number could EVER hand over: the union, over every input a claimant could give for this number
     * (no name; each name on its rows; each e-mail on its rows, as the confirmed e-mail), of the rows given. Writes nothing and
     * reads no account: the question is about the data, "can any claimant get this order", not about one claim. Used by
     * `customers:claims:reach` to count the orders no claim can ever give.
     *
     * @return array{class: ?PhoneGroupClass, orders: int, reachable: int, never: int}
     */
    public function reach(string $phoneKey): array
    {
        [$clients, $orders] = $this->analyzer->load($phoneKey);
        $names = array_unique(array_filter(array_map(fn (array $c): ?string => $c['name'], $clients)));
        $emails = array_unique(array_filter(array_map(fn (array $c): ?string => $c['email'], $clients)));
        $inputs = [['', 'nobody@example.invalid']];
        foreach ($names as $name) {
            $inputs[] = [(string) $name, 'nobody@example.invalid'];
        }
        foreach ($emails as $email) {
            $inputs[] = ['', (string) $email];
        }

        $reachable = [];
        $class = null;
        foreach ($inputs as [$name, $email]) {
            // a stand-in account: only the confirmed e-mail is read; the model is not built through `fill` (it would hash a password)
            $account = new CustomerAccount;
            $account->setRawAttributes(['email' => $email, 'email_verified_at' => '2000-01-01 00:00:00']);
            [$class, $given] = $this->decide($account, $clients, $orders, $name, []);
            $reachable = array_unique([...$reachable, ...$given]);
        }
        $count = count(array_filter($orders, fn (array $o): bool => in_array($o['client'], $reachable, true)));

        return ['class' => $class, 'orders' => count($orders), 'reachable' => $count, 'never' => count($orders) - $count];
    }

    /**
     * @param  array<int, array<string, mixed>>  $clients  keyed by client id, as {@see PhoneGroupAnalyzer::load()}
     * @param  list<array<string, mixed>>  $orders
     * @param  list<int>  $ownedElsewhere  client ids another account owns
     * @return array{0: ?PhoneGroupClass, 1: list<int>, 2: list<int>} class (null: one row), rows given, rows kept back (rows with orders only)
     */
    private function decide(CustomerAccount $account, array $clients, array $orders, string $name, array $ownedElsewhere): array
    {
        $analysis = $this->analyzer->analyze($clients, $orders);
        $class = $analysis['groups'][0]['class'] ?? null;
        $disposition = $class?->disposition() ?? 'all';

        $holders = array_values(array_unique(array_column($orders, 'client')));
        sort($holders);

        $given = [];
        $withheld = [];
        foreach ($holders as $id) {
            $row = $clients[$id];
            $gives = ! isset($analysis['staff_rows'][$id]) && ! in_array($id, $ownedElsewhere, true) && match ($disposition) {
                'all' => true,
                'second' => $this->answersTheSecondQuestion($class, $account, $row, $name),
                'manager' => $class === PhoneGroupClass::StaffNumber && $this->sameEmail($account, $row),
                default => false,
            };
            $gives ? $given[] = $id : $withheld[] = $id;
        }

        return [$class, $given, $withheld];
    }

    private function answersTheSecondQuestion(?PhoneGroupClass $class, CustomerAccount $account, array $row, string $name): bool
    {
        $relation = $name === '' ? 'none' : $this->analyzer->nameRelation($name, $row['name']);

        return match ($class) {
            PhoneGroupClass::SamePersonVariant => in_array($relation, ['same', 'variant'], true),
            PhoneGroupClass::Household => $relation === 'same' || $this->sameEmail($account, $row),
            default => false,
        };
    }

    /** The row's e-mail is the account's, and the account has confirmed it (it cannot sign in otherwise). */
    private function sameEmail(CustomerAccount $account, array $row): bool
    {
        $mine = mb_strtolower(trim((string) $account->email));

        return $account->hasVerifiedEmail() && $mine !== '' && mb_strtolower(trim((string) ($row['email'] ?? ''))) === $mine;
    }

    /** @return list<int> */
    private function ownedElsewhere(CustomerAccount $account, array $clientIds): array
    {
        return DB::table('customer_account_client')->whereIn('client_id', $clientIds)
            ->where('customer_account_id', '!=', $account->getKey())->pluck('client_id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     * @param  list<int>  $given
     * @param  list<int>  $withheld
     */
    private function record(CustomerAccount $account, string $key, ?PhoneGroupClass $class, string $name, array $orders, array $given, array $withheld): ClaimResult
    {
        $claim = AccountClaim::create([
            'customer_account_id' => $account->getKey(), 'phone_key' => $key, 'class' => $class?->value,
            'disposition' => $class?->disposition() ?? 'all', 'outcome' => AccountClaim::REFERRED, 'name_given' => $name === '' ? null : $name,
        ]);

        $now = now();
        $alreadyMine = DB::table('customer_account_client')->where('customer_account_id', $account->getKey())->whereIn('client_id', $given)->pluck('client_id')->map(fn ($id): int => (int) $id)->all();
        foreach (array_diff($given, $alreadyMine) as $id) {
            $inserted = DB::table('customer_account_client')->insertOrIgnore([
                'customer_account_id' => $account->getKey(), 'client_id' => $id, 'claim_id' => $claim->getKey(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($inserted === 0) { // taken by another account between the check and the insert
                $given = array_values(array_diff($given, [$id]));
                $withheld[] = $id;
            }
        }

        $count = fn (array $ids): int => count(array_filter($orders, fn (array $o): bool => in_array($o['client'], $ids, true)));
        $claim->forceFill([
            'rows_given' => count($given), 'rows_withheld' => count($withheld),
            'orders_given' => $count($given), 'orders_withheld' => $count($withheld),
            'outcome' => $given === [] ? AccountClaim::REFERRED : ($withheld === [] ? AccountClaim::GRANTED : AccountClaim::PARTIAL),
        ])->save();

        return new ClaimResult($claim->outcome, $claim);
    }
}
