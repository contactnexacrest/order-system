<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Owner decision D-451 (3 Dec 2026): the associate agreement as a PDF. The PDF is made from the SAME filled Word file
 * (one source — the Word copy and the PDF can never differ): the Word XML that build_associate_agreement.py writes
 * (tables, shaded cells, paragraphs, bold / italic / coloured runs, images, page breaks) is turned into plain HTML and
 * printed by the app's PDF renderer (dompdf here, Chromium in Node) with the running footer "<agreement no.> · Page n of N".
 * Only the structures the generator writes are handled. Owner 4 Dec 2026 (confirmed twice): professional page flow —
 * a clause section flows across pages with its heading kept beside its first clauses, a heading bar stays with what
 * follows it, and a table's heading row repeats on the next page. Node twin: src/services/associateAgreementPdf.js.
 */
final class AssociateAgreementPdf
{
    private const EMU_PER_PT = 12700;

    /** @param array<string,mixed>|null $watermark D-501: the Final watermark's text layer (DocumentGenerationService::finalWatermark()) */
    public static function htmlFromDocx(string $docxPath, ?array $watermark = null): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($docxPath) !== true) {
            throw new \RuntimeException('The agreement file could not be opened.');
        }
        $xml = (string) $zip->getFromName('word/document.xml');
        $rels = (string) $zip->getFromName('word/_rels/document.xml.rels');
        $images = [];
        preg_match_all('#<Relationship [^>]*Id="([^"]+)"[^>]*Target="(media/[^"]+)"#', $rels, $m, PREG_SET_ORDER);
        foreach ($m as $r) {
            $data = $zip->getFromName('word/' . $r[2]);
            if ($data !== false) {
                $ext = strtolower(pathinfo($r[2], PATHINFO_EXTENSION));
                $images[$r[1]] = 'data:image/' . ($ext === 'jpg' ? 'jpeg' : $ext) . ';base64,' . base64_encode($data);
            }
        }
        $zip->close();
        $body = preg_match('#<w:body>(.*)</w:body>#s', $xml, $b) ? $b[1] : $xml;
        $body = (string) preg_replace('#<w:sectPr.*?</w:sectPr>#s', '', $body);
        // Blocks in order. A heading bar is kept on the same page as what follows it; a long clause section flows
        // across pages with its heading kept beside its first clauses (no heading alone at the bottom of a page).
        preg_match_all('#<w:tbl[ >].*?</w:tbl>|<w:p[ >].*?</w:p>|<w:p/>#s', $body, $m);
        $blocks = [];
        foreach ($m[0] as $block) {
            if (str_starts_with($block, '<w:tbl')) {
                $blocks[] = self::tableBlock($block, $images);
            } else {
                $blocks[] = ['html' => self::paragraph($block, $images), 'bar' => false, 'len' => strlen(strip_tags($block)), 'spacer' => trim(strip_tags($block)) === ''];
            }
        }
        $html = '';
        for ($i = 0, $n = count($blocks); $i < $n; $i++) {
            $b = $blocks[$i];
            if ($b['bar']) {
                $j = $i + 1;
                $glue = '';
                while ($j < $n && $blocks[$j]['spacer']) {
                    $glue .= $blocks[$j]['html'];
                    $j++;
                }
                if ($j < $n && $blocks[$j]['len'] < 1800) { // bar + a short block: one unbreakable unit
                    $html .= '<div class="keep">' . $b['html'] . $glue . $blocks[$j]['html'] . '</div>';
                    $i = $j;
                    continue;
                }
                if ($j < $n && isset($blocks[$j]['head'])) { // bar + the first rows of a long table
                    $html .= '<div class="keep">' . $b['html'] . $glue . $blocks[$j]['head'] . '</div>' . $blocks[$j]['tail'];
                    $i = $j;
                    continue;
                }
            }
            $html .= $b['html'];
        }
        return '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'
            . '@page { size: A4; margin: 12.7mm 15mm 18mm 15mm; }'
            . 'body { font-family: Aptos, Carlito, Calibri, sans-serif; font-size: 9pt; color: #000; margin: 0; }'
            . 'table { border-collapse: collapse; width: 100%; page-break-inside: auto; } tr { page-break-inside: avoid; }'
            . 'td { vertical-align: top; } p { margin: 0; line-height: 1.25; } .pb { page-break-before: always; height: 0; }'
            . '.keep { page-break-inside: avoid; } .sec-head { page-break-after: avoid; } thead { display: table-header-group; }'
            . ($wm = DocumentGenerationService::watermarkTextHtml($watermark ?? []))['style']
            . '</style></head><body>' . $wm['div'] . $html . '</body></html>';
    }

    private static function twipsToPt(string $v): string
    {
        return rtrim(rtrim(number_format(((int) $v) / 20, 2, '.', ''), '0'), '.') . 'pt';
    }

    /** A table as a block: a one-column "section" (heading row + clauses) becomes flowing boxes; a heading bar is marked. */
    private static function tableBlock(string $tbl, array $images): array
    {
        preg_match_all('#<w:gridCol w:w="(\d+)"/>#', $tbl, $g);
        preg_match_all('#<w:tr[ >].*?</w:tr>|<w:tr>.*?</w:tr>#s', $tbl, $rows);
        $len = strlen(strip_tags($tbl));
        $navy = static fn (string $tr): bool => (bool) preg_match('#w:fill="17233A"#i', $tr);
        if (count($g[1]) === 1) {
            if (count($rows[0]) === 1 && $navy($rows[0][0])) { // a heading bar on its own
                return ['html' => self::table($tbl, $images), 'bar' => true, 'len' => $len, 'spacer' => false];
            }
            if (count($rows[0]) === 2 && $navy($rows[0][0])) { // a clause section: heading + its clauses
                $head = self::table('<w:tbl>' . (preg_match('#<w:tblPr>.*?</w:tblPr>#s', $tbl, $pr) ? $pr[0] : '') . '<w:tblGrid>' . implode('', array_map(static fn ($w) => '<w:gridCol w:w="' . $w . '"/>', $g[1])) . '</w:tblGrid>' . $rows[0][0] . '</w:tbl>', $images);
                preg_match_all('#<w:p[ >].*?</w:p>|<w:p/>#s', (string) preg_replace('#<w:tcPr>.*?</w:tcPr>#s', '', $rows[0][1]), $ps);
                $paras = array_map(static fn (string $p): string => self::paragraph($p, $images), $ps[0]);
                $fill = preg_match('#w:fill="([0-9A-Fa-f]{6})"#', $rows[0][1], $f) ? $f[1] : 'F9FAFB';
                $box = static fn (string $inner, string $extra): string => '<div style="background:#' . $fill . ';border:0.5pt solid #D0D8E4;border-top:none;padding:3pt 8pt;' . $extra . '">' . $inner . '</div>';
                $first = implode('', array_slice($paras, 0, 2));
                $rest = implode('', array_slice($paras, 2));
                $html = '<div class="keep">' . $head . $box($first, $rest === '' ? 'margin-bottom:0;' : 'border-bottom:none;padding-bottom:0;') . '</div>'
                    . ($rest !== '' ? $box($rest, 'padding-top:0;') : '');
                return ['html' => $html, 'bar' => false, 'len' => $len, 'spacer' => false];
            }
        }
        // A table with columns: its navy heading row repeats on each page; with a heading bar before it the first rows stay with the bar.
        $html = self::table($tbl, $images);
        $out = ['html' => $html, 'bar' => false, 'len' => $len, 'spacer' => false];
        if (count($rows[0]) > 3) {
            $cut = strpos($html, '</tr>', strpos($html, '</tr>', strpos($html, '</tr>') + 5) + 5);
            if ($cut !== false) {
                $out['head'] = substr($html, 0, $cut + 5) . '</table>';
                $open = substr($html, 0, strpos($html, '>') + 1);
                $out['tail'] = $open . substr($html, $cut + 5);
            }
        }
        return $out;
    }

    private static function table(string $tbl, array $images): string
    {
        $noBorders = str_contains((string) (preg_match('#<w:tblBorders>(.*?)</w:tblBorders>#s', $tbl, $tb) ? $tb[1] : ''), 'w:val="none"');
        preg_match_all('#<w:gridCol w:w="(\d+)"/>#', $tbl, $g);
        $total = array_sum(array_map('intval', $g[1])) ?: 1;
        $out = '<table style="width:100%;table-layout:fixed">';
        preg_match_all('#<w:tr[ >].*?</w:tr>|<w:tr>.*?</w:tr>#s', $tbl, $rows);
        foreach ($rows[0] as $ri => $tr) {
            $isHead = $ri === 0 && count($g[1]) > 1 && preg_match('#w:fill="17233A"#i', $tr) && count($rows[0]) > 1;
            $out .= $isHead ? '<thead><tr>' : '<tr>';
            preg_match_all('#<w:tc>.*?</w:tc>#s', $tr, $cells);
            foreach ($cells[0] as $tc) {
                $w = preg_match('#<w:tcW w:w="(\d+)"#', $tc, $cw) ? (int) $cw[1] : 0;
                $fill = preg_match('#<w:shd [^>]*w:fill="([0-9A-Fa-f]{6})"#', $tc, $cf) ? $cf[1] : 'FFFFFF';
                $padV = preg_match('#<w:tcMar><w:top w:w="(\d+)"#', $tc, $mt) ? self::twipsToPt($mt[1]) : '3pt';
                $padH = preg_match('#<w:left w:w="(\d+)" w:type="dxa"/>#', $tc, $ml) ? self::twipsToPt($ml[1]) : '6pt';
                $cellNoBorder = $noBorders || str_contains($tc, '<w:top w:val="nil"/>');
                $border = $cellNoBorder ? 'border:none' : 'border:0.5pt solid #D0D8E4';
                $inner = (string) preg_replace('#<w:tcPr>.*?</w:tcPr>#s', '', $tc);
                $content = '';
                preg_match_all('#<w:p[ >].*?</w:p>|<w:p/>#s', $inner, $ps);
                foreach ($ps[0] as $p) {
                    $content .= self::paragraph($p, $images);
                }
                $out .= '<td style="width:' . round($w / $total * 100, 2) . '%;background:#' . $fill . ';padding:' . $padV . ' ' . $padH . ';' . $border . '">' . $content . '</td>';
            }
            $out .= $isHead ? '</tr></thead>' : '</tr>';
        }
        return $out . '</table>';
    }

    private static function paragraph(string $p, array $images): string
    {
        if (str_contains($p, '<w:br w:type="page"/>')) {
            return '<div class="pb"></div>';
        }
        $ppr = preg_match('#<w:pPr>(.*?)</w:pPr>#s', $p, $pp) ? $pp[1] : '';
        $style = 'margin:' . (preg_match('#w:before="(\d+)"#', $ppr, $sb) ? self::twipsToPt($sb[1]) : '0') . ' 0 ' . (preg_match('#w:after="(\d+)"#', $ppr, $sa) ? self::twipsToPt($sa[1]) : '0') . ' 0;';
        if (preg_match('#<w:ind w:left="(\d+)"(?: w:hanging="(\d+)")?#', $ppr, $ind)) {
            $style .= 'padding-left:' . self::twipsToPt($ind[1]) . ';' . (!empty($ind[2]) ? 'text-indent:-' . self::twipsToPt($ind[2]) . ';' : '');
        }
        if (preg_match('#<w:jc w:val="(\w+)"/>#', $ppr, $jc)) {
            $style .= 'text-align:' . ($jc[1] === 'both' ? 'justify' : $jc[1]) . ';';
        }
        if (str_contains($ppr, '<w:pBdr><w:top ')) {
            $style .= 'border-top:0.75pt solid #000;padding-top:3pt;';
        }
        $runs = '';
        preg_match_all('#<w:r>.*?</w:r>|<w:r [^>]*>.*?</w:r>#s', $p, $rs);
        foreach ($rs[0] as $r) {
            $runs .= self::run($r, $images);
        }
        return '<p style="' . $style . '">' . ($runs === '' ? '&#8203;' : $runs) . '</p>';
    }

    private static function run(string $r, array $images): string
    {
        if (preg_match('#r:embed="([^"]+)"#', $r, $e)) {
            $cx = preg_match('#<wp:extent cx="(\d+)" cy="(\d+)"#', $r, $ex) ? [(int) $ex[1], (int) $ex[2]] : [0, 0];
            return isset($images[$e[1]]) ? '<img src="' . $images[$e[1]] . '" style="width:' . round($cx[0] / self::EMU_PER_PT, 1) . 'pt;height:' . round($cx[1] / self::EMU_PER_PT, 1) . 'pt">' : '';
        }
        $rpr = preg_match('#<w:rPr>(.*?)</w:rPr>#s', $r, $rp) ? $rp[1] : '';
        $css = '';
        if (str_contains($rpr, '<w:b/>')) {
            $css .= 'font-weight:bold;';
        }
        if (str_contains($rpr, '<w:i/>')) {
            $css .= 'font-style:italic;';
        }
        if (preg_match('#<w:color w:val="([0-9A-Fa-f]{6})"/>#', $rpr, $c)) {
            $css .= 'color:#' . $c[1] . ';';
        }
        if (preg_match('#<w:sz w:val="(\d+)"/>#', $rpr, $s)) {
            $css .= 'font-size:' . ((int) $s[1] / 2) . 'pt;';
        }
        if (str_contains($rpr, '<w:highlight w:val="yellow"/>')) {
            $css .= 'background:#FFFF00;';
        }
        $text = '';
        preg_match_all('#<w:t(?: [^>]*)?>(.*?)</w:t>|<w:t/>|<w:br/>|<w:tab/>#s', $r, $ts, PREG_SET_ORDER);
        foreach ($ts as $t) {
            $text .= match ($t[0]) {
                '<w:br/>' => '<br>',
                '<w:tab/>' => '&nbsp;&nbsp;&nbsp;&nbsp;',
                '<w:t/>' => '',
                default => str_replace('  ', ' &nbsp;', htmlspecialchars(html_entity_decode($t[1], ENT_XML1 | ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8')),
            };
        }
        if (str_contains($r, '<w:fldChar') || str_contains($r, '<w:instrText')) {
            return '';
        }
        return $text === '' ? '' : ($css === '' ? $text : '<span style="' . $css . '">' . $text . '</span>');
    }
}
