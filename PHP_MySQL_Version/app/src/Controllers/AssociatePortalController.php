<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Env;
use App\Helpers\Flash;
use App\Helpers\View;
use App\Repositories\AssociateBankRepository;
use App\Repositories\AssociateDocumentRepository;
use App\Repositories\AssociateEventRepository;
use App\Repositories\AssociateInvitationRepository;
use App\Repositories\AssociatePortalRepository;
use App\Repositories\AssociateRepository;
use App\Repositories\AuditLogRepository;
use App\Repositories\IncentiveRepository;
use App\Services\AssociatePortalService;
use App\Services\AssociateService;
use App\Services\FileUploadService;

/**
 * Owner decision 1 Nov 2026 ("AS all as recommended"): the associate's own
 * portal. Every page shows only the signed-in associate's own clients,
 * orders, commission and profile — the queries are scoped to their id on
 * the server, never by anything the browser sends.
 */
final class AssociatePortalController
{
    private const LAYOUT = 'layout/associate';

    private static function me(): array
    {
        return AssociatePortalService::current() ?? [];
    }

    /** Q-R8-2: refuses a change by a suspended associate; true when refused (the redirect is sent). */
    private static function refuseWhenSuspended(array $a, string $back): bool
    {
        if (!AssociatePortalService::isSuspended($a)) {
            return false;
        }
        Flash::set('error', AssociatePortalService::SUSPENDED_REFUSED);
        header('Location: ' . $back);
        return true;
    }

    /** A missing record (or another associate's) inside the portal layout: 404, same wording, a way back home. */
    private static function notFound(string $message): void
    {
        http_response_code(404);
        self::render('not_found', ['message' => $message]);
    }

    private static function render(string $view, array $data = []): void
    {
        $a = self::me();
        View::render('associate_portal/' . $view, $data + ['me' => $a, 'unread' => $a ? AssociateEventRepository::unreadNotices((int) $a['id']) : 0,
            'access' => $a ? \App\Services\AssociateAccess::features($a) : []], self::LAYOUT); // D-261: what the access level shows
    }

    // ---------------------------------------------------------------- login

    public function showLogin(array $params): void
    {
        View::render('associate_portal/login', [], self::LAYOUT);
    }

    /** D-431: a brand's own login address (/associate/login/{code}): the login page with the brand's name, remembered in this browser. */
    public function showBrandLogin(array $params): void
    {
        $brand = \App\Repositories\AssociateBrandRepository::findByCode((string) ($params['code'] ?? ''));
        if ($brand !== null) {
            \App\Services\AssociateBrands::rememberLoginBrand($brand);
        }
        header('Location: /associate/login');
    }

    public function login(array $params): void
    {
        $r = AssociatePortalService::attemptLogin(trim((string) ($_POST['email'] ?? '')), (string) ($_POST['password'] ?? ''));
        if ($r['status'] === 'signed_in') { // D-463: a remembered device — no code
            $brand = \App\Services\AssociateBrands::forAssociate(self::me());
            if ($brand !== null) {
                \App\Services\AssociateBrands::rememberLoginBrand($brand);
            }
            header('Location: /associate');
            return;
        }
        if ($r['status'] !== 'code_sent') {
            Flash::set('error', match ($r['status']) {
                'locked' => 'Too many wrong attempts — try again in 15 minutes.',
                'too_many_codes' => \App\Services\TwoFactorService::TOO_MANY_CODES_MESSAGE, // HNT-L04
                'disabled' => 'Your portal access is not active. Please contact your NexaCrest relationship manager.',
                default => 'E-mail or password is not correct.',
            });
            header('Location: /associate/login');
            return;
        }
        if (AssociatePortalService::showCodeOnScreen()) {
            Flash::set('info', 'Development only — your login code is ' . $r['code'] . '.');
        }
        header('Location: /associate/login/code');
    }

    public function showCode(array $params): void
    {
        if (AssociatePortalService::pendingId() === null) {
            header('Location: /associate/login');
            return;
        }
        View::render('associate_portal/code', [], self::LAYOUT);
    }

    public function verifyCode(array $params): void
    {
        if (!AssociatePortalService::verifyCode((string) ($_POST['code'] ?? ''))) {
            Flash::set('error', 'That code is not correct or has expired. Log in again to get a new code.');
            header('Location: /associate/login/code');
            return;
        }
        $brand = \App\Services\AssociateBrands::forAssociate(self::me()); // D-431: the login page shows this brand next time in this browser
        if ($brand !== null) {
            \App\Services\AssociateBrands::rememberLoginBrand($brand);
        }
        header('Location: /associate');
    }

    public function logout(array $params): void
    {
        // QA ACC-15: signing out changes the session, so only the posted form (with
        // its CSRF token) does it; a plain link or <img src> to the address does nothing.
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            header('Location: ' . (AssociatePortalService::currentId() !== null ? '/associate' : '/associate/login'));
            return;
        }
        if (AssociatePortalService::viewAsStaffId() !== null) {
            $id = AssociatePortalService::endViewAs();
            header('Location: /associates/' . (int) $id);
            return;
        }
        AssociatePortalService::logout();
        header('Location: /associate/login');
    }

    /** D-282: "Forgot password?" for associates. */
    public function showForgotPassword(array $params): void
    {
        View::render('associate_portal/forgot_password', [], self::LAYOUT);
    }

    public function forgotPassword(array $params): void
    {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Flash::set('error', $email === '' ? 'Enter your e-mail address.' : 'Enter a valid e-mail address.');
            header('Location: /associate/forgot-password');
            return;
        }
        $link = AssociatePortalService::sendResetLink($email);
        Flash::set('success', "If {$email} belongs to an associate account, we have sent a link to set a new password. The link is valid for 72 hours and works once.");
        if ($link !== null && AssociatePortalService::showCodeOnScreen()) {
            Flash::set('info', 'Development only — link: ' . $link);
        }
        header('Location: /associate/login');
    }

    public function showSetPassword(array $params): void
    {
        $a = AssociatePortalService::associateForSetPassword((string) $params['token']);
        View::render('associate_portal/set_password', ['valid' => $a !== null, 'token' => (string) $params['token'], 'email' => $a['email'] ?? ''], self::LAYOUT);
    }

    public function setPassword(array $params): void
    {
        $token = (string) $params['token'];
        $p = (string) ($_POST['new_password'] ?? '');
        $c = (string) ($_POST['confirm_password'] ?? '');
        $error = match (true) {
            mb_strlen($p) < 10 || !preg_match('/[A-Za-z]/', $p) || !preg_match('/\d/', $p) => 'Use at least 10 characters, with letters and digits.',
            $p !== $c => 'The two passwords do not match.',
            default => null,
        };
        if ($error !== null) {
            Flash::set('error', $error);
            header("Location: /associate/set-password/{$token}");
            return;
        }
        if (!AssociatePortalService::setPassword($token, $p)) {
            Flash::set('error', 'This link has expired or was already used. Use "Forgot password?" on the login page to get a new one.');
            header("Location: /associate/set-password/{$token}");
            return;
        }
        Flash::set('success', 'Password set. Log in with your e-mail and the new password.');
        header('Location: /associate/login');
    }

    // ---------------------------------------------------------------- pages

    public function home(array $params): void
    {
        // D-504 (owner 5 Dec 2026): until he has sent his details, ID proof and address proof, his first stop is the
        // registration page ("Look around first" lets him skip it for this session).
        $me = self::me();
        if ($me !== [] && ($me['status'] ?? '') === 'invited' && empty($_SESSION['associate_registration_later']) && \App\Services\AssociateKyc::needsRegistration($me)) {
            header('Location: /associate/registration');
            return;
        }
        $id = (int) $me['id'];
        self::render('home', [
            'totals' => AssociatePortalRepository::totals($id),
            'clients' => AssociatePortalRepository::clients($id),
            'orders' => self::visibleOrders(array_slice(AssociatePortalRepository::orders($id), 0, 5)),
            'events' => AssociateEventRepository::forAssociate($id, null, 150), // D-467: notices are filtered and limited in the view
            'invitations' => AssociateInvitationRepository::forAssociate($id),
        ]);
        AssociateEventRepository::markNoticesRead($id);
    }

    public function clients(array $params): void
    {
        $id = (int) self::me()['id'];
        self::render('clients', [
            'clients' => AssociatePortalRepository::clients($id),
            'invitations' => AssociateInvitationRepository::forAssociate($id),
            'newLink' => $_SESSION['_associate_new_link'] ?? null,
            'newLinks' => $_SESSION['_associate_new_links'] ?? [], // D-480
            'inviteRows' => $_SESSION['_associate_invite_rows'] ?? [], // D-480: rows sent back with an error
        ]);
        unset($_SESSION['_associate_new_link'], $_SESSION['_associate_new_links'], $_SESSION['_associate_invite_rows']);
    }

    /** D-261: orders with what the associate's access level does not show taken out on the server (FOB value, commission %). */
    private static function visibleOrders(array $orders): array
    {
        $me = self::me();
        return array_map(static fn (array $o): array => \App\Services\AssociateAccess::filterOrder($me, $o), $orders);
    }

    /** D-480 (owner 4 Dec 2026): at most this many buyers at once on "Invite a client". */
    public const MAX_LINKS_AT_ONCE = 10;

    /** D-480: a different example on each row (made-up companies). */
    public const INVITE_EXAMPLES = [
        ['Rotterdam Stone Trading BV', 'Netherlands', 'buyer@rotterdamstone.example'],
        ['Granit Import GmbH', 'Germany', 'einkauf@granitimport.example'],
        ['Marbres du Sud SARL', 'France', 'achats@marbresdusud.example'],
        ['Emirates Stone Supply LLC', 'United Arab Emirates', 'purchase@emiratesstone.example'],
        ['Thames Stone Ltd', 'United Kingdom', 'buying@thamesstone.example'],
        ['Lakeside Granite LLC', 'United States', 'orders@lakesidegranite.example'],
        ['Maple Stone Inc.', 'Canada', 'purchasing@maplestone.example'],
        ['Pacific Granite Pty Ltd', 'Australia', 'buyer@pacificgranite.example'],
        ['Piedras del Norte SA', 'Spain', 'compras@piedrasdelnorte.example'],
        ['Nordic Sten AB', 'Sweden', 'inkop@nordicsten.example'],
    ];

    /**
     * One link per buyer (D-479). D-480 (owner 4 Dec 2026, mockups approved): up to 10 buyers at once — rows typed
     * or filled from a CSV in the browser. Nothing is created unless every row is right; no e-mail is sent to the
     * buyers (owner choice A): the associate copies each link and sends it himself.
     */
    public function createInvitation(array $params): void
    {
        $a = self::me();
        if (self::refuseWhenSuspended($a, '/associate/clients')) {
            return;
        }
        $companies = $_POST['company_name'] ?? '';
        $countries = $_POST['country'] ?? '';
        $companies = is_array($companies) ? array_values($companies) : [$companies];
        $countries = is_array($countries) ? array_values($countries) : [$countries];
        $emails = $_POST['buyer_email'] ?? ''; // D-485: optional, for NexaCrest only
        $emails = is_array($emails) ? array_values($emails) : [$emails];
        $rows = [];
        $typed = [];
        foreach ($companies as $n => $c) {
            $company = trim(is_string($c) ? $c : '');
            $country = trim(is_string($countries[$n] ?? null) ? $countries[$n] : '');
            $email = trim(is_string($emails[$n] ?? null) ? $emails[$n] : '');
            $typed[] = ['company' => mb_substr($company, 0, 255), 'country' => mb_substr($country, 0, 100), 'email' => mb_substr($email, 0, 255)];
            if ($company !== '' || $country !== '' || $email !== '') {
                $rows[] = ['n' => $n + 1, 'company' => $company, 'country' => $country, 'email' => $email];
            }
        }
        $errors = [];
        $seen = [];
        if ($a['status'] !== 'active') {
            $errors[] = 'You can invite clients once your account is active.';
        } elseif ($rows === []) {
            $errors[] = 'Enter the company name and its country.';
        } elseif (count($rows) > self::MAX_LINKS_AT_ONCE) {
            $errors[] = 'At most ' . self::MAX_LINKS_AT_ONCE . ' buyers at once.';
        } else {
            $one = count($rows) === 1;
            foreach ($rows as $r) {
                $at = $one ? '' : "Row {$r['n']}: ";
                $key = mb_strtolower($r['company']);
                if (mb_strlen($r['company']) < 2 || mb_strlen($r['company']) > 255 || $r['country'] === '' || mb_strlen($r['country']) > 100) {
                    $errors[] = $at . 'enter the company name and its country.';
                } elseif ($r['email'] !== '' && (mb_strlen($r['email']) > 255 || filter_var($r['email'], FILTER_VALIDATE_EMAIL) === false)) {
                    $errors[] = $at . "the buyer's e-mail is not a valid address (or leave it empty).";
                } elseif (isset($seen[$key])) {
                    $errors[] = $at . "{$r['company']} is already in row {$seen[$key]}.";
                } elseif (AssociateInvitationRepository::openLinkFor((int) $a['id'], $r['company']) !== null) {
                    $errors[] = $at . "you already have a link for {$r['company']} — see Links and requests.";
                }
                $seen[$key] = $seen[$key] ?? $r['n'];
            }
        }
        if ($errors !== []) {
            if (count($errors) === 1 && !str_starts_with($errors[0], 'Row ')) {
                $errors[0] = ucfirst($errors[0]);
            }
            $_SESSION['_associate_invite_rows'] = array_slice($typed, 0, self::MAX_LINKS_AT_ONCE); // shown again to correct
            Flash::set('error', implode(' ', $errors) . (count($rows) > 1 ? ' No link was made.' : ''));
            header('Location: /associate/clients#invite');
            return;
        }
        $made = [];
        foreach ($rows as $r) {
            $inv = AssociateInvitationRepository::createLink((int) $a['id'], $r['company'], $r['country'], $r['email'] !== '' ? $r['email'] : null);
            AssociateEventRepository::add((int) $a['id'], 'link_created', "Buyer registration link created for {$r['company']} ({$r['country']}).", null, null, $inv['id'], null, false);
            $made[] = ['company' => $r['company'], 'country' => $r['country'], 'url' => rtrim((string) Env::get('APP_URL', ''), '/') . '/invite/' . $inv['token']];
        }
        if (count($made) === 1) {
            $_SESSION['_associate_new_link'] = $made[0]['url'];
            Flash::set('success', "Buyer registration link for {$made[0]['company']} is ready — copy it below and send it to your buyer.");
            header('Location: /associate/clients');
            return;
        }
        $_SESSION['_associate_new_links'] = $made;
        Flash::set('success', count($made) . ' links made — one for each buyer. Each works once, for 30 days. Send each buyer their own link.');
        header('Location: /associate/clients#invite');
    }

    /**
     * D-463 (owner 4 Dec 2026): what an associate can do when his client is stuck — resend the confirmation e-mail,
     * correct the buyer's e-mail, send a new link, ask NexaCrest. All on "My buyer registration links and codes used".
     */
    public function clientHelp(array $params): void
    {
        $a = self::me();
        if (self::refuseWhenSuspended($a, '/associate/clients')) {
            return;
        }
        $id = (int) ($params['id'] ?? 0);
        $link = null;
        [$ok, $message] = match ((string) ($params['action'] ?? '')) {
            'resend-confirmation' => \App\Services\AssociateClientHelp::resendConfirmation($a, $id),
            'buyer-email' => \App\Services\AssociateClientHelp::correctBuyerEmail($a, $id, (string) ($_POST['email'] ?? '')),
            'new-link' => (static function () use ($a, $id, &$link): array {
                [$ok, $msg, $link] = \App\Services\AssociateClientHelp::newLink($a, $id);
                return [$ok, $msg];
            })(),
            'ask' => \App\Services\AssociateClientHelp::ask($a, $id, (string) ($_POST['reason'] ?? ''), (string) ($_POST['note'] ?? '')),
            default => [false, 'Unknown action.'],
        };
        if ($link !== null) {
            $_SESSION['_associate_new_link'] = $link;
        }
        Flash::set($ok ? 'success' : 'error', $message);
        header('Location: /associate/clients#links');
    }

    public function cancelInvitation(array $params): void
    {
        $a = self::me();
        if (self::refuseWhenSuspended($a, '/associate/clients')) {
            return;
        }
        $inv = AssociateInvitationRepository::find((int) $params['id']);
        if ($inv === null || (int) $inv['associate_id'] !== (int) $a['id']) {
            self::notFound('Invitation not found.');
            return;
        }
        if (!AssociateInvitationRepository::isUsable($inv)) {
            Flash::set('error', 'This invitation can no longer be cancelled.');
        } else {
            AssociateInvitationRepository::setStatus((int) $inv['id'], 'cancelled');
            AssociateEventRepository::add((int) $a['id'], 'link_cancelled', "Buyer registration link for {$inv['company_name']} cancelled.", null, null, (int) $inv['id'], null, false);
            Flash::set('success', 'Invitation cancelled.');
        }
        header('Location: /associate/clients');
    }

    public function orders(array $params): void
    {
        self::render('orders', ['orders' => self::visibleOrders(AssociatePortalRepository::orders((int) self::me()['id']))]);
    }

    public function order(array $params): void
    {
        $id = (int) self::me()['id'];
        $rows = AssociatePortalRepository::orders($id, (int) $params['id']);
        if ($rows === []) {
            self::notFound('Order not found.');
            return;
        }
        self::render('order', ['o' => self::visibleOrders([$rows[0]])[0], 'events' => array_values(array_filter(AssociateEventRepository::forAssociate($id), static fn (array $e): bool => (int) $e['order_id'] === (int) $rows[0]['id']))]);
    }

    public function commission(array $params): void
    {
        $id = (int) self::me()['id'];
        // D-263: the portal shows only the last N months of commission (plus anything still unpaid).
        $months = \App\Services\AssociateCommission::portalMonths();
        $payouts = AssociatePortalRepository::portalPayouts($id, $months);
        if (($_GET['format'] ?? '') === 'csv') {
            // QA Round 8, R8-N03: through the shared CSV writer, so a cell like =HYPERLINK(...) is plain text in Excel.
            // D-484 (owner 4 Dec 2026, confirmed twice): the rupee amount first, then the order currency (was D-264: order currency first).
            if (true) { // D-469 (owner 4 Dec 2026): every associate is paid in rupees — the rupee columns for all (was isIndia)
                \App\Helpers\Csv::send('commission-statement.csv',
                    ['Incentive month', 'Order', 'Client', 'You are paid (INR, fixed)', 'Commission (order currency)', 'Currency', 'Fixed at (INR per unit)', 'Fixed on', 'Status', 'Paid on', 'Paid INR', 'TDS INR', 'Reference', 'Note'],
                    array_map(static fn (array $p): array => [$p['incentive_month'], $p['order_reference'], $p['company_legal_name'], $p['amount_inr'], $p['amount_fc'], $p['currency_code'], $p['fixed_rate'], $p['fixed_on'], $p['status'], $p['paid_on'], $p['paid_inr'], $p['tds_inr'], $p['paid_reference'] ?? '', $p['note'] ?? $p['hold_reason'] ?? ''], $payouts));
                return;
            }
            \App\Helpers\Csv::send('commission-statement.csv',
                ['Incentive month', 'Order', 'Client', 'Commission', 'Currency', 'Status', 'Paid on', 'Reference', 'Note'],
                array_map(static fn (array $p): array => [$p['incentive_month'], $p['order_reference'], $p['company_legal_name'], $p['amount_fc'], $p['currency_code'], $p['status'], $p['paid_on'], $p['paid_reference'] ?? '', $p['note'] ?? $p['hold_reason'] ?? ''], $payouts));
            return;
        }
        self::render('commission', ['payouts' => $payouts, 'totals' => AssociatePortalRepository::totals($id, $months), 'print' => ($_GET['print'] ?? '') === '1',
            'documents' => self::portalDocuments($id),
            'advices' => \App\Services\AssociatePaymentAdvice::forAssociate($id), // D-410 (8): "Payments to you"
            // D-292: the current % and "How it works" at the top; the % fixed on each order in the list.
            'headline' => self::commissionHeadline(self::me()), 'commissionSettings' => \App\Services\AssociateCommission::settings()]);
    }

    public function uploadInvoice(array $params): void
    {
        $a = self::me();
        $payout = IncentiveRepository::findPayout((int) $params['id']);
        if ($payout === null || $payout['payee_kind'] !== 'associate' || (int) $payout['associate_id'] !== (int) $a['id']) {
            self::notFound('Payout not found.');
            return;
        }
        $no = trim((string) ($_POST['invoice_no'] ?? ''));
        if ($no === '' || mb_strlen($no) > 100) {
            Flash::set('error', 'Enter your invoice number.');
            header('Location: /associate/commission');
            return;
        }
        try {
            $fileId = FileUploadService::handleUpload('invoice_file', 'associate_document', 'associates/documents', null, null, null, null, (string) $a['name'], 'Associate commission invoice');
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
            header('Location: /associate/commission');
            return;
        }
        AssociateDocumentRepository::add((int) $a['id'], 'invoice', $fileId, (int) $payout['id'], $no, true, null);
        AssociateEventRepository::add((int) $a['id'], 'invoice_uploaded', "Invoice {$no} uploaded for the commission on order " . $payout['order_id'] . '.', null, (int) $payout['order_id'], null, null, false);
        AuditLogRepository::log(null, 'ASSOCIATE_INVOICE_UPLOADED', 'incentive_payouts', (int) $payout['id'], null, null, $no);
        Flash::set('success', "Invoice {$no} received.");
        header('Location: /associate/commission');
    }


    /**
     * D-292 (owner 11 Nov 2026): the associate's current % only — "5%" + "of the FOB value of each order from
     * the clients you introduced" — and only with "Show commission %" (D-261). Null otherwise.
     * @return array{rate:string,text:string}|null
     */
    public static function commissionHeadline(array $me): ?array
    {
        if ((int) ($me['no_commission'] ?? 0) === 1 || !\App\Services\AssociateAccess::allows($me, 'commission_pct')) {
            return null;
        }
        [$level] = \App\Services\AssociateCommission::levelForAssociate($me, null);
        if ($level === null) {
            return null;
        }
        return ['rate' => \App\Services\AssociateCommission::rateLabel($level),
            'text' => ($level['kind'] ?? 'pct') === 'pct' ? 'of the FOB value of each order from the clients you introduced' : 'on each order from the clients you introduced'];
    }

    public function profile(array $params): void
    {
        $id = (int) self::me()['id'];
        $me = self::me();
        [$level] = \App\Services\AssociateCommission::levelForAssociate($me, null);
        $documents = self::portalDocuments($id);
        self::render('profile', ['banks' => AssociateBankRepository::forAssociate($id), 'documents' => $documents, 'kyc' => \App\Services\AssociateKyc::checklist($me, $documents),
            // D-263: the rate only (no level name, no ladder wording), and only with "Show commission %".
            'commissionNow' => \App\Services\AssociateAccess::allows($me, 'commission_pct')
                ? (($me['commission_mode'] ?? 'ladder') === 'fixed' ? 'Your commission: ' : 'Your commission on your next order: ') . \App\Services\AssociateCommission::rateLabel($level)
                : 'Your commission is as set out in your agreement.',
            'commissionSettings' => \App\Services\AssociateCommission::settings(), 'headline' => self::commissionHeadline($me)]);
    }

    /** D-255 (5 Nov 2026): the P3 price list is replaced by the catalogue and price requests. */
    public function prices(array $params): void
    {
        header('Location: /associate/catalogue');
    }

    /**
     * Owner decision D-255 (5 Nov 2026): the catalogue — products the associate may
     * price, with no prices, supplier names or quarry locations; "Get price" on each.
     */
    public function catalogue(array $params): void
    {
        $me = self::me();
        self::render('catalogue', [
            'products' => \App\Services\PriceRequestService::catalogue($me),
            'left' => \App\Services\PriceRequestService::leftToday($me),
            'limit' => \App\Services\PriceRequestService::dailyLimit($me),
            'requests' => array_map(static function (array $r): array { unset($r['figures']); return $r; }, \App\Services\PriceRequestService::forAssociate((int) $me['id'], 20)), // never the full figures (cost) — D-255
        ]);
    }

    public function getPriceForm(array $params): void
    {
        $me = self::me();
        $product = \App\Repositories\ProductRepository::find((int) ($params['id'] ?? 0));
        if ($product === null || !\App\Services\PriceRequestService::mayPrice($me, $product)) {
            Flash::set('error', 'That product is not in your catalogue.');
            header('Location: /associate/catalogue');
            return;
        }
        self::render('get_price', [
            'product' => $product,
            'specs' => \App\Services\ProductSpecs::offered($product),
            'left' => \App\Services\PriceRequestService::leftToday($me),
        ]);
    }

    public function requestPrice(array $params): void
    {
        $me = self::me();
        $productId = (int) ($params['id'] ?? 0);
        if (self::refuseWhenSuspended($me, "/associate/catalogue/{$productId}")) {
            return;
        }
        $product = \App\Repositories\ProductRepository::find($productId);
        if ($product === null || !\App\Services\PriceRequestService::inAssociateBrand($me, $product)) { // D-435
            Flash::set('error', 'That product is not in your catalogue.');
            header('Location: /associate/catalogue');
            return;
        }
        $selection = [];
        foreach ((array) ($_POST['spec'] ?? []) as $specId => $optionId) {
            if (filter_var($specId, FILTER_VALIDATE_INT) !== false && filter_var($optionId, FILTER_VALIDATE_INT) !== false) {
                $selection[(int) $specId] = (int) $optionId;
            }
        }
        [$id, $error] = \App\Services\PriceRequestService::create($me, $product, $selection, !empty($_POST['other']), isset($_POST['note']) ? (string) $_POST['note'] : null);
        if ($error !== null) {
            Flash::set('error', $error);
            Flash::setOld($_POST);
            header("Location: /associate/catalogue/{$productId}");
            return;
        }
        header("Location: /associate/price-requests/{$id}");
    }

    public function priceRequest(array $params): void
    {
        $me = self::me();
        $r = \App\Services\PriceRequestService::find((int) ($params['id'] ?? 0));
        if ($r === null || (int) $r['associate_id'] !== (int) $me['id']) {
            http_response_code(404);
            Flash::set('error', 'That price request was not found.');
            header('Location: /associate/catalogue');
            return;
        }
        unset($r['figures']); // never the full figures (cost) — D-255
        $__product = \App\Repositories\ProductRepository::find((int) $r['product_id']);
        // Owner decision D-339: the associate's own two prices (their level only) per CBM / SQM / SQFT
        // at the requested thickness — the same prices, nothing new is priced.
        $__mm = $__product !== null ? \App\Services\UnitPrices::selectionThicknessMm($__product, (string) ($r['selection'] ?? '')) : null;
        $otherUnits = $r['quote'] !== null ? [
            'quote' => \App\Services\UnitPrices::convert((float) $r['quote'], (string) ($r['unit'] ?? ''), $__mm),
            'lowest' => \App\Services\UnitPrices::convert((float) $r['lowest'], (string) ($r['unit'] ?? ''), $__mm),
            'mm' => $__mm,
        ] : null;
        self::render('price_request', [
            'r' => $r,
            'otherUnits' => $otherUnits,
            'product' => $__product,
            'status' => \App\Services\PriceRequestService::displayStatus($r),
            'breakdown' => $r['breakdown'] !== null ? (json_decode((string) $r['breakdown'], true) ?: []) : [],
            'left' => \App\Services\PriceRequestService::leftToday($me),
        ]);
    }

    public function saveProfile(array $params): void
    {
        $a = self::me();
        if (self::refuseWhenSuspended($a, '/associate/profile')) {
            return;
        }
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));
        $pan = strtoupper(trim((string) ($_POST['pan'] ?? '')));
        $gstin = strtoupper(trim((string) ($_POST['gstin'] ?? '')));
        $error = match (true) {
            $phone === '' || mb_strlen($address) < 10 => 'Enter your phone number and your full address — both are needed for your agreement.', // D-461
            mb_strlen($phone) > 40 || mb_strlen($address) > 1000 => 'Phone or address is too long.',
            $pan !== '' && $a['based_in'] === 'india' && !preg_match('/^[A-Z]{5}\d{4}[A-Z]$/', $pan) => 'Enter the PAN as on the card (e.g. ABCDE1234F).',
            $gstin !== '' && !preg_match('/^\d{2}[A-Z0-9]{13}$/', $gstin) => 'Enter the 15-character GSTIN, or leave it empty.',
            default => null,
        };
        if ($error !== null) {
            Flash::set('error', $error);
        } else {
            AssociateRepository::setFields((int) $a['id'], ['phone' => $phone ?: null, 'address' => $address ?: null, 'pan' => $pan ?: null, 'gstin' => $gstin ?: null]);
            AuditLogRepository::log(null, 'ASSOCIATE_PROFILE_UPDATED', 'associates', (int) $a['id']);
            Flash::set('success', 'Profile saved.');
        }
        header('Location: /associate/profile');
    }

    /** D-504 (owner 5 Dec 2026): "Finish your registration" — his details, ID proof and address proof on one page. */
    public function registration(array $params): void
    {
        $a = self::me();
        if (($params['later'] ?? null) === '1' || ($_GET['later'] ?? '') === '1') {
            $_SESSION['associate_registration_later'] = 1;
            header('Location: /associate');
            return;
        }
        $docs = AssociateDocumentRepository::forAssociate((int) $a['id']);
        $idKinds = ($a['based_in'] ?? 'india') === 'india' ? ['aadhaar', 'identity'] : ['identity'];
        $onFile = static fn (array $kinds): ?array => array_values(array_filter($docs, static fn (array $d): bool => in_array($d['kind'], $kinds, true) && !in_array($d['status'], ['rejected', 'removed'], true)))[0] ?? null;
        self::render('registration', ['idDoc' => $onFile($idKinds), 'addressDoc' => $onFile(['address']), 'panDoc' => $onFile(['pan']),
            'needed' => \App\Services\AssociateKyc::needsRegistration($a)]);
    }

    /** D-504: saves the registration; "Send for checking" needs everything, "Save and finish later" keeps what is typed. */
    public function saveRegistration(array $params): void
    {
        $a = self::me();
        if (self::refuseWhenSuspended($a, '/associate')) {
            return;
        }
        $india = ($a['based_in'] ?? 'india') === 'india';
        $later = isset($_POST['later']);
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));
        $pan = strtoupper(trim((string) ($_POST['pan'] ?? '')));
        $gstin = strtoupper(trim((string) ($_POST['gstin'] ?? '')));
        $taxId = trim((string) ($_POST['tax_id'] ?? ''));
        $back = static function (string $msg): void {
            Flash::set('error', $msg);
            header('Location: /associate/registration');
        };
        $docs = AssociateDocumentRepository::forAssociate((int) $a['id']);
        $onFile = static fn (array $kinds): bool => array_filter($docs, static fn (array $d): bool => in_array($d['kind'], $kinds, true) && !in_array($d['status'], ['rejected', 'removed'], true)) !== [];
        $idKinds = $india ? ['aadhaar', 'identity'] : ['identity'];
        $hasIdFile = !empty($_FILES['id_file']['name']);
        $hasAddressFile = !empty($_FILES['address_file']['name']);
        $sameAsId = !empty($_POST['id_shows_address']);
        $error = match (true) {
            mb_strlen($phone) > 40 || mb_strlen($address) > 1000 || mb_strlen($taxId) > 50 => 'Phone, address or tax ID is too long.',
            $pan !== '' && $india && !preg_match('/^[A-Z]{5}\d{4}[A-Z]$/', $pan) => 'Enter the PAN as on the card (e.g. ABCDE1234F).',
            $gstin !== '' && !preg_match('/^\d{2}[A-Z0-9]{13}$/', $gstin) => 'Enter the 15-character GSTIN, or leave it empty.',
            $later => null,
            $phone === '' || mb_strlen($address) < 10 => 'Enter your phone number and your full address.',
            $india && $pan === '' && trim((string) ($a['pan'] ?? '')) === '' && !$onFile(['pan']) => 'Enter your PAN.',
            !$hasIdFile && !$onFile($idKinds) => 'Upload your ID proof.',
            !$hasAddressFile && !$sameAsId && !$onFile(['address']) => 'Upload your address proof, or tick "My ID proof also shows my address".',
            default => null,
        };
        if ($error !== null) {
            $back($error);
            return;
        }
        $fields = array_filter(['phone' => $phone, 'address' => $address, 'pan' => $india ? $pan : '', 'gstin' => $india ? $gstin : '', 'tax_id' => $india ? '' : $taxId], static fn (string $v): bool => $v !== '');
        if ($fields !== []) {
            AssociateRepository::setFields((int) $a['id'], $fields);
            AuditLogRepository::log(null, 'ASSOCIATE_PROFILE_UPDATED', 'associates', (int) $a['id'], null, null, null, 'Registration (D-504)');
        }
        $a = AssociateRepository::find((int) $a['id']) ?? $a;
        $sent = [];
        if ($hasIdFile) {
            $kind = $india && ($_POST['id_kind'] ?? '') === 'aadhaar' ? 'aadhaar' : 'identity';
            [$reference, $idDocType, $refError] = \App\Services\AssociateKyc::checkUpload($kind, (string) ($_POST['id_reference'] ?? ''), (string) ($_POST['id_doc_type'] ?? ''));
            if ($refError !== null) {
                $back($refError);
                return;
            }
            try {
                $idFileId = FileUploadService::handleUpload('id_file', 'associate_document', 'associates/documents', null, null, null,
                    \App\Services\AssociateKyc::appFileName($kind, (string) $a['name'], (string) ($_FILES['id_file']['name'] ?? '')), (string) $a['name'], AssociateDocumentRepository::KINDS[$kind]);
            } catch (\Throwable $e) {
                Flash::setErrorFromException($e);
                header('Location: /associate/registration');
                return;
            }
            AssociateDocumentRepository::add((int) $a['id'], $kind, $idFileId, null, $reference, true, null, $idDocType);
            $sent[] = $kind;
            if ($sameAsId && !$hasAddressFile && !$onFile(['address'])) {
                AssociateDocumentRepository::add((int) $a['id'], 'address', $idFileId, null, null, true, null);
                $sent[] = 'address';
            }
        }
        if ($hasAddressFile) {
            try {
                $addrFileId = FileUploadService::handleUpload('address_file', 'associate_document', 'associates/documents', null, null, null,
                    \App\Services\AssociateKyc::appFileName('address', (string) $a['name'], (string) ($_FILES['address_file']['name'] ?? '')), (string) $a['name'], AssociateDocumentRepository::KINDS['address']);
            } catch (\Throwable $e) {
                Flash::setErrorFromException($e);
                header('Location: /associate/registration');
                return;
            }
            AssociateDocumentRepository::add((int) $a['id'], 'address', $addrFileId, null, null, true, null);
            $sent[] = 'address';
        }
        foreach ($sent as $kind) {
            AuditLogRepository::log(null, 'ASSOCIATE_DOCUMENT_UPLOADED', 'associates', (int) $a['id'], 'kind', null, $kind);
            \App\Services\AssociateKyc::notifyStaffOfUpload($a, $kind);
        }
        if ($later) {
            $_SESSION['associate_registration_later'] = 1;
            Flash::set('success', 'Saved — you can finish your registration any time from Home.');
            header('Location: /associate');
            return;
        }
        AuditLogRepository::log(null, 'ASSOCIATE_REGISTRATION_SENT', 'associates', (int) $a['id']);
        unset($_SESSION['associate_registration_later']);
        Flash::set('success', 'Thank you — NexaCrest will check your ID proof and address proof and then send you your agreement to sign.');
        header('Location: /associate');
    }

    public function uploadDocument(array $params): void
    {
        $a = self::me();
        if (self::refuseWhenSuspended($a, '/associate/profile')) {
            return;
        }
        $kind = (string) ($_POST['kind'] ?? '');
        if (!in_array($kind, AssociateDocumentRepository::uploadKinds((string) ($a['based_in'] ?? '')), true)) {
            Flash::set('error', 'Choose what the document is.');
            header('Location: /associate/profile');
            return;
        }
        if ($kind === 'video_kyc') { // D-456: the video he recorded, with the one-time code his portal showed him
            self::uploadOwnVideo($a);
            return;
        }
        // Owner decision D-251 (A4): the document's number / reference, checked per kind (Aadhaar: last 4 digits only).
        // D-290: an ID document carries its type and number; ID and address proofs get app-set file names.
        [$reference, $idDocType, $refError] = \App\Services\AssociateKyc::checkUpload($kind, (string) ($_POST['reference'] ?? ''), (string) ($_POST['id_doc_type'] ?? ''));
        if ($refError !== null) {
            Flash::set('error', $refError);
            header('Location: /associate/profile');
            return;
        }
        try {
            $fileId = FileUploadService::handleUpload('document_file', 'associate_document', 'associates/documents', null, null, null,
                \App\Services\AssociateKyc::appFileName($kind, (string) $a['name'], (string) ($_FILES['document_file']['name'] ?? '')), (string) $a['name'], AssociateDocumentRepository::KINDS[$kind]);
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
            header('Location: /associate/profile');
            return;
        }
        AssociateDocumentRepository::add((int) $a['id'], $kind, $fileId, null, $reference, true, null, $idDocType);
        AuditLogRepository::log(null, 'ASSOCIATE_DOCUMENT_UPLOADED', 'associates', (int) $a['id'], 'kind', null, $kind);
        \App\Services\AssociateKyc::notifyStaffOfUpload($a, $kind);
        Flash::set('success', AssociateDocumentRepository::KINDS[$kind] . ' received — NexaCrest will check it.');
        header('Location: /associate/profile');
    }

    /**
     * D-456 (owner 4 Dec 2026): the video KYC the associate recorded himself — MP4 / MOV / WebM up to 50 MB, with the
     * one-time code he was shown (it must still be valid); a new code is made after the upload. Staff check it and
     * accept or reject it like any other document.
     */
    private static function uploadOwnVideo(array $a): void
    {
        $code = (string) ($a['video_kyc_code'] ?? '');
        $until = substr((string) ($a['video_kyc_code_until'] ?? ''), 0, 10);
        if ($code === '' || $until === '' || $until < date('Y-m-d')) {
            Flash::set('error', 'Your video code has run out. Please record the video again with the new code shown under "Video KYC".');
            header('Location: /associate/profile#kyc');
            return;
        }
        try {
            $fileId = FileUploadService::handleUpload('document_file', 'associate_video_self', 'associates/documents', null, null, null,
                \App\Services\AssociateKyc::appFileName('video_kyc', (string) $a['name'], (string) ($_FILES['document_file']['name'] ?? '')), (string) $a['name'], AssociateDocumentRepository::KINDS['video_kyc']);
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
            header('Location: /associate/profile#kyc');
            return;
        }
        AssociateDocumentRepository::add((int) $a['id'], 'video_kyc', $fileId, null, 'Code ' . $code, true, null);
        \App\Config\Database::connection()->prepare('UPDATE associates SET video_kyc_code = NULL, video_kyc_code_until = NULL WHERE id = :id')->execute(['id' => (int) $a['id']]);
        AuditLogRepository::log(null, 'ASSOCIATE_DOCUMENT_UPLOADED', 'associates', (int) $a['id'], 'kind', null, 'video_kyc');
        \App\Services\AssociateKyc::notifyStaffOfUpload($a, 'video_kyc');
        Flash::set('success', 'Your video KYC was received — NexaCrest will check it.');
        header('Location: /associate/profile#kyc');
    }

    /** Bank details: a request; the verified account keeps being used until Accounts verify the new one (AS-7). */
    public function requestBank(array $params): void
    {
        $a = self::me();
        if (self::refuseWhenSuspended($a, '/associate/profile')) {
            return;
        }
        $result = AssociateAdminController::validateBank($a, $_POST);
        if (is_string($result)) {
            Flash::set('error', $result);
            header('Location: /associate/profile');
            return;
        }
        try {
            $result['proof_file_id'] = FileUploadService::handleUpload('proof_file', 'associate_document', 'associates/bank', null, null, null, null, (string) $a['name'], 'Bank proof');
        } catch (\Throwable $e) {
            Flash::set('error', 'Attach a cancelled cheque or a bank letter (PDF or image).');
            header('Location: /associate/profile');
            return;
        }
        $id = AssociateBankRepository::request((int) $a['id'], $result, true, null);
        // D-293: the associate confirms it first (code to their registered e-mail), then NexaCrest verifies it.
        \App\Services\AssociateBankConfirmation::start($id, $a, true, null);
        // D-281: the relationship manager and Accounts & Finance's verifiers.
        \App\Repositories\NotificationRepository::notifyRouted(\App\Repositories\PermissionRepository::usersWithPermission('manage_associate_bank'), \App\Services\StaffRouting::forAssociate($a, true),
            'associate_bank_change', null, "Associate {$a['name']} asked to change their bank details — they confirm them first, then one person verifies them.");
        Flash::set('success', 'New bank details received. Please confirm them now with the code we e-mail you. ' . AssociateService::bankPaymentsSentence((int) $a['id']));
        header('Location: /associate/bank/confirm');
    }

    // ---------------------------------------------------------------- D-293: the associate confirms new bank details

    /** The confirm page: current vs new, last 4 digits, the e-mailed code, "These are my bank details". */
    public function showBankConfirm(array $params): void
    {
        $me = self::me();
        $b = \App\Services\AssociateBankConfirmation::open((int) $me['id']);
        if ($b === null) {
            Flash::set('info', 'No new bank details are waiting for your confirmation.');
            header('Location: /associate/profile');
            return;
        }
        $devCode = $_SESSION['associate_bank_code_dev'] ?? null;
        unset($_SESSION['associate_bank_code_dev']);
        self::render('bank_confirm', ['b' => $b, 'current' => AssociateBankRepository::usable((int) $me['id']),
            'byName' => (int) $b['requested_by_associate'] === 1 ? 'you' : 'NexaCrest (from your signed form)', 'maskedEmail' => \App\Services\BankDetailsCheck::maskEmail((string) ($me['email'] ?? '')),
            'devCode' => \App\Services\AssociatePortalService::showCodeOnScreen() ? $devCode : null]);
    }

    public function sendBankCode(array $params): void
    {
        $me = self::me();
        $b = \App\Services\AssociateBankConfirmation::open((int) $me['id']);
        if ($b === null) {
            Flash::set('error', 'No new bank details are waiting for your confirmation.');
            header('Location: /associate/profile');
            return;
        }
        \App\Services\AssociateBankConfirmation::sendCode($me, $b)
            ? Flash::set('success', 'We e-mailed a 6-digit code to ' . \App\Services\BankDetailsCheck::maskEmail((string) $me['email']) . '. It is valid for ' . \App\Services\BankDetailsCheck::CODE_MINUTES . ' minutes.')
            : Flash::set('error', 'There is no e-mail address on your account — contact NexaCrest.');
        header('Location: /associate/bank/confirm');
    }

    public function confirmBank(array $params): void
    {
        $me = self::me();
        $b = \App\Services\AssociateBankConfirmation::open((int) $me['id']);
        $error = $b === null ? 'No new bank details are waiting for your confirmation.'
            : \App\Services\AssociateBankConfirmation::confirm($me, (int) $b['id'], (string) ($_POST['last4'] ?? ''), (string) ($_POST['code'] ?? ''), !empty($_POST['mine']));
        if ($error !== null) {
            Flash::set('error', $error);
            header('Location: ' . ($b === null ? '/associate/profile' : '/associate/bank/confirm'));
            return;
        }
        Flash::set('success', 'Thank you — confirmed. NexaCrest will now check the new details. ' . \App\Services\AssociateBankConfirmation::usableSentence((int) $me['id']));
        header('Location: /associate/profile');
    }

    public function bankNotMe(array $params): void
    {
        $me = self::me();
        $b = \App\Services\AssociateBankConfirmation::open((int) $me['id']);
        if ($b === null || !\App\Services\AssociateBankConfirmation::notMe($me, (int) $b['id'])) {
            Flash::set('error', 'No new bank details are waiting for your confirmation.');
            header('Location: /associate/profile');
            return;
        }
        Flash::set('error', \App\Services\AssociateBankConfirmation::NOT_ME_MESSAGE);
        header('Location: /associate/profile');
    }

    /** D-410 (8): the associate downloads their own payment advice (PDF or Word). */
    public function paymentAdvice(array $params): void
    {
        $a = self::me();
        $advice = \App\Services\AssociatePaymentAdvice::find((int) ($params['id'] ?? 0));
        if ($advice === null || (int) $advice['associate_id'] !== (int) $a['id']) {
            self::notFound('Payment advice not found.'); // audit 4 Dec 2026: inside the portal layout, not bare text
            return;
        }
        AssociateAdminController::sendAdvice($advice, (string) ($params['format'] ?? 'pdf'));
    }

    /** D-417: the associate's documents without the staff-only kinds (the video KYC recording). */
    private static function portalDocuments(int $id): array
    {
        return array_values(array_filter(AssociateDocumentRepository::forAssociate($id),
            static fn (array $d): bool => AssociateDocumentRepository::visibleToAssociate($d)));
    }

    /** D-458 (owner 4 Dec 2026): he removes his own upload while it is still Pending; the file is kept and the Audit Log says so. */
    public function removeDocument(array $params): void
    {
        $a = self::me();
        if (self::refuseWhenSuspended($a, '/associate/profile')) {
            return;
        }
        $doc = AssociateDocumentRepository::find((int) $params['id']);
        if ($doc === null || (int) $doc['associate_id'] !== (int) $a['id'] || !AssociateDocumentRepository::removableByAssociate($doc)
            || !AssociateDocumentRepository::removeByAssociate((int) $doc['id'], (int) $a['id'])) {
            Flash::set('error', 'Only a document you uploaded that NexaCrest has not checked yet can be removed.');
        } else {
            AuditLogRepository::log(null, 'ASSOCIATE_DOCUMENT_REMOVED', 'associate_documents', (int) $doc['id'], 'status', 'received', 'removed', 'Removed by the associate while pending: ' . (AssociateDocumentRepository::KINDS[$doc['kind']] ?? $doc['kind']));
            Flash::set('success', (AssociateDocumentRepository::KINDS[$doc['kind']] ?? 'Document') . ' removed.');
        }
        header('Location: /associate/profile#kyc');
    }

    public function downloadDocument(array $params): void
    {
        $a = self::me();
        $doc = AssociateDocumentRepository::find((int) $params['id']);
        if ($doc === null || (int) $doc['associate_id'] !== (int) $a['id'] || !AssociateDocumentRepository::visibleToAssociate($doc)) {
            self::notFound('Document not found.'); // audit 4 Dec 2026: inside the portal layout, not bare text
            return;
        }
        // D-261: TDS paperwork (Form 16A / 15CA / 15CB) only with "TDS certificates".
        if (in_array((string) $doc['kind'], \App\Services\AssociateAccess::TDS_KINDS, true) && !\App\Services\AssociateAccess::allows($a, 'tds_certificates')) {
            \App\Middleware\AssociateAuth::notAvailable($a);
            return;
        }
        AssociateAdminController::sendFile((string) $doc['server_path'], (string) $doc['original_filename'], (string) ($doc['mime_type'] ?? 'application/octet-stream'));
    }

    public function downloadAgreement(array $params): void
    {
        $a = self::me();
        $file = !empty($a['agreement_file_id']) ? \App\Repositories\FileStoreRepository::find((int) $a['agreement_file_id']) : null;
        if ($file === null) {
            self::notFound('No signed agreement is on file yet.'); // audit 4 Dec 2026: inside the portal layout, not bare text
            return;
        }
        AuditLogRepository::log(null, 'ASSOCIATE_AGREEMENT_DOWNLOADED_BY_ASSOCIATE', 'associates', (int) $a['id']);
        AssociateAdminController::sendFile((string) $file['server_path'], (string) $file['original_filename'], (string) ($file['mime_type'] ?? 'application/pdf')); // D-477: PDF, photo or Word
    }

    /** D-459 (owner 4 Dec 2026): the agreement NexaCrest sent to his portal — he downloads it, signs it and uploads the signed copy. */
    public function downloadAgreementToSign(array $params): void
    {
        $a = self::me();
        $sent = \App\Services\AssociateKyc::agreementSent((int) $a['id']);
        // D-475: once he has uploaded his signed copy, the unsigned copy is no longer shown to him (again only if it is sent back).
        if ($sent !== null && !in_array(\App\Services\AssociateKyc::agreementStatus($a)['status'], ['to_sign', 'rejected'], true)) {
            $sent = null;
        }
        $file = $sent !== null ? \App\Repositories\FileStoreRepository::find((int) $sent['file_id']) : null;
        if ($file === null) {
            self::notFound('No agreement has been sent to you yet.'); // audit 4 Dec 2026: inside the portal layout, not bare text
            return;
        }
        AuditLogRepository::log(null, 'ASSOCIATE_AGREEMENT_DOWNLOADED_BY_ASSOCIATE', 'associates', (int) $a['id'], null, null, (string) $sent['agreement_no'] . ' — to sign');
        AssociateAdminController::sendFile((string) $file['server_path'], (string) $file['original_filename'], (string) ($file['mime_type'] ?? 'application/pdf'));
    }

    public function messages(array $params): void
    {
        $a = self::me();
        $rm = !empty($a['relationship_manager_id']) ? \App\Repositories\UserRepository::findById((int) $a['relationship_manager_id']) : null;
        self::render('messages', ['messages' => AssociateEventRepository::messages((int) $a['id']), 'rm' => $rm]);
    }

    public function sendMessage(array $params): void
    {
        $a = self::me();
        $body = trim((string) ($_POST['body'] ?? ''));
        if ($body === '' || mb_strlen($body) > 4000) {
            Flash::set('error', 'Write your message (up to 4,000 characters).');
        } else {
            AssociateEventRepository::addMessage((int) $a['id'], true, null, $body);
            // D-281: the relationship manager (without one: the associate team, else the MD).
            $to = \App\Services\StaffRouting::forAssociate($a);
            foreach ($to as $uid) {
                \App\Repositories\NotificationRepository::create($uid, null, 'associate_message', null, "Message from associate {$a['name']}.");
            }
            Flash::set('success', 'Message sent.');
        }
        header('Location: /associate/messages');
    }
}
