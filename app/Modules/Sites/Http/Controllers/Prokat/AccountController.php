<?php

namespace App\Modules\Sites\Http\Controllers\Prokat;

use App\Modules\Customers\AccountOrders;
use App\Modules\Customers\Claim\ClaimClosures;
use App\Modules\Customers\Claim\ClaimProof;
use App\Modules\Customers\Claim\ClaimResult;
use App\Modules\Customers\Claim\HistoryClaim;
use App\Modules\Customers\Claim\ProvenClaim;
use App\Modules\Customers\Models\AccountClaim;
use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Customers\Notifications\AccountAlreadyExists;
use App\Modules\Customers\Notifications\AccountLetter;
use App\Modules\Customers\Notifications\VerifyAccountEmail;
use App\Modules\Sites\Support\StorefrontUrl;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * P-423 / ADR 0036: the buyer's account - register, confirm the address, sign in, sign out, get a new password.
 * Everything is the framework's: the `customer` guard, the password broker, signed URLs, the rate limiter
 * (SitesServiceProvider) and the notifications. The cabinet (P-424) only reads; no claim of old orders (P-426): the
 * only page behind the sign-in says who is signed in and offers to leave.
 *
 * Nothing here says whether an address has an account where it can be avoided: the letter for a new password and
 * the letter for a new confirmation get the same answer whoever the address belongs to. (Registering an address
 * that is already confirmed answers as for a new one, and the letter goes to the address's owner - P-427.)
 */
class AccountController extends StorefrontController
{
    private function guard()
    {
        return Auth::guard('customer');
    }

    public function registerForm(Request $request): Response
    {
        return $this->form($request, 'register', ['name' => '', 'email' => '']);
    }

    public function register(Request $request): Response|RedirectResponse
    {
        $values = ['name' => trim((string) $request->input('name')), 'email' => trim((string) $request->input('email'))];
        $problems = $this->problems($request, [
            'name' => ['required', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'min:8', 'max:255', 'confirmed'],
        ], $values);

        $existing = $problems === [] ? CustomerAccount::where('email', $values['email'])->first() : null;
        if ($problems !== []) {
            return $this->form($request, 'register', $values, $problems)->setStatusCode(422);
        }

        // An address somebody confirmed is theirs: nothing changes on the row, the form answers as for a new address
        // (so nobody can ask which addresses have an account), and the letter to the address says what to do (P-427).
        if ($existing?->hasVerifiedEmail()) {
            AccountLetter::attempt($existing, AccountLetter::EXISTS, fn () => $existing->notify(new AccountAlreadyExists(app()->getLocale())));
            $request->session()->flash('account_email', $values['email']);

            return $this->go($request, 'account/verify');
        }

        // An address nobody confirmed is not an owner: whoever registers it again takes it over, so a stranger who
        // typed your address first cannot keep you out of it. Confirmation is what makes an account somebody's.
        $account = $existing ?? new CustomerAccount;
        $account->forceFill(['name' => $values['name'], 'email' => $values['email'], 'password' => (string) $request->input('password')])->save();
        AccountLetter::attempt($account, AccountLetter::VERIFY, fn () => $account->sendEmailVerificationNotification());

        $request->session()->flash('account_email', $values['email']);

        return $this->go($request, 'account/verify');
    }

    public function verifyNotice(Request $request): Response
    {
        return $this->form($request, 'verify', ['email' => (string) $request->session()->get('account_email', '')]);
    }

    public function resend(Request $request): RedirectResponse
    {
        $email = trim((string) $request->input('email'));
        $account = $email === '' ? null : CustomerAccount::where('email', $email)->first();
        if ($account !== null && ! $account->hasVerifiedEmail()) {
            AccountLetter::attempt($account, AccountLetter::VERIFY, fn () => $account->sendEmailVerificationNotification());
        }

        $request->session()->flash('account_email', $email);
        $request->session()->flash('account_status', 'resent');

        return $this->go($request, 'account/verify');
    }

    /** The link of the letter. Signed and with a term (middleware `signed`); the hash ties the link to the address and to the password the row holds (P-427), so a link from before a re-registration is dead. */
    public function verify(Request $request, int $id, string $hash): RedirectResponse
    {
        $account = CustomerAccount::find($id);
        if ($account === null || ! hash_equals(VerifyAccountEmail::hashFor($account), $hash)) {
            abort(403);
        }

        if (! $account->hasVerifiedEmail() && $account->markEmailAsVerified()) {
            event(new Verified($account));
        }
        $request->session()->flash('account_status', 'verified');

        return $this->go($request, 'account/login');
    }

    public function loginForm(Request $request): Response|RedirectResponse
    {
        if ($this->guard()->check()) {
            return $this->go($request, 'account');
        }

        return $this->form($request, 'login', ['email' => '']);
    }

    public function login(Request $request): Response|RedirectResponse
    {
        $values = ['email' => trim((string) $request->input('email'))];
        $problems = $this->problems($request, ['email' => ['required', 'email'], 'password' => ['required']], $values);
        if ($problems !== []) {
            return $this->form($request, 'login', $values, $problems)->setStatusCode(422);
        }

        $credentials = ['email' => $values['email'], 'password' => (string) $request->input('password')];
        // A confirmed address only: the query itself leaves the others out, so they are not even tried.
        $confirmed = $credentials + [fn ($query) => $query->whereNotNull('email_verified_at')];

        if ($this->guard()->attempt($confirmed, $request->boolean('remember'))) {
            $request->session()->regenerate();

            return $this->go($request, 'account');
        }

        // The right password on an address nobody confirmed: say what to do. A wrong one says only that.
        $unconfirmed = $this->guard()->validate($credentials);

        return $this->form($request, 'login', $values, ['email' => $unconfirmed ? 'unconfirmed' : 'credentials'], $unconfirmed ? ['resend' => true] : [])
            ->setStatusCode($unconfirmed ? 403 : 422);
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->guard()->logout();
        $request->session()->regenerateToken();

        return $this->go($request, '');
    }

    public function forgotForm(Request $request): Response
    {
        return $this->form($request, 'forgot', ['email' => '']);
    }

    public function forgot(Request $request): Response
    {
        $values = ['email' => trim((string) $request->input('email'))];
        $problems = $this->problems($request, ['email' => ['required', 'email']], $values);
        if ($problems !== []) {
            return $this->form($request, 'forgot', $values, $problems)->setStatusCode(422);
        }

        // P-439: the same answer whether the address has an account or not - and whatever becomes of the letter. The
        // boundary is the whole broker call (token, link, letter, transport), not the transport: for a known address
        // all of it runs, for an unknown one none of it, so anything that can fail would tell them apart.
        AccountLetter::attempt(
            CustomerAccount::where('email', $values['email'])->first(),
            AccountLetter::RESET,
            fn () => Password::broker('customer_accounts')->sendResetLink(['email' => $values['email']]),
        );

        // The same answer whether the address has an account or not.
        return $this->form($request, 'forgot', ['email' => ''], [], ['sent' => true]);
    }

    public function resetForm(Request $request, string $token): Response
    {
        return $this->form($request, 'reset', ['email' => (string) $request->query('email'), 'token' => $token]);
    }

    public function reset(Request $request, string $token): Response|RedirectResponse
    {
        $values = ['email' => trim((string) $request->input('email')), 'token' => $token];
        $problems = $this->problems($request, [
            'email' => ['required', 'email'],
            'password' => ['required', 'min:8', 'max:255', 'confirmed'],
        ], $values);
        if ($problems !== []) {
            return $this->form($request, 'reset', $values, $problems)->setStatusCode(422);
        }

        $status = Password::broker('customer_accounts')->reset(
            ['email' => $values['email'], 'password' => (string) $request->input('password'), 'password_confirmation' => (string) $request->input('password_confirmation'), 'token' => $token],
            function (CustomerAccount $account, string $password): void {
                $account->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return $this->form($request, 'reset', $values, ['email' => 'token'])->setStatusCode(422);
        }

        $request->session()->flash('account_status', 'reset');

        return $this->go($request, 'account/login');
    }

    /** The cabinet (P-424): who is in, the orders of the buyer with their dates, and the way out. Read only. */
    public function home(Request $request): Response
    {
        $account = $this->guard()->user();

        // P-426: what the claims of this account left out or took back is told on the page: the history may be incomplete.
        $claims = AccountClaim::query()->where('customer_account_id', $account->getKey())->orderBy('id')->get();

        return $this->form($request, 'home', ['name' => $account->name, 'email' => $account->email], [], [
            'orders' => AccountOrders::listFor($account),
            'claims' => $claims,
            'claimStatus' => $request->session()->get('claim_status'),
        ]);
    }

    /** P-426: the form where the buyer names the number of the old orders. */
    public function claimForm(Request $request): Response
    {
        return $this->form($request, 'claim', ['phone' => '', 'name' => '', 'order' => '', 'item' => '', 'month' => '']);
    }

    /**
     * P-426: the number is named, the rule of P-422 decides ({@see HistoryClaim}). The answer is the
     * cabinet, which shows the orders now found and says when the history is incomplete; a number with fewer than nine digits stays
     * on the form. P-430: the number alone gives nothing: a fact from the history on it is asked first ({@see ProvenClaim}; the fact
     * proves taking part in an order, not owning the number). A wrong fact stays on the form; the two limits go to the cabinet.
     */
    public function claim(Request $request): Response|RedirectResponse
    {
        $values = [
            'phone' => trim((string) $request->input('phone')), 'name' => trim((string) $request->input('name')),
            'order' => trim((string) $request->input('order')), 'item' => trim((string) $request->input('item')), 'month' => trim((string) $request->input('month')),
        ];
        $problems = $this->problems($request, [
            'phone' => ['required', 'max:32'], 'name' => ['nullable', 'max:255'],
            'order' => ['nullable', 'max:32'], 'item' => ['nullable', 'max:255'], 'month' => ['nullable', 'max:16'],
        ], $values);
        $proof = ClaimProof::fromInput($values['order'], $values['item'], $values['month']);
        $problems += $proof->shapeProblems();
        if ($problems !== []) {
            return $this->form($request, 'claim', $values, $problems)->setStatusCode(422);
        }

        $result = (new ProvenClaim)->claim($this->guard()->user(), $values['phone'], $values['name'], $proof);
        if ($result->status === ClaimResult::SHORT) {
            return $this->form($request, 'claim', $values, ['phone' => 'short'])->setStatusCode(422);
        }
        if ($result->status === ClaimResult::UNPROVEN) {
            return $this->form($request, 'claim', $values, ['fact' => 'unproven'])->setStatusCode(422);
        }

        $request->session()->flash('claim_status', $result->status);

        return $this->go($request, 'account');
    }

    /** One order of the buyer (P-424). Another client's order answers 404, the same as one that does not exist. */
    public function order(Request $request, int $order): Response
    {
        $found = AccountOrders::find($this->guard()->user(), $order);
        abort_if($found === null, 404);

        return $this->page($request, 'sites.prokat.account.order', 'account/orders/'.$order, [
            'order' => $found,
            'urls' => ['home' => StorefrontUrl::path(app()->getLocale(), 'account')],
        ]);
    }

    /**
     * @param  array<string, list<string>>  $rules
     * @param  array<string, string>  $values  what the form echoes back
     * @return array<string, string> field => code of the first rule it broke
     */
    private function problems(Request $request, array $rules, array $values): array
    {
        $validator = Validator::make($request->all(), $rules);
        $problems = [];
        $validator->passes(); // `failed()` is empty until the rules have run
        foreach ($validator->failed() as $field => $failed) {
            $problems[$field] = strtolower((string) array_key_first($failed));
        }

        return $problems;
    }

    /**
     * @param  array<string, string>  $values
     * @param  array<string, string>  $problems
     * @param  array<string, mixed>  $extra
     */
    private function form(Request $request, string $view, array $values, array $problems = [], array $extra = []): Response
    {
        $locale = app()->getLocale();
        $path = fn (string $tail) => StorefrontUrl::path($locale, $tail);
        $tail = match ($view) {
            'register' => 'account/register',
            'verify' => 'account/verify',
            'login' => 'account/login',
            'forgot' => 'account/forgot-password',
            'home' => 'account',
            'claim' => 'account/claim',
            default => 'account/forgot-password',
        };
        $status = $request->hasSession() ? $request->session()->get('account_status') : null;

        return $this->page($request, 'sites.prokat.account.'.$view, $tail, $extra + [
            'values' => $values,
            // P-432: the numbers shut for this account are told on the claim form and in the cabinet, every time, not once as a flash
            'closures' => in_array($view, ['home', 'claim'], true) ? ClaimClosures::forAccount($this->guard()->user()) : [],
            'problems' => $problems,
            'status' => $status,
            'urls' => [
                'register' => $path('account/register'),
                'login' => $path('account/login'),
                'forgot' => $path('account/forgot-password'),
                'verify' => $path('account/verify'),
                'resend' => $path('account/verify/resend'),
                'logout' => $path('account/logout'),
                'home' => $path(''),
                'account' => $path('account'),
                'claim' => $path('account/claim'),
                'reset' => $path('account/reset-password/'.($values['token'] ?? '')),
            ],
        ]);
    }

    private function go(Request $request, string $tail): RedirectResponse
    {
        return redirect()->to($request->getSchemeAndHttpHost().StorefrontUrl::path(app()->getLocale(), $tail), 303);
    }
}
