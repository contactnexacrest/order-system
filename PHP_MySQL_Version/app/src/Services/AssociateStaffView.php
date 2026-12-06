<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\AssociateBankRepository;

/**
 * D-468 (owner 4 Dec 2026: "build staff associate page now"; mockups docs/mockups/2026-12-04-associate-page 1–4):
 * the top of the staff associate page — the "Next step to make him Active" line, the five key facts and the
 * "Waiting for you" list — and the red counts on its tabs. Node twin: services/associateStaffView.js.
 */
final class AssociateStaffView
{
    /** The next-step words that are something staff do (shown as links); the rest ("waiting for him") is plain text. */
    public const STAFF_ACTIONS = ['check it', 'make it available', 'sign it for NexaCrest']; // D-475

    /**
     * @param list<array<string,mixed>> $kyc       AssociateKyc::checklist()
     * @param list<array<string,mixed>> $documents the associate's documents
     * @param list<array<string,mixed>> $banks     the associate's bank accounts
     * @param list<array<string,mixed>> $clients
     * @param list<array<string,mixed>> $orders
     * @param list<array<string,mixed>> $messages
     * @return array<string,mixed>
     */
    public static function summary(array $a, array $kyc, array $documents, array $banks, ?array $usableBank, array $clients, array $orders, array $messages): array
    {
        $accepted = count(array_filter($kyc, static fn (array $i): bool => $i['status'] === 'accepted'));
        // D-475: his signed agreement is not "checked" like a KYC paper — NexaCrest signs it and uploads the copy signed by both.
        $toCheck = count(array_filter($documents, static fn (array $d): bool => ($d['status'] ?? '') === 'received' && ($d['kind'] ?? '') !== 'agreement'));
        $agreement = AssociateKyc::agreementStatus($a, $documents);
        $bankToVerify = count(array_filter($banks, static fn (array $b): bool => ($b['status'] ?? '') === 'pending'));
        $lastMessage = $messages !== [] ? $messages[count($messages) - 1] : null;
        $unanswered = $lastMessage !== null && (int) ($lastMessage['from_associate'] ?? 0) === 1;

        $next = [];
        if (($a['status'] ?? '') === 'invited') {
            foreach ($kyc as $i) {
                $next[] = ['label' => self::shortLabel((string) $i['label']), 'ok' => $i['status'] === 'accepted',
                    'action' => $i['status'] === 'pending' ? 'check it' : ($i['status'] === 'accepted' ? null : 'waiting for the associate'), 'tab' => 'documents'];
            }
            // D-475: Active once the agreement is signed by both parties.
            $next[] = ['label' => 'Agreement signed by both', 'ok' => $agreement['status'] === 'accepted',
                'action' => ['accepted' => null, 'pending' => 'sign it for NexaCrest', 'rejected' => 'waiting for the associate', 'to_sign' => 'made available — waiting for the associate', 'not_sent' => AssociateKyc::complete($a) ? 'make it available' : 'after KYC'][$agreement['status']] ?? null,
                'tab' => 'agreement-copies'];
        }

        $mode = (string) ($a['commission_mode'] ?? 'ladder');
        $facts = [
            ['k' => 'Commission', 'v' => (int) ($a['no_commission'] ?? 0) === 1 ? 'No commission' : (AssociateCommission::RULE_LABELS[$mode] ?? ucfirst($mode)), 's' => 'see Commission & agreement', 'tab' => 'commission-rule'],
            ['k' => 'KYC', 'v' => $accepted . ' of ' . count($kyc) . ' accepted', 's' => $toCheck > 0 ? $toCheck . ' waiting for you' : ($accepted === count($kyc) ? 'complete' : 'waiting for the associate'), 'tab' => 'documents', 'alert' => $toCheck > 0],
            ['k' => 'Agreement', 'v' => ['accepted' => 'Signed by both', 'pending' => 'Signed by the associate — sign it for NexaCrest', 'rejected' => 'Sent back to the associate', 'to_sign' => 'Made available — not signed yet', 'not_sent' => 'Not made available yet'][$agreement['status']] ?? '—',
                's' => $agreement['status'] === 'not_sent' ? 'after KYC' : (!empty($a['agreement_ends_on']) ? 'ends ' . \App\Helpers\Dates::short((string) $a['agreement_ends_on']) : ''), 'tab' => 'agreement-copies', 'alert' => $agreement['status'] === 'pending'],
            ['k' => 'Bank details', 'v' => $usableBank !== null ? AssociateBankRepository::masked($usableBank) : ($banks === [] ? 'Not given' : 'Not checked yet'),
                's' => $bankToVerify > 0 ? $bankToVerify . ' to verify' : ($usableBank !== null ? 'checked' : 'needed before the first payout'), 'tab' => 'bank', 'alert' => $bankToVerify > 0],
            ['k' => 'Clients · orders', 'v' => count($clients) . ' · ' . count($orders), 's' => 'introduced by this associate', 'tab' => 'clients'],
        ];

        $waiting = [];
        if ($toCheck > 0) {
            $waiting[] = ['text' => $toCheck === 1 ? '1 document uploaded — not checked yet' : "{$toCheck} documents uploaded — not checked yet", 'tab' => 'documents', 'button' => 'Check'];
        }
        if ($agreement['status'] === 'pending') {
            $waiting[] = ['text' => 'Their signed agreement — sign it for NexaCrest and upload the copy signed by both', 'tab' => 'agreement-copies', 'button' => 'Open'];
        }
        if ($bankToVerify > 0) {
            $waiting[] = ['text' => 'New bank details — to verify', 'tab' => 'bank', 'button' => 'Verify'];
        }
        if ($unanswered) {
            $waiting[] = ['text' => 'Message: "' . mb_strimwidth((string) $lastMessage['body'], 0, 80, '…') . '"', 'tab' => 'messages', 'button' => 'Reply'];
        }
        if (($a['status'] ?? '') === 'invited' && $agreement['status'] === 'not_sent' && AssociateKyc::complete($a)) {
            $waiting[] = ['text' => 'ID proof and address proof accepted — generate the agreement and make it available to the associate', 'tab' => 'agreement-copies', 'button' => 'Open'];
        }

        return ['next' => $next, 'facts' => $facts, 'waiting' => $waiting,
            'counts' => ['kyc' => $toCheck, 'commission' => $agreement['status'] === 'pending' ? 1 : 0, 'bank' => $bankToVerify, 'history' => $unanswered ? 1 : 0]];
    }

    /** "ID proof (Aadhaar card, passport or other ID document)" → "ID proof". */
    public static function shortLabel(string $label): string
    {
        return trim((string) preg_replace('/\s*\(.*\)$/', '', $label));
    }
}
