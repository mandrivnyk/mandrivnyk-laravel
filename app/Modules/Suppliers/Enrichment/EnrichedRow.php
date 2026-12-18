<?php

namespace App\Modules\Suppliers\Enrichment;

/**
 * P-682: what a supplier's source holds about one row.
 *
 * `attributes` are the supplier's OWN names and values, exactly as the source spells them - no mapping to
 * the catalogue's attributes happens here (that dictionary is content, the owner's, see the card's report).
 */
final class EnrichedRow
{
    /**
     * @param  list<string>  $images  absolute http(s) urls, in the source's order, without repeats
     * @param  list<array{name: string, value: string}>  $attributes
     * @param  ?string  $description  P-687: the offer's own `<description>`, raw - a REFERENCE for whoever writes
     *                                our text, never a text to publish. `null` when the offer has none.
     */
    public function __construct(
        public readonly array $images,
        public readonly array $attributes,
        public readonly ?string $description = null,
    ) {}

    /**
     * The window's lines about this row, HTML with every word escaped (the page does not count anything itself).
     *
     * @param  ?array<string, string>  $targets  P-686: the supplier's attribute map as `param => our attribute's
     *                                           label`. `null` - no map is shown (the lines are the source's own);
     *                                           an array - every line says where it would go, or «пропускається».
     */
    public function windowHtml(?array $targets = null): string
    {
        $html = '<br><br><strong>'.e(__('Буде прикріплено')).':</strong> '.e(__('фото')).': '.count($this->images);
        if ($this->attributes !== []) {
            // P-688: with a map the mapped lines ARE written (the ones the operator keeps below); without one (null, or a map with nothing in it) they are not.
            $html .= '<br>'.e(($targets ?? []) === []
                ? __('Характеристики з джерела (лише для перегляду, у товар не записуються)')
                : __('Характеристики з джерела (у товар лягають лише зіставлені й залишені нижче)')).':';
            foreach ($this->attributes as $pair) {
                $html .= '<br>· '.e($pair['name']).': '.e($pair['value']);
                if ($targets !== null) {
                    $html .= isset($targets[$pair['name']])
                        ? ' → '.e($targets[$pair['name']])
                        : ' → <em>'.e(__('пропускається')).'</em>';
                }
            }
        }

        return $html;
    }
}
