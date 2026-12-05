<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Flash;
use App\Helpers\ReasonValidator;
use App\Helpers\View;
use App\Repositories\AuditLogRepository;
use App\Repositories\ClientIntakeRepository;
use App\Repositories\ClientRepository;
use App\Services\AuthService;
use App\Services\ReferenceNumberService;
use App\Services\UiTemplateService;

/**
 * Staff review queue for public quotation-details submissions
 * (client_intake_submissions). Accepting a submission creates the real
 * `clients` row through the exact same ClientRepository::create() path a
 * manually-entered walk-in client goes through — never a separate,
 * parallel creation path — then hands off to the normal /clients/{id}
 * screen so staff proceeds through order creation and Quotation
 * generation exactly as they always have. Per the confirmed flow, this
 * never auto-generates a Quotation.
 */
final class ClientIntakeReviewController
{
    /**
     * QA batch 2 (ORD-05): the public enquiry form is Export's (foreign buyers) — its queue is reviewed only by
     * people working in Export (or "All divisions"). False after answering 403.
     */
    private static function exportScope(): bool
    {
        if (\App\Services\DivisionService::allows(\App\Services\DivisionService::EXPORT_ID)) {
            return true;
        }
        http_response_code(403);
        echo 'The quotation enquiry queue belongs to the Export division.';
        return false;
    }

    public function index(array $params): void
    {
        if (!self::exportScope()) {
            return;
        }
        $actor = AuthService::currentUser();
        if (UiTemplateService::showsBoard($actor['ui_template_preference_id'] ?? null)) {
            $this->indexKanban();
            return;
        }

        View::render('client_intake_review/index', [
            'pending' => self::withProspectMatches(ClientIntakeRepository::pending()),
            'resolved' => ClientIntakeRepository::recentResolved(self::resolvedLimit()),
            'resolvedAll' => self::showsAllResolved(),
            // Owner hard rule 2026-11-01: a Kanban user who switched to the list can switch back.
            'kanbanUser' => UiTemplateService::resolve($actor['ui_template_preference_id'] ?? null) === 'kanban',
        ], 'layout/base');
    }

    /** The Kanban UI template's Client Intake Review board: Pending / Converted / Rejected columns. */
    private function indexKanban(): void
    {
        $pending = self::withProspectMatches(ClientIntakeRepository::pending());
        $resolved = ClientIntakeRepository::recentResolved(self::resolvedLimit());
        $converted = array_values(array_filter($resolved, static fn(array $s): bool => $s['status'] === 'converted'));
        $rejected = array_values(array_filter($resolved, static fn(array $s): bool => $s['status'] === 'rejected'));

        View::render('client_intake_review/index_kanban', [
            'pending'   => $pending,
            'converted' => $converted,
            'rejected'  => $rejected,
            'resolvedAll' => self::showsAllResolved(),
        ], 'layout/base');
    }

    /** App audit 5 Dec 2026 (mockup a03): the Resolved tab shows the last 20; "Show all" (?resolved=all) shows every one. */
    private static function showsAllResolved(): bool
    {
        return ($_GET['resolved'] ?? '') === 'all';
    }

    private static function resolvedLimit(): int
    {
        return self::showsAllResolved() ? 100000 : 20;
    }

    /**
     * Owner decision D-394: a pending request whose e-mail is a prospect's (active or
     * deactivated, case-insensitive) carries that prospect as 'prospect_match' — the
     * list and the board then offer "Update this prospect".
     *
     * @param list<array<string,mixed>> $pending
     * @return list<array<string,mixed>>
     */
    private static function withProspectMatches(array $pending): array
    {
        foreach ($pending as $i => $s) {
            $pending[$i]['prospect_match'] = \App\Services\ProspectService::matchingProspect($s['email'] ?? null);
        }
        return $pending;
    }

    /** D-394: "Update this prospect" — each change, old → new, before anything is saved. */
    public function updateProspectForm(array $params): void
    {
        if (!self::exportScope()) {
            return;
        }
        $submission = ClientIntakeRepository::find((int) ($params['id'] ?? 0));
        if (!$submission || $submission['status'] !== 'pending') {
            Flash::set('error', 'Submission not found, or already resolved.');
            header('Location: /client-intake');
            return;
        }
        $client = \App\Services\ProspectService::matchingProspect($submission['email'] ?? null);
        if ($client === null) {
            Flash::set('error', 'This request no longer matches a prospect.');
            header('Location: /client-intake');
            return;
        }
        View::render('client_intake_review/update_prospect', [
            'submission' => $submission,
            'client' => $client,
            'changes' => \App\Services\ProspectService::intakeChanges($submission, $client),
            'refusal' => \App\Services\ProspectService::intakeUpdateRefusal($submission, $client),
        ], 'layout/base');
    }

    /** D-394: saves "Update this prospect" (same id, Buyer Inquiry Ref and orders; badge cleared; reactivated). */
    public function updateProspect(array $params): void
    {
        if (!self::exportScope()) {
            return;
        }
        $user = AuthService::currentUser();
        $id = (int) ($params['id'] ?? 0);
        $submission = ClientIntakeRepository::find($id);
        if (!$submission || $submission['status'] !== 'pending') {
            Flash::set('error', 'Submission not found, or already resolved.');
            header('Location: /client-intake');
            return;
        }
        $client = ClientRepository::find((int) ($_POST['client_id'] ?? 0));
        if ($refusal = \App\Services\ProspectService::intakeUpdateRefusal($submission, $client)) {
            Flash::set('error', $refusal);
            header('Location: /client-intake');
            return;
        }
        $result = \App\Services\ProspectService::applyIntake($submission, $client, (int) $user['id']);
        Flash::set('success', "{$submission['company_legal_name']} updated from the request — the same Buyer Inquiry Ref {$client['client_unique_number']} and orders; no longer a prospect"
            . ($result['reactivated'] ? ', and active again' : '') . '. To quote again on an order that did not go ahead, open it and use Duplicate order.'
            . ($result['associate'] !== null ? ' ' . $result['associate'] : '') . \App\Services\BuyerDetailsRefreshService::flashText($result['refresh']));
        header("Location: /clients/{$client['id']}");
    }

    public function accept(array $params): void
    {
        if (!self::exportScope()) {
            return;
        }
        $user = AuthService::currentUser();
        $id = (int) ($params['id'] ?? 0);
        $submission = ClientIntakeRepository::find($id);

        if (!$submission || $submission['status'] !== 'pending') {
            Flash::set('error', 'Submission not found, or already resolved.');
            header('Location: /client-intake');
            return;
        }

        // D-463 (owner 4 Dec 2026): staff may accept an associate's buyer who has not clicked the confirm link after their own check.
        if (\App\Services\AssociateIntakeService::needsStaffCheck($submission) && ($_POST['staff_checked'] ?? '') === '1') {
            if (($error = \App\Services\AssociateIntakeService::recordStaffCheck($id, (string) ($_POST['staff_check_note'] ?? ''), (int) $user['id'])) !== null) {
                Flash::set('error', $error);
                header('Location: /client-intake');
                return;
            }
            $submission = ClientIntakeRepository::find($id);
        }
        // Owner decision 1 Nov 2026 (AS-5) as changed by D-463: the buyer clicked the link or staff confirmed him; the first request counts.
        if ($blocker = \App\Services\AssociateIntakeService::acceptBlocker($submission)) {
            Flash::set('error', $blocker);
            header('Location: /client-intake');
            return;
        }

        // QA Round 5, R5-02: an enquiry from an email another client already
        // uses is not accepted as a new client.
        if ($other = ClientRepository::findOtherWithEmail($submission['email'] ?? null)) {
            Flash::set('error', ClientRepository::duplicateEmailMessage((string) $submission['email'], $other) . ' If this enquiry is from that same buyer, create the order under their existing client record and reject this submission.');
            header('Location: /client-intake');
            return;
        }

        $clientUniqueNumber = ReferenceNumberService::generateClientUniqueNumber();
        $consigneeSameAsBuyer = (int) ($submission['consignee_same_as_buyer'] ?? 1) === 1;
        $clientId = ClientRepository::create([
            'company_legal_name'     => $submission['company_legal_name'],
            'billing_address'        => $submission['billing_address'],
            'billing_address_line1'  => $submission['billing_address_line1'] ?? null,
            'billing_address_line2'  => $submission['billing_address_line2'] ?? null,
            'billing_city'           => $submission['billing_city'] ?? null,
            'billing_postcode'       => $submission['billing_postcode'] ?? null,
            'billing_country'        => $submission['billing_country'] ?? null,
            'vat_eori_tax_no'        => $submission['vat_eori_tax_no'],
            'contact_person'         => $submission['contact_person'],
            'email'                  => $submission['email'],
            'phone'                  => $submission['phone'],
            'country_of_destination' => $submission['country_of_destination'],
            'coo_type'               => $submission['coo_type'] ?: 'To Be Confirmed',
            // Section BB — the client's own self-service Consignee split
            // from the quotation-details form; Notify Party is never
            // collected at this stage (see ClientIntakeController), so it
            // stays at its default (same-as-consignee) here.
            'consignee_same_as_buyer' => $consigneeSameAsBuyer ? 1 : 0,
            'consignee_name'              => $consigneeSameAsBuyer ? null : $submission['consignee_name'],
            'consignee_address_line1'     => $consigneeSameAsBuyer ? null : $submission['consignee_address_line1'],
            'consignee_address_line2'     => $consigneeSameAsBuyer ? null : $submission['consignee_address_line2'],
            'consignee_city'              => $consigneeSameAsBuyer ? null : $submission['consignee_city'],
            'consignee_postcode'          => $consigneeSameAsBuyer ? null : $submission['consignee_postcode'],
            'consignee_country'           => $consigneeSameAsBuyer ? null : $submission['consignee_country'],
            'consignee_vat_eori_tax_no'   => $consigneeSameAsBuyer ? null : $submission['consignee_vat_eori_tax_no'],
            'consignee_contact_person'    => $consigneeSameAsBuyer ? null : $submission['consignee_contact_person'],
            'consignee_phone'             => $consigneeSameAsBuyer ? null : $submission['consignee_phone'],
            'consignee_email'             => $consigneeSameAsBuyer ? null : $submission['consignee_email'],
        ], (int) $user['id'], $clientUniqueNumber);

        ClientIntakeRepository::markConverted($id, $clientId, (int) $user['id']);
        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        AuditLogRepository::log((int) $user['id'], 'CLIENT_INTAKE_ACCEPTED', 'client_intake_submissions', $id, null, 'pending', 'converted', null);
        $associateNote = \App\Services\AssociateIntakeService::onAccepted($submission, $clientId, (int) $user['id']);

        Flash::set('success', "Client created — Buyer Inquiry Ref {$clientUniqueNumber}. Proceed to create the order and generate the Quotation." . ($associateNote !== null ? ' ' . $associateNote : ''));
        header("Location: /clients/{$clientId}");
    }

    /**
     * 90-item backlog "resend-lost-intake-link flow": the correction link
     * issued at submit() time (ClientIntakeController::issueCorrectionLink)
     * expires after 7 days with no recovery path — if the client never
     * got the email, or it expired before they got to it, the submission
     * was stuck pending forever with no way to correct it themselves.
     * Re-issues a fresh token/expiry and re-emails it, same staff-
     * initiated regenerate-and-send pattern as the PI-stage intake link
     * (OrderController::generatePiFormLink) and the Buyer Action link.
     */
    public function resendLink(array $params): void
    {
        if (!self::exportScope()) {
            return;
        }
        $user = AuthService::currentUser();
        $id = (int) ($params['id'] ?? 0);
        $submission = ClientIntakeRepository::find($id);

        if (!$submission || $submission['status'] !== 'pending') {
            Flash::set('error', 'Submission not found, or already resolved.');
            header('Location: /client-intake');
            return;
        }

        $link = ClientIntakeController::issueCorrectionLink($id, $submission['email']);

        AuditLogRepository::log((int) $user['id'], 'INTAKE_CORRECTION_LINK_RESENT', 'client_intake_submissions', $id, null, null, null, null);
        Flash::set('success', "Correction link resent to {$submission['email']}: {$link}");
        header('Location: /client-intake');
    }

    public function reject(array $params): void
    {
        if (!self::exportScope()) {
            return;
        }
        $user = AuthService::currentUser();
        $id = (int) ($params['id'] ?? 0);
        $reason = trim((string) ($_POST['reason'] ?? ''));

        if ($error = ReasonValidator::check($reason)) {
            Flash::set('error', $error);
            header('Location: /client-intake');
            return;
        }

        // QA batch 2 (ORD-13): only a pending submission can be rejected — never one already accepted or rejected.
        $submission = ClientIntakeRepository::find($id);
        if ($submission === null || $submission['status'] !== 'pending' || !ClientIntakeRepository::markRejected($id, (int) $user['id'], $reason)) {
            Flash::set('error', 'Submission not found, or already resolved.');
            header('Location: /client-intake');
            return;
        }
        \App\Services\AssociateIntakeService::onRejected($submission, $reason, (int) $user['id']);
        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        AuditLogRepository::log((int) $user['id'], 'CLIENT_INTAKE_REJECTED', 'client_intake_submissions', $id, null, 'pending', 'rejected', $reason);
        Flash::set('success', 'Request rejected.');
        header('Location: /client-intake');
    }
}
