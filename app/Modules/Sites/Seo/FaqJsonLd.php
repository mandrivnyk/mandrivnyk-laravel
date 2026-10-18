<?php

namespace App\Modules\Sites\Seo;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * P-360: the `FAQPage` block of a static page, made from the questions the page itself prints.
 *
 * Legacy prints the block from a theme file (`schema.org.faq.html`) that holds five hand-written
 * questions on `/faq/` and `/ru/faq/` and nothing anywhere else; the page it sits on has 26 of them,
 * with other answers. A copy of the theme text would be data that exists nowhere in ours, so the
 * block is read from the stored text of the page instead: every `.faq-item` with its `.faq-question`
 * and `.faq-answer`, tags stripped and whitespace collapsed. The types are the snapshot's
 * (`FAQPage`, `Question`, `Answer`); the questions are more than legacy's five and are the page's.
 *
 * A page with no such item (thirteen of the fifteen static pages) gets no block - the rule is the
 * content, not the address, and an item with an empty question or answer is left out.
 *
 * Nothing about the park's stock or bookings is in it (ADR 0010): the input is the page's own text.
 */
final class FaqJsonLd
{
    private const CLASS_TEST = 'contains(concat(" ", normalize-space(@class), " "), " %s ")';

    /** @return ?array<string, mixed> */
    public static function block(string $html): ?array
    {
        if (! str_contains($html, 'faq-item')) {
            return null;
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><div>'.$html.'</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($document);
        $entities = [];
        foreach ($xpath->query('//div['.sprintf(self::CLASS_TEST, 'faq-item').']') ?: [] as $item) {
            $question = $xpath->query('.//*['.sprintf(self::CLASS_TEST, 'faq-question').']', $item)?->item(0);
            $answer = $xpath->query('.//*['.sprintf(self::CLASS_TEST, 'faq-answer').']', $item)?->item(0);
            if (! $question instanceof DOMElement || ! $answer instanceof DOMElement) {
                continue;
            }
            foreach (iterator_to_array($xpath->query('.//*['.sprintf(self::CLASS_TEST, 'faq-icon').']', $question) ?: []) as $icon) {
                $icon->parentNode?->removeChild($icon);
            }

            $name = self::text($question);
            $text = self::text($answer);
            if ($name === '' || $text === '') {
                continue;
            }
            $entities[] = ['@type' => 'Question', 'name' => $name, 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $text]];
        }

        return $entities === [] ? null : ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities];
    }

    /** Elements that end a line: their text never runs into the next one's (`</p><ul>` is a break, `<strong>` is not). */
    private const BREAKS = ['p', 'div', 'ul', 'ol', 'li', 'br', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table', 'tr', 'td', 'th', 'blockquote'];

    private static function text(DOMElement $element): string
    {
        $document = $element->ownerDocument;
        foreach (iterator_to_array($element->getElementsByTagName('*')) as $child) {
            if (in_array(strtolower($child->nodeName), self::BREAKS, true)) {
                $child->parentNode?->insertBefore($document->createTextNode(' '), $child);
                $child->parentNode?->insertBefore($document->createTextNode(' '), $child->nextSibling);
            }
        }

        return trim((string) preg_replace('/\s+/u', ' ', $element->textContent));
    }
}
