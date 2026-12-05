<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * App redesign (owner "approve all", 5 Dec 2026, mockup a10): the SOP as staff read it in the app.
 * The markdown files keep their decision numbers (D-266 …) for traceability; only the page shown in
 * the app leaves them out:
 *   - a bracket that only cites decisions — "(owner decision D-266, 7 Nov 2026)", "(D-280 / D-281)" — goes;
 *   - a bracket that also says something keeps its words — "(SWIFT / UTR; rule D-212)" → "(SWIFT / UTR)";
 *   - a decision number left in a heading or after a comma / dash goes;
 *   - a permission key in backticks (`manage_orders`) becomes the permission's own name when it has one.
 * A chapter page also gets an "On this page" list of its ## headings (each heading gets an id).
 * Same rules in Node helpers/sopText.js (tests compare both on the same sample text).
 */
final class SopText
{
    private const MONTHS = 'Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec';

    /** One decision reference: "owner decision D-245 P2", "rule D-212", "D-382 – D-385, D-389", "D-257 Phase 5". */
    private const DEC = '(?:(?:owner(?:\'s)?[ \t]+)?(?:decisions?|rule)[ \t]+)?D-\d+[a-z]?(?:[ \t]*(?:Phase|phase|P|point)[ \t]*\d+[a-z]?)?(?:[ \t]*(?:[,–—\/&]|-|to|and)[ \t]*D-\d+[a-z]?(?:[ \t]*(?:Phase|phase|P)[ \t]*\d+[a-z]?)?)*';

    /** Words that say nothing once the decision number and its date are gone. */
    private const GLUE = ['owner', "owner's", 'decision', 'decisions', 'rule', 'since', 'see', 'per', 'cf', 'and', 'the', 'from', 'under', 'by', 'on', 'of', 'made', 'also', 'changed', 'choices'];

    private static function date(): string
    {
        return '\d{1,2}[ \t]+(?:' . self::MONTHS . ')[a-z]*\.?[ \t]+\d{4}';
    }

    /** Leaves out decision references from a piece of markdown (see the class note). */
    public static function stripDecisionRefs(string $text): string
    {
        if (!preg_match('/\bD-\d/', $text)) {
            return $text;
        }
        $dec = self::DEC;
        $date = self::date();
        // 1. "**Since D-471** two tabs" → "Two tabs".
        $bold = '\*\*(?:Since|since|Per|per|Under|under|From|from)[ \t]+' . $dec . '(?:[ \t]*\([^()]*\))?\*\*';
        $text = (string) preg_replace_callback('/^([ \t]*(?:[-*>][ \t]+)?)' . $bold . '[ \t]*([a-z])/mu', static fn (array $m): string => $m[1] . strtoupper($m[2]), $text);
        $text = (string) preg_replace('/[ \t]*' . $bold . '/u', '', $text);
        // 2. Brackets that cite a decision (a bracket may run over two lines).
        $text = (string) preg_replace_callback('/((?:[ \t]*\n)?[ \t]*)\(([^()]*\bD-\d+[^()]*)\)(?=([,.;:)]?))/u', static function (array $m) use ($dec, $date): string {
            $inner = $m[2];
            $rest = (string) preg_replace(['/' . $dec . '/u', '/' . $date . '/u'], ' ', $inner);
            $words = preg_split('/[^\p{L}\p{N}₹%*`"\'_]+/u', strtolower($rest), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $words = array_values(array_filter($words, static fn (string $w): bool => !in_array($w, self::GLUE, true)));
            if ($words === []) {
                return ''; // the text either side keeps its own space
            }
            return $m[1] . '(' . preg_replace('/^[\s,;:—–-]+|[\s,;:—–-]+$/u', '', self::removeInline($inner)) . ')';
        }, $text);
        // 3. A decision number still in a line (a heading, after a comma or dash, inside a longer bracket).
        $lines = explode("\n", $text);
        foreach ($lines as $i => $line) {
            if (preg_match('/\bD-\d/', $line)) {
                $lines[$i] = self::removeInline($line);
            }
        }
        return implode("\n", $lines);
    }

    /** Takes decision numbers (and a date written right next to one) out of one line and tidies the separators. */
    private static function removeInline(string $text): string
    {
        $dec = self::DEC;
        $date = self::date();
        $sep = '\s*(?:[,;:]|—|–|-)?\s*(?:(?:since|see|per|under|by)[ \t]+)?';
        $text = (string) preg_replace([
            '/^([ \t]*(?:#+[ \t]+)?)(?:' . $date . '[ \t]*,[ \t]*)?' . $dec . '(?:[ \t]*,[ \t]*' . $date . ')?[ \t]*[:,;—–-][ \t]*/mu', // "## D-266: Who sees"
            '/' . $sep . '(?:' . $date . '[ \t]*,[ \t]*)?' . $dec . '(?:[ \t]*,[ \t]*' . $date . ')?(?=[ \t]*(?:[,;:.)*]|—|–|$))/mu',     // ", D-123", " — D-123, 4 Nov 2026"
            '/(?:' . $date . '[ \t]*,[ \t]*)?' . $dec . '(?:[ \t]*,[ \t]*' . $date . ')?[ \t]*[:,;—–-]?[ \t]*/u',                        // any other
        ], ['$1', '', ''], $text);
        return (string) preg_replace([
            '/\([ \t]*[,;:—–-][ \t]*/u', '/\s*[,;:—–-]?\s*\)/u', '/\([ \t]*\)/u', // tidy inside brackets
            '/[ \t]+([,;.:])/u', '/([,;])(?:[ \t]*[,;])+/u',
            '/\*\*[ \t]*\*\*/u',
            '/(?<=\S)[ \t]{2,}(?=\S)/u',
        ], ['(', ')', '', '$1', '$1', '', ' '], $text);
    }

    /**
     * The markdown as staff read it: decision references out, permission keys in words.
     * Text inside ``` fences is left alone.
     *
     * @param array<string,string> $permissionNames permission_key => name
     */
    public static function cleanMarkdown(string $markdown, array $permissionNames = []): string
    {
        $parts = preg_split('/(^[ \t]*```[^\n]*\n.*?^[ \t]*```[^\n]*$)/msu', str_replace(["\r\n", "\r"], "\n", $markdown), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                continue; // a fenced block
            }
            $part = self::stripDecisionRefs($part);
            if ($permissionNames !== []) {
                $part = (string) preg_replace_callback('/`([a-z][a-z0-9_]*)`/', static fn (array $m): string => $permissionNames[$m[1]] ?? $m[0], $part);
            }
            $parts[$i] = $part;
        }
        return implode('', $parts);
    }

    /** GitHub-style anchor of a heading: "Finding your way around" → "finding-your-way-around". */
    public static function slug(string $text): string
    {
        $text = mb_strtolower(trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $text = (string) preg_replace('/[^\p{L}\p{N}\s_-]/u', '', $text);
        return (string) preg_replace('/\s/u', '-', $text);
    }

    /**
     * Gives every <h2>/<h3> an id (GitHub-style, so links like 00-getting-started#finding-your-way-around
     * keep working) and lists the <h2> headings for "On this page".
     *
     * @return array{html:string,toc:list<array{id:string,text:string}>}
     */
    public static function withHeadingIds(string $html): array
    {
        $seen = [];
        $toc = [];
        $html = (string) preg_replace_callback('/<(h[23])>(.*?)<\/\1>/su', static function (array $m) use (&$seen, &$toc): string {
            $base = self::slug($m[2]);
            if ($base === '') {
                return $m[0];
            }
            $id = $base;
            $n = 0;
            while (isset($seen[$id])) {
                $id = $base . '-' . (++$n);
            }
            $seen[$id] = true;
            if ($m[1] === 'h2') {
                $toc[] = ['id' => $id, 'text' => trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))];
            }
            return '<' . $m[1] . ' id="' . htmlspecialchars($id, ENT_QUOTES) . '">' . $m[2] . '</' . $m[1] . '>';
        }, $html);
        return ['html' => $html, 'toc' => $toc];
    }

    /** The SOP index's own text: no first heading (the page has its own), no old "Menu paths" note, tables styled as lists. */
    public static function indexMarkdown(string $markdown): string
    {
        $markdown = (string) preg_replace('/\A\s*# [^\n]*\n/u', '', $markdown, 1);
        // The "Menu paths (11 Nov 2026) … 13 entries" note describes an old menu: left out (the file keeps it).
        $markdown = (string) preg_replace('/^> \*\*Menu paths[^\n]*(?:\n>[^\n]*)*\n?/mu', '', $markdown);
        return $markdown;
    }

    public static function listTables(string $html): string
    {
        return str_replace('<table>', '<table class="list">', $html);
    }

    /**
     * A chapter's name in the list, numbered one way: "Stage 1 · Enquiry & Quotation", "Departments, …",
     * "Overview & Permissions" (CA chapters sit under their own heading, so the "CA / Accounting —" prefix goes).
     */
    public static function chapterLabel(string $slug, string $title): string
    {
        $title = trim($title);
        if (preg_match('/^Stage\s+(\d+)\s*[—–-]\s*(.+)$/u', $title, $m)) {
            return 'Stage ' . $m[1] . ' · ' . trim($m[2]);
        }
        $title = (string) preg_replace('/^CA\s*\/\s*Accounting\s*[—–-]\s*/u', '', $title);
        $title = (string) preg_replace('/^(?:CA-)?\d+\s*(?:[—–.-]\s*)/u', '', $title);
        return trim($title);
    }

    /** Which fold a chapter sits in on the SOP index. */
    public static function group(string $slug): string
    {
        if (str_starts_with($slug, 'ca-')) {
            return 'ca';
        }
        if (str_starts_with($slug, '00-')) {
            return 'start';
        }
        if (preg_match('/^0[1-9]-stage/', $slug)) {
            return 'stages';
        }
        return 'modules';
    }

    /** fold key => title, in the order shown. */
    public const GROUPS = [
        'start' => 'Start here',
        'stages' => 'Order stages 1–9',
        'modules' => 'Admin, associates, pricing and other modules',
        'ca' => 'CA / Accounting',
    ];
}
