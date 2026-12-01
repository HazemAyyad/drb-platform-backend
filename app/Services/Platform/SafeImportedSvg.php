<?php

namespace App\Services\Platform;

/** Static imported artwork only; no scripts, entities or external resources. */
final class SafeImportedSvg
{
    public static function valid(string $xml): bool
    {
        if ($xml === '' || strlen($xml) > 1024 * 1024 || ! class_exists(\DOMDocument::class)
            || preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $xml)) {
            return false;
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument;
            $document->resolveExternals = false;
            $document->substituteEntities = false;
            if (! $document->loadXML($xml, LIBXML_NONET) || $document->documentElement?->localName !== 'svg'
                || $document->documentElement->namespaceURI !== 'http://www.w3.org/2000/svg') {
                return false;
            }
            foreach ($document->childNodes as $child) {
                if ($child->nodeType === XML_PI_NODE || $child->nodeType === XML_DOCUMENT_TYPE_NODE) {
                    return false;
                }
            }
            $allowed = ['svg', 'g', 'path', 'defs', 'circle', 'rect', 'line', 'polyline', 'polygon', 'ellipse',
                'title', 'desc', 'symbol', 'use', 'clipPath', 'mask', 'linearGradient', 'radialGradient', 'stop',
                'pattern', 'style', 'text', 'tspan', 'textPath', 'filter', 'feGaussianBlur', 'feOffset',
                'feFlood', 'feComposite', 'feBlend', 'feColorMatrix', 'feMorphology', 'feMerge', 'feMergeNode',
                'feComponentTransfer', 'feFuncR', 'feFuncG', 'feFuncB', 'feFuncA', 'feTurbulence', 'feDisplacementMap'];
            foreach ($document->getElementsByTagName('*') as $element) {
                if ($element->namespaceURI !== 'http://www.w3.org/2000/svg' || ! in_array($element->localName, $allowed, true)) {
                    return false;
                }
                foreach ($element->attributes as $attribute) {
                    if (str_starts_with(strtolower($attribute->localName), 'on')
                        || $attribute->localName === 'base' || ! self::styleSafe($attribute->value)) {
                        return false;
                    }
                    if ($attribute->localName === 'href' && ! preg_match('/^#[A-Za-z_][A-Za-z0-9_.:-]*$/D', $attribute->value)) {
                        return false;
                    }
                }
                if ($element->localName === 'style' && ! self::styleSafe($element->textContent)) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function styleSafe(string $value): bool
    {
        $value = preg_replace('~/\*.*?\*/~s', '', $value);
        if (str_contains($value, '\\') || str_contains($value, '@')
            || preg_match('/(?:javascript\s*:|expression\s*\(|behavior\s*:|-moz-binding\s*:)/i', $value)) {
            return false;
        }
        if (stripos($value, 'url') !== false) {
            $remaining = preg_replace('~url\s*\(\s*[\'"]?#[A-Za-z_][A-Za-z0-9_.:-]*[\'"]?\s*\)~i', '', $value);

            return ! preg_match('/url\s*\(/i', $remaining);
        }

        return true;
    }
}
