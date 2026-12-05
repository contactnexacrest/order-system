<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\AssociateBankRepository;
use App\Repositories\AssociateDocumentRepository;

/**
 * D-467 (owner 4 Dec 2026, mockups docs/mockups/2026-12-04-associate-portal approved): what the
 * associate portal's Home, My clients and My profile pages show up front — the "To do" list,
 * the getting-started checklist, the status chip, the order progress bar, and the notices
 * without the lines written for NexaCrest staff. Node twin: services/associatePortalView.js.
 */
final class AssociatePortalView
{
    /** Status → [chip class, words]. */
    public const STATUS_CHIPS = [
        'active' => ['chip-ok', 'Active'], 'invited' => ['chip-wait', 'Getting started'], 'suspended' => ['chip-no', 'Suspended'],
        'ended' => ['chip-grey', 'Agreement ended'], 'inactive' => ['chip-grey', 'Inactive'],
    ];

    /** Events written for NexaCrest staff ("Associate registered by …", "Set-password link e-mailed …", "Reminder sent (30 days).") — kept in his history, not shown as notices. */
    public const STAFF_ONLY_EVENTS = ['registered', 'portal_invite', 'portal_disabled'];
    public const STAFF_ONLY_EVENT_PREFIXES = ['lock_ending_', 'agreement_ending_'];

    /** What each KYC item is and how to give it — shown beside the row (D-465: help text stays next to what it explains). */
    public const KYC_HELP = [
        'pan' => 'A clear photo or scan of the front of your PAN card.',
        'id_india' => 'Aadhaar card, passport or other ID document. For an Aadhaar card we keep only its last 4 digits.',
        'id_abroad' => 'Passport, national ID card, residence permit or driving licence.',
        'address' => 'A document that shows your name and your current address.',
        'gst' => 'Your GST registration certificate.',
        'video' => 'A short video in which you show your ID proof and address proof and say the code shown when you choose "Video KYC".',
    ];

    /** The upload kind a row's button preselects. */
    public const KYC_UPLOAD_KIND = ['pan' => 'pan', 'id' => 'identity', 'address' => 'address', 'gst' => 'gst', 'video' => 'video_kyc'];

    public static function kycHelp(string $key, bool $india): string
    {
        return $key === 'id' ? self::KYC_HELP[$india ? 'id_india' : 'id_abroad'] : (self::KYC_HELP[$key] ?? '');
    }

    /** @return array{0:string,1:string} */
    public static function statusChip(string $status): array
    {
        return self::STATUS_CHIPS[$status] ?? ['chip-grey', ucfirst($status)];
    }

    public static function isStaffOnlyEvent(string $event): bool
    {
        if (in_array($event, self::STAFF_ONLY_EVENTS, true)) {
            return true;
        }
        foreach (self::STAFF_ONLY_EVENT_PREFIXES as $p) {
            if (str_starts_with($event, $p)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<array<string,mixed>> $events @return list<array<string,mixed>> */
    public static function notices(array $events, int $limit): array
    {
        return array_slice(array_values(array_filter($events, static fn (array $e): bool => !self::isStaffOnlyEvent((string) $e['event']))), 0, $limit);
    }

    /** The 9 stages as a bar: 'd' done, 'c' current, '' to come. @return list<string> */
    public static function stageBar(?int $current, string $orderStatus = ''): array
    {
        $n = max(0, min(9, (int) $current));
        $out = [];
        for ($i = 1; $i <= 9; $i++) {
            $out[] = $orderStatus === 'complete' ? 'd' : ($i < $n ? 'd' : ($i === $n ? 'c' : ''));
        }
        return $out;
    }

    /**
     * The getting-started checklist on My profile: his details, documents, video KYC, signed agreement, bank details.
     * @return array{items: list<array{key:string,label:string,detail:string,done:bool,tab:string}>, done:int, total:int, all:bool}
     */
    public static function steps(array $a, ?array $documents = null): array
    {
        $documents ??= AssociateDocumentRepository::forAssociate((int) $a['id']);
        $india = ($a['based_in'] ?? 'india') === 'india';
        $kyc = AssociateKyc::checklist($a, $documents);
        // D-504 (owner 5 Dec 2026): to start = details, ID proof and address proof, then the agreement; video KYC, PAN card,
        // GST certificate and bank details come before his first payment.
        $start = array_values(array_filter($kyc, static fn (array $i): bool => ($i['stage'] ?? 'start') === 'start'));
        $payout = array_values(array_filter($kyc, static fn (array $i): bool => ($i['stage'] ?? 'start') === 'payout'));
        $docsLeft = count(array_filter($start, static fn (array $i): bool => $i['status'] !== 'accepted'));
        $payoutLeft = array_values(array_filter($payout, static fn (array $i): bool => $i['status'] !== 'accepted'));
        $detailsDone = trim((string) ($a['phone'] ?? '')) !== '' && trim((string) ($a['address'] ?? '')) !== '' && (!$india || trim((string) ($a['pan'] ?? '')) !== '' || AssociateAgreementFill::hasDocument((int) $a['id'], 'pan'));
        $agreement = AssociateKyc::agreementStatus($a, $documents)['status'];
        $bankDone = AssociateBankRepository::usable((int) $a['id']) !== null;
        $payItems = array_merge($bankDone ? [] : ['bank details'], array_map(static fn (array $i): string => $i['key'] === 'video' ? 'video KYC' : $i['label'], $payoutLeft));
        $items = [
            ['key' => 'details', 'label' => 'Your details', 'detail' => $india ? 'address, phone and PAN' : 'address and phone', 'done' => $detailsDone, 'tab' => 'contact'],
            ['key' => 'documents', 'label' => 'ID and address proof', 'detail' => $docsLeft === 0 ? 'accepted' : ($docsLeft === 1 ? '1 still needed or being checked' : "{$docsLeft} still needed or being checked"), 'done' => $docsLeft === 0, 'tab' => 'kyc'],
            ['key' => 'agreement', 'label' => 'Sign the agreement', 'detail' => ['accepted' => 'signed by both parties', 'pending' => 'signed by you — waiting for NexaCrest', 'rejected' => 'please upload it again', 'to_sign' => 'ready to download and sign', 'not_sent' => 'we send it once your ID proof and address proof are accepted'][$agreement] ?? '', 'done' => $agreement === 'accepted', 'tab' => 'agreement'],
            ['key' => 'payout', 'label' => 'Before your first payment', 'detail' => $payItems === [] ? 'all in' : 'still needed: ' . implode(', ', $payItems), 'done' => $payItems === [], 'tab' => $bankDone ? 'kyc' : 'bank'],
        ];
        $done = count(array_filter($items, static fn (array $i): bool => $i['done']));
        return ['items' => $items, 'done' => $done, 'total' => count($items), 'all' => $done === count($items)];
    }

    /**
     * The "To do" list on Home: what needs him first, each with its button.
     * @param array<string,bool> $access
     * @param list<array<string,mixed>> $invitations
     * @return array{todo: list<array{title:string,detail:string,url:string,button:string}>, done: list<array{title:string,detail:string}>}
     */
    public static function todo(array $a, array $access, array $invitations): array
    {
        $todo = [];
        $done = [];
        // D-504: first the start items (registration), then — once he can work — what is needed before his first payment.
        $missing = AssociateKyc::missingToStart($a);
        if ($missing !== []) {
            $todo[] = ['title' => 'Finish your registration',
                'detail' => 'Still needed or being checked: ' . implode(', ', $missing) . '. We send you your agreement once your ID proof and address proof are accepted.',
                'url' => '/associate/registration', 'button' => 'Finish registration'];
        }
        $agreement = AssociateKyc::agreementStatus($a);
        if ($agreement['status'] === 'to_sign') {
            $todo[] = ['title' => 'Sign your agreement', 'detail' => 'Download it, sign every page and upload the signed copy. Your account becomes active once NexaCrest has signed it too.', 'url' => '/associate/profile#agreement', 'button' => 'Open my agreement'];
        } elseif ($agreement['status'] === 'rejected') {
            $todo[] = ['title' => 'Upload your signed agreement again', 'detail' => (string) ($agreement['doc']['review_reason'] ?? 'NexaCrest could not accept the signed copy.'), 'url' => '/associate/profile#agreement', 'button' => 'Open my agreement'];
        }
        if (($a['status'] ?? '') === 'active' && AssociateBankRepository::usable((int) $a['id']) === null) {
            $open = array_filter(AssociateBankRepository::forAssociate((int) $a['id']), static fn (array $b): bool => in_array($b['status'], ['awaiting_confirmation', 'pending'], true));
            if ($open === []) {
                $todo[] = ['title' => 'Add your bank details', 'detail' => 'We need them before your first payment. Only our accounts team sees them.', 'url' => '/associate/profile#bank', 'button' => 'Add bank details'];
            }
        }
        if (($a['status'] ?? '') === 'active' && ($later = AssociateKyc::missingBeforePayout($a)) !== []) { // D-504
            $todo[] = ['title' => 'Before your first payment', 'detail' => 'Still needed or being checked: ' . implode(', ', array_map([AssociateStaffView::class, 'shortLabel'], $later)) . '. Your commission is recorded from your first order and paid once these are accepted.',
                'url' => '/associate/profile#kyc', 'button' => 'Open my documents'];
        }
        if (!empty($access['registration_links'])) {
            foreach ($invitations as $inv) {
                $s = AssociateClientHelp::state($inv);
                if (in_array('resend', $s['actions'], true)) {
                    $todo[] = ['title' => trim((string) $inv['company_name']) . ' has not confirmed their e-mail yet', 'detail' => 'Resend the confirmation e-mail, or correct the address if it was typed wrongly. It does not stop NexaCrest preparing the quotation.', 'url' => '/associate/clients#clients', 'button' => 'Open'];
                }
            }
        }
        if ($missing === [] && $agreement['status'] === 'accepted') {
            $done[] = ['title' => 'Registration and agreement', 'detail' => 'ID proof and address proof accepted; agreement signed by both parties.'];
        }
        return ['todo' => $todo, 'done' => $done];
    }
}
