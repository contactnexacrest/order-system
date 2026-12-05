<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controllers\ClientController;
use App\Tests\Support\DbTestCase;

/**
 * Owner decision D-409 (23 Nov 2026): every client card on the Clients page has a "+ New Order" link
 * (the same link as "+ New Order for this client" on the client page), shown only to people who may
 * create orders. Twin: tests/integration/clientCardNewOrderLinkD409.test.js.
 */
final class ClientCardNewOrderLinkD409Test extends DbTestCase
{
    private function renderIndex(?int $clientId = null): string
    {
        // App audit 5 Dec 2026: the list is paged (30 a page) — find the client by its Buyer Inquiry Ref.
        $_GET = $clientId !== null ? ['q' => (string) \App\Repositories\ClientRepository::find($clientId)['client_unique_number']] : [];
        ob_start();
        (new ClientController())->index([]);
        return (string) ob_get_clean();
    }

    public function testTheCardCarriesANewOrderLinkForThatClient(): void
    {
        $clientId = $this->createTestClient();
        $_SESSION['_auth_user_id'] = $this->createTestUser('Export Executive');

        $html = $this->renderIndex($clientId);

        self::assertStringContainsString('<a class="btn-sm btn-secondary" href="/orders/create?client_id=' . $clientId . '" data-testid="client-card-new-order">+ New order</a>', $html);
    }

    public function testAReadOnlyUserSeesNoNewOrderLink(): void
    {
        $this->createTestClient();
        $_SESSION['_auth_user_id'] = $this->createTestUser('Viewer / Auditor');

        self::assertStringNotContainsString('client-card-new-order', $this->renderIndex());
    }
}
