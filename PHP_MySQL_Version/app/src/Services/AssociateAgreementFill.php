<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Config\Env;
use App\Helpers\MoneyFormat;
use App\Repositories\CompanySettingsRepository;

/**
 * Owner decisions D-445 (2 Dec 2026) and D-451 (3 Dec 2026, confirmed twice): "Generate agreement" on the associate page.
 * The staff member chooses the document (Agreement / Addendum), NexaCrest's signature (wet ink — no seal or signature image
 * in the file at all — or the seal and signature images printed, MD / ED only) and the file (Word / PDF). The template of
 * the associate's option (Option 1 the ladder, Option 2 the per-client rate card, D-450) is filled with EVERY field from
 * Company Settings, the brand, the associate's profile and KYC, and his terms; only signatures, date and place stay for
 * signing. If anything is missing the app lists what and where to add it and makes no file. Each copy gets the agreement
 * number (next in the series; the associate keeps his number when it is generated again), a row in
 * associate_agreement_documents and an Audit Log entry. Internal settings never appear (D-452).
 * Node twin: src/services/associateAgreementFill.js (same values, same texts).
 */
final class AssociateAgreementFill
{
    /** [kind][option][signature] => Reference Library file. The Addendum is for Option 1 associates only. */
    public const FILES = [
        'agreement' => [
            1 => ['images' => 'associate_agreement_template.docx', 'wet' => 'associate_agreement_template_wet.docx'],
            2 => ['images' => 'associate_agreement_option2_template.docx', 'wet' => 'associate_agreement_option2_template_wet.docx'],
        ],
        'addendum' => [
            1 => ['images' => 'associate_agreement_addendum_template.docx', 'wet' => 'associate_agreement_addendum_template_wet.docx'],
        ],
    ];
    public const KINDS = ['agreement' => 'Agreement', 'addendum' => 'Addendum (for an associate who signed the earlier agreement)'];
    public const SIGNATURES = ['wet' => 'Wet ink — we sign and stamp by hand (no seal or signature image in the file)', 'images' => 'Seal and signature images printed (MD / ED only)'];
    public const FORMATS = ['pdf' => 'PDF', 'docx' => 'Word'];
    public const LADDER_PLACEHOLDER = '[2% — Counting Orders 1 to 5;  5% — 6 to 10;  7% — 11 to 20;  10% — 21 onward]';

    /** The associate's ladder as one line: "2% — Counting Orders 1 to 5;  5% — 6 to 10;  10% — 21 onward". */
    public static function ladderText(array $associate): string
    {
        if (($associate['commission_mode'] ?? 'ladder') === 'fixed') {
            $level = !empty($associate['commission_level_id']) ? \App\Repositories\PricingRepository::findLevel((int) $associate['commission_level_id']) : null;
            return 'Fixed rate: ' . AssociateCommission::rateLabel($level) . ' on every Counting Order';
        }
        $parts = [];
        foreach (AssociateTopRate::steps($associate) as $i => $s) {
            $range = $s['to'] === null ? $s['from'] . ' onward' : ($s['to'] === $s['from'] ? (string) $s['from'] : $s['from'] . ' to ' . $s['to']);
            $parts[] = AssociateCommission::rateLabel($s['level']) . ' — ' . ($i === 0 ? 'Counting Orders ' : '') . $range;
        }
        return implode(';  ', $parts);
    }

    public static function optionOf(array $associate): int
    {
        return AssociateRateCard::isRateCard($associate) ? 2 : 1;
    }

    /** "3 December 2026". */
    public static function longDate(string $ymd): string
    {
        $t = strtotime($ymd);
        return $t === false ? $ymd : date('j F Y', $t);
    }

    public static function ordinal(int $n): string
    {
        return AssociateCommission::ordinal($n);
    }

    /**
     * Owner 4 Dec 2026: what the associate himself must add before NexaCrest can make his agreement (the same details
     * build() refuses without), in his words, for the portal. Empty = nothing for him to do.
     * @return list<string>
     */
    public static function associateToDo(array $a): array
    {
        $out = [];
        if (trim((string) ($a['address'] ?? '')) === '') {
            $out[] = 'Your full address (house / flat no., street, city, postal code, country) — add it under Contact and tax details on this page.';
        }
        if (trim((string) ($a['phone'] ?? '')) === '') {
            $out[] = 'Your phone number — add it under Contact and tax details on this page.';
        }
        if (($a['based_in'] ?? 'india') === 'india' && trim((string) ($a['pan'] ?? '')) === '') {
            $out[] = 'Your PAN — enter it under Contact and tax details on this page.';
        }
        if (!self::hasIdUpload((int) $a['id'])) { // owner 4 Dec 2026: the number may be added by NexaCrest from the document
            $out[] = 'Your ID proof — upload it in the Documents tab (choose "ID document" or "Aadhaar card").';
        }
        return $out;
    }

    /** Owner 4 Dec 2026: true when an ID proof was uploaded (still valid), with or without its number. */
    public static function hasIdUpload(int $associateId): bool
    {
        $stmt = Database::connection()->prepare("SELECT 1 FROM associate_documents WHERE associate_id = :a AND kind IN ('identity', 'aadhaar') AND status NOT IN ('rejected', 'removed') LIMIT 1");
        $stmt->execute(['a' => $associateId]);
        return $stmt->fetchColumn() !== false;
    }

    /** D-502 (owner 5 Dec 2026, confirmed twice): what is printed when a document is on file but its number is not. */
    public const NO_NUMBER = ' — copy provided, number not available';

    /** D-502: true when the associate has a document of this kind on file (not rejected or removed), with or without its number. */
    public static function hasDocument(int $associateId, string $kind): bool
    {
        $stmt = Database::connection()->prepare("SELECT 1 FROM associate_documents WHERE associate_id = :a AND kind = :k AND status NOT IN ('rejected', 'removed') LIMIT 1");
        $stmt->execute(['a' => $associateId, 'k' => $kind]);
        return $stmt->fetchColumn() !== false;
    }

    /** D-500 (owner 5 Dec 2026, confirmed twice): a stand-in such as "NOT-AVAILABLE", "N/A", "None", "TBD" or "-" is not a real number. */
    public static function isPlaceholder(string $v): bool
    {
        return in_array(preg_replace('/[^a-z0-9]/', '', strtolower($v)), ['', 'notavailable', 'na', 'none', 'nil', 'tbd', 'tba', 'unknown', 'null', '0'], true);
    }

    /**
     * The associate's ID document as printed: "Passport — Z1234567", "Aadhaar — XXXX XXXX 1234" (D-290: only the last 4 kept).
     * D-502 (owner 5 Dec 2026, confirmed twice; changes D-500): on file without a number, or with a stand-in such as
     * "NOT-AVAILABLE", it reads "National ID card — copy provided, number not available". Null only when no ID proof is on file.
     */
    public static function idDocument(int $associateId): ?string
    {
        $stmt = Database::connection()->prepare("SELECT kind, reference, id_doc_type FROM associate_documents WHERE associate_id = :a AND kind IN ('identity', 'aadhaar')
            AND status NOT IN ('rejected', 'removed') ORDER BY (reference IS NOT NULL AND reference <> '') DESC, (status = 'accepted') DESC, id DESC LIMIT 1");
        $stmt->execute(['a' => $associateId]);
        $d = $stmt->fetch();
        if (!$d) {
            return null;
        }
        $label = $d['kind'] === 'aadhaar' ? 'Aadhaar' : (AssociateKyc::ID_DOC_TYPES[(string) ($d['id_doc_type'] ?? '')] ?? 'ID document');
        $ref = trim((string) ($d['reference'] ?? ''));
        if (self::isPlaceholder($ref)) {
            return $label . self::NO_NUMBER;
        }
        return $d['kind'] === 'aadhaar' ? 'Aadhaar — XXXX XXXX ' . preg_replace('/^X{4} X{4} /', '', $ref) : $label . ' — ' . $ref;
    }

    /** Agreement starts on (mockup 5): Option 2 — the start of his current agreement period; Option 1 — his signed date, else today. */
    public static function defaultEffective(array $a, ?string $today = null): string
    {
        $today ??= date('Y-m-d');
        if (AssociateRateCard::isRateCard($a)) {
            $p = AssociateRateCard::currentPeriod($a);
            if ($p !== null) {
                return (string) $p['starts_on'];
            }
        }
        return !empty($a['agreement_signed_on']) ? substr((string) $a['agreement_signed_on'], 0, 10) : $today;
    }

    /** What the form shows before generating: the number (kept, or the next one) and the defaults. */
    public static function preview(array $a): array
    {
        $brand = AssociateBrands::forAssociate($a);
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($brand['code'] ?? '')) ?: 'NX');
        $existing = self::existingNumber((int) $a['id']);
        return ['number' => $existing['no'] ?? self::nextNumber($prefix, date('Y')), 'kept' => $existing !== null, 'effective_on' => self::defaultEffective($a),
            'place' => trim((string) CompanySettingsRepository::companyValue('agreement_place')), 'option' => self::optionOf($a),
            'agreement_dated' => !empty($a['agreement_signed_on']) ? substr((string) $a['agreement_signed_on'], 0, 10) : ''];
    }

    /** The agreement number the associate already has (latest generated), or null. */
    public static function existingNumber(int $associateId): ?array
    {
        $stmt = Database::connection()->prepare("SELECT agreement_no, effective_on FROM associate_agreement_documents WHERE associate_id = :a AND kind = 'agreement' ORDER BY id DESC LIMIT 1");
        $stmt->execute(['a' => $associateId]);
        $r = $stmt->fetch();
        return $r ? ['no' => (string) $r['agreement_no'], 'effective_on' => substr((string) $r['effective_on'], 0, 10)] : null;
    }

    /** Next number in the series: "<BRAND CODE>/ASA/<year>/<nnn>". */
    public static function nextNumber(string $prefix, string $year): string
    {
        $stmt = Database::connection()->prepare('SELECT agreement_no FROM associate_agreement_documents WHERE agreement_no LIKE :p');
        $stmt->execute(['p' => $prefix . '/ASA/' . $year . '/%']);
        $max = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $no) {
            $max = max($max, (int) substr((string) $no, strrpos((string) $no, '/') + 1));
        }
        return sprintf('%s/ASA/%s/%03d', $prefix, $year, $max + 1);
    }

    /**
     * Everything the template needs, and what is missing.
     * $input (mockup 5): effective_on (Agreement starts on), place (Place of signing); for the Addendum agreement_no /
     * agreement_dated when the app has no agreement of his on file.
     *
     * @return array{texts: array<string,string>, missing: list<string>, number: string, effective_on: string}
     */
    public static function values(array $a, string $kind, array $input = [], ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $option = self::optionOf($a);
        $missing = [];
        $need = static function (?string $v, string $what) use (&$missing): string {
            $v = trim((string) $v);
            if ($v === '') {
                $missing[] = $what;
            }
            return $v;
        };
        $c = static fn (string $k): string => trim((string) CompanySettingsRepository::companyValue($k));
        $brand = AssociateBrands::forAssociate($a);
        $brandName = $need($brand['name'] ?? null, "The associate's brand — choose it on this page (Brand)");
        $brandSite = trim((string) ($brand['website'] ?? '')); // optional (owner 4 Dec 2026): without it the header line ends after the brand line
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($brand['code'] ?? '')) ?: 'NX');

        $existing = self::existingNumber((int) $a['id']);
        if ($kind === 'addendum') {
            $number = $need($existing['no'] ?? ($input['agreement_no'] ?? ''), 'The number of the agreement he signed — type it in the form');
            $dated = $need(isset($existing) ? $existing['effective_on'] : (($a['agreement_signed_on'] ?? '') ?: ($input['agreement_dated'] ?? '')), 'The date of the agreement he signed — type it in the form, or record it on the associate (Agreement signed on)');
            $effective = $today;
        } else {
            $number = $existing['no'] ?? self::nextNumber($prefix, substr($today, 0, 4));
            $effective = self::defaultEffective($a, $today);
            $dated = '';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($input['effective_on'] ?? '')) === 1) {
            $effective = (string) $input['effective_on'];
        }
        $india = ($a['based_in'] ?? 'india') === 'india';
        $country = trim((string) ($a['country'] ?? '')) ?: ($india ? 'India' : '');
        $gstin = trim((string) ($a['gstin'] ?? ''));
        $gstinShown = !self::isPlaceholder($gstin) ? $gstin : ($india && self::hasDocument((int) $a['id'], 'gst') ? 'GST certificate' . self::NO_NUMBER : 'Not registered');
        $settings = AssociateCommission::settings();
        $payDay = $settings['run'] === 'weekly' ? 'Every ' . AssociateCommission::WEEKDAYS[$settings['day']]
            : ($settings['last_day'] ? 'Last day of each month' : self::ordinal((int) $settings['day']) . ' of each month');
        $cutoff = $settings['run'] === 'monthly' && $settings['cutoff_day'] > 0 ? self::ordinal((int) $settings['cutoff_day']) . ' of the month' : 'None — paid in the next payout';
        $md = $need($c('md_name'), 'Managing Director\'s name — Settings › Company (md_name)');
        $mdTitle = $need($c('md_title'), 'Managing Director\'s title — Settings › Company (md_title)');
        $texts = [
            '[SC/ASA/YYYY/NNN]' => $number,
            '[Bengaluru, Karnataka, India]' => $need(trim((string) ($input['place'] ?? '')) !== '' ? trim((string) $input['place']) : $c('agreement_place'), 'Place of signing — type it in the form (default: Settings › Company, agreement_place)'),
            '[DD Month YYYY]' => self::longDate($effective),
            '[Agreement dated]' => $dated !== '' ? self::longDate($dated) : '',
            '[StoneCrest International]' => $brandName,
            '[stonecrestinternational.com]' => $brandSite,
            '[Registered office address]' => $need($c('registered_office'), 'Registered office — Settings › Company'),
            '[Corporate office address]' => $c('corporate_office') !== '' ? $c('corporate_office') : $c('registered_office'),
            '[CIN]' => $need(SetupChecklist::isPlaceholder('cin', $c('cin')) ? '' : $c('cin'), 'CIN — Settings › Company (cin): enter the real CIN'),
            '[GSTIN]' => $need($c('gstin'), 'Company GSTIN — Settings › Company'),
            '[notices e-mail address]' => $need($c('email'), 'Company e-mail — Settings › Company'),
            '[+91-0000000000]' => $need($c('phone'), 'Company phone — Settings › Company'),
            '[Name — Designation]' => $md . ' — ' . $mdTitle,
            '[Managing Director]' => $md,
            '[Founder & Managing Director]' => $mdTitle,
            '[Associate full legal name as per ID]' => $need($a['name'] ?? null, "The associate's full legal name — Edit associate"),
            '[Full residential address]' => $need($a['address'] ?? null, "The associate's address — his Profile in the portal, or Edit associate"),
            '[India / Country]' => $need($country, "The associate's country — Edit associate"),
            '[Passport / National ID / Aadhaar — number]' => $need(self::idDocument((int) $a['id']), "The associate's ID proof — KYC documents on this page"),
            // Owner 4 Dec 2026 (confirmed twice): abroad, the line reads "Tax ID: <his tax ID or None given>" (cleanXml relabels it).
            // D-502: a PAN card on file without its number prints "PAN card — copy provided, number not available".
            '[PAN]' => $india ? (!self::isPlaceholder((string) ($a['pan'] ?? '')) ? trim((string) $a['pan'])
                    : (self::hasDocument((int) $a['id'], 'pan') ? 'PAN card' . self::NO_NUMBER : $need('', "The associate's PAN — KYC documents on this page"))) : (trim((string) ($a['tax_id'] ?? '')) !== '' ? trim((string) $a['tax_id']) : 'None given'),
            // D-502: a GST certificate on file without its number prints "GST certificate — copy provided, number not available" and he is "registered".
            '[GSTIN / Not registered]' => $gstinShown,
            '[registered / not registered]' => $gstinShown !== 'Not registered' ? 'registered' : 'not registered',
            '[Associate e-mail]' => $need($a['email'] ?? null, "The associate's e-mail — Edit associate"),
            '[Associate phone]' => $need($a['phone'] ?? null, "The associate's phone — Edit associate"),
            '[Code]' => $need($a['personal_code'] ?? null, "The associate's personal code — Personal code on this page"),
            '[None / details]' => 'None',
            '[No expiry / DD Month YYYY]' => !empty($a['agreement_ends_on']) ? self::longDate((string) $a['agreement_ends_on']) : 'No expiry',
            '[6]' => (string) AssociateService::protectionMonths(),
            '[30]' => (string) PriceRequestService::validDays($a),
            '[Last day of each month]' => $payDay,
            '[the Working Day before]' => $settings['holiday_rule'] === 'after' ? 'the next Working Day' : 'the Working Day before',
            '[20th of the month]' => $cutoff,
            '[USD 100]' => 'USD ' . rtrim(rtrim(number_format((float) $settings['abroad_min_usd'], 2, '.', ''), '0'), '.'),
        ];
        if ($option === 2) {
            $p = AssociateRateCard::currentPeriod($a);
            $texts += [
                '[First-Order Rate]' => AssociateRateCard::pct((float) ($p['first_pct'] ?? 0)),
                '[Repeat-Order Rate]' => AssociateRateCard::pct((float) ($p['repeat_pct'] ?? 0)),
                '[Earning months]' => (string) (int) ($p['earning_months'] ?? 0),
                '[Agreement months]' => (string) ($p !== null ? AssociateRateCard::monthsBetween((string) $p['starts_on'], (string) $p['ends_on']) : 0),
            ];
        } else {
            $texts += [
                self::LADDER_PLACEHOLDER => self::ladderText($a),
                '[4]' => (string) AssociateTopRate::targetFor($a)[0],
                '[₹13,00,000]' => '₹' . MoneyFormat::indian(AssociateRules::minOrderInr((int) $a['id']), 0),
                '[15]' => (string) AssociateRules::groupDays((int) $a['id']),
            ];
        }
        return ['texts' => $texts, 'missing' => array_values(array_unique($missing)), 'number' => $number, 'effective_on' => $effective];
    }

    /**
     * Owner 4 Dec 2026 (confirmed twice): a generated copy carries no template instructions — the "Yellow fields …"
     * sentence, the "Fields marked * …" line and the red "*" marks go; without a brand website the " · [website]" goes.
     * Owner 4 Dec 2026 (confirmed twice): for an associate based abroad, "PAN (if resident in India)" reads "Tax ID", the
     * "GSTIN (if registered)" line goes, and Schedule B (a) reads "… not registered for GST in India;".
     */
    public static function cleanXml(string $xml, bool $hasWebsite, bool $abroad = false): string
    {
        if ($abroad) {
            $xml = str_replace('>PAN (if resident in India):<', '>Tax ID:<', $xml);
            $xml = (string) preg_replace('#<w:p>(?:(?!</w:p>).)*?GSTIN \(if registered\):(?:(?!</w:p>).)*?</w:p>#s', '', $xml);
            $xml = str_replace('<w:t xml:space="preserve"> for GST;</w:t>', '<w:t xml:space="preserve"> for GST in India;</w:t>', $xml);
        }
        $xml = str_replace(' Yellow fields are filled in for each Associate before the Agreement is issued.', '', $xml);
        $xml = (string) preg_replace('#<w:p>(?:(?!</w:p>).)*?Fields marked (?:(?!</w:p>).)*?</w:p>#s', '', $xml);
        $xml = (string) preg_replace('#<w:r><w:rPr>(?:(?!</w:r>).)*?<w:color w:val="C0392B"/></w:rPr><w:t xml:space="preserve"> \*</w:t></w:r>#s', '', $xml);
        if (!$hasWebsite) {
            $xml = (string) preg_replace('# · </w:t></w:r><w:r>(?:(?!</w:r>).)*?\[stonecrestinternational\.com\]</w:t></w:r>#s', '</w:t></w:r>', $xml);
        }
        return $xml;
    }

    /** Fills word XML: each "[placeholder]" run gets its value and loses its yellow highlight. */
    public static function fillXml(string $xml, array $texts): string
    {
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
        foreach ($texts as $placeholder => $value) {
            $needle = '<w:t xml:space="preserve">' . $esc($placeholder) . '</w:t>';
            while (($at = strpos($xml, $needle)) !== false) {
                $rStart = strrpos(substr($xml, 0, $at), '<w:r>');
                $rEnd = strpos($xml, '</w:r>', $at);
                if ($rStart === false || $rEnd === false) {
                    $xml = substr_replace($xml, '<w:t xml:space="preserve">' . $esc($value) . '</w:t>', $at, strlen($needle));
                    continue;
                }
                $run = substr($xml, $rStart, $rEnd - $rStart);
                $run = str_replace(['<w:highlight w:val="yellow"/>', $needle], ['', '<w:t xml:space="preserve">' . $esc($value) . '</w:t>'], $run);
                $xml = substr($xml, 0, $rStart) . $run . substr($xml, $rEnd);
            }
        }
        return $xml;
    }

    /** The associate's own box under "FOR THE ASSOCIATE": Full Legal Name and Associate Code (the empty cell after each label). */
    public static function fillSignatureBox(string $xml, string $name, string $code): string
    {
        foreach (['>Full Legal Name<' => $name, '>Associate Code<' => $code] as $label => $value) {
            $at = strpos($xml, $label);
            if ($at === false) {
                continue;
            }
            $cell = strpos($xml, '</w:tc>', $at);
            $blank = $cell !== false ? strpos($xml, '<w:t xml:space="preserve"> </w:t>', $cell) : false;
            if ($blank !== false) {
                $xml = substr_replace($xml, '<w:t xml:space="preserve">' . htmlspecialchars($value, ENT_XML1 | ENT_NOQUOTES, 'UTF-8') . '</w:t>', $blank, strlen('<w:t xml:space="preserve"> </w:t>'));
            }
        }
        return $xml;
    }

    /** Placeholders still in the XML ("[...]" in a run of its own) — none may remain in a generated copy. */
    public static function leftovers(string $xml): array
    {
        preg_match_all('#<w:t xml:space="preserve">(\[[^<\]]{1,120}\])</w:t>#', $xml, $m);
        return array_values(array_unique(array_map(static fn (string $s): string => html_entity_decode($s, ENT_XML1, 'UTF-8'), $m[1])));
    }

    public static function templatePath(string $kind, int $option, string $signature): ?string
    {
        $file = self::FILES[$kind][$option][$signature] ?? null;
        $src = $file !== null ? rtrim(Env::storageBasePath(), '/') . '/assets/reference_library/' . $file : '';
        return $file !== null && is_file($src) ? $src : null;
    }

    /**
     * Builds the filled Word file. Returns ['path' => tmp file] or ['missing' => [...]] / ['error' => text].
     *
     * @return array{path?: string, missing?: list<string>, error?: string, number?: string, effective_on?: string}
     */
    public static function build(array $a, string $kind, string $signature, array $input = []): array
    {
        $option = self::optionOf($a);
        if ($kind === 'addendum' && $option !== 1) {
            return ['error' => 'The Addendum is for associates on Option 1 (the ladder). An associate on Option 2 signs the Option 2 Agreement.'];
        }
        $src = self::templatePath($kind, $option, $signature);
        if ($src === null) {
            return ['error' => 'The template is missing from the Reference Library (upload ' . (self::FILES[$kind][$option][$signature] ?? '?') . ').'];
        }
        $v = self::values($a, $kind, $input);
        if ($v['missing'] !== []) {
            return ['missing' => $v['missing']];
        }
        $uploaded = $signature === 'images' ? self::uploadedImages() : [];
        if (isset($uploaded['error'])) {
            return ['error' => $uploaded['error']];
        }
        $tmp = tempnam(sys_get_temp_dir(), 'agr') . '.docx';
        copy($src, $tmp);
        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) {
            return ['error' => 'The template could not be opened.'];
        }
        $left = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($name === 'word/document.xml' || preg_match('#^word/(footer|header)\d*\.xml$#', $name)) {
                $xml = self::fillXml(self::cleanXml((string) $zip->getFromName($name), $v['texts']['[stonecrestinternational.com]'] !== '', ($a['based_in'] ?? 'india') !== 'india'), $v['texts']);
                if ($name === 'word/document.xml') {
                    $xml = self::fillSignatureBox($xml, (string) $a['name'], (string) ($a['personal_code'] ?? ''));
                }
                $left = array_merge($left, self::leftovers($xml));
                $zip->addFromString($name, $xml);
            }
        }
        $zip->close();
        // Owner 5 Dec 2026 (confirm 1 and confirm 2): "with seal and signature images" prints the pictures uploaded in the
        // app, never pictures kept inside the template — replaced after the fill is saved, before the watermark.
        if ($uploaded !== [] && $zip->open($tmp) === true) {
            $put = self::putImages($zip, $uploaded);
            $zip->close();
            if ($put !== null) {
                @unlink($tmp);
                return ['error' => $put];
            }
        }
        // D-501: the Final watermark on every page — added after the fill is saved (a ZipArchive cannot read back a part changed in the same session).
        if ($zip->open($tmp) === true) {
            AssociateDocWatermark::addToDocx($zip, DocumentGenerationService::finalWatermark());
            $zip->close();
        }
        if ($left !== []) {
            @unlink($tmp);
            return ['error' => 'The template still has fields the app does not know: ' . implode(', ', array_unique($left)) . '.'];
        }
        return ['path' => $tmp, 'number' => $v['number'], 'effective_on' => $v['effective_on']];
    }

    /**
     * Owner 5 Dec 2026 (confirm 1 and confirm 2): the pictures of the "images" templates, by media part (the logo,
     * word/media/image1.jpg, stays). The templates hold sample pictures only; build() puts the uploaded ones in their place.
     */
    public const IMAGE_PARTS = [
        'word/media/image2.jpg' => 'seal',
        'word/media/image3.png' => 'signature',
        'word/media/image4.jpg' => 'designation_seal',
    ];

    /** What each picture is, as the refusal names it. */
    private const IMAGE_LABELS = [
        'seal' => 'the company seal',
        'signature' => "the Managing Director's signature",
        'designation_seal' => "the Managing Director's designation seal",
    ];

    /**
     * The pictures uploaded in the app that an agreement "with seal and signature images" prints: the active company seal
     * (Settings › Documents › Assets, as on every document) and the default signature and designation seal of the default
     * signatory (Signatories › Default signatory — the Managing Director named by md_name, who signs the agreement; the same
     * person documents fall back to). Returns [kind => ['path' => file, 'mime' => type]] or ['error' => text].
     *
     * @return array<string, array{path: string, mime: string}>|array{error: string}
     */
    public static function uploadedImages(): array
    {
        $out = [];
        $seal = \App\Repositories\AssetRepository::findActiveByType('seal');
        if ($seal !== null && is_file((string) $seal['server_path'])) {
            $out['seal'] = ['path' => (string) $seal['server_path'], 'mime' => (string) ($seal['mime_type'] ?? '')];
        }
        $userId = \App\Repositories\SignatoryRepository::globalDefaultSignatoryUserId();
        foreach (['signature', 'designation_seal'] as $kind) {
            if ($userId === null) {
                break;
            }
            $stmt = Database::connection()->prepare('SELECT server_path, mime_type FROM user_signature_assets
                WHERE user_id = :u AND asset_kind = :k AND is_active = 1 ORDER BY is_default_for_kind DESC, id DESC LIMIT 1');
            $stmt->execute(['u' => $userId, 'k' => $kind]);
            $row = $stmt->fetch();
            if ($row && is_file((string) $row['server_path'])) {
                $out[$kind] = ['path' => (string) $row['server_path'], 'mime' => (string) ($row['mime_type'] ?? '')];
            }
        }
        $missing = [];
        foreach (self::IMAGE_LABELS as $kind => $label) {
            if (!isset($out[$kind])) {
                $missing[] = $label;
            }
        }
        if ($missing !== []) {
            return ['error' => 'Upload ' . implode(', ', $missing) . ' first (Settings › Documents › Assets / Signatories › People & signatures) — the agreement with seal and signature images uses them.'];
        }
        return $out;
    }

    /**
     * Puts the uploaded pictures in place of the template's media parts. Each part keeps its name; a picture of another
     * type gets the same name with its own extension (word/_rels and [Content_Types].xml follow). WebP and GIF are turned
     * into PNG (GD). Returns null, or the reason it could not be done.
     *
     * @param array<string, array{path: string, mime: string}> $images
     */
    public static function putImages(\ZipArchive $zip, array $images): ?string
    {
        $types = (string) $zip->getFromName('[Content_Types].xml');
        $relNames = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = (string) $zip->getNameIndex($i);
            if (preg_match('#^word/_rels/[^/]+\.rels$#', $n)) {
                $relNames[] = $n;
            }
        }
        $rels = [];
        foreach ($relNames as $n) {
            $rels[$n] = (string) $zip->getFromName($n);
        }
        foreach (self::IMAGE_PARTS as $part => $kind) {
            if ($zip->locateName($part) === false) {
                return 'The template has no ' . self::IMAGE_LABELS[$kind] . ' picture to replace (' . $part . ').';
            }
            $data = (string) file_get_contents($images[$kind]['path']);
            $info = @getimagesizefromstring($data);
            $type = $info[2] ?? null;
            if ($type === IMAGETYPE_WEBP || $type === IMAGETYPE_GIF) {
                $im = @imagecreatefromstring($data);
                if ($im === false) {
                    return 'The uploaded ' . substr(self::IMAGE_LABELS[$kind], 4) . ' could not be read — upload it again as PNG or JPEG.';
                }
                imagealphablending($im, false);
                imagesavealpha($im, true);
                ob_start();
                imagepng($im);
                $data = (string) ob_get_clean();
                imagedestroy($im);
                $type = IMAGETYPE_PNG;
            }
            $ext = match ($type) {
                IMAGETYPE_JPEG => 'jpg',
                IMAGETYPE_PNG => 'png',
                default => null,
            };
            if ($ext === null) {
                return 'The uploaded ' . substr(self::IMAGE_LABELS[$kind], 4) . ' is not a PNG, JPEG, WebP or GIF picture — upload it again.';
            }
            $partExt = strtolower(pathinfo($part, PATHINFO_EXTENSION));
            if (($partExt === 'jpeg' ? 'jpg' : $partExt) === $ext) {
                $zip->addFromString($part, $data);
                continue;
            }
            $newPart = substr($part, 0, -strlen($partExt)) . $ext;
            $zip->deleteName($part);
            $zip->addFromString($newPart, $data);
            $old = substr($part, strlen('word/'));
            $new = substr($newPart, strlen('word/'));
            foreach ($rels as $n => $x) {
                $rels[$n] = str_replace('Target="' . $old . '"', 'Target="' . $new . '"', $x);
            }
            $types = str_replace('PartName="/' . $part . '"', 'PartName="/' . $newPart . '"', $types);
            if (!str_contains($types, 'Extension="' . $ext . '"')) {
                $types = str_replace('<Default ', '<Default Extension="' . $ext . '" ContentType="image/' . ($ext === 'jpg' ? 'jpeg' : $ext) . '"/><Default ', $types);
            }
        }
        foreach ($rels as $n => $x) {
            $zip->addFromString($n, $x);
        }
        $zip->addFromString('[Content_Types].xml', $types);
        return null;
    }

    /** Records the generated copy (and so the number in the series). */
    /**
     * @param ?int $fileId the kept copy (D-475: every generated copy is kept on his page)
     * @param ?bool $sent true = shown in his portal now (sent_to_portal_at = now); null = the D-459 rule (sent when a file is kept)
     */
    public static function record(array $a, string $kind, string $signature, string $format, string $number, string $effectiveOn, int $userId, ?int $fileId = null, ?bool $sent = null): int
    {
        $sent ??= $fileId !== null;
        $pdo = Database::connection();
        $pdo->prepare('INSERT INTO associate_agreement_documents (associate_id, kind, option_no, signature, file_format, agreement_no, effective_on, generated_by, file_id, sent_to_portal_at)
            VALUES (:a, :k, :o, :s, :f, :n, :e, :u, :fid, ' . ($sent ? 'NOW()' : 'NULL') . ')')->execute(['a' => (int) $a['id'], 'k' => $kind, 'o' => self::optionOf($a), 's' => $signature, 'f' => $format,
            'n' => $number, 'e' => $effectiveOn, 'u' => $userId, 'fid' => $fileId]);
        return (int) $pdo->lastInsertId();
    }

    /** The footer line of the PDF (the Word file has it in its own footer). */
    public static function pdfReference(string $kind, string $number): string
    {
        return ($kind === 'addendum' ? 'Addendum to the Associate Agreement · ' . $number . ' · Add.01' : 'Associate Agreement · ' . $number . ' · Rev.00')
            . ' · Signature — NexaCrest: ________   Associate: ________';
    }
}
