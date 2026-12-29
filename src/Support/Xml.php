<?php

declare(strict_types=1);

namespace Vpos\Support;

use DOMDocument;
use DOMElement;
use RuntimeException;

/** Builds and parses XML messages for payment providers. */
final class Xml
{
    /** Parse XML without network access or return null on failure. */
    public static function parse(string $xml): ?DOMDocument
    {
        if (trim($xml) === '') {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);

            return $loaded && $dom->doctype === null ? $dom : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Read the first matching element's text. */
    public static function text(DOMDocument $dom, string $tagName): ?string
    {
        $nodes = $dom->getElementsByTagName($tagName);
        if ($nodes->length === 0) {
            return null;
        }

        $node = $nodes->item(0);
        if ($node === null) {
            return null;
        }

        return $node->textContent;
    }

    /**
     * Serialize nested fields under a single XML root.
     *
     * @param array<string, mixed> $data
     * @throws RuntimeException If XML serialization fails.
     */
    public static function build(string $rootName, array $data, string $encoding = 'UTF-8'): string
    {
        $dom = new DOMDocument('1.0', $encoding);
        $dom->formatOutput = false;

        $root = $dom->createElement($rootName);
        $dom->appendChild($root);

        self::append($dom, $root, $data);

        $output = $dom->saveXML();
        if ($output === false) {
            throw new RuntimeException('XML üretilemedi.');
        }

        return $output;
    }

    /**
     * Append child elements and text nodes recursively.
     *
     * @param array<int|string, mixed> $data
     */
    private static function append(DOMDocument $dom, DOMElement $parent, array $data): void
    {
        foreach ($data as $key => $value) {
            if ($value === null || !is_string($key) || $key === '') {
                continue;
            }

            if (is_array($value)) {
                if (array_is_list($value)) {
                    foreach ($value as $item) {
                        $child = $dom->createElement($key);
                        if (is_array($item)) {
                            self::append($dom, $child, $item);
                        } elseif (is_scalar($item)) {
                            $child->appendChild($dom->createTextNode((string) $item));
                        }
                        $parent->appendChild($child);
                    }
                    continue;
                }

                $child = $dom->createElement($key);
                self::append($dom, $child, $value);
                $parent->appendChild($child);
                continue;
            }

            if (is_scalar($value)) {
                $child = $dom->createElement($key);
                $child->appendChild($dom->createTextNode(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value));
                $parent->appendChild($child);
            }
        }
    }
}
