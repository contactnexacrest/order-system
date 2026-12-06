<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Config\Database;
use App\Helpers\Csrf;
use App\Helpers\Flash;
use App\Helpers\Router;
use App\Repositories\AssociateInvitationRepository;
use App\Repositories\AssociateRepository;
use App\Services\AssociateClientHelp;
use App\Services\AuthService;
use App\Services\PermissionService;
use App\Tests\Support\DbTestCase;

/**
 * D-483 (owner 4 Dec 2026, mockups approved): staff see every buyer link of an associate with the status he sees and his
 * question, Copy link (the same link), Change expiry (tomorrow to 90 days) and End this link now — reasons, audit, notice.
 * Node twin: tests/integration/associateStaffLinksD483.test.js.
 */
final class AssociateStaffLinksD483Test extends DbTestCase
{
    private static ?Router $router = null;
    private int $md;

    private static function router(): Router
    {
        if (self::$router === null) {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/__d483-routes-build__';
            ob_start();
            require dirname(__DIR__, 3) . '/public_html/index.php';
            ob_end_clean();
            restore_exception_handler();
            self::$router = $router;
        }
        return self::$router;
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::router();
        $this->md = $this->createTestUser('Managing Director');
        $_SESSION = ['_auth_user_id' => $this->md, '_session_version' => AuthService::sessionVersion() ?? 0];
    }

    protected function tearDown(): void
    {
        Flash::pull();
        $_SESSION = [];
        $_POST = [];
        http_response_code(200);
        parent::tearDown();
    }

    /** @return array{body: string, flash: ?string, type: ?string} */
    private function call(string $method, string $path, array $post = []): array
    {
        Flash::pull();
        $_POST = $method === 'POST' ? $post + ['_csrf' => Csrf::token()] : [];
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $path;
        http_response_code(200);
        PermissionService::resetCache();
        ob_start();
        try {
            self::router()->dispatch($method, $path);
        } finally {
            $body = (string) ob_get_clean();
        }
        $all = Flash::pull();
        $f = end($all) ?: [];
        return ['body' => $body, 'flash' => $f['message'] ?? null, 'type' => $f['type'] ?? null];
    }

    public function testStaffSeeHisLinksChangeTheExpiryAndEndALink(): void
    {
        $id = AssociateRepository::create(['name' => 'D483 Assoc ' . bin2hex(random_bytes(3)), 'based_in' => 'india', 'currency_code' => 'INR',
            'email' => 'd483-' . bin2hex(random_bytes(4)) . '@assoc.test', 'status' => 'active', 'portal_enabled' => 1], $this->md);
        $a = AssociateRepository::find($id);
        $one = AssociateInvitationRepository::createLink($id, 'Rotterdam Stone Trading BV', 'Netherlands', 'buyer@rotterdamstone.example');
        $two = AssociateInvitationRepository::createLink($id, 'Granit Import GmbH', 'Germany');
        AssociateClientHelp::ask($a, $one['id'], 'help', '');

        $page = $this->call('GET', '/associates/' . $id)['body'];
        self::assertStringContainsString('<div class="section" id="buyer-links" data-buyer-links>', $page);
        self::assertLessThan(strpos($page, 'id="clients"'), strpos($page, 'id="buyer-links"'), 'at the top of Clients & links');
        self::assertStringContainsString('(2 — 1 needs help)', $page);
        self::assertStringContainsString('&#9888; The associate asked: Please help with this client — ', $page);
        self::assertStringContainsString('data-copy="' . \App\Config\Env::get('APP_URL', '') . '/invite/' . $one['token'] . '">Copy link</button>', $page, 'the same link');
        self::assertStringContainsString('Link sent — not used yet', $page, 'the status he sees');
        self::assertStringContainsString('&#9993; <a href="mailto:buyer@rotterdamstone.example">buyer@rotterdamstone.example</a> <span class="muted">— given by the associate</span>', $page, 'D-485');

        // Change expiry: a date in range and a reason.
        $url = "/associates/{$id}/invitations/{$one['id']}/expiry";
        self::assertSame('Say why (10 to 300 characters).', $this->call('POST', $url, ['expires_on' => date('Y-m-d', strtotime('+40 days')), 'reason' => 'short'])['flash']);
        self::assertStringStartsWith('Choose a date from tomorrow to ', (string) $this->call('POST', $url, ['expires_on' => date('Y-m-d', strtotime('+91 days')), 'reason' => 'The buyer is travelling until next month'])['flash']);
        self::assertStringStartsWith('Choose a date from tomorrow to ', (string) $this->call('POST', $url, ['expires_on' => date('Y-m-d'), 'reason' => 'The buyer is travelling until next month'])['flash']);
        $new = date('Y-m-d', strtotime('+40 days'));
        $r = $this->call('POST', $url, ['expires_on' => $new, 'reason' => 'The buyer is travelling until next month']);
        self::assertSame(['success', 'The link for Rotterdam Stone Trading BV now works until ' . \App\Helpers\Dates::short($new) . '. The associate is told in their portal.'], [$r['type'], $r['flash']]);
        self::assertSame($new . ' 23:59:59', (string) AssociateInvitationRepository::find($one['id'])['expires_at']);
        $pdo = Database::connection();
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action_type = 'ASSOCIATE_LINK_EXPIRY_CHANGED' AND entity_id = {$one['id']}")->fetchColumn());
        self::assertStringContainsString('NexaCrest changed your link for Rotterdam Stone Trading BV: it now works until', (string) $pdo->query("SELECT message FROM associate_events WHERE associate_id = {$id} AND event = 'link_changed' AND is_notice = 1")->fetchColumn());

        // An expired link can be opened again.
        $pdo->exec("UPDATE associate_invitations SET status = 'expired', expires_at = NOW() - INTERVAL 1 DAY WHERE id = {$two['id']}");
        $this->call('POST', "/associates/{$id}/invitations/{$two['id']}/expiry", ['expires_on' => $new, 'reason' => 'The buyer asked for more time to register']);
        self::assertTrue(AssociateInvitationRepository::isUsable(AssociateInvitationRepository::find($two['id'])));

        // End this link now.
        $r = $this->call('POST', "/associates/{$id}/invitations/{$two['id']}/end", ['reason' => 'Sent to the wrong company']);
        self::assertSame('The link for Granit Import GmbH is ended — it no longer works. The associate is told in their portal.', $r['flash']);
        self::assertSame('cancelled', AssociateInvitationRepository::find($two['id'])['status']);
        self::assertSame('This link no longer works — nothing to end.', $this->call('POST', "/associates/{$id}/invitations/{$two['id']}/end", ['reason' => 'Sent to the wrong company'])['flash']);
        self::assertSame('This link was already used — nothing to change.', $this->call('POST', "/associates/{$id}/invitations/{$two['id']}/expiry", ['expires_on' => $new, 'reason' => 'The buyer asked for more time'])['flash']);
        self::assertStringContainsString('Used or ended — nothing to change', $this->call('GET', '/associates/' . $id)['body']);

        // Another associate's link: not found.
        $other = AssociateRepository::create(['name' => 'D483 Other ' . bin2hex(random_bytes(3)), 'based_in' => 'india', 'currency_code' => 'INR',
            'email' => 'd483o-' . bin2hex(random_bytes(4)) . '@assoc.test', 'status' => 'active', 'portal_enabled' => 1], $this->md);
        self::assertSame('Link not found.', $this->call('POST', "/associates/{$other}/invitations/{$one['id']}/end", ['reason' => 'Trying another associate link'])['flash']);
    }
}
