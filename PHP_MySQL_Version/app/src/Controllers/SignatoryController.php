<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Env;
use App\Helpers\Flash;
use App\Helpers\View;
use App\Repositories\AuditLogRepository;
use App\Repositories\SignatoryRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;

/**
 * Admin screen for the signatory/designation system: designations master
 * list, marking users signatory-eligible, uploading their personal
 * signature and designation-seal images, and the global + per-document-
 * type default signatory configuration that
 * DocumentDataAssembler::signatoryBlock() resolves against at generation
 * time. The company seal itself is NOT managed here — it stays a single
 * shared asset on the /company-assets screen, unchanged.
 */
final class SignatoryController
{
    private const ALLOWED_MIME = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/svg+xml' => 'svg'];
    private const MAX_BYTES = 5 * 1024 * 1024;

    public function index(array $params): void
    {
        $users = SignatoryRepository::usersWithSignatoryInfo();
        $userAssets = [];
        foreach ($users as $u) {
            if ($u['is_signatory_eligible']) {
                $userAssets[$u['id']] = SignatoryRepository::assetsForUser((int) $u['id']);
            }
        }
        View::render('signatories/index', [
            'designations' => SignatoryRepository::designations(),
            'users' => $users,
            'userAssets' => $userAssets,
            'eligible' => SignatoryRepository::eligibleSignatories(),
            'globalDefaultUserId' => SignatoryRepository::globalDefaultSignatoryUserId(),
            'documentTypeSignatories' => SignatoryRepository::documentTypeSignatories(),
        ], 'layout/base');
    }

    public function createDesignation(array $params): void
    {
        $user = AuthService::currentUser();
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($title === '') {
            Flash::set('error', 'Designation title is required.');
            header('Location: /signatories#sig-designations');
            return;
        }
        $designationId = SignatoryRepository::createDesignation($title, (int) $user['id']);
        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        AuditLogRepository::log((int) $user['id'], 'SIGNATORY_DESIGNATION_CREATED', 'designations', $designationId, null, null, $title);
        Flash::set('success', "Designation \"{$title}\" added.");
        header('Location: /signatories#sig-designations');
    }

    public function toggleDesignation(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        if (\App\Helpers\RecordCheck::missing('designations', $id, '/signatories', 'designation')) {
            return;
        }
        SignatoryRepository::toggleDesignationActive($id);
        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        $user = AuthService::currentUser();
        AuditLogRepository::log($user ? (int) $user['id'] : null, 'SIGNATORY_DESIGNATION_TOGGLED', 'designations', $id, null, null, null);
        Flash::set('success', 'Designation updated.');
        header('Location: /signatories#sig-designations');
    }

    public function updateDesignation(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $designation = SignatoryRepository::findDesignation($id);
        if (!$designation) {
            Flash::set('error', 'Designation not found.');
            header('Location: /signatories#sig-designations');
            return;
        }
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($title === '') {
            Flash::set('error', 'Designation title is required.');
            header('Location: /signatories#sig-designations');
            return;
        }
        if ($title !== $designation['title'] && SignatoryRepository::designationAssignedToProtectedAccount($id)) {
            Flash::set('error', 'This designation is assigned to a protected founder account — its title can never be changed through the application.');
            header('Location: /signatories#sig-designations');
            return;
        }
        SignatoryRepository::updateDesignationTitle($id, $title);
        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        $user = AuthService::currentUser();
        AuditLogRepository::log($user ? (int) $user['id'] : null, 'SIGNATORY_DESIGNATION_RENAMED', 'designations', $id, 'title', $designation['title'], $title);
        Flash::set('success', "Designation renamed to \"{$title}\".");
        header('Location: /signatories#sig-designations');
    }

    public function deleteDesignation(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $designation = SignatoryRepository::findDesignation($id);
        if (!$designation) {
            Flash::set('error', 'Designation not found.');
            header('Location: /signatories#sig-designations');
            return;
        }
        $usage = SignatoryRepository::designationUsageCount($id);
        if ($usage > 0) {
            Flash::set('error', "Can't delete \"{$designation['title']}\" — {$usage} user(s) currently carry it. Reassign them first.");
            header('Location: /signatories#sig-designations');
            return;
        }
        SignatoryRepository::deleteDesignation($id);
        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        $user = AuthService::currentUser();
        AuditLogRepository::log($user ? (int) $user['id'] : null, 'SIGNATORY_DESIGNATION_DELETED', 'designations', $id, null, $designation['title'], null);
        Flash::set('success', "Designation \"{$designation['title']}\" deleted.");
        header('Location: /signatories#sig-designations');
    }

    public function setEligibility(array $params): void
    {
        $user = AuthService::currentUser();
        $userId = (int) ($params['id'] ?? 0);
        if (\App\Helpers\RecordCheck::missing('users', $userId, '/signatories', 'user')) {
            return;
        }
        $eligible = ($_POST['eligible'] ?? '0') === '1';
        $designationId = ($_POST['designation_id'] ?? '') !== '' ? (int) $_POST['designation_id'] : null;

        $target = UserRepository::findById($userId);
        if ($target && (int) $target['is_protected_account'] === 1) {
            Flash::set('error', 'This is a protected founder account — their signatory eligibility and designation can never be changed through the application.');
            header('Location: /signatories#sig-people');
            return;
        }

        if ($eligible && $designationId === null) {
            Flash::set('error', 'Pick a designation before marking this person signatory-eligible.');
            header('Location: /signatories#sig-people');
            return;
        }

        SignatoryRepository::setEligibility($userId, $eligible, $designationId, (int) $user['id']);
        Flash::set('success', 'Signatory eligibility updated.');
        header('Location: /signatories#sig-people');
    }

    public function uploadUserAsset(array $params): void
    {
        $user = AuthService::currentUser();
        $userId = (int) ($params['id'] ?? 0);
        $kind = (string) ($_POST['asset_kind'] ?? '');
        $label = trim((string) ($_POST['label'] ?? '')) ?: 'Default';

        if (!in_array($kind, ['signature', 'designation_seal'], true)) {
            Flash::set('error', 'Unknown asset kind.');
            header('Location: /signatories#sig-people');
            return;
        }
        if (!\App\Services\FounderAssetGuard::canChangeUserImages($user, $userId)) {
            Flash::set('error', \App\Services\FounderAssetGuard::OWN_ONLY_MESSAGE);
            header('Location: /signatories#sig-people');
            return;
        }

        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            Flash::set('error', \App\Services\FileUploadService::missingFileMessage('file')); // QA R11-N13: Node's wording for a file under another field
            header('Location: /signatories#sig-people');
            return;
        }

        $file = $_FILES['file'];
        if ($file['size'] > self::MAX_BYTES) {
            Flash::set('error', 'File too large (max 5MB).');
            header('Location: /signatories#sig-people');
            return;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!isset(self::ALLOWED_MIME[$mime])) {
            Flash::set('error', 'Unsupported file type. Use PNG, JPG, WEBP, or SVG.');
            header('Location: /signatories#sig-people');
            return;
        }

        $ext = self::ALLOWED_MIME[$mime];
        $folder = $kind === 'signature' ? 'signatures' : 'designation_seals';
        $storageBase = Env::storageBasePath();
        $targetDir = $storageBase . '/assets/' . $folder;
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $filename = $kind . '_user' . $userId . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $targetPath = $targetDir . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            Flash::set('error', 'Could not save the uploaded file.');
            header('Location: /signatories#sig-people');
            return;
        }

        $assetId = SignatoryRepository::addUserAsset($userId, $kind, $label, $targetPath, $mime, (int) $user['id']);
        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        AuditLogRepository::log((int) $user['id'], 'SIGNATORY_USER_ASSET_UPLOADED', 'user_signature_assets', $assetId, null, null, $kind);
        Flash::set('success', ucfirst(str_replace('_', ' ', $kind)) . ' uploaded.');
        header('Location: /signatories#sig-people');
    }

    public function deactivateUserAsset(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        if (\App\Helpers\RecordCheck::missing('user_signature_assets', $id, '/signatories', 'signature or seal')) {
            return;
        }
        $asset = SignatoryRepository::findUserAsset($id);
        if ($asset !== null && !\App\Services\FounderAssetGuard::canChangeUserImages(AuthService::currentUser(), (int) $asset['user_id'])) {
            Flash::set('error', \App\Services\FounderAssetGuard::OWN_ONLY_MESSAGE);
            header('Location: /signatories#sig-people');
            return;
        }
        SignatoryRepository::deactivateUserAsset($id);
        // External QA report N-08: this action never reached the audit
        // log, so it never notified anyone either.
        $user = AuthService::currentUser();
        AuditLogRepository::log($user ? (int) $user['id'] : null, 'SIGNATORY_USER_ASSET_DEACTIVATED', 'user_signature_assets', $id, null, null, null);
        Flash::set('success', 'Asset removed.');
        header('Location: /signatories#sig-people');
    }

    /** Thumbnail preview for one user's signature/designation-seal asset — same pattern as AssetController::preview(). */
    public function previewUserAsset(array $params): void
    {
        $asset = SignatoryRepository::findUserAsset((int) ($params['id'] ?? 0));
        if (!$asset || !is_file($asset['server_path'])) {
            http_response_code(404);
            return;
        }
        header('Content-Type: ' . ($asset['mime_type'] ?: 'application/octet-stream'));
        header('Cache-Control: private, max-age=60');
        readfile($asset['server_path']);
    }

    public function setGlobalDefault(array $params): void
    {
        $user = AuthService::currentUser();
        $userId = (int) ($_POST['user_id'] ?? 0);
        if ($userId <= 0) {
            Flash::set('error', 'Pick a signatory.');
            header('Location: /signatories#sig-default');
            return;
        }
        SignatoryRepository::setGlobalDefaultSignatory($userId, (int) $user['id']);
        Flash::set('success', 'Global default signatory updated.');
        header('Location: /signatories#sig-default');
    }

    public function setDocumentTypeDefault(array $params): void
    {
        $user = AuthService::currentUser();
        $documentTypeId = (int) ($params['id'] ?? 0);
        if (\App\Helpers\RecordCheck::missing('document_types', $documentTypeId, '/signatories', 'document type')) {
            return;
        }
        $userId = ($_POST['user_id'] ?? '') !== '' ? (int) $_POST['user_id'] : null;
        $useDesignationSeal = ($_POST['use_designation_seal'] ?? '0') === '1';

        SignatoryRepository::setDocumentTypeSignatory($documentTypeId, $userId, $useDesignationSeal, (int) $user['id']);
        Flash::set('success', 'Document-type signatory default updated.');
        header('Location: /signatories#sig-per-doc');
    }
}
