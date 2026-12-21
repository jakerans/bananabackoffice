<?php

namespace App\Support\Pricing;

use Closure;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use Illuminate\Support\HtmlString;

/**
 * Only the editor opts into formatting. Existing notes, imports and pricing
 * labels are literal text, even if they happen to contain markup.
 */
final class EstimateText
{
    public const string PREFIX = '<!--estimate-rich-->';

    /** @return list<string|Closure> */
    public static function rules(int $characters): array
    {
        return ['bail', 'nullable', 'string', 'max:65535', static function (string $attribute, string $value, Closure $fail) use ($characters): void {
            if (strlen($value) > 65535 || strlen(self::clean($value)) > 65535) {
                $fail(__('Please shorten the text or simplify the formatting.'));
            } elseif (mb_strlen(self::plain($value)) > $characters) {
                $fail(__('validation.max.string', ['attribute' => $attribute, 'max' => $characters]));
            }
        }];
    }

    public static function clean(?string $value, bool $links = true): string
    {
        $value = trim((string) $value);
        if (! str_starts_with($value, self::PREFIX)) {
            return $value;
        }

        $html = self::render($value, $links);

        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)) === '' ? '' : self::PREFIX.$html;
    }

    public static function optional(?string $value): ?string
    {
        $text = self::clean($value);

        return $text === '' ? null : $text;
    }

    public static function html(?string $value, bool $links = true): HtmlString
    {
        $value = (string) $value;

        return new HtmlString(str_starts_with($value, self::PREFIX) ? self::render($value, $links) : e($value));
    }

    /** Keep agreement snapshots, handoff and production records plain. */
    public static function plain(?string $value): string
    {
        $value = (string) $value;
        if (! str_starts_with($value, self::PREFIX)) {
            return $value;
        }

        // Browsers can start the first line as bare text and place each
        // following line in a div. Preserve both sides of block boundaries.
        $html = preg_replace('/(?<!<\/div>|<\/p>|<\/li>|<br>)<(?:div|p|li)>/', "\n", self::render($value));
        $html = str_replace(['<br>', '</div>', '</p>', '</li>'], "\n", (string) $html);

        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }

    public static function nullablePlain(?string $value): ?string
    {
        return $value === null ? null : self::plain($value);
    }

    public static function withLabel(string $label, ?string $description, ?string $clientNote = null): string
    {
        if (filled($clientNote)) {
            $parts = array_filter([e($label), self::html($description)->toHtml(), self::html($clientNote)->toHtml()], filled(...));

            return self::PREFIX.implode('<br>', $parts);
        }

        if (str_starts_with((string) $description, self::PREFIX)) {
            return self::PREFIX.($label === '' ? '' : e($label).'<br>').self::render((string) $description);
        }

        return trim($label."\n".$description);
    }

    private static function render(string $value, bool $links = true): string
    {
        $document = HTMLDocument::createFromString('<!doctype html><body>'.$value, LIBXML_NOERROR, 'UTF-8');

        return self::children($document->body, $links);
    }

    /** Rebuild markup from known elements. Never serialize incoming nodes. */
    private static function children(?Node $root, bool $links, int $depth = 0): string
    {
        if ($root === null || $depth > 40) {
            return '';
        }

        $html = '';
        foreach ($root->childNodes as $node) {
            if ($node instanceof Text) {
                $html .= e($node->data);

                continue;
            }
            if (! $node instanceof Element || in_array($node->localName, ['script', 'style', 'svg', 'math', 'template', 'iframe'], true)) {
                continue;
            }

            $tag = $node->localName;
            $content = self::children($node, $links, $depth + 1);
            $html .= match ($tag) {
                'b', 'strong', 'i', 'em', 'u', 'p', 'div', 'ul', 'ol', 'li' => "<{$tag}>{$content}</{$tag}>",
                'br' => '<br>',
                'span', 'font' => self::colored($node, $content),
                'a' => $links ? self::link($node->getAttribute('href'), $content) : $content,
                default => $content,
            };
        }

        return $html;
    }

    private static function link(?string $url, string $content): string
    {
        if (! $url || ! str_starts_with($url, 'https://') || ! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_USER) !== null) {
            return $content;
        }

        return '<a href="'.e($url).'" target="_blank" rel="noopener noreferrer">'.$content.'</a>';
    }

    private static function colored(Element $node, string $content): string
    {
        $styles = [];
        $source = $node->localName === 'font' ? 'color:'.$node->getAttribute('color') : $node->getAttribute('style');
        foreach (explode(';', (string) $source) as $entry) {
            if (preg_match('/^\s*(color|background-color):\s*(#[a-fA-F0-9]{6}|rgb\(\d{1,3}, ?\d{1,3}, ?\d{1,3}\))\s*$/D', $entry, $match)) {
                $styles[$match[1]] = $match[1].':'.$match[2];
            }
        }

        return $styles === [] ? $content : '<span style="'.implode(';', $styles).'">'.$content.'</span>';
    }
}
