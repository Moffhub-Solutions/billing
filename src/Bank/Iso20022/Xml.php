<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Iso20022;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use InvalidArgumentException;

/**
 * Reading ISO 20022 XML safely and without caring which message version it is.
 *
 * Banks send camt.053.001.02 next to camt.053.001.08 and pain.002.001.03 next
 * to .001.10, which differ in namespace and in a few wrappers. Lookups match on
 * local element names, so one reader serves every version.
 *
 * The parser never resolves external entities, never touches the network and
 * refuses DTDs, so a hostile document cannot read a file or call a host.
 */
final class Xml
{
    /** Larger than any single statement a county account produces in a day. */
    public const int MAX_BYTES = 20 * 1024 * 1024;

    public static function load(string $xml): DOMDocument
    {
        if (strlen($xml) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The XML document is larger than 20 MB.');
        }

        // Strip a byte order mark: banks' Windows tools add one.
        $xml = (string) preg_replace('/^\xEF\xBB\xBF/', '', $xml);

        if (trim($xml) === '') {
            throw new InvalidArgumentException('The XML document is empty.');
        }

        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new InvalidArgumentException('An XML document with a DTD or entity declarations is refused.');
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
            $errors = libxml_get_errors();
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previous);
        }

        if ($loaded === false || $document->documentElement === null) {
            $first = $errors[0] ?? null;

            throw new InvalidArgumentException('The document is not well-formed XML'.($first !== null ? ': '.trim($first->message) : '.'));
        }

        return $document;
    }

    /**
     * The message root inside Document (CstmrPmtStsRpt, BkToCstmrStmt, ...).
     */
    public static function messageRoot(DOMDocument $document): DOMElement
    {
        $root = $document->documentElement;

        if (! $root instanceof DOMElement) {
            throw new InvalidArgumentException('The XML document has no root element.');
        }

        if ($root->localName !== 'Document') {
            return $root;
        }

        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement) {
                return $child;
            }
        }

        throw new InvalidArgumentException('The ISO 20022 Document element is empty.');
    }

    /**
     * Elements under $context along a path of local names ("Ntry/NtryDtls/TxDtls").
     *
     * @return list<DOMElement>
     */
    public static function all(DOMNode $context, string $path): array
    {
        $document = $context instanceof DOMDocument ? $context : $context->ownerDocument;

        if (! $document instanceof DOMDocument) {
            return [];
        }

        $xpath = new DOMXPath($document);
        $expression = implode('/', array_map(
            static fn (string $name): string => "*[local-name()='{$name}']",
            explode('/', $path),
        ));

        $nodes = $xpath->query($expression, $context);
        $found = [];

        if ($nodes !== false) {
            foreach ($nodes as $node) {
                if ($node instanceof DOMElement) {
                    $found[] = $node;
                }
            }
        }

        return $found;
    }

    public static function first(DOMNode $context, string $path): ?DOMElement
    {
        return self::all($context, $path)[0] ?? null;
    }

    /**
     * The trimmed text at a path, or null when it is absent or blank.
     */
    public static function text(DOMNode $context, string $path): ?string
    {
        $element = self::first($context, $path);

        if (! $element instanceof DOMElement) {
            return null;
        }

        $text = trim($element->textContent);

        return $text === '' ? null : $text;
    }

    /**
     * The first non-blank text among several paths.
     */
    public static function firstText(DOMNode $context, string ...$paths): ?string
    {
        foreach ($paths as $path) {
            $text = self::text($context, $path);

            if ($text !== null) {
                return $text;
            }
        }

        return null;
    }

    /**
     * A date or date-time element (Dt or DtTm) as YYYY-MM-DD.
     */
    public static function date(DOMNode $context, string $path): ?string
    {
        $text = self::firstText($context, $path.'/Dt', $path.'/DtTm');

        if ($text === null) {
            return null;
        }

        return preg_match('/^(\d{4}-\d{2}-\d{2})/', $text, $match) === 1 ? $match[1] : null;
    }
}
