<?php

/**
 * @file plugins/importexport/doaj/tests/DOAJExportPluginTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DOAJExportPluginTest
 *
 * @brief Tests that the DOAJ XML export is validated without fetching the ISO 639-2b schema from DOAJ.
 */

namespace APP\plugins\importexport\doaj\tests;

use APP\journal\Journal;
use APP\plugins\importexport\doaj\DOAJExportPlugin;
use DOMDocument;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\db\DAORegistry;
use PKP\filter\FilterDAO;
use PKP\plugins\importexport\native\filter\NativeExportFilter;
use PKP\tests\PKPTestCase;

#[CoversClass(DOAJExportPlugin::class)]
class DOAJExportPluginTest extends PKPTestCase
{
    /** @var object Stream wrapper that refuses and records every http URL requested */
    private object $http;
    private bool $previousErrorHandling;

    protected function getMockedDAOs(): array
    {
        return [...parent::getMockedDAOs(), 'FilterDAO'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousErrorHandling = libxml_use_internal_errors(true);
        $this->http = new class () {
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
        $this->http::$requested = [];
        stream_wrapper_unregister('http');
        stream_wrapper_register('http', get_class($this->http));
    }

    protected function tearDown(): void
    {
        stream_wrapper_restore('http');
        libxml_clear_errors();
        libxml_use_internal_errors($this->previousErrorHandling);
        parent::tearDown();
    }

    /**
     * Test that an export is validated without any http request.
     */
    public function testValidatesWithoutFetchingSchema(): void
    {
        self::assertSame([], $this->validateExport('eng'));
        self::assertSame([], $this->http::$requested);
    }

    /**
     * Test that the bundled language codes are used in the validation.
     */
    public function testInvalidLanguageIsReported(): void
    {
        $errors = $this->validateExport('xxx');

        self::assertNotEmpty($errors);
        self::assertStringContainsString("'xxx'", $errors[0]->message);
        self::assertSame([], $this->http::$requested);
    }

    /**
     * Test that other URLs are still loaded as before.
     */
    public function testOtherUrlsPassThrough(): void
    {
        $url = 'http://example.org/other.dtd';
        $this->exportXML(function () use ($url) {
            (new DOMDocument())->loadXML('<!DOCTYPE records SYSTEM "' . $url . '"><records/>', LIBXML_DTDLOAD);
            return new DOMDocument();
        });

        self::assertSame([$url], array_values($this->http::$requested));
    }

    /**
     * Test that the previous loader is used for other URLs and restored after the export, also when it fails.
     */
    public function testPreviousLoaderIsRestored(): void
    {
        $original = libxml_get_external_entity_loader();
        $urls = [];
        $loader = function (?string $publicId, string $systemId) use (&$urls) {
            $urls[] = $systemId;
            return null;
        };
        libxml_set_external_entity_loader($loader);
        try {
            $this->exportXML(function () {
                (new DOMDocument())->loadXML('<!DOCTYPE records SYSTEM "http://example.org/other.dtd"><records/>', LIBXML_DTDLOAD);
                return new DOMDocument();
            });
            self::assertSame(['http://example.org/other.dtd'], $urls);
            self::assertSame($loader, libxml_get_external_entity_loader());

            try {
                $this->exportXML(fn () => throw new Exception('Export failed'));
                self::fail('The exception was not rethrown.');
            } catch (Exception $e) {
                self::assertSame('Export failed', $e->getMessage());
            }
            self::assertSame($loader, libxml_get_external_entity_loader());
        } finally {
            libxml_set_external_entity_loader($original);
        }
    }

    /**
     * Export a minimal document in the given language and get the validation errors.
     */
    private function validateExport(string $language): array
    {
        return $this->exportXML(function () use ($language) {
            $doc = new DOMDocument();
            $doc->loadXML(
                '<records><record>'
                . "<language>{$language}</language>"
                . '<journalTitle>J Pub Knowl</journalTitle>'
                . '<publicationDate>2026-12-09</publicationDate>'
                . "<title language=\"{$language}\">Open access in practice</title>"
                . '<fullTextUrl format="html">https://example.org/article/view/1</fullTextUrl>'
                . '</record></records>'
            );
            $doc->schemaValidate(dirname(__DIR__) . '/doajArticles.xsd');
            return $doc;
        });
    }

    /**
     * Run the plugin's export with a filter that does the given work, and get the errors.
     */
    private function exportXML(callable $work): array
    {
        $filter = $this->createMock(NativeExportFilter::class);
        $filter->method('execute')->willReturnCallback($work);
        $filterDao = $this->createMock(FilterDAO::class);
        $filterDao->method('getObjectsByGroup')->willReturn([$filter]);
        DAORegistry::registerDAO('FilterDAO', $filterDao);

        $plugin = $this->getMockBuilder(DOAJExportPlugin::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $errors = [];
        $plugin->exportXML([], 'article=>doaj-xml', new Journal(), null, $errors);
        return array_values($errors);
    }
}
