<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;
use App\Repositories\FileStoreRepository;

/**
 * Handles a real uploaded file (spec Section 3 / Section 14 "FILE UPLOADS":
 * type validation, size limits, UUID naming, outside web root). Validation
 * limits come from file_upload_contexts — never hardcoded per call site.
 *
 * Only two upload contexts are wired to an actual screen in this delivery:
 * amendment_signed_copy and dispute_document (Phase D scope). The others
 * seeded in file_upload_contexts (draft_bl, fumigation_cert, ...) are
 * reserved for a future phase's upload screens and this service works for
 * them unchanged whenever that's built — it has no idea what a "draft BL"
 * is, same judgment call as CompanySettingsRepository.
 */
final class FileUploadService
{
    /**
     * External QA report L-15 (UP-02): the stored mime_type came straight
     * from the browser's Content-Type header, so an HTML file renamed
     * "invoice.pdf" was stored and served back as text/html — mitigated
     * today only by the sitewide X-Content-Type-Options: nosniff header
     * plus Content-Disposition: attachment (Router::SECURITY_HEADERS /
     * FileStoreController), neither of which this service controls.
     * Rather than a full per-extension MIME matrix (risky: docx/xlsx are
     * zip-based and legitimately detect as application/zip depending on
     * the tool, eml/msg have no single canonical signature, so a wrong
     * entry would reject a real upload), this checks the file's own
     * first bytes for the handful of signatures that mean "this is
     * actually HTML or a script," which is never legitimate content
     * under ANY extension this app accepts (none of
     * file_upload_contexts' allowed_extensions is itself html/js/php) —
     * directly closing the exact attack this defect describes. A plain
     * string match on the leading bytes, not finfo's magic database, so
     * behavior is identical and deterministic on both the PHP and Node
     * stacks (see fileUploadService.js's matching sniffDangerousContent()).
     */
    // HNT-006 (QA 13 Nov 2026): an optional UTF-8 byte-order mark and plain ASCII white space
    // only, written out the same on both stacks (PHP's \s did not skip a BOM, Node's did).
    private const DANGEROUS_CONTENT_PATTERN = '/^(?:\xEF\xBB\xBF)?[\t\n\x0B\f\r ]*(<!doctype[\t\n\x0B\f\r ]+html|<html[\t\n\x0B\f\r >]|<head[\t\n\x0B\f\r >]|<body[\t\n\x0B\f\r >]|<script[\t\n\x0B\f\r >]|<\?php|<%)/i';

    /**
     * HNT-006: an image upload must really be that image — its first bytes carry the
     * format's signature ("magic bytes"). Extension => list of [offset, bytes] of which
     * one must match. The same table is in fileUploadService.js.
     */
    private const IMAGE_SIGNATURES = [
        'jpg' => [[0, "\xFF\xD8\xFF"]],
        'jpeg' => [[0, "\xFF\xD8\xFF"]],
        'png' => [[0, "\x89PNG\r\n\x1A\n"]],
        'gif' => [[0, 'GIF87a'], [0, 'GIF89a']],
        'webp' => [[8, 'WEBP']],
        'bmp' => [[0, 'BM']],
        'tif' => [[0, "II*\x00"], [0, "MM\x00*"]],
        'tiff' => [[0, "II*\x00"], [0, "MM\x00*"]],
        'heic' => [[4, 'ftyp']],
    ];

    /** HNT-006: true when an image extension's file does not start with that image format's signature. */
    public static function imageContentMismatch(string $head, string $extension): bool
    {
        $signatures = self::IMAGE_SIGNATURES[strtolower($extension)] ?? null;
        if ($signatures === null) {
            return false;
        }
        if (strtolower($extension) === 'webp' && strncmp($head, 'RIFF', 4) !== 0) {
            return true;
        }
        foreach ($signatures as [$offset, $bytes]) {
            if (substr($head, $offset, strlen($bytes)) === $bytes) {
                return false;
            }
        }
        return true;
    }

    /** @return bool true if the file's own leading bytes look like HTML/script content, regardless of what extension or Content-Type the browser claimed */
    private static function looksLikeDangerousContent(string $tmpName): bool
    {
        $head = @file_get_contents($tmpName, false, null, 0, 1024);
        if ($head === false || $head === '') {
            return false;
        }
        return (bool) preg_match(self::DANGEROUS_CONTENT_PATTERN, $head);
    }

    /**
     * @param string $formFieldName e.g. 'signed_copy' — the <input type="file" name="...">
     * @throws \RuntimeException on missing file, disallowed extension, or oversize
     */
    public static function handleUpload(
        string $formFieldName,
        string $contextKey,
        string $subPath,
        ?int $clientId,
        ?int $orderId,
        ?int $uploadedBy,
        ?string $originalFilenameOverride = null,
        ?string $receivedFrom = null,
        ?string $documentTypeLabel = null
    ): int {
        if (empty($_FILES[$formFieldName]) || $_FILES[$formFieldName]['error'] !== UPLOAD_ERR_OK) {
            throw new \RuntimeException(self::missingFileMessage($formFieldName));
        }
        $upload = $_FILES[$formFieldName];
        $originalName = $originalFilenameOverride ?? $upload['name'];

        return self::storeOne(
            $upload['tmp_name'],
            $upload['size'],
            $originalName,
            $upload['type'] ?? 'application/octet-stream',
            $contextKey,
            $subPath,
            $clientId,
            $orderId,
            $uploadedBy,
            $receivedFrom,
            $documentTypeLabel
        );
    }

    /**
     * Multiple files under one array-style field (`name="attachments[]"`),
     * e.g. the order progress chat's image/video attachments. Every file
     * must individually pass the same context validation as handleUpload();
     * an empty array (no files chosen) is fine and simply returns [].
     *
     * @return int[] file_store ids, in the same order as the uploaded files
     * @throws \RuntimeException on the first invalid file (nothing is left
     *         partially stored — the caller runs this before creating the
     *         parent row it would attach to)
     */
    public static function handleMultipleUploads(
        string $formFieldName,
        string $contextKey,
        string $subPath,
        ?int $clientId,
        ?int $orderId,
        ?int $uploadedBy,
        ?string $receivedFrom = null,
        ?string $documentTypeLabel = null
    ): array {
        if (empty($_FILES[$formFieldName]) || empty($_FILES[$formFieldName]['name'])) {
            return [];
        }
        $field = $_FILES[$formFieldName];
        // QA UI-016: a field posted without "[]" (one file, as Node's form named it) is taken
        // as a list of one, instead of being silently dropped.
        if (!is_array($field['name'])) {
            $field = array_map(static fn ($v): array => [$v], $field);
        }
        $count = count($field['name']);

        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            if ($field['error'][$i] === UPLOAD_ERR_NO_FILE) {
                continue; // an empty extra <input> slot, not a real selection
            }
            if ($field['error'][$i] !== UPLOAD_ERR_OK) {
                throw new \RuntimeException("Upload failed for \"{$field['name'][$i]}\".");
            }
            $ids[] = self::storeOne(
                $field['tmp_name'][$i],
                $field['size'][$i],
                $field['name'][$i],
                $field['type'][$i] ?? 'application/octet-stream',
                $contextKey,
                $subPath,
                $clientId,
                $orderId,
                $uploadedBy,
                $receivedFrom,
                $documentTypeLabel
            );
        }
        return $ids;
    }

    /**
     * Owner decision D-341: checks one uploaded file (a $_FILES-style entry with
     * name / tmp_name / size / error) against the upload context — empty, type,
     * size and content — without storing it, so a page that saves many things at
     * once can refuse before anything is saved.
     *
     * @throws \RuntimeException with the same message the upload itself would give
     */
    public static function checkUpload(array $upload, string $contextKey): void
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('No file was uploaded, or the upload failed.');
        }
        self::checkFile((string) $upload['tmp_name'], (int) $upload['size'], (string) $upload['name'], $contextKey);
    }

    /** Node multer's answer to a file sent under a field this form does not have (LIMIT_UNEXPECTED_FILE). */
    public const UNEXPECTED_FILE_MESSAGE = 'We could not accept that file, so nothing was saved. Please add the file with the "Choose file" button on this form and try again.';

    /**
     * QA Round 11, R11-N13: a file that came under another field name (not the form's own file box) gets the same
     * message as on Node, where multer refuses it; an empty file box keeps "No file was uploaded".
     */
    public static function missingFileMessage(string $formFieldName): string
    {
        foreach ($_FILES as $name => $f) {
            if ($name !== $formFieldName && is_array($f) && is_int($f['error'] ?? null) && $f['error'] !== UPLOAD_ERR_NO_FILE) {
                return self::UNEXPECTED_FILE_MESSAGE;
            }
        }
        return 'No file was uploaded, or the upload failed.';
    }

    /** D-341: the largest file the upload context accepts, in bytes (null when the context is unknown). */
    public static function maxBytes(string $contextKey): ?int
    {
        $context = self::findContext($contextKey);
        return $context ? (int) $context['max_size_bytes'] : null;
    }

    /** D-341: stores one $_FILES-style entry (checked again) and returns its file_store id. */
    public static function storeUpload(array $upload, string $contextKey, string $subPath, ?int $clientId, ?int $orderId, ?int $uploadedBy): int
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('No file was uploaded, or the upload failed.');
        }
        return self::storeOne((string) $upload['tmp_name'], (int) $upload['size'], (string) $upload['name'], (string) ($upload['type'] ?? 'application/octet-stream'), $contextKey, $subPath, $clientId, $orderId, $uploadedBy, null, null);
    }

    private static function checkFile(string $tmpName, int $size, string $originalName, string $contextKey): void
    {
        $context = self::findContext($contextKey);
        if (!$context) {
            throw new \RuntimeException("Unknown upload context: {$contextKey}");
        }
        if ($size === 0) {
            throw new \RuntimeException("File \"{$originalName}\" is empty — please choose a valid file.");
        }
        $extension = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
        $allowed = array_map('trim', explode(',', strtolower($context['allowed_extensions'])));
        if (!in_array($extension, $allowed, true)) {
            throw new \RuntimeException("File type .{$extension} is not allowed for this upload (allowed: {$context['allowed_extensions']}).");
        }
        if ($size > (int) $context['max_size_bytes']) {
            $maxMb = round(((int) $context['max_size_bytes']) / 1048576, 1);
            throw new \RuntimeException("File \"{$originalName}\" is too large — maximum is {$maxMb} MB for this upload.");
        }
        if (self::looksLikeDangerousContent($tmpName) || self::imageContentMismatch((string) @file_get_contents($tmpName, false, null, 0, 64), $extension)) {
            throw new \RuntimeException("File \"{$originalName}\" was rejected: its content does not match a safe file type for a .{$extension} upload.");
        }
    }

    private static function storeOne(
        string $tmpName,
        int $size,
        string $originalName,
        string $mimeType,
        string $contextKey,
        string $subPath,
        ?int $clientId,
        ?int $orderId,
        ?int $uploadedBy,
        ?string $receivedFrom,
        ?string $documentTypeLabel
    ): int {
        $context = self::findContext($contextKey);
        if (!$context) {
            throw new \RuntimeException("Unknown upload context: {$contextKey}");
        }

        // External QA report R-10: a 0-byte file was accepted as the
        // buyer's signed PO (Buyer Action Link upload) — and anywhere
        // else via this same shared service, since size was only ever
        // checked against the upper bound below, never a lower one.
        if ($size === 0) {
            throw new \RuntimeException("File \"{$originalName}\" is empty — please choose a valid file.");
        }

        $extension = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
        $allowed = array_map('trim', explode(',', strtolower($context['allowed_extensions'])));
        if (!in_array($extension, $allowed, true)) {
            throw new \RuntimeException("File type .{$extension} is not allowed for this upload (allowed: {$context['allowed_extensions']}).");
        }

        if ($size > (int) $context['max_size_bytes']) {
            $maxMb = round(((int) $context['max_size_bytes']) / 1048576, 1);
            throw new \RuntimeException("File \"{$originalName}\" is too large — maximum is {$maxMb} MB for this upload.");
        }

        if (self::looksLikeDangerousContent($tmpName) || self::imageContentMismatch((string) @file_get_contents($tmpName, false, null, 0, 64), $extension)) {
            throw new \RuntimeException("File \"{$originalName}\" was rejected: its content does not match a safe file type for a .{$extension} upload.");
        }

        $storageBase = rtrim(Env::storageBasePath(), '/');
        $targetDir = "{$storageBase}/{$subPath}";
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $uuidFilename = bin2hex(random_bytes(16)) . '.' . $extension;
        $targetPath = "{$targetDir}/{$uuidFilename}";

        if (!move_uploaded_file($tmpName, $targetPath)) {
            throw new \RuntimeException('Failed to move the uploaded file into storage.');
        }

        return FileStoreRepository::insertReceived(
            $clientId,
            $orderId,
            $targetPath,
            $uuidFilename,
            $originalName,
            (int) filesize($targetPath),
            $mimeType,
            $uploadedBy,
            $receivedFrom,
            $documentTypeLabel
        );
    }

    private static function findContext(string $contextKey): ?array
    {
        $stmt = \App\Config\Database::connection()->prepare(
            'SELECT * FROM file_upload_contexts WHERE context_key = :key'
        );
        $stmt->execute(['key' => $contextKey]);
        return $stmt->fetch() ?: null;
    }

    /** Same sanitization DocumentGenerationService uses for its own storage folder names — kept in sync so every caller building a storage subPath does it identically. */
    public static function sanitizePathSegment(string $value): string
    {
        return preg_replace('/[^A-Za-z0-9_-]+/', '-', $value) ?? 'x';
    }
}
