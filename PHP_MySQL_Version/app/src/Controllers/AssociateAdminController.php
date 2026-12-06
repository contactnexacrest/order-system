<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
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
use App\Repositories\LookupRepository;
use App\Repositories\UserRepository;
use App\Services\AssociatePortalService;
use App\Services\AssociateService;
use App\Services\AuthService;
use App\Services\FileUploadService;
use App\Services\IncentiveService;
use App\Services\PermissionService;
use App\Services\UiTemplateService;

/**
 * Owner decision 1 Nov 2026 ("AS all as recommended"): the staff side of
 * the associate system — the register (Standard list and Kanban board,
 * kept parallel), each associate's page, their rates, portal access and
 * personal code, client links (changed only by the MD, with a reason),
 * bank details (two different Accounts people verify a change), documents,
 * messages, payouts on hold and claw-backs, the global ladder and the
 * associates report.
 *
 * view_associates (Sales) sees who introduced which client, never amounts,
 * rates, bank details or agreements. manage_associates (MD, ED, Admin)
 * manages everything but the full bank number. manage_associate_bank
 * (Finance, MD, Admin) sees and verifies bank details.
 */
final class AssociateAdminController
{
    private static function user(): array
    {
        return AuthService::currentUser() ?? [];
    }

    public static function can(string $key): bool
    {
        $u = self::user();
        return $u !== [] && PermissionService::can((int) $u['id'], $u['role_id'] !== null ? (int) $u['role_id'] : null, $key);
    }

    private static function back(int $id, string $anchor = ''): void
    {
        header('Location: /associates/' . $id . ($anchor !== '' ? '#' . $anchor : ''));
    }

    private static function found(array $params): ?array
    {
        $a = AssociateRepository::find((int) ($params['id'] ?? 0));
        if ($a === null) {
            http_response_code(404);
            echo 'Associate not found.';
        }
        return $a;
    }

    // ------------------------------------------------------------ register

    /** The register: Standard list or Kanban board by status, with the same filters, links and actions. */
    public function index(array $params): void
    {
        $user = self::user();
        $status = (string) ($_GET['status'] ?? 'all');
        if ($status !== 'all' && !array_key_exists($status, AssociateRepository::STATUSES)) {
            $status = 'all';
        }
        $q = trim((string) ($_GET['q'] ?? ''));
        // D-431: the Brand filter ('' = all, 'none' = NexaCrest / no brand, or a brand id) — list and board alike.
        $brands = \App\Repositories\AssociateBrandRepository::all();
        $brand = (string) ($_GET['brand'] ?? '');
        if ($brand !== '' && $brand !== 'none' && !in_array((int) $brand, array_map(static fn (array $b): int => (int) $b['id'], $brands), true)) {
            $brand = '';
        }
        $rows = array_values(array_filter(AssociateRepository::all(), static function (array $a) use ($status, $q, $brand): bool {
            return ($status === 'all' || $a['status'] === $status)
                && ($brand === '' || ($brand === 'none' ? empty($a['brand_id']) : (int) ($a['brand_id'] ?? 0) === (int) $brand))
                && ($q === '' || stripos($a['name'] . ' ' . ($a['email'] ?? '') . ' ' . ($a['personal_code'] ?? '') . ' ' . ($a['country'] ?? ''), $q) !== false);
        }));
        $brandNames = [];
        foreach ($brands as $b) {
            $brandNames[(int) $b['id']] = (string) $b['name'];
        }
        foreach ($rows as &$r) {
            $r['clients'] = AssociateRepository::clients((int) $r['id']);
            $r['pending_bank'] = (int) Database::connection()->query("SELECT COUNT(*) FROM associate_bank_accounts WHERE status = 'pending' AND associate_id = " . (int) $r['id'])->fetchColumn();
            // D-293: new details still waiting for the associate's confirmation.
            $r['awaiting_bank'] = (int) Database::connection()->query("SELECT COUNT(*) FROM associate_bank_accounts WHERE status = 'awaiting_confirmation' AND associate_id = " . (int) $r['id'])->fetchColumn();
        }
        unset($r);
        $data = [
            'rows' => $rows,
            'status' => $status,
            'q' => $q,
            'brands' => $brands, 'brand' => $brand, 'brandNames' => $brandNames, // D-431
            'counts' => AssociateRepository::statusCounts(),
            'canManage' => self::can('manage_associates'),
            'canBank' => self::can('manage_associate_bank'),
            'canRules' => self::can('view_associate_commission_rules'), // D-292
            'pendingBank' => AssociateBankRepository::pendingCount(),
            'kanbanUser' => UiTemplateService::resolve($user['ui_template_preference_id'] ?? null) === 'kanban',
        ];
        if (UiTemplateService::showsBoard($user['ui_template_preference_id'] ?? null)) {
            View::render('associates/index_kanban', $data, 'layout/base');
            return;
        }
        View::render('associates/index', $data, 'layout/base');
    }

    public function create(array $params): void
    {
        self::form(null);
    }

    public function edit(array $params): void
    {
        $a = self::found($params);
        if ($a !== null) {
            self::form($a);
        }
    }

    private static function form(?array $a): void
    {
        View::render('associates/form', [
            'editing' => $a,
            'currencies' => LookupRepository::currencies(),
            'users' => UserRepository::listActive(),
            // Owner decision D-245 (4 Nov 2026): commission level (fixed) or the ladder. D-411: "Manage associate rules".
            'commissionLevels' => \App\Repositories\PricingRepository::levels(),
            'canPricing' => self::can('manage_associate_rules'),
        ], 'layout/base');
    }

    /**
     * Owner decision D-245: the associate's commission mode and level, read only for
     * people with manage_associate_rules (D-411; everyone else keeps what is stored).
     *
     * @return array{0: ?array{mode:string,level:?int}, 1: ?string}
     */
    private static function readCommissionLevel(?array $existing): array
    {
        // D-291 (11 Nov 2026): an existing associate's rule is changed on their page (Commission rule), with a reason.
        if (!self::can('manage_associate_rules') || $existing !== null) {
            return [null, null];
        }
        $mode = (string) ($_POST['commission_mode'] ?? '');
        if (!in_array($mode, ['rate_card', 'fixed', 'ladder'], true)) {
            return [null, 'Choose the commission: Option 2 (per-client rate card), the ladder or a fixed level.'];
        }
        $level = null;
        if ($mode === 'fixed') {
            $l = \App\Repositories\PricingRepository::findLevel((int) ($_POST['commission_level_id'] ?? 0));
            $keeping = $l !== null && (int) ($existing['commission_level_id'] ?? 0) === (int) $l['id'];
            if ($l === null || ((int) $l['is_active'] !== 1 && !$keeping)) {
                return [null, 'Choose an active commission level for a fixed level.'];
            }
            $level = (int) $l['id'];
        }
        return [['mode' => $mode, 'level' => $level], null];
    }

    public function save(array $params): void
    {
        $user = self::user();
        $id = isset($params['id']) ? (int) $params['id'] : null;
        if ($id !== null && \App\Helpers\RecordCheck::missing('associates', $id, '/associates', 'associate')) {
            return;
        }
        $existing = $id !== null ? AssociateRepository::find($id) : null;
        $data = [];
        foreach (AssociateRepository::FIELDS as $f) {
            $v = trim((string) ($_POST[$f] ?? ''));
            $data[$f] = $v === '' ? null : $v;
        }
        $data['no_commission'] = !empty($_POST['no_commission']) ? 1 : 0;
        $data['pan'] = $data['pan'] !== null ? strtoupper((string) $data['pan']) : null;
        $data['gstin'] = $data['gstin'] !== null ? strtoupper((string) $data['gstin']) : null;
        // The status changes only through "Change status" (with a reason); a new associate starts as Invited.
        $data['status'] = $existing['status'] ?? 'invited';
        $errors = [];
        if ($data['name'] === null || mb_strlen((string) $data['name']) > 150) {
            $errors[] = 'Enter the associate\'s name (up to 150 characters).';
        }
        if (!in_array($data['based_in'], ['india', 'abroad'], true)) {
            $errors[] = 'Choose whether the associate is in India or abroad.';
        }
        // D-469 (owner 4 Dec 2026, confirmed twice; Agreement 7.3 / 7.4): every associate is paid in rupees — the
        // commission is fixed in rupees at the exchange rate of the buyer's payment; abroad, his bank converts it.
        $data['currency_code'] = 'INR';
        // D-461 (owner 4 Dec 2026): country, e-mail and phone are required. D-505 (owner 5 Dec 2026, changes D-461): the
        // address may be left empty when adding him — he completes it at registration, and his agreement waits for it
        // (D-504); once saved it stays required, so it is never cleared by mistake.
        foreach (['country' => 'the country', 'email' => 'the e-mail (their portal login)', 'phone' => 'the phone number'] as $__f => $__l) {
            if ($data[$__f] === null || trim((string) $data[$__f]) === '') {
                $errors[] = 'Enter ' . $__l . ' — it is needed for their agreement.';
            }
        }
        $__hadAddress = $existing !== null && trim((string) ($existing['address'] ?? '')) !== '';
        if ($data['address'] === null && $__hadAddress) {
            $errors[] = "Keep the associate's full address (house / flat no., street, city, postal code, country) — it is needed for their agreement.";
        } elseif ($data['address'] !== null && mb_strlen((string) $data['address']) < 10) {
            $errors[] = "Enter the associate's full address (house / flat no., street, city, postal code, country), or leave it empty for them to complete.";
        }
        if ($data['email'] !== null && (!filter_var($data['email'], FILTER_VALIDATE_EMAIL) || mb_strlen((string) $data['email']) > 190)) {
            $errors[] = 'Enter a valid email address.';
        } elseif ($data['email'] !== null && ($other = AssociateRepository::findByEmail((string) $data['email'])) !== null && (int) $other['id'] !== (int) $id) {
            $errors[] = 'Another associate already uses this e-mail — it is their portal login.';
        }
        foreach (['agreement_signed_on', 'agreement_ends_on'] as $d) {
            if ($data[$d] !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $data[$d])) {
                $errors[] = 'Enter the agreement dates as dates.';
                break;
            }
        }
        if ($data['agreement_signed_on'] !== null && $data['agreement_ends_on'] !== null && $data['agreement_ends_on'] <= $data['agreement_signed_on']) {
            $errors[] = 'The agreement must end after it was signed.';
        }
        if ($data['pan'] !== null && $data['based_in'] === 'india' && !preg_match('/^[A-Z]{5}\d{4}[A-Z]$/', (string) $data['pan'])) {
            $errors[] = 'Enter the PAN as on the card (e.g. ABCDE1234F).';
        }
        if ($data['gstin'] !== null && !preg_match('/^\d{2}[A-Z0-9]{13}$/', (string) $data['gstin'])) {
            $errors[] = 'Enter the 15-character GSTIN, or leave it empty.';
        }
        if ($data['relationship_manager_id'] !== null && (!ctype_digit((string) $data['relationship_manager_id']) || UserRepository::findById((int) $data['relationship_manager_id']) === null)) {
            $errors[] = 'Choose who the associate reports to from the list.';
        }
        foreach (['country' => 80, 'phone' => 40, 'tax_id' => 50, 'notes' => 500, 'address' => 1000] as $f => $max) {
            if ($data[$f] !== null && mb_strlen((string) $data[$f]) > $max) {
                $errors[] = "The {$f} is too long (up to {$max} characters).";
            }
        }
        // Owner decision 2026-10-30: the signed agreement is kept with its date.
        $hasUpload = !empty($_FILES['agreement_file']['name']);
        if ($data['agreement_signed_on'] !== null && !$hasUpload && empty($existing['agreement_file_id'])) {
            $errors[] = 'Attach the signed agreement (PDF, photo or Word) with its signing date.';
        }
        if (($hasUpload || !empty($existing['agreement_file_id'])) && $data['agreement_signed_on'] === null) {
            $errors[] = 'Enter the date the agreement was signed with its signed copy.';
        }
        [$commission, $commissionError] = self::readCommissionLevel($existing);
        if ($commissionError !== null) {
            $errors[] = $commissionError;
        }
        $back = $id ? "/associates/{$id}/edit" : '/associates/new';
        if ($errors !== []) {
            Flash::set('error', implode(' ', $errors));
            header('Location: ' . $back);
            return;
        }
        $fileId = null;
        if ($hasUpload) {
            try {
                $fileId = FileUploadService::handleUpload('agreement_file', 'associate_agreement', 'associates/agreements', null, null, (int) $user['id'], null, (string) $data['name'], 'Signed associate agreement');
            } catch (\Throwable $e) {
                Flash::setErrorFromException($e);
                header('Location: ' . $back);
                return;
            }
        }
        if ($id === null) {
            $id = AssociateRepository::create($data, (int) $user['id']);
            AssociateRepository::setFields($id, ['access_level' => 'starter']); // D-261: a new associate starts on Starter
            AuditLogRepository::log((int) $user['id'], 'ASSOCIATE_ADDED', 'associates', $id, null, null, (string) $data['name']);
            AssociateEventRepository::add($id, 'registered', 'Associate registered by ' . $user['name'] . '.', null, null, null, (int) $user['id'], false);
            Flash::set('success', "Associate \"{$data['name']}\" added. Next: upload their KYC, have Accounts verify their bank, then send portal access and set them Active.");
        } else {
            AssociateRepository::update($id, $data);
            AuditLogRepository::log((int) $user['id'], 'ASSOCIATE_UPDATED', 'associates', $id, null, null, (string) json_encode($data));
            $changed = [];
            if ((int) ($existing['no_commission'] ?? 0) !== (int) $data['no_commission']) {
                $changed[] = 'no_commission';
            }
            if ($changed !== []) {
                AssociateEventRepository::add($id, 'rates_changed', 'Commission terms changed by ' . $user['name'] . ' — applies to new quotes; orders with a Proforma Invoice keep the level fixed on them.', null, null, null, (int) $user['id'], true);
            }
            Flash::set('success', "Associate \"{$data['name']}\" saved.");
        }
        if ($commission !== null) {
            $before = ($existing['commission_mode'] ?? 'ladder') . ':' . ($existing['commission_level_id'] ?? '');
            $after = $commission['mode'] . ':' . ($commission['level'] ?? '');
            \App\Repositories\PricingRepository::setAssociateCommission($id, $commission['mode'], $commission['level']);
            if ($existing === null || $before !== $after) {
                $describe = static function (string $mode, $levelId): string {
                    if ($mode !== 'fixed') {
                        return $mode === 'rate_card' ? 'Option 2 — per-client rate card' : 'Option 1 — the ladder';
                    }
                    $l = \App\Repositories\PricingRepository::findLevel((int) $levelId);
                    return 'Fixed: ' . ($l === null ? '?' : $l['name'] . ' — ' . \App\Services\PricingService::levelLabel($l));
                };
                $old = $existing === null ? null : $describe((string) ($existing['commission_mode'] ?? 'ladder'), $existing['commission_level_id'] ?? null);
                $new = $describe($commission['mode'], $commission['level']);
                AuditLogRepository::log((int) $user['id'], 'ASSOCIATE_COMMISSION_LEVEL_CHANGED', 'associates', $id, 'commission_level', $old, $new);
                if ($existing !== null) {
                    AssociateEventRepository::add($id, 'rates_changed', 'Commission level changed by ' . $user['name'] . " to {$new} — applies to new quotes only.", null, null, null, (int) $user['id'], false);
                }
            }
        }
        if ($fileId !== null) {
            AssociateRepository::setAgreementFile($id, $fileId);
            AuditLogRepository::log((int) $user['id'], 'ASSOCIATE_AGREEMENT_UPLOADED', 'associates', $id, 'agreement_file_id', isset($existing['agreement_file_id']) ? (string) $existing['agreement_file_id'] : null, (string) $fileId);
        }
        header('Location: /associates/' . $id);
    }

    /** One associate: profile, rates, portal, clients, invitations, bank, documents, commission, history, messages. */
    public function show(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $id = (int) $a['id'];
        $canManage = self::can('manage_associates');
        $canBank = self::can('manage_associate_bank');
        $data = [
            'a' => $a,
            'canManage' => $canManage,
            'canBank' => $canBank,
            'canBrand' => self::can('manage_divisions') && \App\Services\AssociateBrands::userBrandId() === null, // D-432: never a brand manager // D-431: only the MD (and Admin) moves an associate to another brand
            'canChangeLink' => AssociateService::canChangeLink(self::user()),
            // D-292: the rule, level and progress only with "See associate commission rules"; others see "Set by the MD".
            'rule' => self::can('view_associate_commission_rules') ? \App\Services\AssociateCommission::ruleProgress($a) : null,
            // D-410: the price rule, what comes from the margin, and the ladder status per order (same permission as the rule).
            'priceRule' => self::can('view_associate_commission_rules') ? \App\Services\AssociateRules::priceRuleFor($a) : null,
            'rightNow' => self::can('view_associate_commission_rules') ? \App\Services\AssociateRules::rightNow($a, \App\Services\AssociateCommission::levelForAssociate($a, null)[0]) : null,
            'marginSoFar' => self::can('view_associate_commission_rules') ? \App\Services\AssociateRules::marginSoFar((int) $a['id']) : null,
            'advices' => self::can('manage_associates') ? \App\Services\AssociatePaymentAdvice::forAssociate((int) $a['id']) : [], // D-410 (8)
            'canPricing' => self::can('manage_associate_rules'), // D-411: may change the rule and correct advices
            'clients' => AssociatePortalRepository::clients($id),
            'me' => self::user(),
        ];
        if ($canManage || $canBank) {
            $data += [
                'orders' => $canManage ? AssociatePortalRepository::orders($id) : [],
                'payouts' => $canManage ? AssociatePortalRepository::payouts($id) : [],
                'invitations' => AssociateInvitationRepository::forAssociate($id),
                'buyerLinks' => \App\Services\AssociateStaffLinks::rows($a), // D-483
                'banks' => AssociateBankRepository::forAssociate($id),
                'usableBank' => AssociateBankRepository::usable($id),
                'documents' => ($__docs = AssociateDocumentRepository::forAssociate($id)),
                'kyc' => \App\Services\AssociateKyc::checklist($a, $__docs),
                'events' => AssociateEventRepository::forAssociate($id, null, 200),
                'messages' => AssociateEventRepository::messages($id),
                'unlinkedClients' => AssociateRepository::unlinkedClients(),
                // D-245 P3: commission level or ladder, counting orders so far, when commission is paid.
                'commissionNow' => \App\Services\AssociateCommission::levelForAssociate($a, null),
                'commissionSettings' => \App\Services\AssociateCommission::settings(),
                'rm' => !empty($a['relationship_manager_id']) ? UserRepository::findById((int) $a['relationship_manager_id']) : null,
                'tdsPct' => AssociateService::tdsPct(),
                // D-261: portal access level, track record and the "Ready for Quoting?" suggestion.
                'portalAccess' => (static function () use ($a, $id): array {
                    $track = \App\Services\AssociateAccess::trackRecord($id);
                    return ['track' => $track, 'history' => \App\Services\AssociateAccess::history($id, 20),
                        'isMd' => \App\Services\AssociateRules::canManage(self::user()) /* D-411: may change the level */, 'upgradeAfter' => \App\Services\AssociateAccess::upgradeAfter(),
                        'suggest' => \App\Services\AssociateAccess::suggestUpgrade($a, $track['completed_paid'])];
                })(),
            ];
        }
        View::render('associates/show', $data, 'layout/base');
    }

    // ------------------------------------------------------------ D-291: commission rule (the MD)

    /** The rule page: Standard ladder / Own ladder (a copy of the standard ladder to change) / Fixed %. */
    public function commissionRule(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $chosen = (string) ($_GET['rule'] ?? $a['commission_mode'] ?? 'ladder');
        $chosen = isset(\App\Services\AssociateCommission::RULE_LABELS[$chosen]) ? $chosen : 'ladder';
        $own = \App\Repositories\PricingRepository::ownLadder((int) $a['id']);
        $standard = \App\Repositories\PricingRepository::ladder();
        $rows = $own !== [] ? $own : $standard; // "Add own ladder" opens a copy of the standard ladder
        $blank = ['from_order' => '', 'to_order' => '', 'level_id' => ''];
        // D-450: Option 2 — his current rates, or the brand / company defaults for an associate not on Option 2 yet.
        [$rc, $rcFrom] = self::rateCardNow($a);
        View::render('associates/commission_rule', ['a' => $a, 'chosen' => $chosen, 'standard' => $standard, 'rows' => array_merge(array_map(static fn (array $s): array => $s, $rows), [$blank, $blank]),
            'levels' => \App\Repositories\PricingRepository::levels(), 'rc' => $rc, 'rcFrom' => $rcFrom, 'rcMax' => \App\Services\AssociateRateCard::maxPct()], 'layout/base');
    }

    /** D-450: the Option 2 rates shown on the rule form — his current agreement's, or the defaults — and where they come from. */
    private static function rateCardNow(array $a): array
    {
        $num = static fn (float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        if (\App\Services\AssociateRateCard::isRateCard($a) && ($p = \App\Services\AssociateRateCard::currentPeriod($a)) !== null) {
            return [['first_pct' => $num((float) $p['first_pct']), 'repeat_pct' => $num((float) $p['repeat_pct']), 'earning_months' => (int) $p['earning_months'],
                'agreement_months' => \App\Services\AssociateRateCard::monthsBetween((string) $p['starts_on'], (string) $p['ends_on'])],
                'Current agreement (' . \App\Helpers\Dates::short((string) $p['starts_on']) . ' – ' . \App\Helpers\Dates::short((string) $p['ends_on']) . '). A change applies to clients registered from today.'];
        }
        $c = \App\Services\AssociateRateCard::defaultCard($a);
        return [['first_pct' => $num((float) $c['first_pct']), 'repeat_pct' => $num((float) $c['repeat_pct']), 'earning_months' => (int) $c['earning_months'], 'agreement_months' => (int) $c['agreement_months']],
            'The default rates (brand / company — Associates › Commission settings). Change them here for this associate.'];
    }

    /** D-410 (8): sends a payment advice as PDF or Word. */
    public static function sendAdvice(array $advice, string $format): void
    {
        $docx = $format === 'docx';
        $bytes = $docx ? \App\Services\AssociatePaymentAdvice::docx($advice) : \App\Services\AssociatePaymentAdvice::pdf($advice);
        header('Content-Type: ' . ($docx ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : 'application/pdf'));
        header('Content-Disposition: attachment; filename="' . \App\Services\AssociatePaymentAdvice::fileName($advice, $docx ? 'docx' : 'pdf') . '"');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
    }

    /** D-410 (8): staff download of one of this associate's payment advices. */
    public function paymentAdvice(array $params): void
    {
        $a = self::found($params);
        $advice = $a !== null ? \App\Services\AssociatePaymentAdvice::find((int) ($params['adviceId'] ?? 0)) : null;
        if ($advice === null || (int) $advice['associate_id'] !== (int) $a['id']) {
            http_response_code(404);
            echo 'Payment advice not found.';
            return;
        }
        self::sendAdvice($advice, (string) ($params['format'] ?? 'pdf'));
    }

    /** D-410 (8): the MD corrects a payment advice — a new "Rev n" with a reason; the old one is kept, marked superseded. */
    public function revisePaymentAdvice(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $advice = \App\Services\AssociatePaymentAdvice::find((int) ($params['adviceId'] ?? 0));
        $error = $advice === null || (int) $advice['associate_id'] !== (int) $a['id'] ? 'That payment advice no longer exists.'
            : \App\Services\AssociatePaymentAdvice::revise((int) $advice['id'], (string) ($_POST['reason'] ?? ''), (int) self::user()['id']);
        Flash::set($error === null ? 'success' : 'error', $error ?? 'Corrected advice made. The associate sees the new one; the earlier one is kept and marked superseded.');
        header('Location: /associates/' . (int) $a['id'] . '#payment-advices');
    }

    /** D-410: the associate's own choice of what the client's price includes (empty = the company setting). MD, with a reason. */
    public function savePriceRule(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $back = '/associates/' . (int) $a['id'] . '#commission-rule';
        $rule = (string) ($_POST['price_rule'] ?? '');
        $reason = trim((string) ($_POST['price_rule_reason'] ?? ''));
        if ($rule !== 'company' && !isset(\App\Services\AssociateRules::PRICE_RULES[$rule])) {
            Flash::set('error', "Choose what this associate's client prices include.");
            header('Location: ' . $back);
            return;
        }
        $pct = null;
        if ($rule === 'fixed') {
            $v = trim((string) ($_POST['price_rule_fixed_pct'] ?? ''));
            if (!preg_match('/^\d{1,2}(\.\d{1,2})?$/', $v) || (float) $v > 50) {
                Flash::set('error', 'Enter the fixed % from 0 to 50, with at most 2 decimals.');
                header('Location: ' . $back);
                return;
            }
            $pct = number_format((float) $v, 2, '.', '');
        }
        if (mb_strlen($reason) < 10) {
            Flash::set('error', 'Give the reason for the change (at least 10 characters) — it is kept in the Audit Log.');
            header('Location: ' . $back);
            return;
        }
        $before = (string) ($a['price_rule_override'] ?? '') === '' ? 'company setting' : $a['price_rule_override'] . ($a['price_rule_fixed_pct'] !== null ? ' ' . $a['price_rule_fixed_pct'] . '%' : '');
        $after = $rule === 'company' ? 'company setting' : $rule . ($pct !== null ? ' ' . $pct . '%' : '');
        \App\Config\Database::connection()->prepare('UPDATE associates SET price_rule_override = :r, price_rule_fixed_pct = :p WHERE id = :id')
            ->execute(['r' => $rule === 'company' ? null : $rule, 'p' => $pct, 'id' => (int) $a['id']]);
        \App\Repositories\AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_PRICE_RULE_CHANGED', 'associates', (int) $a['id'], 'price_rule_override', $before, $after . ' — reason: ' . $reason);
        Flash::set('success', "Saved. New prices for this associate's clients follow it; orders with fixed prices keep theirs.");
        header('Location: ' . $back);
    }

    /** D-291 / D-450: one line for a rule (Audit Log, the confirmation page and the flash). */
    private static function ruleDescriber(array $levelsById): \Closure
    {
        return static function (string $m, ?int $lid, array $rows, ?array $card = null) use ($levelsById): string {
            if ($m === 'fixed') {
                $l = $levelsById[(int) $lid] ?? null;
                return 'Fixed %: ' . ($l === null ? '?' : $l['name'] . ' — ' . \App\Services\PricingService::levelLabel($l));
            }
            if ($m === 'rate_card') {
                return 'Option 2 — per-client rate card' . ($card === null ? '' : ': ' . \App\Services\AssociateRateCard::pct((float) $card['first']) . ' first order, '
                    . \App\Services\AssociateRateCard::pct((float) $card['repeat']) . ' repeat orders, ' . (int) $card['earning'] . ' months; ' . (int) $card['months'] . '-month agreement');
            }
            if ($m === 'own_ladder') {
                return 'Own ladder: ' . implode('; ', array_map(static fn (array $s): string => ($s['from'] ?? $s['from_order']) . '–' . ((($s['to'] ?? $s['to_order'] ?? null) === null) ? 'onward' : ($s['to'] ?? $s['to_order']))
                    . ': ' . ($levelsById[(int) $s['level_id']]['name'] ?? '?'), $rows));
            }
            return 'Standard ladder';
        };
    }

    public function saveCommissionRule(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $user = self::user();
        $back = static function (string $error) use ($a): void {
            Flash::set('error', $error);
            header('Location: /associates/' . (int) $a['id'] . '/commission-rule?rule=' . urlencode((string) ($_POST['rule'] ?? '')));
        };
        $mode = (string) ($_POST['rule'] ?? '');
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if (!isset(\App\Services\AssociateCommission::RULE_LABELS[$mode])) {
            $back('Choose the rule: Option 2 (per-client rate card), Standard ladder, Own ladder or Fixed %.');
            return;
        }
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            $back('Give the reason for the change (10 to 300 characters) — it is kept in the Audit Log.');
            return;
        }
        $levelsById = [];
        foreach (\App\Repositories\PricingRepository::levels() as $l) {
            $levelsById[(int) $l['id']] = $l;
        }
        $levelId = null;
        $steps = [];
        if ($mode === 'fixed') {
            $l = $levelsById[(int) ($_POST['commission_level_id'] ?? 0)] ?? null;
            if ($l === null || ((int) $l['is_active'] !== 1 && (int) ($a['commission_level_id'] ?? 0) !== (int) $l['id'])) {
                $back('Choose an active commission level for the fixed %.');
                return;
            }
            $levelId = (int) $l['id'];
        } elseif ($mode === 'own_ladder') {
            [$steps, $errors] = \App\Services\PricingService::readLadderForm($_POST, $levelsById);
            if ($errors !== []) {
                $back('Own ladder: ' . implode(' ', $errors));
                return;
            }
        }
        // D-442 (a): no level above the highest commission % allowed.
        $cap = \App\Services\AssociateTopRate::maxPct();
        $used = $mode === 'fixed' ? [$levelId] : ($mode === 'own_ladder' ? array_map(static fn (array $st): int => (int) $st['level_id'], $steps) : []);
        foreach ($used as $lid) {
            $l = $levelsById[(int) $lid] ?? null;
            if ($l !== null && ($l['kind'] ?? 'pct') === 'pct' && (float) $l['value'] > $cap + 0.00001) {
                $back('Level "' . $l['name'] . '" is above the highest commission % allowed (' . rtrim(rtrim(number_format($cap, 2, '.', ''), '0'), '.') . '%, D-442).');
                return;
            }
        }
        // D-442: the associate's own number of new clients a year to keep his top rate (empty = brand / company).
        $oldTarget = isset($a['new_client_target']) && $a['new_client_target'] !== null ? (int) $a['new_client_target'] : null;
        // Shown only for the ladder rules: when the box is hidden (not sent), the stored number stays.
        $rawTarget = array_key_exists('new_client_target', $_POST) ? trim((string) $_POST['new_client_target']) : ($oldTarget === null ? '' : (string) $oldTarget);
        $target = $rawTarget === '' ? null : filter_var($rawTarget, FILTER_VALIDATE_INT);
        if ($target === false || ($target !== null && ($target < 1 || $target > 50))) {
            $back('New clients a year: 1 to 50, or empty to follow the brand / company number.');
            return;
        }
        // D-450: Option 2 — his rates, checked as typed.
        $card = null;
        if ($mode === 'rate_card') {
            $card = ['first' => trim((string) ($_POST['rc_first_pct'] ?? '')), 'repeat' => trim((string) ($_POST['rc_repeat_pct'] ?? '')),
                'earning' => trim((string) ($_POST['rc_earning_months'] ?? '')), 'months' => trim((string) ($_POST['rc_agreement_months'] ?? ''))];
            $err = \App\Services\AssociateRateCard::validateCard($card['first'], $card['repeat'], $card['earning'], $card['months']);
            if ($err !== null) {
                $back($err);
                return;
            }
        }
        $describe = self::ruleDescriber($levelsById);
        $oldMode = (string) ($a['commission_mode'] ?? 'ladder');
        $oldCard = null;
        if ($oldMode === 'rate_card' && ($p = \App\Services\AssociateRateCard::currentPeriod($a)) !== null) {
            $oldCard = ['first' => (string) (float) $p['first_pct'], 'repeat' => (string) (float) $p['repeat_pct'], 'earning' => (string) (int) $p['earning_months'],
                'months' => (string) \App\Services\AssociateRateCard::monthsBetween((string) $p['starts_on'], (string) $p['ends_on']), 'starts_on' => (string) $p['starts_on']];
        }
        $before = $describe($oldMode, isset($a['commission_level_id']) ? (int) $a['commission_level_id'] : null, $oldMode === 'own_ladder' ? \App\Repositories\PricingRepository::ownLadder((int) $a['id']) : [], $oldCard);
        $after = $describe($mode, $levelId, $steps, $card);
        $targetText = static fn (?int $t): string => $t === null ? 'follows the brand / company number' : (string) $t;
        // Owner 4 Dec 2026: a double confirmation — Save first shows now → after; nothing is saved until it is confirmed.
        if (($_POST['confirmed'] ?? '') !== '1' || ($_POST['checked'] ?? '') !== '1') {
            $changes = [];
            if ($before !== $after) {
                $changes[] = ['Commission rule', $before, $after];
            }
            if ($target !== $oldTarget) {
                $changes[] = ['New clients a year to keep the top rate', $targetText($oldTarget), $targetText($target)];
            }
            if ($changes === []) {
                Flash::set('success', 'Nothing changed.');
                header('Location: /associates/' . (int) $a['id'] . '#commission-rule');
                return;
            }
            View::render('associates/commission_rule_confirm', ['a' => $a, 'changes' => $changes, 'post' => $_POST, 'reason' => $reason, 'mode' => $mode], 'layout/base');
            return;
        }
        if ($target !== $oldTarget) {
            AssociateRepository::setFields((int) $a['id'], ['new_client_target' => $target]);
            AuditLogRepository::log((int) $user['id'], 'ASSOCIATE_NEW_CLIENT_TARGET_CHANGED', 'associates', (int) $a['id'], 'new_client_target',
                $oldTarget === null ? 'company' : (string) $oldTarget, $target === null ? 'company' : (string) $target, $reason);
            $a['new_client_target'] = $target;
        }
        if ($before === $after) {
            Flash::set('success', $target !== $oldTarget ? 'New clients a year saved: ' . $targetText($target) . '.' : 'Nothing changed.');
            header('Location: /associates/' . (int) $a['id'] . '#commission-rule');
            return;
        }
        $rateBefore = \App\Services\AssociateCommission::rateLabel(\App\Services\AssociateCommission::levelForAssociate($a, null)[0]);
        if ($oldMode !== $mode || $mode !== 'rate_card') {
            \App\Repositories\PricingRepository::setAssociateRule((int) $a['id'], $mode, $levelId, $steps, $reason, (int) $user['id']);
        }
        AuditLogRepository::log((int) $user['id'], 'ASSOCIATE_COMMISSION_RULE_CHANGED', 'associates', (int) $a['id'], 'commission_rule', $before, $after, $reason);
        $fresh = AssociateRepository::find((int) $a['id']) ?? $a;
        if ($card !== null) {
            // D-450: the rates apply to the current agreement, for clients registered from today (earlier clients keep theirs).
            $cur = \App\Services\AssociateRateCard::currentPeriod($fresh);
            $same = $cur !== null && abs((float) $cur['first_pct'] - (float) $card['first']) < 0.0001 && abs((float) $cur['repeat_pct'] - (float) $card['repeat']) < 0.0001
                && (int) $cur['earning_months'] === (int) $card['earning'] && \App\Services\AssociateRateCard::monthsBetween((string) $cur['starts_on'], (string) $cur['ends_on']) === (int) $card['months'];
            if ($cur !== null && !$same) {
                $err = \App\Services\AssociateRateCard::setNextPeriod($fresh, (string) $cur['starts_on'], (int) $card['months'], (float) $card['first'], (float) $card['repeat'], (int) $card['earning'], $reason, (int) $user['id']);
                if ($err !== null) {
                    Flash::set('error', $err);
                    header('Location: /associates/' . (int) $a['id'] . '#commission-rule');
                    return;
                }
            }
            AssociateEventRepository::add((int) $a['id'], 'rates_changed', 'Your commission for clients you register from today: ' . \App\Services\AssociateRateCard::pct((float) $card['first'])
                . ' on the first order, ' . \App\Services\AssociateRateCard::pct((float) $card['repeat']) . ' on repeat orders, for ' . (int) $card['earning'] . ' months. Clients you registered before keep their rates.',
                null, null, null, (int) $user['id'], true);
        } else {
            $rateAfter = \App\Services\AssociateCommission::rateLabel(\App\Services\AssociateCommission::levelForAssociate($fresh, null)[0]);
            if ($rateAfter !== $rateBefore) {
                // D-292: the associate sees only their current % — never the rule, levels or ladder.
                AssociateEventRepository::add((int) $a['id'], 'rates_changed', "Your commission for new orders is now {$rateAfter} of the FOB value of each order from the clients you introduced. Orders whose Proforma Invoice was already sent keep their %.", null, null, null, (int) $user['id'], true);
            }
        }
        Flash::set('success', 'Commission rule saved: ' . $after . '. It applies to new orders only.');
        header('Location: /associates/' . (int) $a['id'] . '#commission-rule');
    }

    // ------------------------------------------------------------ status, portal, code

    public function changeStatus(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $user = self::user();
        $status = (string) ($_POST['status'] ?? '');
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if (!array_key_exists($status, AssociateRepository::STATUSES) || $status === 'inactive') {
            Flash::set('error', 'Choose the new status.');
        } elseif ($status === $a['status']) {
            Flash::set('error', 'The associate already has this status.');
        } elseif (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            Flash::set('error', 'Give the reason for the change (10 to 300 characters).');
        } elseif ($status === 'active' && $a['status'] === 'invited' && ($__wait = \App\Services\AssociateKyc::missingForActive($a)) !== []) {
            // D-459 / D-462 (owner 4 Dec 2026): an Invited associate becomes Active only after KYC and his accepted signed agreement (bank details may come later).
            Flash::set('error', 'Not yet — still needed: ' . implode(', ', $__wait) . '.');
        } else {
            AssociateRepository::setFields((int) $a['id'], ['status' => $status, 'status_reason' => $reason]);
            AuditLogRepository::log((int) $user['id'], 'ASSOCIATE_STATUS_CHANGED', 'associates', (int) $a['id'], 'status', (string) $a['status'], $status);
            // AS-3: suspension holds every due payout; reactivation leaves the held ones for the MD to release one by one.
            if ($status === 'suspended') {
                Database::connection()->prepare("UPDATE incentive_payouts SET status = 'held', hold_reason = 'The associate is suspended.' WHERE associate_id = :a AND payee_kind = 'associate' AND status = 'due' AND amount_inr > 0")->execute(['a' => $a['id']]);
            }
            AssociateService::notify($a, 'status_changed', 'Your associate status is now: ' . AssociateRepository::STATUSES[$status] . ". Reason: {$reason}", null, null, null, (int) $user['id']);
            Flash::set('success', 'Status changed to ' . AssociateRepository::STATUSES[$status] . '.');
        }
        self::back((int) $a['id']);
    }

    /** D-431: only the MD (and Admin, "Manage divisions") moves an associate to another brand, with a reason. New orders follow the new brand's rules. */
    public function changeBrand(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $user = self::user();
        $raw = trim((string) ($_POST['brand_id'] ?? ''));
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $brand = $raw !== '' ? \App\Repositories\AssociateBrandRepository::find((int) $raw) : null;
        $oldBrand = \App\Services\AssociateBrands::forAssociate($a);
        if ($raw !== '' && ($brand === null || $brand['status'] === 'inactive')) {
            Flash::set('error', 'Choose a brand from the list.');
        } elseif ((int) ($oldBrand['id'] ?? 0) === (int) ($brand['id'] ?? 0)) {
            Flash::set('error', 'The associate already has this brand.');
        } elseif (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            Flash::set('error', 'Give the reason for the change (10 to 300 characters).');
        } else {
            \App\Repositories\AssociateBrandRepository::setAssociateBrand((int) $a['id'], $brand !== null ? (int) $brand['id'] : null);
            \App\Services\AssociateBrands::reset();
            AuditLogRepository::log((int) $user['id'], 'ASSOCIATE_BRAND_CHANGED', 'associates', (int) $a['id'], 'brand_id',
                (string) ($oldBrand['name'] ?? 'NexaCrest'), (string) ($brand['name'] ?? 'NexaCrest'), $reason);
            Flash::set('success', 'Brand changed to ' . ($brand['name'] ?? 'NexaCrest (no brand)') . '. New orders follow its rules; existing orders keep theirs.');
        }
        self::back((int) $a['id']);
    }

    public function invitePortal(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        try {
            $link = AssociateService::invitePortal((int) $a['id'], (int) self::user()['id']);
            // D-280: "e-mailed" only when it was; the link is always shown to copy.
            Flash::set('success', AssociateService::inviteOutcome((string) $a['email']), $link);
        } catch (\RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        self::back((int) $a['id'], 'portal');
    }

    public function disablePortal(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        AssociateRepository::setFields((int) $a['id'], ['portal_enabled' => 0]);
        AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_PORTAL_DISABLED', 'associates', (int) $a['id']);
        AssociateEventRepository::add((int) $a['id'], 'portal_disabled', 'Portal switched off by ' . self::user()['name'] . '.', null, null, null, (int) self::user()['id'], false);
        Flash::set('success', 'Portal switched off. Their clients stay as they are.');
        self::back((int) $a['id'], 'portal');
    }

    /** Opens the associate's portal exactly as they see it, read-only (every form post is refused). */
    public function viewAs(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        AssociatePortalService::startViewAs((int) self::user()['id'], (int) $a['id']);
        header('Location: /associate');
    }

    public function downloadAgreement(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $file = !empty($a['agreement_file_id']) ? \App\Repositories\FileStoreRepository::find((int) $a['agreement_file_id']) : null;
        if ($file === null || !is_file((string) $file['server_path'])) {
            http_response_code(404);
            echo 'No signed agreement is on file for this associate.';
            return;
        }
        AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_AGREEMENT_DOWNLOADED', 'associates', (int) $a['id'], null, null, (string) $file['original_filename']);
        self::sendFile((string) $file['server_path'], (string) $file['original_filename'], (string) ($file['mime_type'] ?? 'application/pdf')); // D-477: PDF, photo or Word
    }

    /**
     * D-445 (2 Dec 2026): the Agreement or the Addendum filled with this associate's details, ladder, highest rate,
     * new-client target and minimum order value (other placeholders stay yellow). "Manage associate rules" only.
     */
    /** D-451: the MD and the ED (the four MD role names) may print NexaCrest's seal and signature images. */
    public static function isMdOrEd(): bool
    {
        $u = self::user();
        if ($u === [] || empty($u['role_id'])) {
            return false;
        }
        $stmt = \App\Config\Database::connection()->prepare('SELECT name FROM roles WHERE id = :id');
        $stmt->execute(['id' => (int) $u['role_id']]);
        return in_array((string) $stmt->fetchColumn(), \App\Services\ReportAccess::MD_ROLE_NAMES, true);
    }

    /**
     * D-451 (owner 3 Dec 2026, confirmed twice): "Generate agreement" — document, NexaCrest's signature, file. Every field
     * is filled; if anything is missing the page says what and where, and no file is made. Audit Log + numbered register.
     */
    public function generateAgreement(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $back = static function (string $msg) use ($a): void {
            Flash::set('error', $msg);
            header('Location: /associates/' . (int) $a['id'] . '#generate-agreement');
        };
        if (!self::can('manage_associate_rules')) {
            http_response_code(403);
            echo 'Generating an agreement needs "Manage associate rules".';
            return;
        }
        $kind = (string) ($_POST['kind'] ?? '');
        $signature = (string) ($_POST['signature'] ?? '');
        $format = (string) ($_POST['format'] ?? '');
        // D-517 (owner 6 Dec 2026): step 4 removed — Generate always keeps the copy and downloads it; Download is also on every copy in the Agreement list.
        // Any posted 'deliver' value is ignored.
        if (!isset(\App\Services\AssociateAgreementFill::KINDS[$kind], \App\Services\AssociateAgreementFill::SIGNATURES[$signature], \App\Services\AssociateAgreementFill::FORMATS[$format])) {
            $back('Choose the document, NexaCrest\'s signature and the file.');
            return;
        }
        if ($signature === 'images' && !self::isMdOrEd()) {
            $back('Only the MD or the ED can print the seal and signature images. Choose wet ink.');
            return;
        }
        $input = ['agreement_no' => trim((string) ($_POST['agreement_no'] ?? '')), 'agreement_dated' => trim((string) ($_POST['agreement_dated'] ?? '')),
            'effective_on' => trim((string) ($_POST['effective_on'] ?? '')), 'place' => trim((string) ($_POST['place'] ?? ''))];
        if ($input['effective_on'] !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $input['effective_on']) || strtotime($input['effective_on']) === false)) {
            $back('Agreement starts on: enter a real date.');
            return;
        }
        if (mb_strlen($input['place']) > 100) {
            $back('Place of signing: at most 100 characters.');
            return;
        }
        if ($input['agreement_dated'] !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $input['agreement_dated']) || $input['agreement_dated'] > date('Y-m-d'))) {
            $back('The date of the signed agreement must be a real date, today or earlier.');
            return;
        }
        if (mb_strlen($input['agreement_no']) > 40) {
            $back('The agreement number is at most 40 characters.');
            return;
        }
        $r = \App\Services\AssociateAgreementFill::build($a, $kind, $signature, $input);
        if (isset($r['missing'])) {
            $_SESSION['agreement_missing'][(int) $a['id']] = $r['missing']; // listed in the Generate agreement box
            $back('The agreement was not made — some details are missing (listed below, with where to add them).');
            return;
        }
        if (isset($r['error'])) {
            $back((string) $r['error']);
            return;
        }
        $title = ($kind === 'addendum' ? 'Associate Agreement Addendum' : 'Associate Agreement') . ' ' . str_replace('/', '-', (string) $r['number'])
            . ' - ' . preg_replace('/[^\p{L}\p{N} .-]/u', '', (string) $a['name']);
        $path = (string) $r['path'];
        if ($format === 'pdf') {
            $wm = \App\Services\DocumentGenerationService::finalWatermark(); // D-501
            $pdf = \App\Services\DocumentGenerationService::renderStandalonePdf(\App\Services\AssociateAgreementPdf::htmlFromDocx($path, $wm),
                \App\Services\AssociateAgreementFill::pdfReference($kind, (string) $r['number']), $wm);
            @unlink($path);
            $path = tempnam(sys_get_temp_dir(), 'agr') . '.pdf';
            file_put_contents($path, $pdf);
        }
        // D-475 (owner 4 Dec 2026): every generated copy is kept on the associate's page (staff only) until "Make available to the associate".
        $dir = rtrim(\App\Config\Env::storageBasePath(), '/') . '/associates/agreements';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $uuid = bin2hex(random_bytes(16)) . '.' . $format;
        $mime = $format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        rename($path, $dir . '/' . $uuid);
        $fileId = \App\Repositories\FileStoreRepository::insertGenerated(null, null, null, $dir . '/' . $uuid, $uuid, $title . '.' . $format, (int) filesize($dir . '/' . $uuid), $mime, (int) self::user()['id'], true);
        $docId = \App\Services\AssociateAgreementFill::record($a, $kind, $signature, $format, (string) $r['number'], (string) $r['effective_on'], (int) self::user()['id'], $fileId, false);
        AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_AGREEMENT_GENERATED', 'associates', (int) $a['id'], null, null,
            $r['number'] . ' — ' . ($kind === 'addendum' ? 'Addendum' : 'Agreement') . ', Option ' . \App\Services\AssociateAgreementFill::optionOf($a)
            . ', ' . ($signature === 'wet' ? 'wet ink' : 'seal and signature images') . ', ' . strtoupper($format));
        // The page always comes back (so the button does not stay on "Working…" and the new copy is listed at once);
        // the copy then downloads by itself from the list (D-477, app.js, data-auto-download) — always, since D-517.
        $_SESSION['agreement_download'][(int) $a['id']] = $docId;
        Flash::set('success', 'Agreement ' . $r['number'] . ' made, kept on the associate\'s page and downloaded (not shown to the associate yet).');
        header('Location: /associates/' . (int) $a['id'] . '#agreement-copies');
    }

    /** D-475: the generated copy NexaCrest chose is shown in his portal to sign; he is e-mailed (portal notice + e-mail). */
    public function makeAgreementAvailable(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $doc = self::agreementDocument((int) $a['id'], (int) ($params['docId'] ?? 0));
        $error = $doc === null || empty($doc['file_id']) ? 'That copy was not kept, so it cannot be made available — generate it again.'
            : (!empty($doc['sent_to_portal_at']) ? 'That copy is already available to the associate.'
            : (!\App\Services\AssociateKyc::complete($a) ? 'Only once the associate\'s ID proof, address proof and details are in (D-459, D-504): ' . implode(', ', \App\Services\AssociateKyc::missingToStart($a)) . '.'
            : (\App\Services\AssociateKyc::agreementStatus($a)['status'] === 'pending' ? 'The associate has already signed a copy — upload the copy signed by both, or send their copy back first.' : null)));
        if ($error !== null) {
            Flash::set('error', $error);
            header('Location: /associates/' . (int) $a['id'] . '#agreement-copies');
            return;
        }
        \App\Config\Database::connection()->prepare('UPDATE associate_agreement_documents SET sent_to_portal_at = NOW() WHERE id = :id')->execute(['id' => (int) $doc['id']]);
        AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_AGREEMENT_MADE_AVAILABLE', 'associates', (int) $a['id'], null, null, (string) $doc['agreement_no']);
        AssociateService::notify($a, 'agreement_to_sign', 'Your agreement ' . $doc['agreement_no'] . ' is ready. Log in to your portal (My profile → Agreement), download it, sign every page and upload the signed copy there. Your account becomes active once NexaCrest has signed it too.', null, null, null, (int) self::user()['id']);
        Flash::set('success', 'Agreement ' . $doc['agreement_no'] . ' is now in the associate\'s portal to sign — the associate was told by e-mail and a portal notice.'
            . (!empty($a['agreement_file_id']) ? ' This is a later agreement: the associate stays Active and keeps their current copy until both have signed this one.' : ''));
        header('Location: /associates/' . (int) $a['id'] . '#agreement-copies');
    }

    /** D-475: staff download any kept generated copy. */
    public function downloadAgreementDocument(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $doc = self::agreementDocument((int) $a['id'], (int) ($params['docId'] ?? 0));
        $file = $doc !== null && !empty($doc['file_id']) ? \App\Repositories\FileStoreRepository::find((int) $doc['file_id']) : null;
        if ($file === null) {
            http_response_code(404);
            echo 'That copy was not kept.';
            return;
        }
        AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_AGREEMENT_DOWNLOADED', 'associates', (int) $a['id'], null, null, (string) $file['original_filename']);
        self::sendFile((string) $file['server_path'], (string) $file['original_filename'], (string) ($file['mime_type'] ?? 'application/pdf'));
    }

    /** D-475: NexaCrest uploads the copy signed by both — that accepts his signed copy and (D-459) makes him Active. */
    public function uploadAgreementSignedByBoth(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        if (\App\Services\AssociateKyc::agreementStatus($a)['status'] !== 'pending') {
            Flash::set('error', 'The associate has not uploaded a signed agreement waiting for NexaCrest\'s signature.');
            header('Location: /associates/' . (int) $a['id'] . '#agreement-copies');
            return;
        }
        try {
            $fileId = FileUploadService::handleUpload('document', 'associate_agreement', 'associates/agreements', null, null, (int) self::user()['id'], null, (string) $a['name'], 'Associate agreement signed by both parties');
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
            header('Location: /associates/' . (int) $a['id'] . '#agreement-copies');
            return;
        }
        $error = \App\Services\AssociateKyc::countersign($a, (int) $fileId, (int) self::user()['id']);
        $now = \App\Repositories\AssociateRepository::find((int) $a['id']);
        Flash::set($error === null ? 'success' : 'error', $error ?? ('Copy signed by both uploaded — the associate can download it in their portal.' . (($now['status'] ?? '') === 'active' && ($a['status'] ?? '') !== 'active' ? ' The associate is now Active.' : '')));
        header('Location: /associates/' . (int) $a['id'] . '#agreement-copies');
    }

    /** D-476 (owner 4 Dec 2026: "yes 1"): the MD / ED replace a wrong copy signed by both, with a reason; the old copy is kept. */
    public function replaceAgreementSignedByBoth(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $back = static function (string $type, string $msg) use ($a): void {
            Flash::set($type, $msg);
            header('Location: /associates/' . (int) $a['id'] . '#agreement-copies');
        };
        if (!self::isMdOrEd()) {
            $back('error', 'Only the MD or the ED can replace the copy signed by both.');
            return;
        }
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if (empty($a['agreement_file_id']) || mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            $back('error', empty($a['agreement_file_id']) ? 'There is no copy signed by both to replace.' : 'Say why the copy is replaced (10 to 300 characters).');
            return;
        }
        try {
            $fileId = FileUploadService::handleUpload('document', 'associate_agreement', 'associates/agreements', null, null, (int) self::user()['id'], null, (string) $a['name'], 'Associate agreement signed by both parties (replacement)');
        } catch (\Throwable $e) {
            $back('error', $e->getMessage());
            return;
        }
        $error = \App\Services\AssociateKyc::replaceFinal($a, (int) $fileId, $reason, (int) self::user()['id']);
        $back($error === null ? 'success' : 'error', $error ?? 'Copy signed by both replaced — the old copy stays in the list; the associate sees the new one and was told.');
    }

    /** D-476: staff download an earlier or replaced copy signed by both. */
    public function downloadAgreementFinal(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $stmt = \App\Config\Database::connection()->prepare('SELECT file_id FROM associate_agreement_finals WHERE id = :id AND associate_id = :a');
        $stmt->execute(['id' => (int) ($params['finalId'] ?? 0), 'a' => (int) $a['id']]);
        $fid = $stmt->fetchColumn();
        $file = $fid !== false ? \App\Repositories\FileStoreRepository::find((int) $fid) : null;
        if ($file === null) {
            http_response_code(404);
            echo 'That copy was not found.';
            return;
        }
        AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_AGREEMENT_DOWNLOADED', 'associates', (int) $a['id'], null, null, (string) $file['original_filename']);
        self::sendFile((string) $file['server_path'], (string) $file['original_filename'], (string) ($file['mime_type'] ?? 'application/pdf'));
    }

    /** @return array<string,mixed>|null */
    private static function agreementDocument(int $associateId, int $docId): ?array
    {
        $stmt = \App\Config\Database::connection()->prepare('SELECT * FROM associate_agreement_documents WHERE id = :id AND associate_id = :a');
        $stmt->execute(['id' => $docId, 'a' => $associateId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public static function sendFile(string $path, string $name, string $mime): void
    {
        if (!is_file($path)) {
            http_response_code(404);
            echo 'The file is missing from storage.';
            return;
        }
        $name = preg_replace('/[\x00-\x1F\x7F"\/\\\\]/', '-', $name) ?? 'file';
        if (!headers_sent()) {
            header('Content-Type: ' . $mime);
            header('Content-Disposition: attachment; filename="' . $name . '"');
            header('Content-Length: ' . (string) filesize($path));
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
        }
        readfile($path);
    }

    // ------------------------------------------------------------ client links (guarantee 3)

    /** A staff link: a client already on file that the associate introduced (manage_associates); the lock starts now. */
    public function linkClient(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $user = self::user();
        $clientId = (int) ($_POST['client_id'] ?? 0);
        $registeredOn = (string) ($_POST['registered_on'] ?? '');
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $client = $clientId > 0 ? \App\Repositories\ClientRepository::find($clientId) : null;
        if ($client === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $registeredOn) || $registeredOn > date('Y-m-d')) {
            Flash::set('error', 'Choose the client and the date the associate introduced them (today or earlier).');
        } elseif (!empty($client['associate_id'])) {
            Flash::set('error', 'This client is already linked to an associate — only the MD can change that link.');
        } elseif (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            Flash::set('error', 'Say how the associate introduced this client (10 to 300 characters).');
        } else {
            AssociateService::linkClient($clientId, (int) $a['id'], 'staff', null, $registeredOn, (int) $user['id']);
            AuditLogRepository::log((int) $user['id'], 'ASSOCIATE_CLIENT_LINKED', 'clients', $clientId, 'associate_id', null, (string) $a['id']);
            AssociateService::notify($a, 'client_accepted', "{$client['company_legal_name']} is now registered as your client (NexaCrest linked them to you: {$reason}). Once they place an order, they stay your client while your agreement runs; if they place no order by "
                . \App\Helpers\Dates::short(date('Y-m-d', strtotime('+' . AssociateService::protectionMonths() . ' months'))) . ', the registration ends.', $clientId, null, null, (int) $user['id']);
            Flash::set('success', 'Client linked to the associate.');
        }
        self::back((int) $a['id'], 'clients');
    }

    /** D-483 (owner 4 Dec 2026): staff change a buyer registration link's expiry (tomorrow to 90 days), with a reason. */
    public function changeLinkExpiry(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        [$ok, $msg] = \App\Services\AssociateStaffLinks::changeExpiry($a, (int) ($params['invId'] ?? 0), trim((string) ($_POST['expires_on'] ?? '')), (string) ($_POST['reason'] ?? ''), (int) self::user()['id']);
        Flash::set($ok ? 'success' : 'error', $msg);
        self::back((int) $a['id'], 'buyer-links');
    }

    /** D-483: staff end a buyer registration link now, with a reason; he is told. */
    public function endLink(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        [$ok, $msg] = \App\Services\AssociateStaffLinks::end($a, (int) ($params['invId'] ?? 0), (string) ($_POST['reason'] ?? ''), (int) self::user()['id']);
        Flash::set($ok ? 'success' : 'error', $msg);
        self::back((int) $a['id'], 'buyer-links');
    }

    /** Guarantee 3: only the MD removes or moves a client's associate, with a written reason; the associate is told at once. */
    public function unlinkClient(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $user = self::user();
        $clientId = (int) $params['clientId'];
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $moveTo = (int) ($_POST['move_to'] ?? 0);
        if (\App\Helpers\RecordCheck::missing('clients', $clientId, '/associates/' . (int) $a['id'], 'client link', ['associate_id' => (int) $a['id']])) {
            return;
        }
        if (!AssociateService::canChangeLink($user)) {
            http_response_code(403);
            Flash::set('error', 'Only the MD, the ED and people with "Manage associate rules" can change or remove a client\'s associate.');
            self::back((int) $a['id'], 'clients');
            return;
        }
        $target = $moveTo > 0 ? AssociateRepository::find($moveTo) : null;
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            Flash::set('error', 'Write the reason (10 to 300 characters) — the associate is shown it.');
        } elseif ($moveTo > 0 && ($target === null || $moveTo === (int) $a['id'])) {
            Flash::set('error', 'Choose the other associate.');
        } else {
            $client = \App\Repositories\ClientRepository::find($clientId);
            if ($target !== null) {
                AssociateService::linkClient($clientId, (int) $target['id'], 'md_change', null, date('Y-m-d'), (int) $user['id']);
                AssociateService::notify($target, 'link_changed', "{$client['company_legal_name']} is now registered as your client (decided by NexaCrest management: {$reason}).", $clientId, null, null, (int) $user['id']);
            } else {
                Database::connection()->prepare('UPDATE clients SET associate_id = NULL, associate_registered_on = NULL, associate_locked_until = NULL, associate_source = NULL, associate_invitation_id = NULL WHERE id = :id')->execute(['id' => $clientId]);
            }
            AuditLogRepository::log((int) $user['id'], 'ASSOCIATE_CLIENT_UNLINKED', 'clients', $clientId, 'associate_id', (string) $a['id'], $target !== null ? (string) $target['id'] : null);
            AssociateService::notify($a, 'link_changed', "{$client['company_legal_name']} is no longer registered as your client" . ($target !== null ? '' : '') . ". Decided by NexaCrest management. Reason: {$reason}", $clientId, null, null, (int) $user['id']);
            Flash::set('success', $target !== null ? "Client moved to {$target['name']}; both associates were told." : 'Client unlinked; the associate was told.');
        }
        self::back((int) $a['id'], 'clients');
    }

    // ------------------------------------------------------------ bank (AS-7)

    /**
     * Checks a bank form (associate's request or staff entry).
     * @return string|array<string,mixed> the error, or the cleaned fields
     */
    public static function validateBank(array $associate, array $post): string|array
    {
        $d = [];
        foreach (['holder_name', 'account_number', 'account_number_confirm', 'ifsc', 'swift', 'bank_name', 'bank_branch_address', 'intermediary_bank', 'account_currency'] as $f) {
            $d[$f] = trim((string) ($post[$f] ?? ''));
        }
        $d['account_number'] = strtoupper(preg_replace('/\s+/', '', $d['account_number']) ?? '');
        $d['account_number_confirm'] = strtoupper(preg_replace('/\s+/', '', $d['account_number_confirm']) ?? '');
        $d['ifsc'] = strtoupper($d['ifsc']);
        $d['swift'] = strtoupper($d['swift']);
        $d['account_currency'] = strtoupper($d['account_currency'] ?: (string) ($associate['currency_code'] ?? 'INR'));
        $india = ($associate['based_in'] ?? 'india') === 'india';
        return match (true) {
            mb_strlen($d['holder_name']) < 2 || mb_strlen($d['holder_name']) > 150 => 'Enter the account holder\'s name as the bank has it' . ($india ? ' (as on the PAN)' : '') . '.',
            !preg_match('/^[A-Z0-9]{6,34}$/', $d['account_number']) => $india ? 'Enter the account number (6 to 34 letters or digits).' : 'Enter the IBAN or account number (6 to 34 letters or digits).',
            $d['account_number'] !== $d['account_number_confirm'] => 'The two account numbers do not match — type it again.',
            $india && !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $d['ifsc']) => 'Enter the 11-character IFSC (e.g. HDFC0001234).',
            !$india && !preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $d['swift']) => 'Enter the bank\'s SWIFT / BIC (8 or 11 characters).',
            $d['swift'] !== '' && !preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $d['swift']) => 'Enter the SWIFT / BIC as 8 or 11 characters, or leave it empty.',
            mb_strlen($d['bank_name']) < 2 || mb_strlen($d['bank_name']) > 150 => 'Enter the bank\'s name.',
            !$india && mb_strlen($d['bank_branch_address']) < 5 => 'Enter the bank\'s address (needed for a foreign transfer).',
            mb_strlen($d['bank_branch_address']) > 300 || mb_strlen($d['intermediary_bank']) > 300 => 'The bank address or intermediary bank is too long.',
            !preg_match('/^[A-Z]{3}$/', $d['account_currency']) => 'Choose the account currency.',
            default => array_diff_key($d, ['account_number_confirm' => 1]),
        };
    }

    /**
     * Accounts enter the bank details themselves (from the associate's signed form). D-293: the associate
     * confirms them first (portal + e-mailed code), then one person other than the enterer verifies them.
     */
    public function addBank(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $result = self::validateBank($a, $_POST);
        if (is_string($result)) {
            Flash::set('error', $result);
            self::back((int) $a['id'], 'bank');
            return;
        }
        try {
            $result['proof_file_id'] = FileUploadService::handleUpload('proof_file', 'associate_document', 'associates/bank', null, null, (int) self::user()['id'], null, (string) $a['name'], 'Bank proof');
        } catch (\Throwable $e) {
            Flash::set('error', 'Attach a cancelled cheque or a bank letter (PDF or image).');
            self::back((int) $a['id'], 'bank');
            return;
        }
        $id = AssociateBankRepository::request((int) $a['id'], $result, false, (int) self::user()['id']);
        \App\Services\AssociateBankConfirmation::start($id, $a, false, (int) self::user()['id']);
        Flash::set('success', 'Bank details recorded. The associate must now confirm them in their portal (they were e-mailed, ' . \App\Services\BankDetailsCheck::CONFIRM_DAYS . ' days to answer); then '
            . (\App\Services\BankDetailsCheck::people() === 'two' ? 'two people other than you check them.' : 'one person other than you verifies them.'));
        self::back((int) $a['id'], 'bank');
    }

    /** D-293: the checks every verifier must pass — confirmed by the associate, not the enterer (unless the self-approval rule allows, with a reason). */
    private static function bankCheckRefusal(array $bank, int $uid): ?string
    {
        if ($bank['status'] === 'awaiting_confirmation') {
            return 'Verify is available once the associate confirms the new details.';
        }
        if ($bank['status'] !== 'pending') {
            return 'This request is no longer waiting to be checked.';
        }
        return \App\Services\BankDetailsCheck::selfCheckError(isset($bank['requested_by_user']) ? (int) $bank['requested_by_user'] : null, $uid, (string) ($_POST['self_reason'] ?? ''));
    }

    /** Two-people setting only: the first of the two checks (with the "how I checked" ticks). */
    public function firstCheck(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $bank = AssociateBankRepository::find((int) $params['bankId']);
        $uid = (int) self::user()['id'];
        [$checks, $checkError] = \App\Services\BankDetailsCheck::readChecks($_POST);
        if ($bank === null || (int) $bank['associate_id'] !== (int) $a['id']) {
            Flash::set('error', 'Bank request not found.');
        } elseif (\App\Services\BankDetailsCheck::people() !== 'two') {
            Flash::set('error', 'One person verifies bank details — use Verify.');
        } elseif (($refusal = self::bankCheckRefusal($bank, $uid)) !== null) {
            Flash::set('error', $refusal);
        } elseif ($checkError !== null) {
            Flash::set('error', $checkError);
        } elseif (!AssociateBankRepository::firstCheck((int) $bank['id'], $uid, \App\Services\BankDetailsCheck::checksText($checks))) {
            Flash::set('error', 'This request was already checked or is no longer pending.');
        } else {
            $selfReason = (int) ($bank['requested_by_user'] ?? 0) === $uid ? trim((string) ($_POST['self_reason'] ?? '')) : null;
            AssociateBankRepository::saveChecks((int) $bank['id'], $checks, $selfReason);
            AuditLogRepository::log($uid, 'ASSOCIATE_BANK_FIRST_CHECK', 'associate_bank_accounts', (int) $bank['id'], null, null, \App\Services\BankDetailsCheck::checksText($checks), $selfReason);
            Flash::set('success', 'First check recorded. A different person now verifies it.');
        }
        self::back((int) $a['id'], 'bank');
    }

    /**
     * D-293: Verify — one person (default), ticking at least 2 of the checks; with the "Two people"
     * setting, the second person after the first check. Usable after the waiting days (first account /
     * change of account). The associate is always e-mailed (the bank-changed alert, MUST).
     */
    public function verifyBank(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $bank = AssociateBankRepository::find((int) $params['bankId']);
        $uid = (int) self::user()['id'];
        $two = \App\Services\BankDetailsCheck::people() === 'two';
        [$checks, $checkError] = $two ? [null, null] : \App\Services\BankDetailsCheck::readChecks($_POST);
        $wait = $bank !== null ? \App\Services\BankDetailsCheck::waitDays(!AssociateBankRepository::hasVerified((int) $bank['associate_id'], (int) $bank['id'])) : 0;
        if ($bank === null || (int) $bank['associate_id'] !== (int) $a['id']) {
            Flash::set('error', 'Bank request not found.');
        } elseif (($refusal = self::bankCheckRefusal($bank, $uid)) !== null) {
            Flash::set('error', $refusal);
        } elseif ($two && empty($bank['first_checked_by'])) {
            Flash::set('error', 'Record the first check before verifying.');
        } elseif ($two && (int) $bank['first_checked_by'] === $uid) {
            Flash::set('error', 'A different person must verify — you already acted on this request.');
        } elseif ($checkError !== null) {
            Flash::set('error', $checkError);
        } elseif (!($two ? AssociateBankRepository::verify((int) $bank['id'], $uid, $wait) : AssociateBankRepository::verifyOne((int) $bank['id'], $uid, $wait))) {
            Flash::set('error', 'This request is no longer pending.');
        } else {
            $selfReason = (int) ($bank['requested_by_user'] ?? 0) === $uid ? trim((string) ($_POST['self_reason'] ?? '')) : null;
            if ($checks !== null) {
                AssociateBankRepository::saveChecks((int) $bank['id'], $checks, $selfReason);
            }
            $b = AssociateBankRepository::find((int) $bank['id']);
            AuditLogRepository::log($uid, 'ASSOCIATE_BANK_VERIFIED', 'associate_bank_accounts', (int) $bank['id'], 'status', 'pending', 'verified',
                trim(($checks !== null ? 'Checked: ' . \App\Services\BankDetailsCheck::checksText($checks) . '. ' : '') . ($selfReason !== null ? 'Own entry — reason: ' . $selfReason : '')) ?: null);
            // ACCESS / SECURITY-CRITICAL e-mail (MUST — the bank-changed alert, kept): always sent through the existing mail send.
            $mailed = AssociateService::notify($a, 'bank_changed', 'We have checked your bank account ' . AssociateBankRepository::masked($b) . '. We will pay into it from '
                . \App\Helpers\Dates::short((string) $b['usable_from']) . '. If you did not ask for this change, contact NexaCrest at once.', null, null, null, $uid);
            // D-280: "e-mailed" only when it was.
            \App\Services\AssociateKyc::activateIfReady((int) $a['id'], $uid); // D-459
            Flash::set('success', 'Verified. Usable from ' . \App\Helpers\Dates::short((string) $b['usable_from']) . ($mailed ? '; the associate was e-mailed.' : '; the associate sees it in their portal (the e-mail could not be sent).'));
        }
        self::back((int) $a['id'], 'bank');
    }

    /** D-293: "Remind associate" — the confirmation e-mail again while they have not answered. */
    public function remindBank(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $bank = AssociateBankRepository::find((int) $params['bankId']);
        if ($bank === null || (int) $bank['associate_id'] !== (int) $a['id'] || !\App\Services\AssociateBankConfirmation::remind((int) $bank['id'], (int) self::user()['id'])) {
            Flash::set('error', 'These bank details are no longer waiting for the associate.');
        } else {
            Flash::set('success', 'Reminder e-mailed to the associate.');
        }
        self::back((int) $a['id'], 'bank');
    }

    public function rejectBank(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $bank = AssociateBankRepository::find((int) $params['bankId']);
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if ($bank === null || (int) $bank['associate_id'] !== (int) $a['id']) {
            Flash::set('error', 'Bank request not found.');
        } elseif (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            Flash::set('error', 'Give the reason (10 to 300 characters) — the associate is shown it.');
        } elseif (!AssociateBankRepository::reject((int) $bank['id'], $reason)) {
            Flash::set('error', 'This request is no longer pending.');
        } else {
            AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_BANK_REJECTED', 'associate_bank_accounts', (int) $bank['id'], 'status', 'pending', 'rejected');
            // QA Round 8 (R8-N01): one full stop after the reason; the verified account named only when there is one.
            AssociateService::notify($a, 'bank_rejected', 'Your new bank details (' . AssociateBankRepository::masked($bank) . ') were not accepted: ' . AssociateService::cleanReason($reason) . '. '
                . AssociateService::bankPaymentsSentence((int) $a['id']), null, null, null, (int) self::user()['id']);
            Flash::set('success', 'Bank request rejected; the associate was told.');
        }
        self::back((int) $a['id'], 'bank');
    }

    /** The full account number — Finance / MD only (manage_associate_bank), every view audit-logged. */
    public function bankNumber(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $bank = AssociateBankRepository::find((int) $params['bankId']);
        if ($bank === null || (int) $bank['associate_id'] !== (int) $a['id']) {
            http_response_code(404);
            echo 'Bank account not found.';
            return;
        }
        AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_BANK_NUMBER_VIEWED', 'associate_bank_accounts', (int) $bank['id']);
        View::render('associates/bank_number', ['a' => $a, 'b' => $bank, 'number' => AssociateBankRepository::fullNumber((int) $bank['id'])], 'layout/base');
    }

    // ------------------------------------------------------------ documents, messages

    public function uploadDocument(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $kind = (string) ($_POST['kind'] ?? '');
        $reference = trim((string) ($_POST['reference'] ?? ''));
        if (!array_key_exists($kind, AssociateDocumentRepository::KINDS)) {
            Flash::set('error', 'Choose what the document is.');
            self::back((int) $a['id'], 'documents');
            return;
        }
        // Owner decision D-251 (A4): checked per kind; an Aadhaar card keeps only its last 4 digits.
        // D-290: an ID document carries its type and number; ID and address proofs get app-set file names.
        [$reference, $idDocType, $refError] = \App\Services\AssociateKyc::checkUpload($kind, $reference, (string) ($_POST['id_doc_type'] ?? ''));
        if ($refError !== null) {
            Flash::set('error', $refError);
            self::back((int) $a['id'], 'documents');
            return;
        }
        $reference = (string) $reference;
        try {
            $fileId = FileUploadService::handleUpload('document_file', 'associate_document', 'associates/documents', null, null, (int) self::user()['id'],
                \App\Services\AssociateKyc::appFileName($kind, (string) $a['name'], (string) ($_FILES['document_file']['name'] ?? '')), (string) $a['name'], AssociateDocumentRepository::KINDS[$kind]);
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
            self::back((int) $a['id'], 'documents');
            return;
        }
        AssociateDocumentRepository::add((int) $a['id'], $kind, $fileId, null, $reference ?: null, false, (int) self::user()['id'], $idDocType);
        AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_DOCUMENT_UPLOADED', 'associates', (int) $a['id'], 'kind', null, $kind);
        if (in_array($kind, ['form_16a', 'form_15ca', 'form_15cb'], true)) {
            AssociateService::notify($a, 'document_added', AssociateDocumentRepository::KINDS[$kind] . ($reference !== '' ? " ({$reference})" : '') . ' is in your portal.', null, null, null, (int) self::user()['id']);
        }
        Flash::set('success', AssociateDocumentRepository::KINDS[$kind] . ' saved.');
        self::back((int) $a['id'], 'documents');
    }

    /** Owner decision D-252 (A3): accept or reject one KYC document (reason required to reject). */
    public function reviewDocument(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $error = \App\Services\AssociateKyc::review($a, (int) $params['docId'], (string) ($_POST['decision'] ?? ''), (string) ($_POST['reason'] ?? ''), (int) self::user()['id']);
        Flash::set($error === null ? 'success' : 'error', $error ?? (($_POST['decision'] ?? '') === 'accept' ? 'Document accepted.' : 'Document rejected — the associate is asked to upload it again.'));
        self::back((int) $a['id'], 'documents');
    }

    /** Owner 4 Dec 2026: staff correct a document's number / reference and ID type (not bank or payment papers). */
    public function correctDocumentReference(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $error = \App\Services\AssociateKyc::correctReference($a, (int) $params['docId'], (string) ($_POST['reference'] ?? ''), (string) ($_POST['id_doc_type'] ?? ''), (int) self::user()['id']);
        Flash::set($error === null ? 'success' : 'error', $error ?? 'Document number saved.');
        self::back((int) $a['id'], 'documents');
    }

    /** Owner decision D-417: record the live video KYC (date seen + what was seen). */
    public function recordVideoKyc(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $seenOn = (string) ($_POST['seen_on'] ?? '');
        $note = (string) ($_POST['note'] ?? '');
        if (($error = \App\Services\AssociateKyc::videoInputError($seenOn, $note)) !== null) {
            Flash::set('error', $error);
            self::back((int) $a['id'], 'documents');
            return;
        }
        // D-417 (owner 25 Nov 2026): an optional recording or screenshots of the call, kept with the KYC documents (staff only).
        $file = $_FILES['video_file'] ?? null;
        $fileId = null;
        if (is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                $fileId = FileUploadService::handleUpload('video_file', 'associate_video_kyc', 'associates/documents', null, null, (int) self::user()['id'],
                    \App\Services\AssociateKyc::appFileName('video_kyc', (string) $a['name'], (string) ($file['name'] ?? '')), (string) $a['name'], AssociateDocumentRepository::KINDS['video_kyc']);
            } catch (\Throwable $e) {
                Flash::setErrorFromException($e);
                self::back((int) $a['id'], 'documents');
                return;
            }
        }
        $error = \App\Services\AssociateKyc::recordVideo($a, $seenOn, $note, (int) self::user()['id']);
        if ($error === null && $fileId !== null) {
            $docId = AssociateDocumentRepository::add((int) $a['id'], 'video_kyc', $fileId, null, null, false, (int) self::user()['id']);
            \App\Config\Database::connection()->prepare("UPDATE associate_documents SET status = 'accepted', reviewed_by = :u, reviewed_at = NOW() WHERE id = :id")
                ->execute(['u' => (int) self::user()['id'], 'id' => $docId]);
            AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_DOCUMENT_UPLOADED', 'associates', (int) $a['id'], 'kind', null, 'video_kyc');
        }
        Flash::set($error === null ? 'success' : 'error', $error ?? ($fileId !== null ? 'Live video KYC recorded, with the file.' : 'Live video KYC recorded.'));
        self::back((int) $a['id'], 'documents');
    }

    public function downloadDocument(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $doc = AssociateDocumentRepository::find((int) $params['docId']);
        if ($doc === null || (int) $doc['associate_id'] !== (int) $a['id']) {
            http_response_code(404);
            echo 'Document not found.';
            return;
        }
        AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_DOCUMENT_DOWNLOADED', 'associate_documents', (int) $doc['id']);
        self::sendFile((string) $doc['server_path'], (string) $doc['original_filename'], (string) ($doc['mime_type'] ?? 'application/octet-stream'));
    }

    public function reply(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $body = trim((string) ($_POST['body'] ?? ''));
        if ($body === '' || mb_strlen($body) > 4000) {
            Flash::set('error', 'Write the message (up to 4,000 characters).');
        } else {
            AssociateEventRepository::addMessage((int) $a['id'], false, (int) self::user()['id'], $body);
            AssociateService::notify($a, 'message', 'New message from ' . self::user()['name'] . ' (NexaCrest): ' . mb_substr($body, 0, 300), null, null, null, (int) self::user()['id']);
            Flash::set('success', 'Message sent.');
        }
        self::back((int) $a['id'], 'messages');
    }

    // ------------------------------------------------------------ payouts: hold, release, claw-back (AS-3, AS-9)

    private static function associatePayout(array $params): ?array
    {
        $p = IncentiveRepository::findPayout((int) $params['payoutId']);
        if ($p === null || $p['payee_kind'] !== 'associate') {
            http_response_code(404);
            echo 'Payout not found.';
            return null;
        }
        return $p;
    }

    public function holdPayout(array $params): void
    {
        $p = self::associatePayout($params);
        if ($p === null) {
            return;
        }
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            Flash::set('error', 'Give the reason for the hold (10 to 300 characters) — the associate is shown it.');
        } elseif (!IncentiveRepository::holdPayout((int) $p['id'], $reason)) {
            Flash::set('error', 'Only a payout waiting to be paid can be put on hold.');
        } else {
            AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_PAYOUT_HELD', 'incentive_payouts', (int) $p['id'], 'status', 'due', 'held');
            $a = AssociateRepository::find((int) $p['associate_id']);
            AssociateService::notify($a, 'payout_held', "A commission payment was put on hold: {$reason}", null, (int) $p['order_id'], null, (int) self::user()['id']);
            Flash::set('success', 'Payout on hold.');
        }
        self::back((int) $p['associate_id'], 'commission');
    }

    public function releasePayout(array $params): void
    {
        $p = self::associatePayout($params);
        if ($p === null) {
            return;
        }
        if (!IncentiveRepository::releasePayout((int) $p['id'])) {
            Flash::set('error', 'This payout is not on hold.');
        } else {
            AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_PAYOUT_RELEASED', 'incentive_payouts', (int) $p['id'], 'status', 'held', 'due');
            $a = AssociateRepository::find((int) $p['associate_id']);
            AssociateService::notify($a, 'payout_released', 'A commission payment on hold was released and will be paid.', null, (int) $p['order_id'], null, (int) self::user()['id']);
            Flash::set('success', 'Payout released — it is due again.');
        }
        self::back((int) $p['associate_id'], 'commission');
    }

    /**
     * Owner decision D-245 P3: a paid commission is taken back only for the associate's
     * fraud or breach of the agreement — never for a later buyer claim or refund — with
     * a written reason. The amount is deducted from the associate's next payout.
     */
    public function clawback(array $params): void
    {
        $p = self::associatePayout($params);
        if ($p === null) {
            return;
        }
        $amount = filter_var($_POST['amount_inr'] ?? '', FILTER_VALIDATE_FLOAT);
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $kind = (string) ($_POST['takeback_kind'] ?? '');
        if (!in_array($kind, ['fraud', 'breach'], true)) {
            Flash::set('error', 'A paid commission is taken back only for the associate\'s fraud or breach of the agreement — choose which, and say what happened. A later buyer claim or refund does not take it back.');
            self::back((int) $p['associate_id'], 'commission');
            return;
        }
        $already = (float) Database::connection()->query('SELECT COALESCE(-SUM(amount_inr), 0) FROM incentive_payouts WHERE clawback_of_payout_id = ' . (int) $p['id'])->fetchColumn();
        $leftMessage = static fn (float $left): string => 'Enter the amount to claw back, above 0 and at most what is left of the paid commission (₹' . \App\Helpers\MoneyFormat::indian($left, 2) . ').';
        if ($p['status'] !== 'paid' || (float) $p['amount_inr'] <= 0) {
            Flash::set('error', 'Only a paid commission can be clawed back.');
        } elseif ($amount === false || $amount <= 0 || $amount > (float) $p['paid_inr'] - $already + 0.005) {
            Flash::set('error', $leftMessage((float) $p['paid_inr'] - $already));
        } elseif (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            Flash::set('error', 'Say what the ' . $kind . ' was (10 to 300 characters) — the associate is shown it.');
        } else {
            $month = IncentiveService::incentiveMonth(date('Y-m-d'));
            $order = \App\Repositories\OrderRepository::find((int) $p['order_id']);
            // QA Round 8, R8-N12: re-checked with the paid payout locked, so simultaneous claw-backs cannot exceed what was paid.
            $saved = IncentiveRepository::addClawbackWithinPaid((int) $p['id'], (float) $amount, $month, 'Taken back for ' . $kind . ': commission paid on order ' . ($order['order_reference'] ?? $p['order_id']) . " (payout no. {$p['id']}, ref " . ($p['paid_reference'] ?? '—') . "): {$reason}");
            if ($saved['id'] === null) {
                Flash::set('error', $leftMessage(max(0.0, $saved['left'])));
            } else {
                $id = (int) $saved['id'];
                \App\Config\Database::connection()->prepare('UPDATE incentive_payouts SET takeback_kind = :k WHERE id = :id')->execute(['k' => $kind, 'id' => $id]);
                AuditLogRepository::log((int) self::user()['id'], 'ASSOCIATE_CLAWBACK', 'incentive_payouts', $id, 'takeback_kind', null, (string) $amount, $kind . ': ' . $reason);
                $a = AssociateRepository::find((int) $p['associate_id']);
                AssociateService::notify($a, 'clawback', 'We are taking back INR ' . number_format((float) $amount, 2) . ' of the commission we paid you on order ' . ($order['order_reference'] ?? '') . ', because of ' . ($kind === 'fraud' ? 'fraud' : 'a breach of the agreement') . '. We will take it off your ' . IncentiveService::monthLabel($month) . " payment. Reason: {$reason}", null, (int) $p['order_id'], null, (int) self::user()['id']);
                Flash::set('success', 'Take-back recorded (' . $kind . '); it is deducted from the associate\'s next payout.');
            }
        }
        self::back((int) $p['associate_id'], 'commission');
    }

    // ------------------------------------------------------------ commission settings (D-245 P3)

    /**
     * Owner decision D-245 P3: when an associate's commission is paid, the counting-order
     * threshold, buyer registration, GST — "Manage associate rules" (D-411: MD, ED, others given it); TDS and
     * the bank waiting days as before. Commission levels and the ladder: Admin → Pricing.
     */
    /** @return list<string> D-264: the currencies an associate abroad can be paid in — the active currencies other than INR. */
    public static function abroadCurrencies(): array
    {
        return array_values(array_filter(array_map(static fn (array $c): string => (string) ($c['code'] ?? ''), \App\Repositories\LookupRepository::currencies()), static fn (string $c): bool => $c !== '' && $c !== 'INR'));
    }

    public function ladder(array $params): void
    {
        View::render('associates/ladder', [
            'tds' => AssociateService::tdsPct(),
            // D-293: two waits (first account / change of account) and one or two people check.
            'waitFirst' => \App\Services\BankDetailsCheck::waitDays(true), 'waitChange' => \App\Services\BankDetailsCheck::waitDays(false),
            'bankPeople' => \App\Services\BankDetailsCheck::people(),
            'upgradeAfter' => \App\Services\AssociateAccess::upgradeAfter(),
            'commission' => \App\Services\AssociateCommission::settings(),
            'canPricing' => self::can('manage_associate_rules'), // D-411: may change the rule and correct advices
            'canMd' => self::can('manage_pricing'), // D-442 (a): the highest commission % allowed is the MD's
            // D-421: the "How it works with these settings" table — examples worked out by the real rule, and the
            // holidays the page's live preview needs.
            'payExamples' => \App\Services\AssociateCommission::payExamples(),
            'payHolidays' => array_map(static fn ($d): string => substr((string) $d, 0, 10),
                \App\Repositories\CompanyHolidayRepository::datesBetween(date('Y-m-01'), date('Y-m-d', (int) strtotime(date('Y-m-01') . ' +4 months')))),
        ], 'layout/base');
    }

    /**
     * D-450 (3 Dec 2026): Option 2 company defaults — the option new associates get and the default rate card. The highest %
     * is the MD's ("Manage pricing", as D-442 (a)); every change needs a reason (Audit Log).
     */
    public function saveRateCardSettings(array $params): void
    {
        $user = self::user();
        $back = static function (string $type, string $msg): void {
            Flash::set($type, $msg);
            header('Location: /associates/ladder#rate-card');
        };
        $s = \App\Repositories\IncentiveRepository::settings() + \App\Services\AssociateRateCard::DEFAULTS;
        $mode = (string) ($_POST['associate_default_mode'] ?? '');
        if (!isset(\App\Services\AssociateRateCard::MODES[$mode])) {
            $back('error', 'Choose the commission option for new associates.');
            return;
        }
        $max = (string) ($_POST['rc_max_pct'] ?? $s['rc_max_pct']);
        if (!self::can('manage_pricing')) {
            $max = (string) $s['rc_max_pct']; // only the MD changes the highest %
        }
        if (!preg_match('/^\d+(\.\d{1,2})?$/', trim($max)) || (float) $max <= 0 || (float) $max > 50) {
            $back('error', 'Highest commission % allowed: enter more than 0 and up to 50, with at most 2 decimals.');
            return;
        }
        $first = trim((string) ($_POST['rc_first_pct'] ?? ''));
        $repeat = trim((string) ($_POST['rc_repeat_pct'] ?? ''));
        $earning = trim((string) ($_POST['rc_earning_months'] ?? ''));
        $agreement = trim((string) ($_POST['rc_agreement_months'] ?? ''));
        foreach ([[$first, "Commission on a client's first order"], [$repeat, "Commission on a client's repeat orders"]] as [$v, $label]) {
            if (!preg_match('/^\d+(\.\d{1,2})?$/', $v) || (float) $v > (float) $max + 1e-9) {
                $back('error', $label . ': enter 0 to ' . \App\Services\AssociateRateCard::pct((float) $max) . ' with at most 2 decimals.');
                return;
            }
        }
        if (filter_var($earning, FILTER_VALIDATE_INT) === false || (int) $earning < 1 || (int) $earning > 120) {
            $back('error', 'How long a client earns commission: enter 1 to 120 months.');
            return;
        }
        if (filter_var($agreement, FILTER_VALIDATE_INT) === false || (int) $agreement < 1 || (int) $agreement > 60) {
            $back('error', 'Length of one agreement: enter 1 to 60 months.');
            return;
        }
        $minRaw = trim(str_replace(',', '', (string) ($_POST['rc_min_order_inr'] ?? '0')));
        if ($minRaw === '') {
            $minRaw = '0';
        }
        if (!preg_match('/^\d+$/', $minRaw) || (float) $minRaw > 100000000) {
            $back('error', 'Option 2 minimum order value: enter whole rupees, 0 for none.');
            return;
        }
        $new = ['associate_default_mode' => $mode, 'rc_first_pct' => number_format((float) $first, 2, '.', ''), 'rc_repeat_pct' => number_format((float) $repeat, 2, '.', ''),
            'rc_earning_months' => (string) (int) $earning, 'rc_agreement_months' => (string) (int) $agreement, 'rc_max_pct' => number_format((float) $max, 2, '.', ''),
            'rc_min_order_inr' => (string) (int) $minRaw];
        $changed = array_filter($new, static fn (string $v, string $k): bool => (string) ($s[$k] ?? '') !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changed === []) {
            $back('success', 'Nothing changed.');
            return;
        }
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 300) {
            $back('error', 'Give the reason for the change (10 to 300 characters) — it is kept in the Audit Log.');
            return;
        }
        foreach ($changed as $k => $v) {
            \App\Repositories\IncentiveRepository::setSetting($k, $v, (int) $user['id']);
            AuditLogRepository::log((int) $user['id'], 'ASSOCIATE_SETTING_CHANGED', 'incentive_settings', null, $k, (string) ($s[$k] ?? ''), $v, $reason);
        }
        $back('success', 'Saved. New associates and agreements use these defaults; clients already registered keep their rates.');
    }

    /** D-450 / D-454: the associate's next agreement (renewal) with its rate card — or a change of the current one. */
    public function saveNextAgreement(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        if (!\App\Services\AssociateRateCard::isRateCard($a)) {
            Flash::set('error', 'This associate is not on Option 2 (per-client rate card).');
            header('Location: /associates/' . (int) $a['id'] . '#commission-rule');
            return;
        }
        $f = trim((string) ($_POST['first_pct'] ?? ''));
        $r = trim((string) ($_POST['repeat_pct'] ?? ''));
        $m = trim((string) ($_POST['months'] ?? ''));
        $e = trim((string) ($_POST['earning_months'] ?? ''));
        // The typed values are checked as typed (never "abc" → 0, never rounded) before anything is saved.
        $err = \App\Services\AssociateRateCard::validateCard($f, $r, $e, $m)
            ?? \App\Services\AssociateRateCard::setNextPeriod($a, trim((string) ($_POST['starts_on'] ?? '')), (int) $m, (float) $f, (float) $r, (int) $e,
                (string) ($_POST['reason'] ?? ''), (int) self::user()['id']);
        Flash::set($err === null ? 'success' : 'error', $err ?? 'Next agreement saved. Clients registered from its start date get these rates; earlier clients keep theirs.');
        header('Location: /associates/' . (int) $a['id'] . '#agreements');
    }

    /** D-450: change a client's rates or remove the client from the associate (reason; Audit Log; the associate is told). */
    public function saveClientRates(array $params): void
    {
        $a = self::found($params);
        if ($a === null) {
            return;
        }
        $clientId = (int) ($params['clientId'] ?? 0);
        $client = \App\Repositories\ClientRepository::find($clientId);
        if ($client === null || (int) ($client['associate_id'] ?? 0) !== (int) $a['id']) {
            http_response_code(404);
            echo 'Not found.';
            return;
        }
        $action = (string) ($_POST['action'] ?? '') === 'remove' ? 'remove' : 'change';
        $err = \App\Services\AssociateRateCard::changeClient($clientId, $action, trim((string) ($_POST['first_pct'] ?? '')), trim((string) ($_POST['repeat_pct'] ?? '')),
            trim((string) ($_POST['earns_until'] ?? '')), (string) ($_POST['reason'] ?? ''), (int) self::user()['id']);
        Flash::set($err === null ? 'success' : 'error', $err ?? ($action === 'remove' ? 'Client removed from the associate. The associate has been told.' : "Client's rates changed. The associate has been told."));
        header('Location: /associates/' . (int) $a['id'] . '#client-rates');
    }

    /** Whole-app redesign (5 Dec 2026): the tab whose Save button was pressed, so the save comes back to it. */
    private static function ladderTab(): string
    {
        $tab = (string) ($_POST['return_tab'] ?? '');
        return in_array($tab, ['ladder-top-rate', 'payout-run', 'tax-zoho', 'portal-bank'], true) ? '#' . $tab : '';
    }

    public function saveLadder(array $params): void
    {
        $user = self::user();
        $values = [];
        // D-411: someone with "Manage associate rules" but not "Manage associates" changes only the rules; TDS and the
        // bank-details checks keep what is stored.
        if (!self::can('manage_associates')) {
            $_POST['associate_tds_pct'] = (string) AssociateService::tdsPct();
            $_POST['associate_bank_wait_first_days'] = (string) \App\Services\BankDetailsCheck::waitDays(true);
            $_POST['associate_bank_wait_change_days'] = (string) \App\Services\BankDetailsCheck::waitDays(false);
            $_POST['bank_details_check_people'] = \App\Services\BankDetailsCheck::people();
        }
        $tds = filter_var($_POST['associate_tds_pct'] ?? '', FILTER_VALIDATE_FLOAT);
        // D-293: two waits (0–90) and one or two people; left as they are when not on the form.
        $waitFirst = filter_var($_POST['associate_bank_wait_first_days'] ?? \App\Services\BankDetailsCheck::waitDays(true), FILTER_VALIDATE_INT);
        $waitChange = filter_var($_POST['associate_bank_wait_change_days'] ?? \App\Services\BankDetailsCheck::waitDays(false), FILTER_VALIDATE_INT);
        $people = (string) ($_POST['bank_details_check_people'] ?? \App\Services\BankDetailsCheck::people());
        if ($tds === false || $tds < 0 || $tds > 30 || $waitFirst === false || $waitFirst < 0 || $waitFirst > 90 || $waitChange === false || $waitChange < 0 || $waitChange > 90) {
            Flash::set('error', 'Enter TDS as 0–30 % and each bank waiting time as 0–90 days.');
            header('Location: /associates/ladder' . self::ladderTab());
            return;
        }
        if (!in_array($people, ['one', 'two'], true)) {
            Flash::set('error', 'Choose who checks new bank details: one person or two people.');
            header('Location: /associates/ladder' . self::ladderTab());
            return;
        }
        $values['associate_tds_pct'] = number_format($tds, 2, '.', '');
        $values['associate_bank_wait_first_days'] = (string) $waitFirst;
        $values['associate_bank_wait_change_days'] = (string) $waitChange;
        $values['bank_details_check_people'] = $people;
        // The commission rules: "Manage associate rules" only (D-411; fields posted by others are ignored).
        if (self::can('manage_associate_rules')) {
            $days = filter_var($_POST['associate_commission_due_days'] ?? '', FILTER_VALIDATE_INT);
            $run = (string) ($_POST['associate_payout_run'] ?? '');
            // D-292: monthly 1–28 or 'last'; weekly 1–7 (the weekday field, or the old single field).
            $rawDay = trim((string) ($run === 'weekly' ? ($_POST['associate_payout_weekday'] ?? $_POST['associate_payout_day'] ?? '') : ($_POST['associate_payout_day'] ?? '')));
            $day = $run === 'monthly' && $rawDay === 'last' ? 'last' : filter_var($rawDay, FILTER_VALIDATE_INT);
            $holidayRule = (string) ($_POST['associate_payout_holiday_rule'] ?? \App\Services\AssociateCommission::settings()['holiday_rule']);
            $upgradeAfter = filter_var($_POST['associate_upgrade_after_orders'] ?? \App\Services\AssociateAccess::upgradeAfter(), FILTER_VALIDATE_INT);
            $threshold = filter_var($_POST['associate_counting_threshold_inr'] ?? '', FILTER_VALIDATE_FLOAT);
            $months = filter_var($_POST['associate_protection_months'] ?? '', FILTER_VALIDATE_INT);
            $gst = filter_var($_POST['associate_gst_pct'] ?? '', FILTER_VALIDATE_FLOAT);
            $portalMonths = filter_var($_POST['associate_portal_commission_months'] ?? '', FILTER_VALIDATE_INT);
            // D-264: left as they are when not on the form.
            $current = \App\Services\AssociateCommission::settings();
            $abroadCharges = 'OUR'; // D-470: SHA removed
            $abroadMin = filter_var($_POST['associate_abroad_min_payout_usd'] ?? $current['abroad_min_usd'], FILTER_VALIDATE_FLOAT);
            // D-421: the monthly run's cut-off day (1–28), before the payment day; left as it is when not on the form.
            $cutoff = $run === 'monthly' ? filter_var($_POST['associate_payout_cutoff_day'] ?? $current['cutoff_day'], FILTER_VALIDATE_INT) : (int) $current['cutoff_day'];
            $error = match (true) {
                $days === false || $days < 0 || $days > 365 => 'Enter the waiting days after the client\'s last payment is cleared as 0 to 365.',
                !in_array($run, ['monthly', 'weekly'], true) => 'Choose a monthly or a weekly payout run.',
                $day === false || ($day !== 'last' && (($run === 'monthly' && ($day < 1 || $day > 28)) || ($run === 'weekly' && ($day < 1 || $day > 7)))) => 'Choose the payout day: the 1st to the 28th or the last day of the month for a monthly run, a weekday for a weekly run.',
                !in_array($holidayRule, ['before', 'after'], true) => 'Choose what happens when the payment day is a Sunday or holiday: the working day before or after.',
                $run === 'monthly' && ($cutoff === false || $cutoff < 1 || $cutoff > 28) => 'Choose the cut-off day: the 1st to the 28th of the month.',
                $run === 'monthly' && $day !== 'last' && $cutoff >= (int) $day => 'The cut-off day must be before the payment day (the ' . \App\Services\AssociateCommission::ordinal((int) $day) . ').',
                $upgradeAfter === false || $upgradeAfter < 1 || $upgradeAfter > 50 => 'Enter after how many paid orders "Quoting" is suggested, 1 to 50.',
                $threshold === false || $threshold < 0 || $threshold > 1000000000 => 'Enter the counting-order threshold in rupees (0 or more).',
                $months === false || $months < 1 || $months > 60 => 'Enter the buyer registration period as 1 to 60 months.',
                $gst === false || $gst < 0 || $gst > 28 => 'Enter the GST on commission as 0 to 28 %.',
                !in_array($portalMonths, \App\Services\AssociateCommission::PORTAL_MONTH_CHOICES, true) => 'Choose the commission period shown to associates: 3, 6, 9, 12, 15, 18 or 24 months.',
                !in_array($abroadCharges, ['OUR', 'SHA'], true) => 'Choose who pays the bank charges of a transfer abroad (OUR or SHA).',
                $abroadMin === false || $abroadMin < 0 || $abroadMin > 100000 => 'Enter the minimum payout abroad in US dollars (0 to 100,000).',
                default => null,
            };
            if ($error !== null) {
                Flash::set('error', $error);
                header('Location: /associates/ladder' . self::ladderTab());
                return;
            }
            $values['associate_commission_due_days'] = (string) $days;
            $values['associate_payout_cutoff_day'] = (string) (int) $cutoff; // D-421
            $values['associate_claim_hold'] = !empty($_POST['associate_claim_hold']) ? '1' : '0';
            $values['associate_payout_run'] = $run;
            $values['associate_payout_day'] = (string) $day;
            $values['associate_payout_holiday_rule'] = $holidayRule;
            $values['associate_upgrade_after_orders'] = (string) $upgradeAfter;
            // D-292: a change of the payment run (run, day, Sunday/holiday rule) needs a reason, kept in the Audit Log.
            $current = IncentiveRepository::settings();
            $runChanged = (string) ($current['associate_payout_run'] ?? 'monthly') !== $run || (string) ($current['associate_payout_day'] ?? 'last') !== (string) $day
                || (string) ($current['associate_payout_holiday_rule'] ?? 'before') !== $holidayRule
                || (string) (int) ($current['associate_payout_cutoff_day'] ?? 0) !== (string) (int) $cutoff // D-421
                || (string) (int) ($current['associate_commission_due_days'] ?? 30) !== (string) $days;
            $payoutReason = trim((string) ($_POST['payout_reason'] ?? ''));
            if ($runChanged && (mb_strlen($payoutReason) < 10 || mb_strlen($payoutReason) > 300)) {
                Flash::set('error', 'Give the reason for changing the payment run (10 to 300 characters) — it is kept in the Audit Log.');
                header('Location: /associates/ladder' . self::ladderTab());
                return;
            }
            // D-410: the group days (7–45); a change of the minimum or the days needs a reason (Audit Log).
            $groupDays = filter_var($_POST['associate_group_days'] ?? \App\Services\AssociateRules::groupDays(), FILTER_VALIDATE_INT);
            if ($groupDays === false || $groupDays < \App\Services\AssociateRules::GROUP_DAYS_MIN || $groupDays > \App\Services\AssociateRules::GROUP_DAYS_MAX) {
                Flash::set('error', 'Enter the days for one ladder step as 7 to 45.');
                header('Location: /associates/ladder' . self::ladderTab());
                return;
            }
            $ladderChanged = abs((float) ($current['associate_counting_threshold_inr'] ?? 1300000) - (float) $threshold) > 0.004
                || (int) ($current['associate_group_days'] ?? 15) !== $groupDays
                || (isset($_POST['associate_new_client_target']) && (int) $_POST['associate_new_client_target'] !== \App\Services\AssociateTopRate::companyTarget())
                || (isset($_POST['associate_max_commission_pct']) && self::can('manage_pricing') && abs((float) $_POST['associate_max_commission_pct'] - \App\Services\AssociateTopRate::maxPct()) > 0.004);
            $ladderReason = trim((string) ($_POST['ladder_reason'] ?? ''));
            if ($ladderChanged && (mb_strlen($ladderReason) < 10 || mb_strlen($ladderReason) > 300)) {
                Flash::set('error', 'Give the reason for changing the minimum order value, the days, the new clients a year or the highest % (10 to 300 characters) — it is kept in the Audit Log.');
                header('Location: /associates/ladder' . self::ladderTab());
                return;
            }
            $values['associate_group_days'] = (string) $groupDays;
            $values['associate_counting_threshold_inr'] = number_format($threshold, 2, '.', '');
            // D-442: new clients a year to keep the top rate, and the reminder before the year ends (left as they are when not on the form).
            $target = filter_var($_POST['associate_new_client_target'] ?? \App\Services\AssociateTopRate::companyTarget(), FILTER_VALIDATE_INT);
            $remind = filter_var($_POST['associate_new_client_reminder_months'] ?? \App\Services\AssociateTopRate::reminderMonths(), FILTER_VALIDATE_INT);
            if ($target === false || $target < 1 || $target > 50 || $remind === false || $remind < 0 || $remind > 11) {
                Flash::set('error', 'New clients a year to keep the top rate: 1 to 50; the reminder: 0 to 11 months before the year ends.');
                header('Location: /associates/ladder' . self::ladderTab());
                return;
            }
            $values['associate_new_client_target'] = (string) $target;
            $values['associate_new_client_reminder_months'] = (string) $remind;
            // D-442 (a): the highest commission % allowed — the MD only ("Manage pricing"); posted by others it is ignored.
            if (self::can('manage_pricing') && isset($_POST['associate_max_commission_pct'])) {
                $cap = filter_var($_POST['associate_max_commission_pct'], FILTER_VALIDATE_FLOAT);
                if ($cap === false || $cap <= 0 || $cap > 50) {
                    Flash::set('error', 'Enter the highest commission % allowed as more than 0 and up to 50.');
                    header('Location: /associates/ladder' . self::ladderTab());
                    return;
                }
                $values['associate_max_commission_pct'] = number_format((float) $cap, 2, '.', '');
            }
            $values['associate_protection_months'] = (string) $months;
            $values['associate_gst_pct'] = number_format($gst, 2, '.', '');
            $values['associate_portal_commission_months'] = (string) $portalMonths;
            $values['associate_abroad_charges'] = $abroadCharges;
            $values['associate_abroad_min_payout_usd'] = number_format((float) $abroadMin, 2, '.', '');
            // D-256: the Zoho Books GST tax booked on an associate's commission bill when GST is paid on top.
            $gstTax = trim((string) ($_POST['zoho_gst_commission_tax_id'] ?? ''));
            if ($gstTax !== '' && preg_match('/^[0-9A-Za-z_\-]{1,40}$/', $gstTax) !== 1) {
                Flash::set('error', 'Zoho GST tax for commission: enter the tax id from Zoho Books (letters, digits, - and _ only), or leave it empty.');
                header('Location: /associates/ladder' . self::ladderTab());
                return;
            }
            $values['zoho_gst_commission_tax_id'] = $gstTax;
            // D-264: the Zoho Books account of the associate payout costs (the exchange difference and transfer charges).
            $costsAccount = trim((string) ($_POST['zoho_payout_costs_account_id'] ?? ''));
            if ($costsAccount !== '' && preg_match('/^[0-9A-Za-z_\-]{1,40}$/', $costsAccount) !== 1) {
                Flash::set('error', 'Zoho account for associate payout costs: enter the account id from Zoho Books (letters, digits, - and _ only), or leave it empty.');
                header('Location: /associates/ladder' . self::ladderTab());
                return;
            }
            $values['zoho_payout_costs_account_id'] = $costsAccount;
        }
        $before = IncentiveRepository::settings();
        foreach ($values as $k => $v) {
            if ((string) ($before[$k] ?? '') !== $v) {
                IncentiveRepository::setSetting($k, $v, (int) $user['id']);
                AuditLogRepository::log((int) $user['id'], 'ASSOCIATE_SETTING_CHANGED', 'incentive_settings', null, $k, $before[$k] ?? null, $v,
                    in_array($k, ['associate_payout_run', 'associate_payout_day', 'associate_payout_holiday_rule'], true) ? (trim((string) ($_POST['payout_reason'] ?? '')) ?: null)
                        : (in_array($k, ['associate_counting_threshold_inr', 'associate_group_days', 'associate_new_client_target', 'associate_max_commission_pct'], true) ? (trim((string) ($_POST['ladder_reason'] ?? '')) ?: null) : null));
            }
        }
        Flash::set('success', 'Saved. The commission rules apply to orders whose buyer pays in full from now on; payouts already worked out keep their dates.');
        header('Location: /associates/ladder' . self::ladderTab());
    }

    // ------------------------------------------------------------ report (phase D)

    /** Performance per associate, ageing of commission waiting, and the TDS register; CSV of each. */
    public function report(array $params): void
    {
        $year = (string) ($_GET['fy'] ?? '');
        if (!preg_match('/^\d{4}$/', $year)) {
            $year = (string) ((int) date('n') >= 4 ? (int) date('Y') : (int) date('Y') - 1);
        }
        $from = $year . '-04-01';
        $to = ((int) $year + 1) . '-03-31';
        $pdo = Database::connection();
        // D-431: the Brand filter ('' = all, 'none' = NexaCrest / no brand, or a brand id).
        $brands = \App\Repositories\AssociateBrandRepository::all();
        $brand = (string) ($_GET['brand'] ?? '');
        if ($brand !== '' && $brand !== 'none' && !in_array((int) $brand, array_map(static fn (array $b): int => (int) $b['id'], $brands), true)) {
            $brand = '';
        }
        $brandSql = ($brand === '' ? '' : ($brand === 'none' ? ' AND a.brand_id IS NULL' : ' AND a.brand_id = ' . (int) $brand))
            . \App\Services\AssociateBrands::scopeSql('a.brand_id'); // D-432: a brand manager sees only their brand
        $perf = [];
        foreach (AssociateRepository::all() as $a) {
            if ($brand !== '' && ($brand === 'none' ? !empty($a['brand_id']) : (int) ($a['brand_id'] ?? 0) !== (int) $brand)) {
                continue;
            }
            $orders = AssociatePortalRepository::orders((int) $a['id']);
            $inYear = array_filter($orders, static fn (array $o): bool => substr((string) $o['created_at'], 0, 10) >= $from && substr((string) $o['created_at'], 0, 10) <= $to);
            $s = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN status='paid' THEN paid_inr END),0) AS paid, COALESCE(SUM(CASE WHEN status='paid' THEN tds_inr END),0) AS tds,
                    COALESCE(SUM(CASE WHEN status IN ('due','held') THEN amount_inr END),0) AS waiting
                FROM incentive_payouts WHERE payee_kind='associate' AND associate_id=:a AND (status <> 'paid' OR paid_on BETWEEN :f AND :t)");
            $s->execute(['a' => $a['id'], 'f' => $from, 't' => $to]);
            $m = $s->fetch();
            $perf[] = ['id' => (int) $a['id'], 'name' => $a['name'], 'status' => $a['status'], 'clients' => (int) $a['client_count'],
                'orders' => count($inYear), 'fob' => round(array_sum(array_map(static fn (array $o): float => (float) $o['fob_value'], $inYear)), 2),
                'paid' => (float) $m['paid'], 'tds' => (float) $m['tds'], 'waiting' => (float) $m['waiting']];
        }
        $ageing = $pdo->query("SELECT p.id, p.incentive_month, p.amount_inr, p.status, p.hold_reason, a.name, a.id AS associate_id, o.order_reference,
                DATEDIFF(CURDATE(), STR_TO_DATE(CONCAT(p.incentive_month, '-01'), '%Y-%m-%d')) AS age_days
              FROM incentive_payouts p JOIN associates a ON a.id = p.associate_id JOIN orders o ON o.id = p.order_id
             WHERE p.payee_kind = 'associate' AND p.status IN ('due','held')" . $brandSql . ' ORDER BY p.incentive_month, a.name')->fetchAll();
        $tds = $pdo->prepare("SELECT p.id, p.paid_on, p.paid_inr, p.tds_inr, p.paid_reference, a.name, a.pan, a.based_in, a.country, o.order_reference
              FROM incentive_payouts p JOIN associates a ON a.id = p.associate_id JOIN orders o ON o.id = p.order_id
             WHERE p.payee_kind = 'associate' AND p.status = 'paid' AND p.amount_inr > 0 AND p.paid_on BETWEEN :f AND :t" . $brandSql . ' ORDER BY p.paid_on, a.name');
        $tds->execute(['f' => $from, 't' => $to]);
        $tdsRows = $tds->fetchAll();
        $format = (string) ($_GET['format'] ?? '');
        if ($format === 'performance') {
            \App\Helpers\Csv::stream("associate-performance-FY{$year}.csv", ['Associate', 'Status', 'Clients', 'Orders in year', 'FOB value of orders', 'Commission paid INR', 'TDS INR', 'Waiting INR'],
                array_map(static fn (array $r): array => [$r['name'], $r['status'], $r['clients'], $r['orders'], $r['fob'], $r['paid'], $r['tds'], $r['waiting']], $perf));
        }
        if ($format === 'ageing') {
            \App\Helpers\Csv::stream('associate-commission-ageing.csv', ['Associate', 'Order', 'Incentive month', 'Amount INR', 'Status', 'Days since month start', 'Hold reason'],
                array_map(static fn (array $r): array => [$r['name'], $r['order_reference'], $r['incentive_month'], $r['amount_inr'], $r['status'], $r['age_days'], $r['hold_reason']], $ageing));
        }
        if ($format === 'tds') {
            \App\Helpers\Csv::stream("associate-tds-register-FY{$year}.csv", ['Paid on', 'Associate', 'PAN', 'Based in', 'Order', 'Paid INR', 'TDS INR', 'Bank reference'],
                array_map(static fn (array $r): array => [$r['paid_on'], $r['name'], $r['pan'], $r['based_in'] === 'india' ? 'India' : 'Abroad ' . $r['country'], $r['order_reference'], $r['paid_inr'], $r['tds_inr'], $r['paid_reference']], $tdsRows));
        }
        View::render('associates/report', ['year' => $year, 'perf' => $perf, 'ageing' => $ageing, 'tds' => $tdsRows, 'brands' => $brands, 'brand' => $brand], 'layout/base');
    }
}
