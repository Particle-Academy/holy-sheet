<?php

declare(strict_types=1);

namespace HolySheet\Reader\Ods;

use DOMNode;
use HolySheet\Reader\ReadLimits;
use SimpleXMLElement;

/**
 * The text of a cell or annotation: its paragraphs, one line each.
 *
 * A paragraph is mixed content — runs, links, `text:s` for extra spaces,
 * `text:tab`, `text:line-break` — and its meaning depends on ORDER, which
 * SimpleXML does not expose. So each paragraph is walked as the DOM nodes it
 * is. Inside a paragraph, elements are matched by local name: the
 * only elements that change the text are all in the text namespace, and no
 * other namespace defines one with the same name.
 *
 * White space follows ODF 1.3 §6.1.2, the way LibreOffice applies it: a run of
 * space, tab, CR and LF characters in the XML is ONE space, and white space at
 * the start of a paragraph or straight after another collapsed space is
 * dropped. Spaces that matter are written as `text:s`, which is never collapsed.
 */
final class OdsText
{
    /** Elements whose text is not part of the paragraph (a note, a comment). */
    private const SKIPPED = ['annotation', 'note'];

    /** The most one count is read as: past every limit, and still an exact number. */
    private const MANY = 1000000000000000;

    /**
     * The `text:p` / `text:h` children joined with "\n", or null when there are none.
     * The spaces a `text:s` stands for are counted against `$limits` before they
     * are made: thirty bytes can ask for any number of them.
     */
    public static function paragraphs(SimpleXMLElement $element, ?ReadLimits $limits = null): ?string
    {
        $lines = [];
        foreach ($element->children(Ns::TEXT) as $name => $paragraph) {
            if ($name === 'p' || $name === 'h') {
                $lines[] = self::paragraph($paragraph, $limits);
            }
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    public static function paragraph(SimpleXMLElement $paragraph, ?ReadLimits $limits = null): string
    {
        $out = '';
        $ignoreSpace = true; // at the start of a paragraph, white space is dropped
        self::walk(dom_import_simplexml($paragraph), $limits, $out, $ignoreSpace);

        return $out;
    }

    private static function walk(DOMNode $parent, ?ReadLimits $limits, string &$out, bool &$ignoreSpace): void
    {
        for ($node = $parent->firstChild; $node !== null; $node = $node->nextSibling) {
            if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
                self::appendCharacters($out, (string) $node->nodeValue, $ignoreSpace);
                continue;
            }
            if ($node->nodeType !== XML_ELEMENT_NODE) continue;

            $name = $node->localName;
            if (in_array($name, self::SKIPPED, true)) continue;
            if ($name === 's') {
                $count = 1;
                foreach ($node->attributes as $attribute) {
                    if ($attribute->localName === 'c' && preg_match('/^\d+$/D', $attribute->nodeValue) === 1) {
                        $count = min(self::MANY, max(1, (int) $attribute->nodeValue));
                    }
                }
                if ($count > 1) $limits?->repeatedText($count);
                $out .= str_repeat(' ', $count);
                $ignoreSpace = false;
            } elseif ($name === 'tab') {
                $out .= "\t";
                $ignoreSpace = false;
            } elseif ($name === 'line-break') {
                $out .= "\n";
                $ignoreSpace = false;
            }
            self::walk($node, $limits, $out, $ignoreSpace);
        }
    }

    private static function appendCharacters(string &$out, string $chars, bool &$ignoreSpace): void
    {
        $length = strlen($chars);
        for ($i = 0; $i < $length; $i++) {
            $c = $chars[$i];
            if ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r") {
                if (!$ignoreSpace) {
                    $out .= ' ';
                    $ignoreSpace = true;
                }
                continue;
            }
            $out .= $c;
            $ignoreSpace = false;
        }
    }
}
