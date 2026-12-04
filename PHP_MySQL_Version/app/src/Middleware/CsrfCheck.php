<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Helpers\Csrf;
use App\Helpers\Router;
use App\Helpers\View;

final class CsrfCheck
{
    public static function verify(): callable
    {
        return function (array $params): bool {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                return true;
            }

            if (self::isLikelyOversizedUploadDrop()) {
                // External QA report L-34: this used to echo a bare,
                // unstyled line with no site navigation — a dead end for
                // whoever hit it. Rendered inside layout/bare (branding,
                // styling, no DB-backed nav — this chokepoint must stay
                // usable even if the DB itself is what's under strain)
                // with a same-origin Back link, same as every other
                // error page in this app.
                http_response_code(413);
                $maxLabel = ((string) ini_get('post_max_size')) !== ''
                    ? ((string) ini_get('post_max_size')) . 'B'
                    : 'the configured limit';
                View::render('errors/413', ['maxLabel' => $maxLabel, 'backUrl' => Router::safeRedirectBack(), 'wrapClass' => 'intake-wrap'], 'layout/bare');
                return false;
            }

            if (!Csrf::verify($_POST['_csrf'] ?? null)) {
                // 90-item backlog #25: this used to echo a bare, unstyled
                // "419 — Session expired" page with no navigation — a
                // dead end for a staff/client member whose session had
                // genuinely timed out while a form sat open, since the
                // suggested "refresh the page" just re-submits into the
                // same wall. Redirect to the right login screen instead,
                // same as every other session-expiry path (SessionAuth's
                // idle-timeout branch) already does.
                $requestPath = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/');
                $loginPath = str_starts_with($requestPath, '/client/') ? '/client/login' : (str_starts_with($requestPath, '/associate/') ? '/associate/login' : '/login');
                header('Location: ' . $loginPath);
                return false;
            }
            return true;
        };
    }

    /**
     * QA-5 UP-03: when a POST body exceeds php.ini's post_max_size, PHP
     * silently empties $_POST and $_FILES entirely before any application
     * code runs (and raises an E_WARNING nobody sees), rather than failing
     * just the offending file. CsrfCheck then saw no _csrf field and
     * reported the generic "419 — Session expired" — indistinguishable
     * from an actually-stale session, sending a staff member trying to
     * upload a large amendment/dispute document down the wrong
     * troubleshooting path entirely instead of telling them the real
     * problem. Detected by: a POST request with both $_POST and $_FILES
     * empty (the drop only clears these two — request headers survive) and
     * a declared Content-Length that actually exceeds post_max_size; a
     * genuinely empty form submission never has a Content-Length anywhere
     * near that size, so this can't misfire on a legitimate near-empty POST.
     */
    public static function isLikelyOversizedUploadDrop(): bool
    {
        if (!empty($_POST) || !empty($_FILES)) {
            return false;
        }
        $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($contentLength <= 0) {
            return false;
        }
        $postMaxSize = self::iniSizeToBytes((string) ini_get('post_max_size'));
        if ($postMaxSize <= 0) {
            return false; // 0 (or unset) means "no limit" in PHP's own semantics
        }
        return $contentLength > $postMaxSize;
    }

    /** Parses a php.ini shorthand size (e.g. "8M", "512K", "2G", "1024") into bytes. */
    public static function iniSizeToBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        $lastChar = strtolower($value[strlen($value) - 1]);
        $number = (int) $value;
        return match ($lastChar) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
