<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Env;
use App\Helpers\CountryList;
use App\Helpers\Flash;
use App\Helpers\RateLimiter;
use App\Helpers\View;
use App\Repositories\AuditLogRepository;
use App\Repositories\ClientIntakeRepository;
use App\Repositories\EmailTemplateRepository;
use App\Repositories\LookupRepository;
use App\Services\EmailService;

/**
 * Public, unauthenticated quotation-stage intake form — the actual entry
 * point into this system, per the confirmed scope: a Zoho-qualified
 * prospect is sent this form's link by staff; filling it out is their
 * onboarding. Submitting never creates a client or an order — it only
 * ever lands in the staff review queue (ClientIntakeReviewController).
 */
final class ClientIntakeController
{
    /** D-431 (owner 26 Nov 2026): the associate's link or code is kept for this visit, so the address bar shows only /quotation-details. */
    private const INTRO_SESSION = '_intake_introducer';

    public function show(array $params): void
    {
        if (isset($_GET['code']) || isset($_GET['inv'])) {
            $_SESSION[self::INTRO_SESSION] = ['code' => mb_substr(trim((string) ($_GET['code'] ?? '')), 0, 60), 'inv' => mb_substr(trim((string) ($_GET['inv'] ?? '')), 0, 100)];
            header('Location: /quotation-details', true, 303);
            return;
        }
        $given = $_SESSION[self::INTRO_SESSION] ?? ['code' => '', 'inv' => ''];
        $_GET['code'] = $given['code'] !== '' ? $given['code'] : null;
        $_GET['inv'] = $given['inv'] !== '' ? $given['inv'] : null;
        // Owner decision 1 Nov 2026 (AS-5): the associate's link (?inv=) or personal code (?code=).
        $intro = \App\Services\AssociateIntakeService::introducer($_GET['code'] ?? null, $_GET['inv'] ?? null);
        if ($intro['invitation'] !== null && $intro['invitation']['status'] === 'created') {
            \App\Repositories\AssociateInvitationRepository::setStatus((int) $intro['invitation']['id'], 'opened');
            \App\Repositories\AssociateEventRepository::add((int) $intro['associate']['id'], 'link_opened', "Your invitation link for {$intro['invitation']['company_name']} was opened.", null, null, (int) $intro['invitation']['id'], null, false);
        }
        View::render('client_intake/form', [
            'introducer' => $intro['associate'] !== null ? ['name' => (string) $intro['associate']['name'], 'code' => $intro['invitation'] === null ? (string) $intro['associate']['personal_code'] : '', 'inv' => (string) ($intro['invitation']['token'] ?? ''),
                'company' => (string) ($intro['invitation']['company_name'] ?? ''), 'country' => (string) ($intro['invitation']['country'] ?? '')] : null,
            // Owner decision 4 Nov 2026 (A6): a buyer never sees an associate-code error; a code/link that
            // cannot be applied travels on silently so staff see it on the intake review.
            'introGiven' => ($intro['note'] ?? null) !== null ? ['code' => mb_substr(trim((string) ($_GET['code'] ?? '')), 0, 60), 'inv' => mb_substr(trim((string) ($_GET['inv'] ?? '')), 0, 100)] : null,
            'wrapClass' => 'intake-wrap',
            'containerTypes' => LookupRepository::dropdownOptions('container_type'),
            'cooTypes' => LookupRepository::dropdownOptions('coo_type'),
            'incoterms' => LookupRepository::incoterms(),
            'countries' => CountryList::names(),
        ], 'layout/bare');
    }

    // QA-5 INT-05: this form has no auth, no CAPTCHA, and no per-order
    // token the way PI-intake does — a scripted flood from a single IP is
    // otherwise unlimited. 5 submissions per 15 minutes is generous for a
    // genuine prospect (who submits once) while making a burst-flood of
    // the review queue impractical.
    private const RATE_LIMIT_BUCKET = 'quotation_intake_submit';
    private const RATE_LIMIT_MAX_REQUESTS = 5;
    private const RATE_LIMIT_WINDOW_MINUTES = 15;

    public function submit(array $params): void
    {
        unset($_SESSION[self::INTRO_SESSION]); // D-431: the hidden fields carry it from here; a form sent back with errors keeps it again
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if (RateLimiter::tooManyRequests(self::RATE_LIMIT_BUCKET, $ip, self::RATE_LIMIT_MAX_REQUESTS, self::RATE_LIMIT_WINDOW_MINUTES)) {
            Flash::set('error', 'We have received too many forms from your network in a short time. Please wait a few minutes and try again.');
            header('Location: /quotation-details');
            return;
        }

        $back = '/quotation-details' . (!empty($_POST['associate_inv']) ? '?inv=' . rawurlencode((string) $_POST['associate_inv']) : (!empty($_POST['associate_code']) ? '?code=' . rawurlencode((string) $_POST['associate_code']) : ''));
        $data = self::extractAndValidate();
        if ($data === null) {
            header('Location: ' . $back);
            return;
        }
        // Owner decision 1 Nov 2026 (AS-5): introduced by an associate — their link or personal code.
        $intro = \App\Services\AssociateIntakeService::introducer($_POST['associate_code'] ?? null, $_POST['associate_inv'] ?? null);
        $website = trim((string) ($_POST['website'] ?? ''));
        if (mb_strlen($website) > 255 || ($website !== '' && !preg_match('#^(https?://)?[A-Za-z0-9.-]+\.[A-Za-z]{2,}(/\S*)?$#', $website))) {
            Flash::set('error', 'Enter your company website as an address (e.g. www.example.com), or leave it empty.');
            header('Location: ' . $back);
            return;
        }

        $id = ClientIntakeRepository::create($data, $_SERVER['REMOTE_ADDR'] ?? null);
        // QA Round 8, R8-N04: a one-off link registers one company — the first registration through it takes it.
        // A6: a link another registration just took — the buyer carries on as a direct buyer; staff see why.
        if ($intro['invitation'] !== null && !\App\Repositories\AssociateInvitationRepository::claim((int) $intro['invitation']['id'], $id)) {
            $intro = ['associate' => null, 'invitation' => null, 'error' => null,
                'note' => "Invitation link of associate {$intro['associate']['name']} given but not applied: another registration used it first."];
        }
        \App\Services\AssociateIntakeService::recordNote($id, $intro['note'] ?? null);
        $link = self::issueCorrectionLink($id, $data['email']);
        if ($intro['associate'] !== null) {
            // D-463 (owner 4 Dec 2026): no code to type — the request is saved, staff are told at once, the buyer gets a
            // one-click confirm link that nothing waits for.
            $token = \App\Services\AssociateIntakeService::attach($id, $intro['associate'], $intro['invitation'], $data['company_legal_name'], $data['country_of_destination'], $data['email'], true, $website ?: null, $intro['code'] ?? null);
            \App\Repositories\AuditLogRepository::log(null, 'CLIENT_INTAKE_SUBMITTED', 'client_intake_submissions', $id, 'associate_id', null, (string) $intro['associate']['id'], "Submitted by {$data['company_legal_name']} via the public quotation-details form, introduced by associate {$intro['associate']['name']}.");
            \App\Repositories\NotificationRepository::notifyRouted(\App\Repositories\PermissionRepository::usersWithPermission('manage_orders'), \App\Services\StaffRouting::managers('SALES') ?: \App\Services\StaffRouting::managingDirectors(), 'client_intake_submitted', null, "New Quotation-stage intake submitted: {$data['company_legal_name']} (introduced by associate {$intro['associate']['name']}).");
            if (\App\Services\AssociatePortalService::showCodeOnScreen()) {
                Flash::set('info', 'Development only — the confirm link is /quotation-details/confirm/' . $token);
            }
            View::render('client_intake/thank_you', ['correctionLink' => $link, 'wrapClass' => 'intake-wrap'], 'layout/bare');
            return;
        }
        if ($website !== '') {
            \App\Config\Database::connection()->prepare('UPDATE client_intake_submissions SET website = :w WHERE id = :id')->execute(['w' => $website, 'id' => $id]);
        }
        \App\Services\AssociateIntakeService::directContactCheck($id, $data);

        // "SYSTEM MUST SEND NOTIFICATION FOR ALL ACTIONS ... THIS IS
        // NON NEGOTIABLE" — export process step 0: a prospect filling in
        // the public Quotation-stage intake form must notify staff, not
        // just sit silently in the review queue behind a nav badge.
        // D-281: in-app as before; e-mailed only to the department on the order (no order: its manager).
        \App\Repositories\NotificationRepository::notifyRouted(\App\Repositories\PermissionRepository::usersWithPermission('manage_orders'), \App\Services\StaffRouting::managers('SALES') ?: \App\Services\StaffRouting::managingDirectors(), 'client_intake_submitted', null, "New Quotation-stage intake submitted: {$data['company_legal_name']}.");
        \App\Repositories\AuditLogRepository::log(null, 'CLIENT_INTAKE_SUBMITTED', 'client_intake_submissions', $id, null, null, null, "Submitted by {$data['company_legal_name']} via the public quotation-details form.");

        View::render('client_intake/thank_you', ['correctionLink' => $link, 'wrapClass' => 'intake-wrap'], 'layout/bare');
    }

    /** /invite/{token} — an associate's one-off link: the quotation form, with the associate's name to confirm. */
    public function invite(array $params): void
    {
        header('Location: /quotation-details?inv=' . rawurlencode((string) ($params['token'] ?? '')));
    }

    /** The buyer's e-mail code and "X introduced us" (owner decision 1 Nov 2026, AS-5). */
    public function showVerify(array $params): void
    {
        $id = (int) ($_SESSION[\App\Services\AssociateIntakeService::SESSION_KEY] ?? 0);
        $s = $id > 0 ? \App\Services\AssociateIntakeService::submission($id) : null;
        if ($s === null || $s['status'] !== 'pending' || empty($s['associate_id'])) {
            View::render('client_intake/link_expired', ['wrapClass' => 'intake-wrap'], 'layout/bare');
            return;
        }
        View::render('client_intake/verify', ['s' => $s, 'wrapClass' => 'intake-wrap'], 'layout/bare');
    }

    public function verify(array $params): void
    {
        $id = (int) ($_SESSION[\App\Services\AssociateIntakeService::SESSION_KEY] ?? 0);
        $s = $id > 0 ? \App\Services\AssociateIntakeService::submission($id) : null;
        if ($s === null) {
            View::render('client_intake/link_expired', ['wrapClass' => 'intake-wrap'], 'layout/bare');
            return;
        }
        if (RateLimiter::tooManyRequests('quotation_intake_verify', (string) $id, 10, 30)) {
            Flash::set('error', 'Too many attempts. Please wait and try again.');
            header('Location: /quotation-details/verify');
            return;
        }
        $error = \App\Services\AssociateIntakeService::verify($id, (string) ($_POST['code'] ?? ''), true);
        if ($error !== null) {
            if (str_contains($error, 'expired')) {
                $code = \App\Services\AssociateIntakeService::sendEmailCode($id, (string) $s['email']);
                if (\App\Services\AssociatePortalService::showCodeOnScreen()) {
                    $error .= " Development only — the new code is {$code}.";
                }
            }
            Flash::set('error', $error);
            header('Location: /quotation-details/verify');
            return;
        }
        unset($_SESSION[\App\Services\AssociateIntakeService::SESSION_KEY]);
        // D-281: in-app as before; e-mailed only to the department on the order (no order: its manager).
        \App\Repositories\NotificationRepository::notifyRouted(\App\Repositories\PermissionRepository::usersWithPermission('manage_orders'), \App\Services\StaffRouting::managers('SALES') ?: \App\Services\StaffRouting::managingDirectors(), 'client_intake_submitted', null, "New Quotation-stage intake submitted: {$s['company_legal_name']} (introduced by associate {$s['associate_name']}).");
        View::render('client_intake/thank_you', ['correctionLink' => null, 'wrapClass' => 'intake-wrap'], 'layout/bare');
    }

    /** D-463: the buyer's one-click "Yes, this is my request" link — never expires, nothing waits for it. */
    public function confirmLink(array $params): void
    {
        $s = \App\Services\AssociateIntakeService::confirmByLink((string) ($params['token'] ?? ''));
        View::render('client_intake/confirmed', ['s' => $s, 'wrapClass' => 'intake-wrap'], 'layout/bare');
    }

    public function showEdit(array $params): void
    {
        $submission = ClientIntakeRepository::findValidByToken((string) ($params['token'] ?? ''));
        if (!$submission) {
            View::render('client_intake/link_expired', ['wrapClass' => 'intake-wrap'], 'layout/bare');
            return;
        }
        View::render('client_intake/edit_form', [
            'submission' => $submission,
            'token' => $params['token'],
            'wrapClass' => 'intake-wrap',
            'containerTypes' => LookupRepository::dropdownOptions('container_type'),
            'cooTypes' => LookupRepository::dropdownOptions('coo_type'),
            'incoterms' => LookupRepository::incoterms(),
            'countries' => CountryList::names(),
        ], 'layout/bare');
    }

    public function updateSubmission(array $params): void
    {
        $token = (string) ($params['token'] ?? '');
        $submission = ClientIntakeRepository::findValidByToken($token);
        if (!$submission) {
            View::render('client_intake/link_expired', ['wrapClass' => 'intake-wrap'], 'layout/bare');
            return;
        }

        $data = self::extractAndValidate();
        if ($data === null) {
            header("Location: /quotation-details/edit/{$token}");
            return;
        }

        ClientIntakeRepository::updateFromClient((int) $submission['id'], $data);
        // External QA report N-08: this action never reached the audit
        // log or anyone's notifications.
        // D-281: in-app as before; e-mailed only to the department on the order (no order: its manager).
        \App\Repositories\NotificationRepository::notifyRouted(\App\Repositories\PermissionRepository::usersWithPermission('manage_orders'), \App\Services\StaffRouting::managers('SALES') ?: \App\Services\StaffRouting::managingDirectors(), 'client_intake_updated', null, "Quotation-stage intake corrected by the client: {$data['company_legal_name']}.");
        AuditLogRepository::log(null, 'CLIENT_INTAKE_SUBMISSION_UPDATED_BY_CLIENT', 'client_intake_submissions', (int) $submission['id'], null, null, null, 'Corrected by the client via the no-login edit link.');
        View::render('client_intake/thank_you', ['correctionLink' => null, 'updated' => true, 'wrapClass' => 'intake-wrap'], 'layout/bare');
    }

    /** @return array<string,string>|null null means validation failed and a flash error was already set */
    private static function extractAndValidate(): ?array
    {
        // Point 8 — the Billing Address field used to be one free-text box;
        // it's now structured (Line 1/Line 2/City/Postcode/Country), same
        // pattern as the Consignee section just below it on this same
        // form, since documents need these as discrete fields. The flat
        // billing_address column stays NOT NULL (every older consumer —
        // reports, the review screen fallback — still reads it), so it's
        // composed here from the structured parts rather than collected
        // directly from the client.
        $billingAddressLine1 = trim((string) ($_POST['billing_address_line1'] ?? ''));
        $billingAddressLine2 = trim((string) ($_POST['billing_address_line2'] ?? ''));
        $billingCity = trim((string) ($_POST['billing_city'] ?? ''));
        $billingPostcode = trim((string) ($_POST['billing_postcode'] ?? ''));
        $billingCountry = trim((string) ($_POST['billing_country'] ?? ''));
        // D-346: one shared composer for every path ("Line 1, Line 2, City Postcode, Country").
        $composedBillingAddress = \App\Helpers\ClientAddress::compose(
            $billingAddressLine1, $billingAddressLine2, $billingCity, $billingPostcode, $billingCountry
        );

        $data = [
            'company_legal_name'     => trim((string) ($_POST['company_legal_name'] ?? '')),
            'billing_address'        => $composedBillingAddress,
            'billing_address_line1'  => $billingAddressLine1,
            'billing_address_line2'  => $billingAddressLine2,
            'billing_city'           => $billingCity,
            'billing_postcode'       => $billingPostcode,
            'billing_country'        => $billingCountry,
            'vat_eori_tax_no'        => trim((string) ($_POST['vat_eori_tax_no'] ?? '')),
            'contact_person'         => trim((string) ($_POST['contact_person'] ?? '')),
            'email'                  => trim((string) ($_POST['email'] ?? '')),
            'phone'                  => trim((string) ($_POST['phone'] ?? '')),
            'country_of_destination' => trim((string) ($_POST['country_of_destination'] ?? '')),
            'port_of_discharge_text' => trim((string) ($_POST['port_of_discharge_text'] ?? '')),
            'coo_type'               => LookupRepository::sanitizeOption('coo_type', trim((string) ($_POST['coo_type'] ?? ''))),
            'incoterm_preference'    => trim((string) ($_POST['incoterm_preference'] ?? '')),
            'container_type_text'    => trim((string) ($_POST['container_type_text'] ?? '')),
            'buyer_own_reference'    => trim((string) ($_POST['buyer_own_reference'] ?? '')),
            'notes'                  => trim((string) ($_POST['notes'] ?? '')),
        ];

        // Required set per the business's own Quotation Form spec (Client_Forms.xlsx):
        // Company Legal Name, Billing Address (now Line 1/City/Country),
        // VAT/EORI/Tax Reg. No., Contact Person, Email, Country of
        // Destination, Incoterm. Address Line 2/Postcode stay optional,
        // same as the Consignee section's own optionality on this form.
        $required = ['company_legal_name', 'billing_address_line1', 'billing_city', 'billing_country', 'vat_eori_tax_no', 'contact_person', 'email', 'country_of_destination', 'incoterm_preference'];
        foreach ($required as $field) {
            if ($data[$field] === '') {
                Flash::set('error', 'Please fill in all required fields (marked *).');
                return null;
            }
        }
        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            Flash::set('error', "\"{$data['email']}\" doesn't look like a valid email address.");
            return null;
        }
        return array_merge($data, self::collectConsigneeFields());
    }

    /**
     * Section BB — lets the client self-serve the same Consignee "Same as
     * Buyer?" split staff already had on the admin Clients form (see
     * ClientController::collectPartyFields()). Never Notify Party here —
     * the Quotation stage doesn't show a Notify Party section on any
     * document (docs/SOP/01-stage1-enquiry-quotation.md), so there's
     * nothing for this form to collect.
     */
    private static function collectConsigneeFields(): array
    {
        $consigneeSameAsBuyer = !empty($_POST['consignee_same_as_buyer']);
        $fields = ['consignee_same_as_buyer' => $consigneeSameAsBuyer ? 1 : 0];

        if ($consigneeSameAsBuyer) {
            $fields['consignee_name'] = null;
            $fields['consignee_address_line1'] = null;
            $fields['consignee_address_line2'] = null;
            $fields['consignee_city'] = null;
            $fields['consignee_postcode'] = null;
            $fields['consignee_country'] = null;
            $fields['consignee_vat_eori_tax_no'] = null;
            $fields['consignee_contact_person'] = null;
            $fields['consignee_phone'] = null;
            $fields['consignee_email'] = null;
        } else {
            $fields['consignee_name'] = trim((string) ($_POST['consignee_name'] ?? '')) ?: null;
            $fields['consignee_address_line1'] = trim((string) ($_POST['consignee_address_line1'] ?? '')) ?: null;
            $fields['consignee_address_line2'] = trim((string) ($_POST['consignee_address_line2'] ?? '')) ?: null;
            $fields['consignee_city'] = trim((string) ($_POST['consignee_city'] ?? '')) ?: null;
            $fields['consignee_postcode'] = trim((string) ($_POST['consignee_postcode'] ?? '')) ?: null;
            $fields['consignee_country'] = trim((string) ($_POST['consignee_country'] ?? '')) ?: null;
            $fields['consignee_vat_eori_tax_no'] = trim((string) ($_POST['consignee_vat_eori_tax_no'] ?? '')) ?: null;
            $fields['consignee_contact_person'] = trim((string) ($_POST['consignee_contact_person'] ?? '')) ?: null;
            $fields['consignee_phone'] = trim((string) ($_POST['consignee_phone'] ?? '')) ?: null;
            $fields['consignee_email'] = trim((string) ($_POST['consignee_email'] ?? '')) ?: null;
        }

        return $fields;
    }

    /**
     * Emails the client a one-time correction link and returns it, so the
     * thank-you page can also show it directly. Public — also called by
     * ClientIntakeReviewController::resendLink() (90-item backlog
     * "resend-lost-intake-link flow") to re-issue a fresh token/expiry
     * when the client never got (or lost) the original.
     */
    public static function issueCorrectionLink(int $submissionId, string $email): string
    {
        $rawToken = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', time() + (7 * 86400));
        ClientIntakeRepository::setAccessToken($submissionId, hash('sha256', $rawToken), $expiresAt);

        $link = rtrim(Env::get('APP_URL', ''), '/') . '/quotation-details/edit/' . $rawToken;

        // 90-item backlog #37: admin-editable (Admin > Settings > Email
        // Templates) — this exact original wording is the fallback.
        $rendered = EmailTemplateRepository::renderOrDefault(
            'quotation_correction_link',
            ['{correction_link}' => $link],
            'Your NexaCrest quotation request — correction link',
            "Hello,\n\n"
                . "Thank you for your quotation request. We'll review it and get back to you within 24 hours.\n\n"
                . "Did you make a mistake in your request? You can correct it yourself until our team starts checking it. Use this link:\n{correction_link}\n\n"
                . "This link works for 7 days.\n\n"
                . "NexaCrest International Private Limited"
        );
        EmailService::sendPlainText($email, $rendered['subject'], $rendered['body'], false, 'buyer_links', 'buyer');

        return $link;
    }
}
