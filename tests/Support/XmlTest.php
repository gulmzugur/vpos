<?php

declare(strict_types=1);

namespace Vpos\Tests\Support;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Vpos\Support\Xml;

final class XmlTest extends TestCase
{
    public function testXmlBuildAndParse(): void
    {
        $xml = Xml::build('CC5Request', [
            'Name' => 'user',
            'Amount' => '149.90',
            'Note' => 'A & B <tag>',
        ]);

        $dom = Xml::parse($xml);
        self::assertNotNull($dom);
        self::assertSame('user', Xml::text($dom, 'Name'));
        self::assertSame('149.90', Xml::text($dom, 'Amount'));
        self::assertSame('A & B <tag>', Xml::text($dom, 'Note'));
        self::assertNull(Xml::parse('<broken>'));
    }

    #[Group('security')]
    public function testRejectsDocumentTypesAndPreservesParserSettings(): void
    {
        $previous = libxml_use_internal_errors(false);
        try {
            self::assertNull(Xml::parse('<!DOCTYPE Payment><Payment/>'));
            self::assertNull(Xml::parse('<Payment>'));
            self::assertFalse(libxml_use_internal_errors());
            self::assertNotNull(Xml::parse('<Payment/>'));
        } finally {
            libxml_use_internal_errors($previous);
        }
    }
}
