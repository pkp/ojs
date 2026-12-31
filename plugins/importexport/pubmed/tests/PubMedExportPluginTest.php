<?php

/**
 * @file plugins/importexport/pubmed/tests/PubMedExportPluginTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class PubMedExportPluginTest
 *
 * @brief Tests that the PubMed export validates against the bundled DTD without fetching it from NCBI.
 */

namespace APP\plugins\importexport\pubmed\tests;

use APP\plugins\importexport\pubmed\filter\ArticlePubMedXmlFilter;
use APP\plugins\importexport\pubmed\PubMedExportPlugin;
use DOMDocument;
use DOMImplementation;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\filter\Filter;
use PKP\tests\PKPTestCase;
use PKP\xslt\XMLTypeDescription;

#[CoversClass(PubMedExportPlugin::class)]
class PubMedExportPluginTest extends PKPTestCase
{
    /** @var object Stream wrapper that refuses and records every https URL requested */
    private object $https;

    protected function setUp(): void
    {
        parent::setUp();
        $this->https = new class () {
            public static array $requested = [];
            public $context;

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                self::$requested[$path] = $path;
                return false;
            }

            public function url_stat(string $path, int $flags): array|false
            {
                self::$requested[$path] = $path;
                return false;
            }
        };
        $this->https::$requested = [];
        stream_wrapper_unregister('https');
        stream_wrapper_register('https', get_class($this->https));
    }

    protected function tearDown(): void
    {
        stream_wrapper_restore('https');
        parent::tearDown();
    }

    /**
     * Test that the files of the PubMed DTD set are found in the bundled copy, and nothing else is.
     */
    public function testBundledDtdPath(): void
    {
        $dtdDir = dirname(__DIR__) . '/dtd/';
        self::assertSame(realpath($dtdDir . 'PubMed.dtd'), PubMedExportPlugin::getBundledDtdPath(ArticlePubMedXmlFilter::DTD_URL . 'PubMed.dtd'));
        self::assertSame(realpath($dtdDir . 'pubmedchars/ISOchars.ent'), PubMedExportPlugin::getBundledDtdPath(ArticlePubMedXmlFilter::DTD_URL . 'pubmedchars/ISOchars.ent'));
        self::assertNull(PubMedExportPlugin::getBundledDtdPath(ArticlePubMedXmlFilter::DTD_URL . 'missing.dtd'));
        self::assertNull(PubMedExportPlugin::getBundledDtdPath(ArticlePubMedXmlFilter::DTD_URL . '../PubMedExportPlugin.php'));
        self::assertNull(PubMedExportPlugin::getBundledDtdPath('https://example.org/PubMed.dtd'));
    }

    /**
     * Test that an export document validates against the bundled DTD set without any https request.
     */
    public function testValidatesWithoutFetchingDtd(): void
    {
        $valid = null;
        $errors = [];
        $this->executeExportFilter(function () use (&$valid, &$errors) {
            $doc = $this->createExportDocument();
            $previous = libxml_use_internal_errors(true);
            libxml_clear_errors();
            $valid = (new XMLTypeDescription('dtd'))->isCompatible($doc);
            $errors = libxml_get_errors();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            return $doc;
        });

        self::assertTrue($valid);
        self::assertSame([], $errors);
        self::assertSame([], $this->https::$requested);
    }

    /**
     * Test that URLs outside the bundled DTD set are still loaded as before.
     */
    public function testOtherUrlsPassThrough(): void
    {
        $this->executeExportFilter(function () {
            $this->loadDtd('https://example.org/other.dtd');
            $this->loadDtd(ArticlePubMedXmlFilter::DTD_URL . 'missing.dtd');
            return new DOMDocument();
        });

        self::assertSame(['https://example.org/other.dtd', ArticlePubMedXmlFilter::DTD_URL . 'missing.dtd'], array_values($this->https::$requested));
    }

    /**
     * Test that the bundled DTD is only used during the export, also when the export filter fails.
     */
    public function testLoaderIsRestored(): void
    {
        $this->executeExportFilter(fn (): DOMDocument => new DOMDocument());
        $this->loadDtd(ArticlePubMedXmlFilter::DTD_URL . 'PubMed.dtd');
        self::assertSame([ArticlePubMedXmlFilter::DTD_URL . 'PubMed.dtd'], array_values($this->https::$requested));
        $this->https::$requested = [];

        try {
            $this->executeExportFilter(fn (): never => throw new Exception('Export failed'));
            self::fail('The exception was not rethrown.');
        } catch (Exception $e) {
            self::assertSame('Export failed', $e->getMessage());
        }
        $this->loadDtd(ArticlePubMedXmlFilter::DTD_URL . 'PubMed.dtd');

        self::assertSame([ArticlePubMedXmlFilter::DTD_URL . 'PubMed.dtd'], array_values($this->https::$requested));
    }

    /**
     * Create a minimal export document the way ArticlePubMedXmlFilter does, with the DOCTYPE pointing at NCBI.
     */
    private function createExportDocument(): DOMDocument
    {
        $implementation = new DOMImplementation();
        $doc = $implementation->createDocument('', '', $implementation->createDocumentType('ArticleSet', '-//NLM//DTD PubMed 2.8//EN', ArticlePubMedXmlFilter::DTD_URL . 'PubMed.dtd'));
        $doc->appendChild($articleSet = $doc->createElement('ArticleSet'));
        $articleSet->appendChild($article = $doc->createElement('Article'));
        $article->appendChild($journal = $doc->createElement('Journal'));
        $journal->appendChild($doc->createElement('PublisherName', 'Public Knowledge Project'));
        $journal->appendChild($doc->createElement('JournalTitle', 'J Pub Knowl'));
        $journal->appendChild($doc->createElement('Issn', '1234-5679'));
        $journal->appendChild($pubDate = $doc->createElement('PubDate'));
        $pubDate->appendChild($doc->createElement('Year', '2026'));
        $article->appendChild($doc->createElement('ArticleTitle', 'Open access in practice'));
        return $doc;
    }

    /**
     * Parse a document whose DOCTYPE points at the given DTD URL, loading the DTD.
     */
    private function loadDtd(string $url): void
    {
        $previous = libxml_use_internal_errors(true);
        (new DOMDocument())->loadXML('<!DOCTYPE ArticleSet SYSTEM "' . $url . '"><ArticleSet/>', LIBXML_DTDLOAD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }

    /**
     * Run the plugin's export wrapper around a filter that does the given work.
     */
    private function executeExportFilter(callable $work): DOMDocument
    {
        $filter = $this->createMock(Filter::class);
        $filter->method('execute')->willReturnCallback($work);

        $plugin = $this->getMockBuilder(PubMedExportPlugin::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        return $plugin->executeExportFilter($filter, []);
    }
}
