<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\FieldValidator;
use App\Helpers\Flash;
use App\Helpers\ReasonValidator;
use App\Helpers\View;
use App\Repositories\AdminOverrideRepository;
use App\Repositories\AuditLogRepository;
use App\Repositories\ClientLoginRepository;
use App\Repositories\ClientRepository;
use App\Repositories\CompanySettingsRepository;
use App\Repositories\FileStoreRepository;
use App\Repositories\LookupRepository;
use App\Repositories\OrderRepository;
use App\Services\AuthService;
use App\Services\ClientPortalService;
use App\Services\FileUploadService;
use App\Services\ReferenceNumberService;
use App\Services\SuperAdminService;
use App\Services\TestModeService;

final class ClientController
{
    /** App audit 5 Dec 2026 (mockup a04): 30 clients per page. */
    private const CLIENTS_PER_PAGE = 30;

    public function index(array $params): void
    {
        // Owner decision D-394: All · Clients · Prospects. Owner 5 Dec 2026 ("approve 3"): shown as one D-472 link-tab
        // bar "All (n) · Clients (n) · Prospects (n) · Deactivated (n)" — every count follows the Find box.
        // App audit 5 Dec 2026 (mockup a04): Find (name, ref, country, e-mail), 30 per page.
        $search = self::clientSearch();
        $all = self::searchClients(ClientRepository::all(), $search);
        $show = (string) ($_GET['show'] ?? 'all');
        if (!in_array($show, ['all', 'clients', 'prospects'], true)) {
            $show = 'all';
        }
        $prospects = array_values(array_filter($all, static fn (array $c): bool => (int) ($c['is_prospect'] ?? 0) === 1));
        $clients = match ($show) {
            'prospects' => $prospects,
            'clients' => array_values(array_filter($all, static fn (array $c): bool => (int) ($c['is_prospect'] ?? 0) !== 1)),
            default => $all,
        };
        $total = count($clients);
        $totalPages = max(1, (int) ceil($total / self::CLIENTS_PER_PAGE));
        $page = max(1, min($totalPages, (int) ($_GET['page'] ?? 1)));
        View::render('clients/index', [
            'clients' => array_slice($clients, ($page - 1) * self::CLIENTS_PER_PAGE, self::CLIENTS_PER_PAGE),
            'show' => $show,
            'search' => $search,
            'page' => $page,
            'totalPages' => $totalPages,
            'total' => $total,
            'perPage' => self::CLIENTS_PER_PAGE,
            'tabCounts' => self::listTabCounts($all, count(self::searchClients(ClientRepository::allInactive(), $search))),
        ], 'layout/base');
    }

    public function inactiveIndex(array $params): void
    {
        $search = self::clientSearch();
        $inactive = self::searchClients(ClientRepository::allInactive(), $search);
        View::render('clients/inactive', [
            'clients' => $inactive,
            'search' => $search,
            'tabCounts' => self::listTabCounts(self::searchClients(ClientRepository::all(), $search), count($inactive)),
        ], 'layout/base');
    }

    /**
     * Owner 5 Dec 2026 ("approve 3"): the counts of the Clients tab bar — All / Clients / Prospects (active records)
     * and Deactivated — all after the Find box. @param list<array<string,mixed>> $active @return array<string,int>
     */
    private static function listTabCounts(array $active, int $inactive): array
    {
        $prospects = count(array_filter($active, static fn (array $c): bool => (int) ($c['is_prospect'] ?? 0) === 1));
        return ['all' => count($active), 'clients' => count($active) - $prospects, 'prospects' => $prospects, 'inactive' => $inactive];
    }

    private static function clientSearch(): string
    {
        return mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
    }

    /**
     * App audit 5 Dec 2026 (mockup a04): the Clients Find box — company name, Buyer Inquiry Ref, contact, country and
     * (only for someone who may see the full e-mail) the e-mail.
     * @param list<array<string,mixed>> $rows @return list<array<string,mixed>>
     */
    public static function searchClients(array $rows, string $search): array
    {
        $needle = mb_strtolower(trim($search));
        if ($needle === '') {
            return $rows;
        }
        $u = AuthService::currentUser();
        $fullEmail = $u && \App\Services\PermissionService::can((int) $u['id'], $u['role_id'] !== null ? (int) $u['role_id'] : null, 'view_client_email_full');
        return array_values(array_filter($rows, static function (array $c) use ($needle, $fullEmail): bool {
            $fields = [$c['company_legal_name'] ?? '', $c['client_unique_number'] ?? '', $c['contact_person'] ?? '', $c['country_of_destination'] ?? '', $c['billing_country'] ?? ''];
            if ($fullEmail) {
                $fields[] = $c['email'] ?? '';
            }
            foreach ($fields as $f) {
                if ($f !== null && $f !== '' && str_contains(mb_strtolower((string) $f), $needle)) {
                    return true;
                }
            }
            return false;
        }));
    }

    public function create(array $params): void
    {
        // Batch 3 #4 — if this page is being shown again after a validation failure on submit,
        // re-populate the form from what was typed rather than making the user retype everything.
        View::render('clients/create', [
            'old' => Flash::pullOld(),
            'cooTypes' => LookupRepository::dropdownOptions('coo_type'),
        ], 'layout/base');
    }

    public function store(array $params): void
    {
        $user = AuthService::currentUser();

        $companyLegalName = trim((string) ($_POST['company_legal_name'] ?? ''));
        $billingAddress = self::composedBillingAddress();
        // Owner decision D-394: "Quick quote" — a prospect needs only the company name, e-mail and country of destination.
        $isProspect = \App\Services\ProspectService::requested($_POST);
        if ($isProspect) {
            if ($error = \App\Services\ProspectService::createError($_POST)) {
                Flash::set('error', $error);
                Flash::setOld($_POST);
                header('Location: /clients/create');
                return;
            }
            $billingAddress ??= \App\Services\ProspectService::partialBillingAddress($_POST);
        }

        if ($companyLegalName === '' || $billingAddress === null) {
            Flash::set('error', self::REQUIRED_MESSAGE);
            Flash::setOld($_POST);
            header('Location: /clients/create');
            return;
        }

        if ($countryError = self::countryError()) {
            Flash::set('error', $countryError);
            Flash::setOld($_POST);
            header('Location: /clients/create');
            return;
        }
        $data = self::collectClientFields($companyLegalName, $billingAddress);
        if ($emailError = self::clientEmailError($data)) {
            Flash::set('error', $emailError);
            Flash::setOld($_POST);
            header('Location: /clients/create');
            return;
        }
        if ($other = ClientRepository::findOtherWithEmail($data['email'] ?? null)) {
            Flash::set('error', ClientRepository::duplicateEmailMessage((string) $data['email'], $other));
            Flash::setOld($_POST);
            header('Location: /clients/create');
            return;
        }
        $clientUniqueNumber = ReferenceNumberService::generateClientUniqueNumber();
        $clientId = ClientRepository::create($data, (int) $user['id'], $clientUniqueNumber);
        if (TestModeService::isEnabled()) {
            ClientRepository::markTest($clientId);
        }
        // External QA report L-23: client creation was never audit-logged.
        AuditLogRepository::log((int) $user['id'], 'CLIENT_CREATED', 'clients', $clientId, 'company_legal_name', null, $companyLegalName);
        // D-394: a "prospect" whose details are all there anyway is an ordinary client.
        if ($isProspect && !\App\Services\ProspectService::hasRequiredDetails($data)) {
            $expires = \App\Services\ProspectService::markNew($clientId, (int) $user['id']);
            Flash::set('success', "Prospect created — Buyer Inquiry Ref {$clientUniqueNumber}. Its quotation expires on " . \App\Helpers\Dates::short($expires) . ' unless an order goes ahead; fill in the details any time.');
            header("Location: /clients/{$clientId}");
            return;
        }

        Flash::set('success', "Client created — Buyer Inquiry Ref {$clientUniqueNumber}.");
        header("Location: /clients/{$clientId}");
    }

    /**
     * 90-item backlog Phase 6: "Duplicate" a client — re-onboard a
     * near-identical but genuinely distinct entity (a sister company, a
     * corrected re-entry) under a brand-new Buyer Inquiry Ref, never the
     * source's own. Pre-fills the ordinary New Client form from the
     * source client's current field values; duplicateStore() below
     * refuses to save unless at least one of those values was actually
     * changed, since an exact duplicate serves no purpose the original
     * record doesn't already serve.
     */
    public function duplicateForm(array $params): void
    {
        $source = ClientRepository::find((int) $params['id']);
        if (!$source) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }

        View::render('clients/create', [
            'old' => Flash::pullOld() ?: $source,
            'cooTypes' => LookupRepository::dropdownOptions('coo_type'),
            'duplicateOf' => $source,
        ], 'layout/base');
    }

    public function duplicateStore(array $params): void
    {
        $source = ClientRepository::find((int) $params['id']);
        if (!$source) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }
        $user = AuthService::currentUser();

        $companyLegalName = trim((string) ($_POST['company_legal_name'] ?? ''));
        $billingAddress = self::composedBillingAddress();

        if ($companyLegalName === '' || $billingAddress === null) {
            Flash::set('error', self::REQUIRED_MESSAGE);
            Flash::setOld($_POST);
            header("Location: /clients/{$source['id']}/duplicate");
            return;
        }

        if ($countryError = self::countryError((string) ($source['country_of_destination'] ?? ''))) {
            Flash::set('error', $countryError);
            Flash::setOld($_POST);
            header("Location: /clients/{$source['id']}/duplicate");
            return;
        }
        $data = self::collectClientFields($companyLegalName, $billingAddress);

        if (self::isIdenticalToSource($data, $source)) {
            Flash::set('error', 'Change at least one detail before saving a duplicate — if nothing is different, there is no need for a new client record.');
            Flash::setOld($_POST);
            header("Location: /clients/{$source['id']}/duplicate");
            return;
        }

        if ($emailError = self::clientEmailError($data)) {
            Flash::set('error', $emailError);
            Flash::setOld($_POST);
            header("Location: /clients/{$source['id']}/duplicate");
            return;
        }
        if ($other = ClientRepository::findOtherWithEmail($data['email'] ?? null)) {
            Flash::set('error', ClientRepository::duplicateEmailMessage((string) $data['email'], $other));
            Flash::setOld($_POST);
            header("Location: /clients/{$source['id']}/duplicate");
            return;
        }

        $clientUniqueNumber = ReferenceNumberService::generateClientUniqueNumber();
        $clientId = ClientRepository::create($data, (int) $user['id'], $clientUniqueNumber);
        ClientRepository::markDuplicateOf($clientId, (int) $source['id']);
        if (TestModeService::isEnabled()) {
            ClientRepository::markTest($clientId);
        }
        AuditLogRepository::log((int) $user['id'], 'CLIENT_DUPLICATED', 'clients', $clientId, 'duplicate_of_client_id', null, (string) $source['id']);

        Flash::set('success', "Client created as a duplicate of \"{$source['company_legal_name']}\" — Buyer Inquiry Ref {$clientUniqueNumber}.");
        header("Location: /clients/{$clientId}");
    }

    /**
     * D-441 (2 Dec 2026): the country of destination is required and chosen from the one country list (it decides the
     * destination market). A value already on the client from before (free text) may stay as it is on an edit.
     */
    private static function countryError(?string $current = null): ?string
    {
        $c = trim((string) ($_POST['country_of_destination'] ?? ''));
        if ($c === '') {
            return 'Country of Destination is required — choose it from the list (it decides the destination market, D-441).';
        }
        if (!in_array($c, \App\Helpers\CountryList::names(), true) && $c !== (string) $current) {
            return 'Choose the Country of Destination from the list.';
        }
        return null;
    }

    /** D-346: shown when the company name or a required billing-address part is missing. */
    public const REQUIRED_MESSAGE = 'Company legal name, Billing Address Line 1, City / Town and Billing Country are required.';

    /**
     * Owner decision D-346 (12 Nov 2026): the single "Billing Address" box is
     * gone — clients.billing_address is composed from the structured parts by
     * the shared ClientAddress::compose(). Null when Line 1, City / Town or
     * Billing Country is missing (all three are required).
     */
    private static function composedBillingAddress(): ?string
    {
        $part = static fn (string $key): string => trim((string) ($_POST[$key] ?? ''));
        if ($part('billing_address_line1') === '' || $part('billing_city') === '' || $part('billing_country') === '') {
            return null;
        }
        return \App\Helpers\ClientAddress::compose(
            $part('billing_address_line1'),
            $part('billing_address_line2'),
            $part('billing_city'),
            $part('billing_postcode'),
            $part('billing_country')
        );
    }

    /** @return array<string,mixed> every field store()/duplicateStore() can set, shared so both build it identically. */
    /** QA Round 5, R5-28: the server refuses a malformed e-mail the browser would have stopped. */
    private static function clientEmailError(array $data): ?string
    {
        foreach (['email' => 'Email', 'consignee_email' => 'Consignee email', 'notify_party_email' => 'Notify party email'] as $field => $label) {
            if ($error = FieldValidator::email((string) ($data[$field] ?? ''), $label)) {
                return $error;
            }
        }
        return null;
    }

    private static function collectClientFields(string $companyLegalName, string $billingAddress): array
    {
        return array_merge([
            'company_legal_name'    => $companyLegalName,
            'billing_address'       => $billingAddress,
            'vat_eori_tax_no'       => trim((string) ($_POST['vat_eori_tax_no'] ?? '')) ?: null,
            'contact_person'        => trim((string) ($_POST['contact_person'] ?? '')) ?: null,
            'email'                 => trim((string) ($_POST['email'] ?? '')) ?: null,
            'phone'                 => trim((string) ($_POST['phone'] ?? '')) ?: null,
            'country_of_destination' => trim((string) ($_POST['country_of_destination'] ?? '')) ?: null,
            'coo_type'              => LookupRepository::sanitizeOption('coo_type', trim((string) ($_POST['coo_type'] ?? ''))) ?: 'To Be Confirmed',
        ], self::collectPartyFields());
    }

    /** True only if every field in $data (that also exists on $source) matches $source's current value — loose/string comparison so null vs. '' never counts as a difference. */
    private static function isIdenticalToSource(array $data, array $source): bool
    {
        foreach ($data as $key => $value) {
            if (!array_key_exists($key, $source)) {
                continue;
            }
            $a = $value === null ? '' : (string) $value;
            $b = $source[$key] === null ? '' : (string) $source[$key];
            if ($a !== $b) {
                return false;
            }
        }
        return true;
    }

    public function show(array $params): void
    {
        $client = ClientRepository::find((int) $params['id']);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }
        // QA Round 6, R6-N01: only the orders this user may open.
        $orders = \App\Services\OrderAccessService::visibleRows(OrderRepository::forClient((int) $client['id']), 'id');
        $additionalDocuments = FileStoreRepository::additionalDocumentsForClient((int) $client['id']);
        View::render('clients/show', [
            'client' => $client,
            'orders' => $orders,
            'additionalDocuments' => $additionalDocuments,
            'duplicateOfClient' => $client['duplicate_of_client_id'] ? ClientRepository::find((int) $client['duplicate_of_client_id']) : null,
            'duplicatedInto' => ClientRepository::findDuplicatesOf((int) $client['id']),
            'clientLogin' => ClientLoginRepository::findByClientId((int) $client['id']),
            // Owner decision D-394: the prospect box names its quotation order.
            'prospectOrder' => (int) ($client['is_prospect'] ?? 0) === 1 ? \App\Services\ProspectService::quotationOrder((int) $client['id']) : null,
        ], 'layout/base');
    }

    public function editForm(array $params): void
    {
        $client = ClientRepository::find((int) $params['id']);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }
        $user = AuthService::currentUser();
        View::render('clients/edit', [
            'client' => $client,
            'editFingerprint' => \App\Helpers\EditFingerprint::of($client, self::editFields()),
            'isSuperAdmin' => SuperAdminService::isEffective((int) $user['id']),
            'cooTypes' => LookupRepository::dropdownOptions('coo_type'),
        ], 'layout/base');
    }

    /**
     * Every field except client_unique_number, which stays behind the
     * separate reason-required override below (Spec Section 13 names it
     * explicitly as admin-only, logged with old/new value — general edit
     * shouldn't quietly bypass that).
     */
    public function update(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }

        $companyLegalName = trim((string) ($_POST['company_legal_name'] ?? ''));
        $billingAddress = self::composedBillingAddress();
        // Owner decision D-394: a prospect may be saved with only the prospect's required details.
        if ((int) ($client['is_prospect'] ?? 0) === 1 && \App\Services\ProspectService::requested($_POST)) {
            if ($error = \App\Services\ProspectService::createError($_POST)) {
                Flash::set('error', $error);
                header("Location: /clients/{$clientId}/edit");
                return;
            }
            $billingAddress ??= \App\Services\ProspectService::partialBillingAddress($_POST);
        }
        if ($companyLegalName === '' || $billingAddress === null) {
            Flash::set('error', self::REQUIRED_MESSAGE);
            header("Location: /clients/{$clientId}/edit");
            return;
        }

        $user = AuthService::currentUser();
        if ((int) $client['is_data_locked'] === 1) {
            // Locked forever once consented to (PI-details) or advance-in-motion
            // (Record Advance Remittance) — see docs/schema.sql Section AC. The
            // one narrow escape hatch: a Super Admin fixing their own or
            // another staff member's data-entry mistake, never a client-
            // requested change, mandatory reason, fully audit-logged.
            $isOverride = !empty($_POST['override_lock']) && SuperAdminService::isEffective((int) $user['id']);
            if (!$isOverride) {
                Flash::set('error', 'This client\'s details are locked and can never be edited — create a new client record instead. (A Super Admin can override this only to fix a genuine staff data-entry error, never a client-requested change.)');
                header("Location: /clients/{$clientId}/edit");
                return;
            }
            $overrideReason = trim((string) ($_POST['override_reason'] ?? ''));
            $reasonError = ReasonValidator::check($overrideReason);
            if ($reasonError !== null) {
                Flash::set('error', $reasonError);
                header("Location: /clients/{$clientId}/edit");
                return;
            }
        }

        if ($countryError = self::countryError((string) ($client['country_of_destination'] ?? ''))) {
            Flash::set('error', $countryError);
            Flash::setOld($_POST);
            header("Location: /clients/{$clientId}/edit");
            return;
        }
        $data = array_merge([
            'company_legal_name'    => $companyLegalName,
            'billing_address'       => $billingAddress,
            'vat_eori_tax_no'       => trim((string) ($_POST['vat_eori_tax_no'] ?? '')) ?: null,
            'contact_person'        => trim((string) ($_POST['contact_person'] ?? '')) ?: null,
            'email'                 => trim((string) ($_POST['email'] ?? '')) ?: null,
            'phone'                 => trim((string) ($_POST['phone'] ?? '')) ?: null,
            'country_of_destination' => trim((string) ($_POST['country_of_destination'] ?? '')) ?: null,
            'coo_type'              => LookupRepository::sanitizeOption('coo_type', trim((string) ($_POST['coo_type'] ?? ''))) ?: null,
        ], self::collectPartyFields());

        if ($emailError = self::clientEmailError($data)) {
            Flash::set('error', $emailError);
            header("Location: /clients/{$clientId}/edit");
            return;
        }
        // QA Round 6, R6-N27: someone else saved this client since the form was opened.
        if ($conflict = \App\Helpers\EditFingerprint::conflict($client, self::editFields(), 'clients', $clientId, 'client')) {
            Flash::set('error', $conflict);
            header("Location: /clients/{$clientId}/edit");
            return;
        }
        if ($other = ClientRepository::findOtherWithEmail($data['email'] ?? null, $clientId)) {
            Flash::set('error', ClientRepository::duplicateEmailMessage((string) $data['email'], $other));
            header("Location: /clients/{$clientId}/edit");
            return;
        }

        $changes = array_filter(
            array_map(
                static fn(string $field) => [$field, $client[$field] ?? null, $data[$field] ?? null],
                array_keys($data)
            ),
            static fn(array $c): bool => (string) ($c[1] ?? '') !== (string) ($c[2] ?? '')
        );

        ClientRepository::update($clientId, $data);

        foreach ($changes as [$field, $oldVal, $newVal]) {
            AuditLogRepository::log(
                (int) $user['id'],
                'CLIENT_UPDATED',
                'clients',
                $clientId,
                $field,
                $oldVal !== null ? (string) $oldVal : null,
                $newVal !== null ? (string) $newVal : null,
                (int) $client['is_data_locked'] === 1 ? trim((string) ($_POST['override_reason'] ?? '')) : null
            );
        }
        if ((int) $client['is_data_locked'] === 1) {
            AuditLogRepository::log((int) $user['id'], 'CLIENT_LOCK_OVERRIDDEN', 'clients', $clientId, null, null, null, trim((string) ($_POST['override_reason'] ?? '')));
        }

        // Owner decision D-337 (12 Nov 2026): running orders of this client with nothing
        // issued yet take the new details at once; a waiting request whose details
        // changed again lapses.
        $refresh = \App\Services\BuyerDetailsRefreshService::afterClientSaved($clientId, (int) $user['id'], 'client edit');

        // Owner decision D-394: every normally required detail filled in — no longer a prospect.
        $confirmed = '';
        if ((int) ($client['is_prospect'] ?? 0) === 1 && \App\Services\ProspectService::hasRequiredDetails($data)) {
            \App\Services\ProspectService::confirm($clientId, (int) $user['id'], 'Every required detail filled in on Edit client.');
            $confirmed = ' Every required detail is filled in, so it is no longer a prospect and never expires on its own.';
        }

        Flash::set('success', "{$companyLegalName} updated." . $confirmed . \App\Services\BuyerDetailsRefreshService::flashText($refresh));
        header("Location: /clients/{$clientId}");
    }

    /**
     * Billing address line fields, plus the Consignee/Notify Party "Same
     * as" blocks: each one's own fields are read from $_POST only when its
     * checkbox is off, since the checked state leaves them disabled client-
     * side (so the browser never submits them) — this keeps a stale,
     * previously-typed value from silently overwriting a flip back to
     * same-as-buyer/consignee from this same request.
     */
    /**
     * QA Round 6, R6-N27: the columns the client edit form saves (its edit
     * fingerprint) — the same keys update() builds $data from.
     *
     * @return list<string>
     */
    public static function editFields(): array
    {
        $post = $_POST;
        $_POST = [];
        try {
            $party = array_keys(self::collectPartyFields());
        } finally {
            $_POST = $post;
        }
        return array_merge(['company_legal_name', 'billing_address', 'vat_eori_tax_no', 'contact_person', 'email', 'phone', 'country_of_destination', 'coo_type'], $party);
    }

    private static function collectPartyFields(): array
    {
        $consigneeSameAsBuyer = !empty($_POST['consignee_same_as_buyer']);
        $notifySameAsConsignee = !empty($_POST['notify_party_same_as_consignee']);

        $fields = [
            'billing_address_line1'          => trim((string) ($_POST['billing_address_line1'] ?? '')) ?: null,
            'billing_address_line2'          => trim((string) ($_POST['billing_address_line2'] ?? '')) ?: null,
            'billing_city'                   => trim((string) ($_POST['billing_city'] ?? '')) ?: null,
            'billing_postcode'               => trim((string) ($_POST['billing_postcode'] ?? '')) ?: null,
            'billing_country'                => trim((string) ($_POST['billing_country'] ?? '')) ?: null,
            'consignee_same_as_buyer'        => $consigneeSameAsBuyer ? 1 : 0,
            'notify_party_same_as_consignee' => $notifySameAsConsignee ? 1 : 0,
        ];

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

        if ($notifySameAsConsignee) {
            $fields['notify_party'] = null;
            $fields['notify_party_address_line1'] = null;
            $fields['notify_party_address_line2'] = null;
            $fields['notify_party_city'] = null;
            $fields['notify_party_postcode'] = null;
            $fields['notify_party_country'] = null;
            $fields['notify_party_contact_person'] = null;
            $fields['notify_party_phone'] = null;
            $fields['notify_party_email'] = null;
        } else {
            $fields['notify_party'] = trim((string) ($_POST['notify_party'] ?? '')) ?: null;
            $fields['notify_party_address_line1'] = trim((string) ($_POST['notify_party_address_line1'] ?? '')) ?: null;
            $fields['notify_party_address_line2'] = trim((string) ($_POST['notify_party_address_line2'] ?? '')) ?: null;
            $fields['notify_party_city'] = trim((string) ($_POST['notify_party_city'] ?? '')) ?: null;
            $fields['notify_party_postcode'] = trim((string) ($_POST['notify_party_postcode'] ?? '')) ?: null;
            $fields['notify_party_country'] = trim((string) ($_POST['notify_party_country'] ?? '')) ?: null;
            $fields['notify_party_contact_person'] = trim((string) ($_POST['notify_party_contact_person'] ?? '')) ?: null;
            $fields['notify_party_phone'] = trim((string) ($_POST['notify_party_phone'] ?? '')) ?: null;
            $fields['notify_party_email'] = trim((string) ($_POST['notify_party_email'] ?? '')) ?: null;
        }

        return $fields;
    }

    /**
     * Batch 3 #12 — deliberately its own endpoint, bypassing is_data_locked
     * entirely: a client-level agreement T&C footer is a staff-authored
     * annotation of an externally-negotiated term, not a client-submitted
     * identity detail, so it must stay editable at any time, lock or no lock.
     */
    public function updateAgreementFooter(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }

        $user = AuthService::currentUser();
        $oldText = $client['agreement_footer_text'] ?? null;
        $newText = trim((string) ($_POST['agreement_footer_text'] ?? '')) ?: null;

        ClientRepository::updateAgreementFooterText($clientId, $newText);

        if ((string) ($oldText ?? '') !== (string) ($newText ?? '')) {
            AuditLogRepository::log(
                (int) $user['id'],
                'CLIENT_UPDATED',
                'clients',
                $clientId,
                'agreement_footer_text',
                $oldText,
                $newText
            );
        }

        Flash::set('success', 'Agreement T&C footer updated.');
        header("Location: /clients/{$clientId}#client-documents"); // App audit 5 Dec 2026: back to the Documents & agreements tab
    }

    /**
     * Item 2 — the actual signed-agreement file, with an expiry date so
     * downstream orders know how long the footer text above should keep
     * printing. Uploading always starts the agreement fresh: force_expired
     * is cleared regardless of its previous state.
     */
    public function uploadAgreement(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }

        $expiryDate = trim((string) ($_POST['agreement_expiry_date'] ?? '')) ?: null;

        try {
            $fileId = FileUploadService::handleUpload(
                'agreement_file',
                'client_agreement_file',
                'clients/' . FileUploadService::sanitizePathSegment((string) $client['client_unique_number']) . '/agreement',
                $clientId,
                null,
                (int) AuthService::currentUser()['id']
            );
            $file = FileStoreRepository::find($fileId);
            ClientRepository::setAgreementFile($clientId, $file['server_path'], $file['original_filename'], $expiryDate);
            AuditLogRepository::log((int) AuthService::currentUser()['id'], 'CLIENT_AGREEMENT_FILE_UPLOADED', 'clients', $clientId, 'agreement_file_original_name', null, $file['original_filename']);
            Flash::set('success', 'Agreement file uploaded.');
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
        }
        header("Location: /clients/{$clientId}#client-documents"); // App audit 5 Dec 2026: back to the Documents & agreements tab
    }

    /**
     * Manually ends an agreement immediately, regardless of its expiry
     * date — e.g. the client breached a term and staff don't want to wait
     * for the natural expiry.
     */
    public function forceExpireAgreement(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }

        ClientRepository::setAgreementForceExpired($clientId, true);
        AuditLogRepository::log((int) AuthService::currentUser()['id'], 'CLIENT_AGREEMENT_FORCE_EXPIRED', 'clients', $clientId, 'agreement_force_expired', '0', '1');
        Flash::set('success', 'Agreement force-expired. The footer will stop printing on new documents immediately.');
        header("Location: /clients/{$clientId}#client-documents"); // App audit 5 Dec 2026: back to the Documents & agreements tab
    }

    /**
     * Resets the expiry date (and, optionally, the file) and clears
     * force_expired. The UI only shows this button within 30 days of the
     * current expiry date or after it's passed (see clients/show.php) —
     * that's a staff workflow nudge, not a security gate, so nothing here
     * enforces it server-side.
     */
    public function renewAgreement(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }

        $expiryDate = trim((string) ($_POST['agreement_expiry_date'] ?? '')) ?: null;

        try {
            if (!empty($_FILES['agreement_file']['name'])) {
                $fileId = FileUploadService::handleUpload(
                    'agreement_file',
                    'client_agreement_file',
                    'clients/' . FileUploadService::sanitizePathSegment((string) $client['client_unique_number']) . '/agreement',
                    $clientId,
                    null,
                    (int) AuthService::currentUser()['id']
                );
                $file = FileStoreRepository::find($fileId);
                ClientRepository::renewAgreement($clientId, $expiryDate, $file['server_path'], $file['original_filename']);
            } else {
                ClientRepository::renewAgreement($clientId, $expiryDate);
            }
            AuditLogRepository::log((int) AuthService::currentUser()['id'], 'CLIENT_AGREEMENT_RENEWED', 'clients', $clientId, 'agreement_expiry_date', $client['agreement_expiry_date'] ?? null, $expiryDate);
            Flash::set('success', 'Agreement renewed.');
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
        }
        header("Location: /clients/{$clientId}#client-documents"); // App audit 5 Dec 2026: back to the Documents & agreements tab
    }

    /** Streams the agreement file directly from its stored path — never public, always permission-gated by the route. */
    public function downloadAgreement(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client || empty($client['agreement_file_path']) || !is_file($client['agreement_file_path'])) {
            http_response_code(404);
            echo 'File is missing from storage.';
            return;
        }

        $safeDownloadName = str_replace(['/', '\\'], '-', (string) $client['agreement_file_original_name']);
        $safeDownloadName = preg_replace('/[\x00-\x1F\x7F"]/', '', $safeDownloadName) ?? $safeDownloadName;
        header('Content-Type: ' . (mime_content_type($client['agreement_file_path']) ?: 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . $safeDownloadName . '"');
        header('Content-Length: ' . (string) filesize($client['agreement_file_path']));
        readfile($client['agreement_file_path']);
    }

    /**
     * Deactivate/reactivate only — never a deletion path. A client with
     * orders on file must stay in the database indefinitely (same
     * reasoning as order archiving); this only removes them from the
     * default /clients list (ClientRepository::all() filters is_active),
     * never from search-by-direct-URL, and never touches their orders.
     */
    public function toggleActive(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }

        $user = AuthService::currentUser();
        $newState = !((bool) $client['is_active']);
        ClientRepository::setActive($clientId, $newState);
        AuditLogRepository::log(
            (int) $user['id'],
            $newState ? 'CLIENT_REACTIVATED' : 'CLIENT_DEACTIVATED',
            'clients',
            $clientId,
            'is_active',
            $client['is_active'] ? '1' : '0',
            $newState ? '1' : '0'
        );

        // Owner decision D-394: a prospect comes back with a fresh expiry date.
        if ($newState && (int) ($client['is_prospect'] ?? 0) === 1) {
            $expires = \App\Services\ProspectService::onReactivated($clientId, (int) $user['id']);
            Flash::set('success', \App\Services\ProspectService::reactivatedMessage((string) $client['company_legal_name'], $expires));
            header("Location: /clients/{$clientId}");
            return;
        }

        Flash::set('success', $newState
            ? "{$client['company_legal_name']} reactivated — visible in the main Clients list again."
            : "{$client['company_legal_name']} deactivated — hidden from the main Clients list. Nothing was deleted; their orders are untouched.");
        header('Location: /clients');
    }

    /** Owner decision D-394: "Keep for N more days" on a prospect (audit-logged). */
    public function keepProspect(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }
        $new = \App\Services\ProspectService::extend($clientId, (int) AuthService::currentUser()['id']);
        if ($new === null) {
            Flash::set('error', 'Only an active prospect can be kept longer — reactivate a deactivated one instead.');
        } else {
            Flash::set('success', "{$client['company_legal_name']} is kept until " . \App\Helpers\Dates::short($new) . '. The order\'s owner is reminded again ' . \App\Services\ProspectService::reminderDays() . ' days before.');
        }
        header('Location: ' . (($_POST['back'] ?? '') === 'notifications' ? '/notifications' : "/clients/{$clientId}"));
    }

    /**
     * Owner decision D-394: e-mails the existing Public Quotation Form link to the
     * prospect's e-mail — a buyer link e-mail, so Testing mode and Admin › E-mail
     * settings apply and the screen says plainly when it was held. Audit-logged.
     */
    public function sendQuotationForm(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }
        $email = trim((string) ($client['email'] ?? ''));
        if ($email === '') {
            Flash::set('error', 'This client has no e-mail address — add one first.');
            header("Location: /clients/{$clientId}");
            return;
        }
        $link = rtrim((string) \App\Config\Env::get('APP_URL', ''), '/') . '/quotation-details';
        $body = \App\Services\ProspectService::quotationFormEmailBody((string) $client['company_legal_name'], $email, $link);
        $sent = \App\Services\EmailService::sendPlainText($email, \App\Services\ProspectService::QUOTATION_FORM_SUBJECT, $body, false, 'buyer_links', 'buyer');
        $why = $sent ? null : \App\Services\EmailPolicy::notSentReason('buyer_links', 'buyer');
        AuditLogRepository::log((int) AuthService::currentUser()['id'], $sent ? 'CLIENT_QUOTATION_FORM_EMAILED' : 'CLIENT_QUOTATION_FORM_NOT_EMAILED', 'clients', $clientId, 'email', null, $email,
            $sent ? 'Public Quotation Form link e-mailed (D-394).' : "Not e-mailed: {$why} (D-394).");
        Flash::set($sent ? 'success' : 'error', $sent
            ? "The Public Quotation Form link was e-mailed to {$email}."
            : "Not e-mailed: {$why}. Send the link yourself: {$link}");
        header("Location: /clients/{$clientId}");
    }

    /**
     * Spec Section 13 — "Client unique numbers" is explicitly named as an
     * Admin-editable field. Reason mandatory, logged with old/new value.
     */
    public function overrideUniqueNumber(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }

        $user = AuthService::currentUser();
        $newNumber = trim((string) ($_POST['client_unique_number'] ?? ''));
        $reason = trim((string) ($_POST['reason'] ?? ''));

        if ($newNumber === '' || $newNumber === $client['client_unique_number']) {
            Flash::set('success', 'No change was made.');
            header("Location: /clients/{$clientId}");
            return;
        }
        if ($error = ReasonValidator::check($reason)) {
            Flash::set('error', $error);
            header("Location: /clients/{$clientId}");
            return;
        }

        AdminOverrideRepository::updateClientUniqueNumber($clientId, $newNumber);
        AuditLogRepository::log((int) $user['id'], 'FIELD_EDIT', 'clients', $clientId, 'client_unique_number', $client['client_unique_number'], $newNumber, $reason);
        Flash::set('success', "Buyer Inquiry Ref overridden to {$newNumber}.");
        header("Location: /clients/{$clientId}");
    }

    /**
     * docs/schema.sql Section AV — admin-only toggle deciding whether THIS
     * client can ever be impersonated, independent of the global
     * client_impersonation_enabled switch and of who holds the
     * impersonate_client permission. Deliberately gated behind
     * manage_company_settings (not manage_orders, which every ordinary
     * client-edit action uses) since it's a security-relevant switch, not
     * routine client data.
     */
    public function setImpersonationAllowed(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }

        $allow = !empty($_POST['allow_staff_impersonation']);
        ClientRepository::setAllowStaffImpersonation($clientId, $allow);
        $user = AuthService::currentUser();
        AuditLogRepository::log(
            (int) $user['id'],
            'CLIENT_IMPERSONATION_ALLOWED_CHANGED',
            'clients',
            $clientId,
            'allow_staff_impersonation',
            $client['allow_staff_impersonation'] ? '1' : '0',
            $allow ? '1' : '0'
        );
        Flash::set('success', $allow
            ? "Staff can now log in as {$client['company_legal_name']} (if the global switch and the impersonate_client permission also allow it)."
            : "Staff can no longer log in as {$client['company_legal_name']}.");
        header("Location: /clients/{$clientId}");
    }

    /**
     * For a non-technical client who's locked out of the portal and
     * can't follow their own "Forgot password" email link: the client's
     * own /client/account "Change Password" form requires their CURRENT
     * password, so even staff impersonating them cannot set a new one —
     * there was no path at all before this. Mirrors
     * UserController::forceResetPassword() exactly (same temp-password
     * generation, same reason requirement, same "shown once, hand it
     * over directly" flash) but against client_logins instead of users.
     * Requires client_logins to already exist (docs/schema.sql Section —
     * ClientLoginRepository's own docblock: that row is created ONLY by
     * ClientPortalService::provisionIfNeeded(), never here) — this resets
     * an existing portal account, it does not provision one.
     */
    public function resetPortalPassword(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }

        $login = ClientLoginRepository::findByClientId($clientId);
        if (!$login) {
            Flash::set('error', "{$client['company_legal_name']} has no client-portal account yet — portal access is provisioned automatically once this client's first order's advance payment clears.");
            header("Location: /clients/{$clientId}");
            return;
        }

        $reason = trim((string) ($_POST['reason'] ?? ''));
        if ($error = ReasonValidator::check($reason)) {
            Flash::set('error', $error);
            header("Location: /clients/{$clientId}");
            return;
        }

        $tempPassword = self::generateTempPassword();
        ClientLoginRepository::updatePassword($clientId, password_hash($tempPassword, PASSWORD_DEFAULT), true);

        $user = AuthService::currentUser();
        AuditLogRepository::log((int) $user['id'], 'CLIENT_PASSWORD_ADMIN_RESET', 'clients', $clientId, null, null, null, $reason);

        Flash::set('success', "Password reset for {$client['company_legal_name']}'s client-portal account. One-time temporary password: {$tempPassword} — give this to them directly; they'll be asked to change it on first login.");
        header("Location: /clients/{$clientId}");
    }

    /**
     * Owner decision D-282 (11 Nov 2026, point 22): "Send set-password link" in the
     * Client portal login block — a new 72-hour, one-use link to the client's login
     * e-mail. The screen says "e-mailed" only when it was, and always shows the link
     * with a Copy button.
     */
    public function sendPortalLink(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }
        try {
            $r = \App\Services\ClientPortalService::sendSetPasswordLink($clientId, (int) AuthService::currentUserId());
            Flash::set('success', $r['sent']
                ? "A link to set a new portal password was e-mailed to {$r['email']}. If they did not get it, copy this link and send it yourself — valid 72 hours, works once."
                : "The set-password e-mail could NOT be sent to {$r['email']} — copy this link and send it yourself (valid 72 hours, works once).", $r['link']);
        } catch (\RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        header("Location: /clients/{$clientId}");
    }

    private static function generateTempPassword(): string
    {
        // Same shape as UserController::generateTempPassword() — 12
        // random bytes -> 16-char base64url, always contains mixed case
        // + digits, no dependency on a symbol since force_password_change
        // means it only has to survive one login.
        return rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
    }

    /**
     * 90-item backlog Phase 6 Item B — per-client override of whether
     * this client's own "My Orders" portal dashboard shows their full
     * order history (completed/lost orders included) or active orders
     * only. '' posted = clear the override back to NULL (inherit the
     * global client_portal_show_order_history switch).
     */
    public function setOrderHistoryVisibilityOverride(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }

        $raw = $_POST['order_history_visibility_override'] ?? '';
        $newValue = $raw === '' ? null : ($raw === '1');
        ClientRepository::setOrderHistoryVisibilityOverride($clientId, $newValue);
        $user = AuthService::currentUser();
        $oldOverride = $client['order_history_visibility_override'];
        AuditLogRepository::log(
            (int) $user['id'],
            'CLIENT_ORDER_HISTORY_VISIBILITY_CHANGED',
            'clients',
            $clientId,
            'order_history_visibility_override',
            $oldOverride === null ? null : (string) (int) $oldOverride,
            $newValue === null ? null : (string) (int) $newValue
        );
        Flash::set('success', "Order history visibility for {$client['company_legal_name']} updated.");
        header("Location: /clients/{$clientId}");
    }

    /**
     * External QA report M-02: same global + per-client override pattern
     * as setOrderHistoryVisibilityOverride() above, for document-download
     * visibility (company_settings client_portal_show_document_downloads
     * / clients.document_downloads_visibility_override).
     */
    public function setDocumentDownloadsVisibilityOverride(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }

        $raw = $_POST['document_downloads_visibility_override'] ?? '';
        $newValue = $raw === '' ? null : ($raw === '1');
        ClientRepository::setDocumentDownloadsVisibilityOverride($clientId, $newValue);
        $user = AuthService::currentUser();
        $oldOverride = $client['document_downloads_visibility_override'];
        AuditLogRepository::log(
            (int) $user['id'],
            'CLIENT_DOCUMENT_DOWNLOADS_VISIBILITY_CHANGED',
            'clients',
            $clientId,
            'document_downloads_visibility_override',
            $oldOverride === null ? null : (string) (int) $oldOverride,
            $newValue === null ? null : (string) (int) $newValue
        );
        Flash::set('success', "Document download visibility for {$client['company_legal_name']} updated.");
        header("Location: /clients/{$clientId}");
    }

    /**
     * docs/schema.sql Section AV — staff-initiated client-portal session,
     * for a client who cannot use the portal themselves. Three gates, all
     * re-checked here (defense in depth — the button itself is only shown
     * when all three already hold): the route's own impersonate_client
     * permission, the global client_impersonation_enabled switch, and this
     * specific client's own allow_staff_impersonation flag.
     */
    public function impersonate(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }
        if (CompanySettingsRepository::get('client_impersonation_enabled') !== '1') {
            Flash::set('error', 'Staff client-portal impersonation is switched off (Company Settings).');
            header("Location: /clients/{$clientId}");
            return;
        }
        if (!$client['allow_staff_impersonation']) {
            Flash::set('error', "Impersonation isn't enabled for {$client['company_legal_name']} — turn it on below first.");
            header("Location: /clients/{$clientId}");
            return;
        }
        if (!$client['is_active']) {
            Flash::set('error', 'This client is deactivated and cannot be impersonated.');
            header("Location: /clients/{$clientId}");
            return;
        }

        $user = AuthService::currentUser();
        ClientPortalService::startImpersonation((int) $user['id'], $clientId);
        header('Location: /client');
    }

    /**
     * Batch 3 #13b — a free-form extra document attached to this client
     * (not tied to one specific order), e.g. a standing NDA or a general
     * compliance certificate. Reuses file_store/FileUploadService rather
     * than a new table — see schema.sql Section AZ.
     */
    public function uploadAdditionalDocument(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }

        $title = trim((string) ($_POST['title'] ?? ''));
        if ($title === '') {
            Flash::set('error', 'A title is required for the document.');
            header("Location: /clients/{$clientId}");
            return;
        }
        $notes = trim((string) ($_POST['notes'] ?? '')) ?: null;

        try {
            $fileId = FileUploadService::handleUpload(
                'document',
                'client_additional_document',
                'clients/' . FileUploadService::sanitizePathSegment((string) $client['client_unique_number']) . '/additional_documents',
                $clientId,
                null,
                (int) AuthService::currentUser()['id'],
                null,
                trim((string) ($_POST['received_from'] ?? '')) ?: null,
                $title
            );
            FileStoreRepository::markAsAdditionalDocument($fileId, $notes);
            AuditLogRepository::log((int) AuthService::currentUser()['id'], 'CLIENT_ADDITIONAL_DOCUMENT_ADDED', 'file_store', $fileId, 'document_type_label', null, $title);
            Flash::set('success', "\"{$title}\" attached to this client.");
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
        }
        header("Location: /clients/{$clientId}");
    }

    /**
     * Soft delete only — the row is deactivated, the file on disk is
     * never touched.
     *
     * External QA report L-18: "deleteAdditionalDocument (order + client)
     * still takes no reason; no 'show removed' view." Now requires a
     * reason (ReasonValidator::MIN_LENGTH, same standing instruction as
     * every other reason field in this app), logged on the audit entry —
     * see showRemovedAdditionalDocuments() for the "show removed" half.
     */
    public function deleteAdditionalDocument(array $params): void
    {
        $clientId = (int) $params['id'];
        $fileId = (int) $params['fileId'];
        $file = FileStoreRepository::find($fileId);
        if (!$file || (int) $file['client_id'] !== $clientId || !$file['is_additional_document']) {
            Flash::set('error', 'Document not found.');
            header("Location: /clients/{$clientId}");
            return;
        }

        $reason = trim((string) ($_POST['reason'] ?? ''));
        if ($error = ReasonValidator::check($reason)) {
            Flash::set('error', $error);
            header("Location: /clients/{$clientId}");
            return;
        }

        FileStoreRepository::deactivate($fileId);
        AuditLogRepository::log((int) AuthService::currentUser()['id'], 'CLIENT_ADDITIONAL_DOCUMENT_REMOVED', 'file_store', $fileId, 'document_type_label', $file['document_type_label'], null, $reason);
        Flash::set('success', "\"{$file['document_type_label']}\" removed. The file itself is never deleted from disk.");
        header("Location: /clients/{$clientId}");
    }

    /** External QA report L-18: "no screen to see removed files" — a read-only list of this client's deactivated additional documents, newest first. */
    public function showRemovedAdditionalDocuments(array $params): void
    {
        $clientId = (int) $params['id'];
        $client = ClientRepository::find($clientId);
        if (!$client) {
            http_response_code(404);
            echo 'Client not found.';
            return;
        }
        View::render('clients/removed_additional_documents', [
            'client' => $client,
            'removedDocuments' => FileStoreRepository::removedAdditionalDocumentsForClient($clientId),
        ]);
    }
}
