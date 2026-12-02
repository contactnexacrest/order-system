<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;
use App\Helpers\MoneyFormat;

/**
 * Owner decision D-445 (2 Dec 2026, confirmed twice; builds on D-438 and D-442 point 5c): "Download agreement (filled)"
 * on the associate page. The Word template from the Reference Library (the Agreement, or the one-page Addendum for an
 * associate who signed the earlier template) is filled with what the app knows about this associate — name, contact,
 * code, his own ladder (own → brand → company), the highest commission rate, his new-client target and the minimum
 * order value. Every other [placeholder] stays yellow, to be completed at signing. Nothing is stored; every download
 * is in the Audit Log. Node twin: src/services/associateAgreementFill.js (same values, same text).
 */
final class AssociateAgreementFill
{
    public const FILES = [
        'agreement' => 'associate_agreement_template.docx',
        'addendum' => 'associate_agreement_addendum_template.docx',
    ];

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

    /**
     * What is filled in: [row label in Schedule A => value] and [exact placeholder text => value].
     *
     * @return array{rows: array<string,string>, texts: array<string,string>}
     */
    public static function values(array $a): array
    {
        $trim = static fn (float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $rows = [
            "The Associate's ladder" => self::ladderText($a),
            'Highest Commission Rate' => $trim(AssociateTopRate::maxPct()) . '%',
            'New-Client Target' => (string) AssociateTopRate::targetFor($a)[0],
            'Minimum Order Value' => '₹' . MoneyFormat::indian(AssociateRules::minOrderInr((int) $a['id']), 0),
        ];
        $texts = [];
        foreach ([
            '[Associate full legal name as per ID]' => $a['name'] ?? null,
            '[Full residential address]' => $a['address'] ?? null,
            '[India / Country]' => $a['country'] ?? null,
            '[PAN]' => $a['pan'] ?? null,
            '[GSTIN / Not registered]' => $a['gstin'] ?? null,
            '[Associate e-mail]' => $a['email'] ?? null,
            '[Associate phone]' => $a['phone'] ?? null,
            '[Code]' => $a['personal_code'] ?? null,
        ] as $k => $v) {
            if ($v !== null && trim((string) $v) !== '') {
                $texts[$k] = trim((string) $v);
            }
        }
        return ['rows' => $rows, 'texts' => $texts];
    }

    /** Fills word/document.xml: the run's text is replaced and its yellow highlight removed. */
    public static function fillXml(string $xml, array $values): string
    {
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
        $unhighlight = static function (string $xml, int $tAt, string $value) use ($esc): string {
            $rStart = strrpos(substr($xml, 0, $tAt), '<w:r>');
            $rEnd = strpos($xml, '</w:r>', $tAt);
            if ($rStart === false || $rEnd === false) {
                return $xml;
            }
            $run = substr($xml, $rStart, $rEnd - $rStart);
            $run = str_replace('<w:highlight w:val="yellow"/>', '', $run);
            $run = (string) preg_replace('#<w:t xml:space="preserve">.*?</w:t>#s', '<w:t xml:space="preserve">' . $esc($value) . '</w:t>', $run, 1);
            return substr($xml, 0, $rStart) . $run . substr($xml, $rEnd);
        };
        foreach ($values['rows'] as $label => $value) {
            $at = strpos($xml, '>' . $esc($label) . '</w:t>');
            if ($at === false) {
                continue;
            }
            $end = strpos($xml, '</w:tr>', $at);
            $hl = strpos($xml, '<w:highlight w:val="yellow"/>', $at);
            if ($end === false || $hl === false || $hl > $end) {
                continue;
            }
            $tAt = strpos($xml, '<w:t xml:space="preserve">', $hl);
            if ($tAt !== false && $tAt < $end) {
                $xml = $unhighlight($xml, $tAt, $value);
            }
        }
        foreach ($values['texts'] as $placeholder => $value) {
            $needle = '<w:t xml:space="preserve">' . $esc($placeholder) . '</w:t>';
            while (($at = strpos($xml, $needle)) !== false) {
                $xml = $unhighlight($xml, $at, $value);
            }
        }
        return $xml;
    }

    /** The filled document as a temporary file path, or null when the template is missing. */
    public static function build(array $associate, string $kind): ?string
    {
        $file = self::FILES[$kind] ?? null;
        $src = $file !== null ? rtrim(Env::storageBasePath(), '/') . '/assets/reference_library/' . $file : '';
        if ($file === null || !is_file($src)) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'agr') . '.docx';
        copy($src, $tmp);
        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) {
            return null;
        }
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->addFromString('word/document.xml', self::fillXml($xml, self::values($associate)));
        $zip->close();
        return $tmp;
    }
}
