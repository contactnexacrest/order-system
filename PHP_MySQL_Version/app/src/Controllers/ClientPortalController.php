<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Env;
use App\Helpers\Flash;
use App\Helpers\ReasonValidator;
use App\Helpers\View;
use App\Repositories\AuditLogRepository;
use App\Repositories\ClientLoginRepository;
use App\Repositories\ClientPasswordResetTokenRepository;
use App\Repositories\ClientPaymentReportRepository;
use App\Repositories\ClientRepository;
use App\Repositories\DocumentRepository;
use App\Repositories\EmailTemplateRepository;
use App\Repositories\FileStoreRepository;
use App\Repositories\HsCodeRepository;
use App\Repositories\LookupRepository;
use App\Repositories\OrderBuyerPoDocumentRepository;
use App\Repositories\OrderCommentRepository;
use App\Repositories\OrderOcAcknowledgmentRepository;
use App\Repositories\OrderPaymentStatusRepository;
use App\Repositories\OrderProductRepository;
use App\Repositories\OrderRepository;
use App\Repositories\OrderReorderRequestRepository;
use App\Services\DocumentGenerationService;
use App\Services\ClientPortalService;
use App\Services\EmailService;
use App\Services\FileUploadService;
use App\Services\OrderCommentService;
use App\Services\PasswordPolicyService;

/**
 * The client-facing portal — structurally separate screens from the staff
 * app (own layout, own nav, own session key via ClientPortalService).
 * Read-only for the client's own profile/order data throughout (no
 * editing, no audit visibility) — the exceptions are the client's own
 * password; reportPayment(), which is purely an informational note to
 * staff and never writes to the order/payment records itself; and
 * acknowledgeOc(), the one real state change a client can trigger, gated
 * to only ever move the Stage 4->5 gate forward, never anything else.
 */
final class ClientPortalController
{
    public function showLogin(array $params): void
    {
        if (ClientPortalService::currentClientId()) {
            header('Location: /client');
            return;
        }
        View::render('client_portal/login', [], 'layout/bare');
    }

    public function login(array $params): void
    {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');

        $result = ClientPortalService::attemptLogin($email, $password);

        switch ($result['status']) {
            case 'ok': // D-463: a remembered device — signed in without a code
                header('Location: ' . ($result['force_password_change'] ? '/client/account' : '/client'));
                return;
            case 'requires_code':
                // D-265: the buyer finishes signing in with the 6-digit code e-mailed to them.
                $_SESSION['_client_2fa_dev_code'] = $result['dev_code'] ?? '';
                header('Location: /client/login/code');
                return;
            case 'too_many_codes': // HNT-L04: at most 5 codes in 15 minutes
                Flash::set('error', \App\Services\TwoFactorService::TOO_MANY_CODES_MESSAGE);
                break;
            case 'locked_out':
                Flash::set('error', 'Too many failed attempts. Try again after ' . htmlspecialchars((string) $result['locked_until']) . '.');
                break;
            case 'account_disabled':
                Flash::set('error', 'This account is disabled. Contact NexaCrest if you believe this is a mistake.');
                break;
            default:
                Flash::set('error', 'Incorrect email or password.');
        }
        header('Location: /client/login');
    }

    /** D-265: the code screen. */
    public function showLoginCode(array $params): void
    {
        if (!\App\Services\TwoFactorService::pendingUserId('client')) {
            header('Location: /client/login');
            return;
        }
        View::render('client_portal/login_code', ['devCode' => $_SESSION['_client_2fa_dev_code'] ?? ''], 'layout/bare');
    }

    public function verifyLoginCode(array $params): void
    {
        $result = ClientPortalService::completeLogin(trim((string) ($_POST['code'] ?? '')));
        if ($result['status'] === 'ok') {
            unset($_SESSION['_client_2fa_dev_code']);
            header('Location: ' . ($result['force_password_change'] ? '/client/account' : '/client'));
            return;
        }
        if ($result['status'] === 'invalid_code') {
            Flash::set('error', 'That code is wrong or too old. Please try again, or ask for a new code.');
            header('Location: /client/login/code');
            return;
        }
        unset($_SESSION['_client_2fa_dev_code']);
        Flash::set('error', 'That code can no longer be used. Please sign in again to get a new one.');
        header('Location: /client/login');
    }

    public function resendLoginCode(array $params): void
    {
        $r = \App\Services\TwoFactorService::resend('client');
        if ($r['status'] === 'none') {
            header('Location: /client/login');
            return;
        }
        if ($r['status'] === 'too_soon') {
            Flash::set('error', 'Please wait ' . $r['wait'] . ' second(s) before asking for a new code.');
        } elseif ($r['status'] === 'too_many') {
            Flash::set('error', \App\Services\TwoFactorService::TOO_MANY_CODES_MESSAGE); // HNT-L04
        } else {
            $_SESSION['_client_2fa_dev_code'] = $r['dev_code'] ?? '';
            Flash::set('success', 'A new code has been sent to your e-mail.');
        }
        header('Location: /client/login/code');
    }

    public function logout(array $params): void
    {
        ClientPortalService::logout();
        header('Location: /client/login');
    }

    /**
     * docs/schema.sql Section AV — ends a staff-started impersonation and
     * returns the staff member to that client's own staff-side page. Their
     * own staff session (a different $_SESSION key, untouched throughout)
     * is still intact, so this is "stop viewing as the client", not a
     * logout. No permission gate here deliberately — matches /client/logout
     * — the worst case of calling this with nothing to end is a no-op
     * redirect to /client/login.
     */
    public function endImpersonation(array $params): void
    {
        $clientId = ClientPortalService::endImpersonation();
        header('Location: ' . ($clientId ? "/clients/{$clientId}" : '/client/login'));
    }

    public function showForgotPassword(array $params): void
    {
        View::render('client_portal/forgot_password', [], 'layout/bare');
    }

    /**
     * 90-item backlog #88: the client portal had no self-service password
     * recovery at all — client_password_reset_tokens and
     * ClientPasswordResetTokenRepository already existed (built for the
     * initial "set your password" email) but nothing ever let a client who
     * forgot their password request a fresh one; their only option was
     * asking staff. Mirrors AuthController::forgotPassword() exactly: a
     * generic "if that address exists..." response regardless of whether
     * the email matched (CP-07-style anti-enumeration), reusing the same
     * /client/set-password/{token} flow and token table the original
     * provisioning email already uses.
     */
    public function forgotPassword(array $params): void
    {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $genericMessage = "If we have an account for {$email}, we have sent a password reset link to it. The link works for 72 hours.";

        // QA Round 5: a blank or malformed address is answered on the form
        // ("If  matches an account…" read oddly). This only checks the format,
        // so it still never reveals whether an account exists.
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Flash::set('error', $email === '' ? 'Enter your e-mail address.' : 'Enter a valid e-mail address.');
            header('Location: /client/forgot-password');
            return;
        }

        $login = ClientLoginRepository::findByEmail($email);

        if ($login && $login['client_is_active'] && $login['is_active']) {
            // Same 5-per-hour cap as the staff-side flow — a public,
            // unauthenticated form that triggers an outbound email is a
            // mail-bombing vector against anyone whose address you know.
            if (ClientPasswordResetTokenRepository::countRecentForClient((int) $login['client_id'], 60) < 5) {
                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);
                $expiresAt = date('Y-m-d H:i:s', time() + (72 * 3600));
                $ip = $_SERVER['REMOTE_ADDR'] ?? null;

                ClientPasswordResetTokenRepository::create((int) $login['client_id'], $tokenHash, $expiresAt, $ip);

                $resetUrl = rtrim(Env::get('APP_URL', ''), '/') . '/client/set-password/' . $rawToken;

                // 90-item backlog #37: admin-editable (Admin > Settings >
                // Email Templates) — this exact original wording is the
                // fallback.
                $rendered = EmailTemplateRepository::renderOrDefault(
                    'client_portal_password_reset',
                    ['{email}' => $email, '{reset_link}' => $resetUrl],
                    'Reset your NexaCrest order portal password',
                    "Hello,\n\n"
                        . "Someone asked to reset the password of your NexaCrest buyer account ({email}).\n\n"
                        . "To set a new password, open this link within 72 hours:\n{reset_link}\n\n"
                        . "If you didn't request this, you can ignore this email — your password will not be changed."
                );

                EmailService::sendPlainText($email, $rendered['subject'], $rendered['body'], true, 'forgot_password', 'buyer');
                AuditLogRepository::log(null, 'CLIENT_PASSWORD_RESET_REQUESTED', 'clients', (int) $login['client_id'], null, null, null, "Requested from IP {$ip}");
            }
        }

        Flash::set('success', $genericMessage);
        header('Location: /client/login');
    }

    public function showSetPassword(array $params): void
    {
        $token = (string) ($params['token'] ?? '');
        $row = ClientPasswordResetTokenRepository::findValidByHash(hash('sha256', $token));
        if (!$row) {
            Flash::set('error', 'This link is invalid or has expired. Contact NexaCrest for a new one.');
            header('Location: /client/login');
            return;
        }
        View::render('client_portal/set_password', ['token' => $token, 'email' => $row['client_email']], 'layout/bare');
    }

    public function setPassword(array $params): void
    {
        $token = (string) ($params['token'] ?? '');
        $row = ClientPasswordResetTokenRepository::findValidByHash(hash('sha256', $token));
        if (!$row) {
            Flash::set('error', 'This link is invalid or has expired. Contact NexaCrest for a new one.');
            header('Location: /client/login');
            return;
        }

        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');
        $policyError = PasswordPolicyService::validate($new);
        if ($policyError !== null) {
            Flash::set('error', $policyError);
            header('Location: /client/set-password/' . $token);
            return;
        }
        if ($new !== $confirm) {
            Flash::set('error', 'Passwords do not match.');
            header('Location: /client/set-password/' . $token);
            return;
        }

        ClientPortalService::changePassword((int) $row['client_id'], $new);
        ClientPasswordResetTokenRepository::markUsed((int) $row['id']);
        ClientPasswordResetTokenRepository::invalidateAllForClient((int) $row['client_id']);

        Flash::set('success', 'Password set. Sign in below.');
        header('Location: /client/login');
    }

    public function dashboard(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $client = ClientPortalService::currentClient();
        $historyHidden = !ClientRepository::orderHistoryVisible($client);
        $orders = OrderRepository::forClient($clientId, $historyHidden);
        $downloadsHidden = !ClientRepository::documentDownloadsVisible($client);
        // D-471: per order — product, progress track and what waits for the buyer; "Latest from us" across orders.
        $todo = [];
        $perOrder = [];
        foreach ($orders as &$o) {
            $id = (int) $o['id'];
            $w = self::waitingFor($o);
            $o['waiting'] = $w;
            $o['product_line'] = \App\Services\ClientPortalView::productLine(OrderProductRepository::forOrder($id));
            foreach ($w as $item) {
                $todo[] = $item + ['order_id' => $id, 'order_reference' => (string) ($o['order_reference'] ?? '')];
            }
            if (!in_array($o['status'], ['cancelled', 'lost'], true)) {
                $perOrder[] = ['order' => $o, 'documents' => DocumentRepository::customerFacingForOrder($id), 'comments' => OrderCommentRepository::forOrder($id)];
            }
        }
        unset($o);
        View::render('client_portal/dashboard', [
            'client' => $client,
            'orderGroups' => self::groupOrdersByClientFacingStatus($orders),
            'orderCount' => count($orders),
            'historyHidden' => $historyHidden,
            'todo' => $todo,
            'latest' => \App\Services\ClientPortalView::latest($perOrder, $downloadsHidden),
            'company' => \App\Services\DocumentDataAssembler::companyBlock(),
        ], 'layout/client');
    }

    /**
     * D-471: what waits for the buyer on one order (see ClientPortalView::waiting).
     * @return list<array<string,mixed>>
     */
    private static function waitingFor(array $order): array
    {
        $id = (int) $order['id'];
        $ps = OrderPaymentStatusRepository::find($id);
        return \App\Services\ClientPortalView::waiting(
            $order,
            self::ocAcknowledgmentFor($id),
            count(OrderBuyerPoDocumentRepository::forOrder($id)),
            $ps !== null && $ps['advance_cleared_at'] !== null,
            ClientPortalService::paymentReportRefusal($order),
            ClientPaymentReportRepository::forOrder($id),
            \App\Repositories\OrderFeedbackRepository::find($id) ?: null,
        );
    }

    /**
     * User-reported batch item 10 — the acknowledgement row is made lazily once the OC counts as
     * issued (approved while e-mail is off, sent while it is on), the same rule the Stage 4 gate applies.
     * @return array<string,mixed>|null
     */
    private static function ocAcknowledgmentFor(int $orderId): ?array
    {
        $ack = OrderOcAcknowledgmentRepository::find($orderId);
        if (!$ack) {
            $ocDoc = DocumentRepository::findLatestForOrderAndTypeCode($orderId, 'OC');
            if ($ocDoc && DocumentGenerationService::stageDocumentBlockedBy($orderId, 4) === []) {
                OrderOcAcknowledgmentRepository::ensureRowExists($orderId, (int) $ocDoc['id']);
                $ack = OrderOcAcknowledgmentRepository::find($orderId);
            }
        }
        return $ack ?: null;
    }

    /**
     * A lightweight "group by status" split for the client's own My
     * Orders list — not a full Kanban board (the client portal stays
     * the simple list it is), just a quick visual split once a client
     * has more than a couple of orders on file. Grouped by the
     * client-FACING label (docs/schema.sql Section BU), not the raw
     * status, so shipped_docs_sent and complete share one "Complete"
     * group rather than rendering as two separate ones — the client was
     * never meant to see that internal distinction at all, let alone as
     * two buckets. Only labels that actually have an order are
     * returned, in this fixed, most-relevant-first order; a future
     * status not in this list still renders, appended at the end.
     *
     * @param array<int, array<string,mixed>> $orders
     * @return array<int, array{label: string, orders: array<int, array<string,mixed>>}>
     */
    private static function groupOrdersByClientFacingStatus(array $orders): array
    {
        // D-330: the buyer never sees the word "lost" — such an order "did not go ahead".
        // D-471: shipped orders are "Shipped" (the buyer's own step name), was "Complete".
        $clientStatusLabels = ['shipped_docs_sent' => 'Shipped', 'complete' => 'Shipped', 'lost' => 'Did not go ahead'];
        $labelOrder = ['Active', 'Shipped', 'Disputed', 'Did not go ahead', 'Cancelled'];

        $grouped = [];
        foreach ($orders as $o) {
            // D-330: the stage in the buyer's words (the associate portal's mapping), never our internal step name.
            $o['buyer_stage'] = \App\Repositories\AssociatePortalRepository::stageLabel($o);
            $label = $clientStatusLabels[$o['status']] ?? ucfirst((string) $o['status']);
            $grouped[$label][] = $o;
        }

        $orderedLabels = array_unique(array_merge(array_intersect($labelOrder, array_keys($grouped)), array_keys($grouped)));

        $groups = [];
        foreach ($orderedLabels as $label) {
            $groups[] = ['label' => $label, 'orders' => $grouped[$label]];
        }
        return $groups;
    }

    public function showOrder(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $orderId = (int) ($params['id'] ?? 0);
        $order = OrderRepository::find($orderId);

        // Ownership check — the one thing this whole controller exists to
        // enforce: a client can never reach another client's order by
        // guessing/changing the id in the URL. Treated identically to "not
        // found" so no information about other clients' orders leaks.
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }

        $paymentStatus = OrderPaymentStatusRepository::find($orderId);

        $ocAcknowledgment = self::ocAcknowledgmentFor($orderId);

        $client = ClientPortalService::currentClient();

        View::render('client_portal/order_show', [
            'client' => $client,
            'order' => $order,
            'paymentReportRefusal' => ClientPortalService::paymentReportRefusal($order),
            'oldCommentBody' => (string) (Flash::pullOld()['body'] ?? ''),
            'products' => OrderProductRepository::forOrder($orderId),
            'totalFobValue' => OrderProductRepository::totalFobValue($orderId),
            'documents' => DocumentRepository::customerFacingForOrder($orderId),
            // External QA report M-02: global + per-client download
            // visibility, independent of the order-history one above.
            'downloadsHidden' => !ClientRepository::documentDownloadsVisible($client),
            'paymentReports' => ClientPaymentReportRepository::forOrder($orderId),
            'ocAcknowledgment' => $ocAcknowledgment,
            'comments' => OrderCommentRepository::forOrder($orderId),
            'buyerPoDocuments' => OrderBuyerPoDocumentRepository::forOrder($orderId),
            // 90-item backlog #19: gates the self-upload form below once
            // the advance has cleared — see BuyerActionService::uploadBuyerPo(),
            // which this page's own form submits to.
            'advanceCleared' => $paymentStatus !== null && $paymentStatus['advance_cleared_at'] !== null,
            'orderFeedback' => \App\Repositories\OrderFeedbackRepository::find($orderId),
            'testimonialSuggestion' => \App\Services\TestimonialSuggestionService::forOrder($orderId),
            'orderComplaints' => self::complaintsWithReplies($orderId),
            'waiting' => self::waitingFor($order), // D-471
            'company' => \App\Services\DocumentDataAssembler::companyBlock(),
        ], 'layout/client');
    }

    /** @return array<int, array<string,mixed>> each complaint plus its 'replies' key. */
    private static function complaintsWithReplies(int $orderId): array
    {
        $complaints = \App\Repositories\OrderComplaintRepository::forOrder($orderId);
        foreach ($complaints as &$c) {
            $c['replies'] = \App\Repositories\OrderComplaintReplyRepository::forComplaint((int) $c['id']);
        }
        return $complaints;
    }

    /**
     * Lets the client attach their own scanned/signed copy of the Buyer PO
     * at any time — a self-service supplement to the staff-side upload
     * (OrderController::uploadBuyerPoDocument), sharing the same
     * order_buyer_po_documents table so every copy, staff- or
     * client-uploaded, shows up in one place with full version history
     * (never overwrites a prior upload).
     */
    public function uploadBuyerPo(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $orderId = (int) ($params['id'] ?? 0);
        $order = OrderRepository::find($orderId);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }

        // 90-item backlog #75: shared with the no-login
        // BuyerActionController route — see BuyerActionService's docblock.
        $result = \App\Services\BuyerActionService::uploadBuyerPo($order);
        Flash::set($result['ok'] ? 'success' : 'error', $result['message']);
        header("Location: /client/orders/{$orderId}");
    }

    /**
     * Order-Edit feature — a client wants to place a repeat order from one
     * they've already placed, even long after it closed. Pre-fills the
     * form from this order's own product lines; the client may edit,
     * remove, or add lines before submitting. Never becomes a live order
     * itself — lands in the staff reorder-request review queue exactly
     * like the intake queues (see ReorderRequestController).
     */
    public function showReorderForm(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $orderId = (int) ($params['id'] ?? 0);
        $order = OrderRepository::find($orderId);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }

        View::render('client_portal/reorder', [
            'client' => ClientPortalService::currentClient(),
            'order' => $order,
            'products' => OrderProductRepository::forOrder($orderId),
            'units' => LookupRepository::dropdownOptions('unit'),
            'surfaceFinishes' => LookupRepository::dropdownOptions('surface_finish'),
        ], 'layout/client');
    }

    public function submitReorder(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $orderId = (int) ($params['id'] ?? 0);
        $order = OrderRepository::find($orderId);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }

        $descriptions = $_POST['product_description'] ?? [];
        $hasAtLeastOneProduct = false;
        foreach ($descriptions as $description) {
            if (trim((string) $description) !== '') {
                $hasAtLeastOneProduct = true;
                break;
            }
        }
        if (!$hasAtLeastOneProduct) {
            Flash::set('error', 'At least one product line (with a description) is required.');
            header("Location: /client/orders/{$orderId}/reorder");
            return;
        }

        // D-338 (1a): "As per annexure" — never with "Quantity not decided yet", and the quantity stays required.
        $lineCheck = 0;
        foreach ($descriptions as $i => $description) {
            if (trim((string) $description) === '') {
                continue;
            }
            $lineCheck++;
            $annexureError = \App\Services\AnnexureChoice::reorderLineError($lineCheck, !empty($_POST['product_as_per_annexure'][$i]),
                !empty($_POST['product_quantity_tbc'][$i]), (string) ($_POST['product_quantity'][$i] ?? ''), 'Quantity not decided yet');
            if ($annexureError !== null) {
                Flash::set('error', $annexureError);
                header("Location: /client/orders/{$orderId}/reorder");
                return;
            }
        }

        $notes = trim((string) ($_POST['notes'] ?? '')) ?: null;
        $requestId = OrderReorderRequestRepository::create($clientId, $orderId, $notes);

        $lineNo = 1;
        foreach ($descriptions as $i => $description) {
            $description = trim((string) $description);
            if ($description === '') {
                continue;
            }
            $perAnnexure = !empty($_POST['product_as_per_annexure'][$i]);
            OrderReorderRequestRepository::addProductLine(
                $requestId,
                $lineNo++,
                $description,
                $perAnnexure ? null : (trim((string) ($_POST['product_dimensions'][$i] ?? '')) ?: null),
                trim((string) ($_POST['product_finish'][$i] ?? '')) ?: null,
                trim((string) ($_POST['product_quantity'][$i] ?? '')) ?: null,
                !empty($_POST['product_quantity_tbc'][$i]),
                trim((string) ($_POST['product_unit'][$i] ?? '')) ?: null,
                null, // pricing is never client-set — staff fills it in when reviewing
                null, // HS code likewise — staff confirms/assigns from the master list on review
                $perAnnexure
            );
        }

        // D-281: in-app as before; e-mailed only to the department on the order (no order: its manager).
        \App\Repositories\NotificationRepository::notifyRouted(\App\Repositories\PermissionRepository::usersWithPermission('manage_orders'), \App\Services\StaffRouting::forOrder((int) $orderId, \App\Services\StaffRouting::departmentFor('reorder_request_submitted'))['email'], 'reorder_request_submitted', $orderId, "Client submitted a reorder request based on order {$order['order_reference']}.");
        AuditLogRepository::log(null, 'REORDER_REQUEST_SUBMITTED', 'orders', $orderId, null, null, null, 'Reorder request submitted by the client via the client portal.');

        Flash::set('success', 'Reorder request submitted — our team will review it and confirm the new order with you shortly.');
        header("Location: /client/orders/{$orderId}");
    }

    /** docs/schema.sql Section AI — the client's side of the order progress chat. */
    public function postComment(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $orderId = (int) ($params['id'] ?? 0);
        $order = OrderRepository::find($orderId);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }

        $body = trim((string) ($_POST['body'] ?? ''));
        // QA Round 6, R6-N03: a file under any other field name is refused (as
        // on Node), not silently dropped — and what was typed is kept.
        foreach ($_FILES as $field => $file) {
            $errors = (array) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($field !== 'attachments' && array_filter($errors, static fn ($e): bool => (int) $e !== UPLOAD_ERR_NO_FILE) !== []) {
                Flash::set('error', 'We could not accept that file, so nothing was saved. Please add the file with the "Choose file" button on this form and try again.');
                Flash::setOld($_POST);
                header("Location: /client/orders/{$orderId}");
                return;
            }
        }
        try {
            $subPath = \App\Helpers\OrderStorage::folder($order, 'order_updates');
            $fileIds = FileUploadService::handleMultipleUploads(
                'attachments',
                'order_comment_media',
                $subPath,
                $clientId,
                $orderId,
                null,
                'Buyer',
                'Order Update Attachment'
            );
            OrderCommentService::postAsClient($orderId, $clientId, $body !== '' ? $body : null, $fileIds);
            Flash::set('success', 'Message sent.');
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
        }
        header("Location: /client/orders/{$orderId}#order-updates");
    }

    /** Client download of a comment attachment — same ownership check as every other client-facing file. */
    public function downloadCommentAttachment(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $orderId = (int) ($params['id'] ?? 0);
        $fileId = (int) ($params['fileId'] ?? 0);
        $order = OrderRepository::find($orderId);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }

        $file = OrderCommentRepository::findAttachmentForOrder($fileId, $orderId);
        if (!$file || !is_file($file['server_path'])) {
            http_response_code(404);
            echo 'File not found.';
            return;
        }
        $safeDownloadName = preg_replace('/[\x00-\x1F\x7F"\/\\\\]/', '', $file['original_filename']) ?? $file['original_filename'];
        header('Content-Type: ' . ($file['mime_type'] ?: 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . $safeDownloadName . '"');
        header('Content-Length: ' . filesize($file['server_path']));
        readfile($file['server_path']);
    }

    /** A client's own previously-uploaded payment screenshot — same ownership-check pattern as downloadCommentAttachment(). */
    public function downloadPaymentScreenshot(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $orderId = (int) ($params['id'] ?? 0);
        $reportId = (int) ($params['reportId'] ?? 0);
        $order = OrderRepository::find($orderId);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }

        $report = ClientPaymentReportRepository::find($reportId);
        if (!$report || (int) $report['order_id'] !== $orderId || !$report['screenshot_file_id']) {
            http_response_code(404);
            echo 'Attachment not found.';
            return;
        }

        $file = FileStoreRepository::find((int) $report['screenshot_file_id']);
        if (!$file || !is_file($file['server_path'])) {
            http_response_code(404);
            echo 'File is missing from storage.';
            return;
        }
        $safeDownloadName = preg_replace('/[\x00-\x1F\x7F"\/\\\\]/', '', $file['original_filename']) ?? $file['original_filename'];
        header('Content-Type: ' . ($file['mime_type'] ?: 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . $safeDownloadName . '"');
        header('Content-Length: ' . filesize($file['server_path']));
        readfile($file['server_path']);
    }

    /**
     * The client's own Order Confirmation acknowledgment — the single
     * button offered (docs/schema.sql Section AE). Deliberately no
     * decline/dispute option here: raising doubt at this exact step isn't
     * the confirmed design, and a genuine dispute has its own channel
     * (the per-order dispute button, where enabled) once the order is
     * further along.
     */
    public function acknowledgeOc(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $orderId = (int) ($params['id'] ?? 0);
        $order = OrderRepository::find($orderId);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }

        // 90-item backlog #75: shared with the no-login
        // BuyerActionController route — see BuyerActionService's docblock.
        $result = \App\Services\BuyerActionService::acknowledgeOc($orderId);
        Flash::set($result['ok'] ? 'success' : 'error', $result['message']);
        header("Location: /client/orders/{$orderId}");
    }

    /**
     * docs/schema.sql Section AF — only reachable when staff have switched
     * the per-order flag on; re-checked here server-side (not just hidden
     * in the view) so a client can't file one on an order it wasn't
     * enabled for by guessing the URL.
     */
    public function raiseDispute(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $orderId = (int) ($params['id'] ?? 0);
        $order = OrderRepository::find($orderId);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }
        if ((int) $order['dispute_button_visible_to_client'] !== 1) {
            Flash::set('error', 'You cannot ask to cancel this order here. Please send our team a message.');
            header("Location: /client/orders/{$orderId}");
            return;
        }

        $description = trim((string) ($_POST['description'] ?? ''));
        if ($description === '') {
            Flash::set('error', 'Please describe the issue before submitting.');
            header("Location: /client/orders/{$orderId}");
            return;
        }

        $noticeDate = date('Y-m-d');
        $responseDays = (int) (\App\Repositories\CompanySettingsRepository::get('dispute_response_days_n') ?? '10');
        $responseDueDate = \App\Services\WorkingDaysCalculator::addWorkingDays($noticeDate, $responseDays);
        $disputeId = \App\Repositories\DisputeRepository::create($orderId, $noticeDate, 'Buyer (via client portal)', $description, null, $responseDueDate);
        // External QA report N-07: this only ever wrote the audit log
        // (the catch-all notification email), so the one team actually
        // responsible for disputes — manage_disputes holders — never got
        // a targeted in-app alert, same dual-channel pattern
        // submitFeedback() above already uses for manage_orders.
        // D-281: in-app as before; e-mailed only to the department on the order (no order: its manager).
        \App\Repositories\NotificationRepository::notifyRouted(\App\Repositories\PermissionRepository::usersWithPermission('manage_disputes'), \App\Services\StaffRouting::forOrder((int) $orderId, \App\Services\StaffRouting::departmentFor('dispute_raised'))['email'], 'dispute_raised', $orderId, "Client raised a dispute on order {$order['order_reference']}.");
        \App\Repositories\AuditLogRepository::log(null, 'DISPUTE_RAISED', 'disputes', $disputeId, null, null, $description, 'Raised by the client via the client portal.');

        Flash::set('success', 'We have received your request. Our team will reply by ' . $responseDueDate . '.');
        header("Location: /client/orders/{$orderId}");
    }

    /**
     * docs/schema.sql Section BX — a Complaint / Process Issue, not a
     * Dispute: no refund/cancellation intent, always available on any
     * order regardless of the dispute_button_visible_to_client toggle.
     */
    public function raiseComplaint(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $orderId = (int) ($params['id'] ?? 0);
        $order = OrderRepository::find($orderId);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }

        $description = trim((string) ($_POST['description'] ?? ''));
        if ($description === '') {
            Flash::set('error', 'Please describe the issue before submitting.');
            header("Location: /client/orders/{$orderId}");
            return;
        }

        \App\Services\OrderComplaintService::raiseAsClient($orderId, $clientId, $description);

        Flash::set('success', 'Thank you. We have received your message and our team will reply.');
        header("Location: /client/orders/{$orderId}");
    }

    public function postComplaintReply(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $orderId = (int) ($params['id'] ?? 0);
        $complaintId = (int) ($params['complaintId'] ?? 0);
        $order = OrderRepository::find($orderId);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }
        $complaint = \App\Repositories\OrderComplaintRepository::find($complaintId);
        if (!$complaint || (int) $complaint['order_id'] !== $orderId || (int) $complaint['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Complaint not found.';
            return;
        }

        $body = trim((string) ($_POST['body'] ?? ''));
        if ($body === '') {
            Flash::set('error', 'Write a message before posting.');
            header("Location: /client/orders/{$orderId}");
            return;
        }

        \App\Services\OrderComplaintService::replyAsClient($complaintId, $clientId, $body);

        Flash::set('success', 'Your message has been sent.');
        header("Location: /client/orders/{$orderId}");
    }

    /**
     * docs/schema.sql Section BV — export process step 14. Resubmission is
     * allowed (upsert), not a one-shot submission — there's no stated
     * reason to stop a client revising their own rating/comments.
     */
    public function submitFeedback(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $orderId = (int) ($params['id'] ?? 0);
        $order = OrderRepository::find($orderId);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }

        // External QA report N-12: step 14 is a post-shipment step —
        // feedback on an order that's still active (production/shipping
        // in progress) asks the client to rate work that isn't finished
        // yet. Same status pair addExportBenefit() already gates on.
        if (!in_array($order['status'], ['shipped_docs_sent', 'complete'], true)) {
            Flash::set('error', "You can leave a review after we send you the shipping documents for this order.");
            header("Location: /client/orders/{$orderId}");
            return;
        }

        $rating = (int) ($_POST['rating'] ?? 0);
        if ($rating < 1 || $rating > 5) {
            Flash::set('error', 'Please choose a rating between 1 and 5 stars.');
            header("Location: /client/orders/{$orderId}");
            return;
        }
        $comments = trim((string) ($_POST['comments'] ?? '')) ?: null;

        \App\Repositories\OrderFeedbackRepository::upsert($orderId, $clientId, $rating, $comments);

        // "SYSTEM MUST SEND NOTIFICATION FOR ALL ACTIONS ... THIS IS
        // NON NEGOTIABLE" — same dual-channel pattern as
        // OrderCommentService::postAsClient(): an in-app notification per
        // manage_orders holder, plus the catch-all email via the audit log.
        // D-281: in-app as before; e-mailed only to the department on the order (no order: its manager).
        \App\Repositories\NotificationRepository::notifyRouted(\App\Repositories\PermissionRepository::usersWithPermission('manage_orders'), \App\Services\StaffRouting::forOrder((int) $orderId, \App\Services\StaffRouting::departmentFor('order_feedback_submitted'))['email'], 'order_feedback_submitted', $orderId, "Client submitted feedback ({$rating}/5) on order {$order['order_reference']}.");
        AuditLogRepository::log(null, 'ORDER_FEEDBACK_SUBMITTED', 'orders', $orderId, null, null, (string) $rating, 'Order feedback submitted by the client via the client portal.');

        Flash::set('success', 'Thank you — your feedback has been recorded.');
        header("Location: /client/orders/{$orderId}");
    }

    /**
     * Client's own "I've paid" note — transaction ref + optional screenshot
     * of the remittance advice. Purely informational (docs/schema.sql
     * Section AD): staff still verify the real bank statement by hand
     * before recording the payment the normal way: nothing here ever
     * touches order_payment_status or unlocks a stage gate.
     */
    public function reportPayment(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $orderId = (int) ($params['id'] ?? 0);
        $order = OrderRepository::find($orderId);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Order not found.';
            return;
        }

        if ($refusal = ClientPortalService::paymentReportRefusal($order)) {
            Flash::set('error', $refusal);
            header("Location: /client/orders/{$orderId}");
            return;
        }

        $paymentType = (string) ($_POST['payment_type'] ?? '');
        $transactionRef = trim((string) ($_POST['transaction_ref'] ?? ''));
        if (!in_array($paymentType, ['advance', 'balance', 'freight'], true) || $transactionRef === '') {
            Flash::set('error', 'Choose which payment this is, and enter the bank reference number.');
            header("Location: /client/orders/{$orderId}");
            return;
        }
        // QA Round 6, R6-N19/N20/N21: an amount above 0 that can be stored,
        // and a real payment date that is not in the future.
        $reportError = \App\Helpers\FieldValidator::reportedPayment((string) ($_POST['amount'] ?? ''), (string) ($_POST['payment_date'] ?? ''));
        if ($reportError !== null) {
            Flash::set('error', $reportError);
            header("Location: /client/orders/{$orderId}");
            return;
        }

        $screenshotFileId = null;
        if (!empty($_FILES['screenshot']['name'])) {
            try {
                $screenshotFileId = FileUploadService::handleUpload(
                    'screenshot',
                    'received_remittance',
                    \App\Helpers\OrderStorage::folder($order, 'payments'),
                    $clientId,
                    $orderId,
                    null,
                    null,
                    'Client (self-reported)',
                    'Client payment self-report screenshot'
                );
            } catch (\Throwable $e) {
                Flash::setErrorFromException($e);
                header("Location: /client/orders/{$orderId}");
                return;
            }
        }

        $amount = trim((string) ($_POST['amount'] ?? ''));
        $paymentDate = trim((string) ($_POST['payment_date'] ?? ''));
        ClientPaymentReportRepository::create(
            $orderId,
            $paymentType,
            $transactionRef,
            trim((string) ($_POST['payer_bank_details'] ?? '')) ?: null,
            $amount !== '' ? (float) $amount : null,
            $paymentDate !== '' ? $paymentDate : null,
            $screenshotFileId
        );
        // External QA report L-30/M-07: same missing-notification gap as
        // BuyerActionService::reportAdvancePayment() — see its own comment.
        \App\Repositories\NotificationRepository::notifyOrderTeam($orderId, 'client_payment_reported', "The buyer reported a {$paymentType} payment on order {$order['order_reference']} — verify it against the bank statement.");
        AuditLogRepository::log(null, 'CLIENT_PAYMENT_REPORTED', 'orders', $orderId, 'payment_type', null, $paymentType, "Client self-reported a {$paymentType} payment: ref {$transactionRef}.");

        Flash::set('success', 'Thank you — we have noted your payment details. Our team will verify this against our bank statement and update your order.');
        header("Location: /client/orders/{$orderId}");
    }

    public function downloadDocument(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $documentId = (int) ($params['id'] ?? 0);
        $document = DocumentRepository::find($documentId);

        if (!$document || $document['order_id'] === null) {
            http_response_code(404);
            echo 'Document not found.';
            return;
        }
        $order = OrderRepository::find((int) $document['order_id']);
        if (!$order || (int) $order['client_id'] !== $clientId) {
            http_response_code(404);
            echo 'Document not found.';
            return;
        }
        // External QA report M-02: the "Download PDF" link is hidden on
        // the page itself when downloads are off, but a client could
        // still guess/replay this exact URL — so it's refused here too,
        // not just hidden client-side.
        if (!ClientRepository::documentDownloadsVisible(ClientPortalService::currentClient())) {
            http_response_code(404);
            echo 'Document not found.';
            return;
        }
        // A client only ever sees the FINAL, approved/sent PDF of a
        // customer-facing document type — never a draft, never an
        // internal-only DOCX, regardless of what's asked for in the URL.
        // An allow-list, not a block-list (owner review 2026-10-26): the
        // old check refused only category 'internal', so a guessed id could
        // still fetch a 'procurement' document (Supplier PO with its INR
        // prices, COO Prep Sheet). CAFIN and every never-shown-to-buyer type
        // are refused however the id is reached.
        if (!in_array($document['status'], ['approved', 'sent'], true)
            || $document['document_type_category'] !== 'customer_facing'
            || !empty($document['document_type_never_shown_to_buyer'])) {
            http_response_code(404);
            echo 'Document not found.';
            return;
        }
        if (!$document['pdf_file_id']) {
            http_response_code(404);
            echo 'Document not found.';
            return;
        }

        $file = FileStoreRepository::find((int) $document['pdf_file_id']);
        if (!$file || !is_file($file['server_path'])) {
            http_response_code(404);
            echo 'File is missing from storage.';
            return;
        }

        // Owner points 5/8/9 (2 Nov 2026): the client now has this copy — flag it so the
        // document copies clean-up never removes it.
        FileStoreRepository::markSentToClient((int) $file['id']);

        $safeDownloadName = str_replace(['/', '\\'], '-', $file['original_filename']);
        $safeDownloadName = preg_replace('/[\x00-\x1F\x7F"]/', '', $safeDownloadName) ?? $safeDownloadName;
        header('Content-Type: ' . $file['mime_type']);
        header('Content-Disposition: attachment; filename="' . $safeDownloadName . '"');
        header('Content-Length: ' . (string) (filesize((string) $file['server_path']) ?: $file['file_size_bytes'])); // the real size on disk, so a stale size in the database can never break the download
        readfile($file['server_path']);
    }

    public function showAccount(array $params): void
    {
        $client = ClientPortalService::currentClient();
        // D-471: company details (read-only), our contact, password and the remembered computers.
        $stmt = \App\Config\Database::connection()->prepare("SELECT COUNT(*) AS n, MAX(COALESCE(last_used_at, created_at)) AS last_used FROM outside_remembered_devices WHERE party = 'client' AND party_id = :id AND expires_at > NOW()");
        $stmt->execute(['id' => (int) $client['id']]);
        View::render('client_portal/account', ['client' => $client, 'company' => \App\Services\DocumentDataAssembler::companyBlock(),
            'devices' => $stmt->fetch() ?: ['n' => 0, 'last_used' => null], 'rememberDays' => \App\Services\OutsideDeviceService::days()], 'layout/client');
    }

    public function changePassword(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');

        $login = \App\Repositories\ClientLoginRepository::findByClientId($clientId);
        if (!$login || !password_verify($current, $login['password_hash'])) {
            Flash::set('error', 'Current password is incorrect.');
            header('Location: /client/account');
            return;
        }
        $policyError = PasswordPolicyService::validate($new);
        if ($policyError !== null) {
            Flash::set('error', $policyError);
            header('Location: /client/account');
            return;
        }
        if ($new !== $confirm) {
            Flash::set('error', 'New passwords do not match.');
            header('Location: /client/account');
            return;
        }

        ClientPortalService::changePassword($clientId, $new);
        Flash::set('success', 'Password updated.');
        header('Location: /client/account');
    }

    /** D-471: "Forget all remembered computers" — the e-mailed login code is asked again on every computer. */
    public function forgetDevices(array $params): void
    {
        $clientId = (int) ClientPortalService::currentClientId();
        \App\Config\Database::connection()->prepare("DELETE FROM outside_remembered_devices WHERE party = 'client' AND party_id = :id")->execute(['id' => $clientId]);
        setcookie(\App\Services\OutsideDeviceService::cookieName('client'), '', ['expires' => time() - 3600, 'path' => '/']);
        Flash::set('success', 'Done. We will ask for the e-mailed login code again on every computer.');
        header('Location: /client/account#login');
    }
}
