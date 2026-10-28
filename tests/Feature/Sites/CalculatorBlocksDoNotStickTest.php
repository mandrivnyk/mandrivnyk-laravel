<?php

namespace Tests\Feature\Sites;

use Tests\Browser\NarrowStorefrontTest;
use Tests\TestCase;

/**
 * docs/tasks/P-537: the gap between two neighbouring blocks of the calculator belongs to the CONTAINER.
 *
 * Before this card every block decided how much to leave UNDER itself and left nothing above: the deposit carried
 * `margin: 0 16px 16px`, the variant `0 16px 12px`, the submit `0 0 16px`. While the blocks stood in one order that
 * happened to add up; the moment the deposit appeared between the quantity and the choice (P-492, P-508) it stopped,
 * and the yellow strip stood flush against the quantity field - which is the screenshot the owner sent on 28.10.
 *
 * So this test does not measure a gap. It holds the RULE: no block of the calculator carries a vertical margin of
 * its own, and the two containers that hold them declare one and the same gap. A block added tomorrow then stands
 * in place by itself, which is the only way this does not come back.
 */
class CalculatorBlocksDoNotStickTest extends TestCase
{
    private const CSS = 'public/css/storefront.css';

    /** The seven blocks of the calculator (P-459 fixed their ORDER; this card only their spacing). */
    private const BLOCKS = [
        '.calculator__form',
        '.calculator__closed, .calculator__note',
        '.calculator__price',
        '.calculator .calculator__deposit',
        '.calculator__offer',
        '.calculator__variant',
        '.calculator__submit',
    ];

    private function css(): string
    {
        return (string) file_get_contents(base_path(self::CSS));
    }

    /** @return list<string> every declaration block of the selector, as written */
    private function rules(string $selector): array
    {
        $found = [];
        foreach (explode('}', $this->css()) as $chunk) {
            [$head, $body] = array_pad(explode('{', $chunk, 2), 2, '');
            if (trim(preg_replace('~\s+~', ' ', (string) strrchr("\n".$head, "\n")) ?? '') === $selector) {
                $found[] = trim((string) $body);
            }
        }

        return $found;
    }

    /** The top and bottom of a `margin`/`margin-top`/`margin-bottom` shorthand, in the order written. */
    private function verticals(string $body): array
    {
        $out = [];
        foreach (explode(';', $body) as $declaration) {
            [$property, $value] = array_pad(array_map('trim', explode(':', $declaration, 2)), 2, '');
            if ($property === 'margin') {
                $parts = preg_split('~\s+~', $value) ?: [];
                $out[] = $parts[0];
                $out[] = count($parts) >= 3 ? $parts[2] : $parts[0];
            }
            if ($property === 'margin-top' || $property === 'margin-bottom') {
                $out[] = $value;
            }
        }

        return $out;
    }

    public function test_no_block_of_the_calculator_carries_a_vertical_margin_of_its_own(): void
    {
        $guilty = [];
        foreach (self::BLOCKS as $selector) {
            $rules = $this->rules($selector);
            $this->assertNotSame([], $rules, $selector.': the test names a selector the stylesheet does not have');
            foreach ($rules as $body) {
                foreach ($this->verticals($body) as $value) {
                    if ($value !== '0') {
                        $guilty[] = $selector.': '.$value;
                    }
                }
            }
        }

        $this->assertSame([], $guilty, 'a vertical margin on a block is the bug of P-537: the gap belongs to the container');
    }

    public function test_the_two_containers_declare_one_and_the_same_gap(): void
    {
        $outer = $this->rules('.calculator');
        $inner = $this->rules('.calculator form[data-cart-add]');
        $this->assertCount(1, $outer);
        $this->assertCount(1, $inner);

        // One number, written once: the blocks of the box and the two inside the posting form cannot drift apart.
        $this->assertMatchesRegularExpression('~--calculator-gap:\s*16px~', $outer[0], 'the gap is named on the container');
        foreach ([$outer[0], $inner[0]] as $body) {
            $this->assertStringContainsString('display: flex', $body);
            $this->assertStringContainsString('flex-direction: column', $body);
            $this->assertStringContainsString('gap: var(--calculator-gap)', $body, 'both containers take the SAME gap');
        }
    }

    /**
     * «На телефоні проміжки ті самі»: not a second set of rules under a width, which is how two answers to one
     * question start. The narrow window is looked at in {@see NarrowStorefrontTest} and by the eye.
     */
    public function test_no_media_query_gives_the_calculator_a_second_set_of_gaps(): void
    {
        $inside = [];
        foreach ($this->mediaBlocks() as $block) {
            foreach (['--calculator-gap', 'calculator__deposit', 'calculator__submit', 'calculator__variant', 'calculator__price'] as $needle) {
                if (str_contains($block, $needle)) {
                    $inside[] = $needle;
                }
            }
        }

        $this->assertNotSame([], $this->mediaBlocks(), 'the file really has width rules, or this test reads nothing');
        $this->assertSame([], $inside, 'a width-specific gap would be a second answer to the same question');
    }

    /**
     * The body of every `@media` rule, braces balanced - the whole point being to look INSIDE them and nowhere else.
     * My first attempt split the file on `@media` and then read to the end of it, so it matched the entire
     * stylesheet and said every block was width-specific. A reader that reads too much fails the same way as one
     * that reads too little, and only the brace count tells them apart.
     *
     * @return list<string>
     */
    private function mediaBlocks(): array
    {
        $css = $this->css();
        $blocks = [];
        $at = 0;
        while (($at = strpos($css, '@media', $at)) !== false) {
            $open = strpos($css, '{', $at);
            if ($open === false) {
                break;
            }
            $depth = 0;
            for ($i = $open; $i < strlen($css); $i++) {
                $depth += $css[$i] === '{' ? 1 : ($css[$i] === '}' ? -1 : 0);
                if ($depth === 0) {
                    $blocks[] = substr($css, $open + 1, $i - $open - 1);
                    $at = $i;
                    break;
                }
            }
            if ($depth !== 0) {
                break;
            }
        }

        return $blocks;
    }
}
