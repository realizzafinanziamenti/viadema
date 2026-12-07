<?php

namespace App\Services\Fides;

use DOMDocument;
use DOMElement;

final class SoapXml
{
    public const NS = 'http://servizio';

    public const SOAP = 'http://schemas.xmlsoap.org/soap/envelope/';

    public static function load(string $xml): DOMDocument
    {
        if (strlen($xml) > 2097152 || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw new FidesException('response');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new DOMDocument;
            if (! $doc->loadXML($xml, LIBXML_NONET) || $doc->doctype !== null) {
                throw new FidesException('response');
            }

            return $doc;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public static function validate(DOMElement $element): void
    {
        $schema = config('fides.schema_path');
        if (! is_string($schema) || ! is_file($schema) || ! is_readable($schema)) {
            throw new FidesException('schema');
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new DOMDocument;
            $doc->appendChild($doc->importNode($element, true));
            if (! $doc->schemaValidate($schema)) {
                throw new FidesException('response');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
