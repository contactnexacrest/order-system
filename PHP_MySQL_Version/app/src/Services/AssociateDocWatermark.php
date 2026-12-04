<?php

declare(strict_types=1);

namespace App\Services;

/**
 * D-501 (owner 5 Dec 2026: "doesn't our agreement should have the watermark, like all other documents"; "can we use the same
 * watermark setting which we already have in our DB"; "yes payment advice too"; confirm 1 and confirm 2): the associate
 * agreement and Addendum (Word) carry the Final watermark of Settings › Watermarks on every page, exactly as an approved
 * order document's Word copy does (DocxComponents::addWatermark — the same picture, in the page header). A template-built
 * Word file has no PHPWord section, so the header part is added to the file here. Node twin: services/associateDocWatermark.js.
 */
final class AssociateDocWatermark
{
    private const REL_ID = 'rIdNxWatermark';

    /** Adds the watermark header to every section of the open Word file. Nothing is added when the watermark is off. */
    public static function addToDocx(\ZipArchive $zip, array $watermark): void
    {
        $png = Docx\DocxComponents::watermarkPng($watermark);
        if ($png === null || !is_file($png)) {
            return;
        }
        [$w, $h] = (static function (string $p): array { $i = @getimagesize($p); return $i ? [(int) $i[0], (int) $i[1]] : [300, 150]; })($png);
        $zip->addFromString('word/media/nx_watermark.png', (string) file_get_contents($png));
        $zip->addFromString('word/header_nx_watermark.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:hdr xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w10="urn:schemas-microsoft-com:office:word" xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:p><w:r><w:pict><v:shape type="#_x0000_t75" stroked="f" style="position:absolute; width:' . $w . 'pt; height:' . $h . 'pt; z-index:-251658240; mso-position-horizontal:center; mso-position-horizontal-relative:margin; mso-position-vertical:center; mso-position-vertical-relative:margin;">'
            . '<w10:wrap anchorx="margin" anchory="margin"/><v:imagedata r:id="rId1" o:title=""/></v:shape></w:pict></w:r></w:p></w:hdr>'); // centred on the page, behind the text (as Word places its own watermarks)
        $zip->addFromString('word/_rels/header_nx_watermark.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/nx_watermark.png"/></Relationships>');
        $rels = (string) $zip->getFromName('word/_rels/document.xml.rels');
        if (!str_contains($rels, self::REL_ID)) {
            $zip->addFromString('word/_rels/document.xml.rels', str_replace('</Relationships>', '<Relationship Id="' . self::REL_ID . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header" Target="header_nx_watermark.xml"/></Relationships>', $rels));
        }
        $types = (string) $zip->getFromName('[Content_Types].xml');
        if (!preg_match('#<Default Extension="png"#i', $types)) {
            $types = str_replace('</Types>', '<Default Extension="png" ContentType="image/png"/></Types>', $types);
        }
        if (!str_contains($types, '/word/header_nx_watermark.xml')) {
            $types = str_replace('</Types>', '<Override PartName="/word/header_nx_watermark.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/></Types>', $types);
        }
        $zip->addFromString('[Content_Types].xml', $types);
        $doc = (string) $zip->getFromName('word/document.xml');
        $doc = preg_replace('#<w:headerReference w:type="default"[^>]*/>#', '', $doc) ?? $doc; // the template has none; never two
        $doc = preg_replace('#(<w:sectPr(?:\s[^>]*)?>)#', '$1<w:headerReference w:type="default" r:id="' . self::REL_ID . '"/>', $doc) ?? $doc;
        $zip->addFromString('word/document.xml', $doc);
    }
}
