<?php

namespace App\Modules\Sites\Seo;

/**
 * P-320: the `<title>` and the meta description of a blog post.
 *
 * There is no mask for the blog (the `titlemask` plugin knows product, category, tag, page and
 * brand only): the rule is the blog app's own, `blogFrontendPostAction::frontendExecute()` of the
 * rental shop (lines 96-103, 271-286):
 *
 * - title: the post's own `meta_title`, otherwise the post title as it is. PHP truthiness: `''` and
 *   `'0'` are empty, `' '` is not;
 * - description: the post's own `meta_description` (trimmed), otherwise a text made of the post
 *   itself - the text before the cut when there is one, else the whole text: scripts and styles
 *   cut out, tags stripped, entities decoded, whitespace collapsed, and up to 155 characters; a
 *   longer one is cut at the last space when that space is past character 110, loses trailing
 *   `, . ; : — -` and ends in a full stop.
 *
 * Nothing here may touch the park's stock or bookings (ADR 0010): the inputs are strings of the post.
 */
final class BlogPostMeta
{
    /**
     * @return array{title: string, description: string}
     */
    public static function for(string $title, ?string $ownTitle, ?string $ownDescription, string $body, ?string $bodyBeforeCut): array
    {
        $description = trim((string) $ownDescription);

        return [
            'title' => ($ownTitle !== null && $ownTitle !== '' && $ownTitle !== '0') ? $ownTitle : $title,
            'description' => $description !== '' ? $description : self::describe(($bodyBeforeCut !== null && $bodyBeforeCut !== '' && $bodyBeforeCut !== '0') ? $bodyBeforeCut : $body),
        ];
    }

    private static function describe(string $html): string
    {
        $text = (string) preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', ' ', $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text, 'UTF-8') <= 155) {
            return $text;
        }

        $text = mb_substr($text, 0, 155, 'UTF-8');
        $space = mb_strrpos($text, ' ', 0, 'UTF-8');
        if ($space !== false && $space > 110) {
            $text = mb_substr($text, 0, $space, 'UTF-8');
        }

        return rtrim($text, " \t\n\r\0\x0B,.;:—-").'.';
    }
}
