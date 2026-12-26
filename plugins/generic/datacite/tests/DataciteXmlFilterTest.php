<?php

/**
 * @file plugins/generic/datacite/tests/DataciteXmlFilterTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class DataciteXmlFilterTest
 *
 * @brief Tests for DataciteXmlFilter.
 */

namespace APP\plugins\generic\datacite\tests;

use APP\plugins\generic\datacite\DataciteExportDeployment;
use APP\plugins\generic\datacite\DataciteExportPlugin;
use APP\plugins\generic\datacite\filter\DataciteXmlFilter;
use APP\plugins\PubObjectCache;
use DOMDocument;
use DOMElement;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\galley\Galley;
use PKP\submission\Genre;
use PKP\submissionFile\SubmissionFile;
use PKP\tests\PKPTestCase;

#[CoversClass(DataciteXmlFilter::class)]
class DataciteXmlFilterTest extends PKPTestCase
{
    /**
     * Issues have no publication or submission, so they get no funding references.
     */
    public function testFundingReferencesNodeForIssue(): void
    {
        $filter = $this->getMockBuilder(DataciteXmlFilter::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $filter->setDeployment(Mockery::mock(DataciteExportDeployment::class));

        self::assertNull($filter->createFundingReferencesNode(new DOMDocument(), null, null));
    }

    /**
     * Remote galleys and galleys without an uploaded file have no submission file
     */
    public static function galleysWithoutFile(): array
    {
        return [
            'remote galley' => ['https://example.com/article.pdf'],
            'galley without a file or a remote URL' => [null],
        ];
    }

    /**
     * A galley without a submission file is deposited as a journal article
     */
    #[DataProvider('galleysWithoutFile')]
    public function testResourceTypeNodeForGalleyWithoutFile(?string $urlRemote): void
    {
        $galley = new Galley();
        $galley->setData('urlRemote', $urlRemote);

        $node = $this->getFilter()->createResourceTypeNode(new DOMDocument(), null, null, $galley, null);

        self::assertSame('JournalArticle', $node->getAttribute('resourceTypeGeneral'));
    }

    /**
     * A galley without a submission file has no description
     */
    #[DataProvider('galleysWithoutFile')]
    public function testDescriptionsNodeForGalleyWithoutFile(?string $urlRemote): void
    {
        $galley = new Galley();
        $galley->setData('urlRemote', $urlRemote);

        self::assertNull($this->getFilter()->createDescriptionsNode(new DOMDocument(), null, null, null, $galley, null, ['en']));
    }

    /**
     * The resource type of a galley with a submission file still depends on the genre of the file
     */
    public function testResourceTypeNodeForGalleyFile(): void
    {
        $galley = new Galley();
        $articleText = $this->getGalleyFile(1);
        $dataset = $this->getGalleyFile(2);
        $filter = $this->getFilter([
            1 => $this->getGenre(Genre::GENRE_CATEGORY_DOCUMENT, false),
            2 => $this->getGenre(Genre::GENRE_CATEGORY_SUPPLEMENTARY, true),
        ]);

        self::assertSame('JournalArticle', $filter->createResourceTypeNode(new DOMDocument(), null, null, $galley, $articleText)->getAttribute('resourceTypeGeneral'));
        self::assertSame('Dataset', $filter->createResourceTypeNode(new DOMDocument(), null, null, $galley, $dataset)->getAttribute('resourceTypeGeneral'));
    }

    /**
     * The description of a supplementary galley file is still exported
     */
    public function testDescriptionsNodeForSupplementaryGalleyFile(): void
    {
        $galleyFile = $this->getGalleyFile(2);
        $galleyFile->setData('description', ['en' => 'Raw data']);
        $filter = $this->getFilter([2 => $this->getGenre(Genre::GENRE_CATEGORY_SUPPLEMENTARY, true)]);

        $node = $filter->createDescriptionsNode(new DOMDocument(), null, null, null, new Galley(), $galleyFile, ['en']);

        self::assertInstanceOf(DOMElement::class, $node);
        self::assertSame('Raw data', $node->textContent);
    }

    /**
     * Get a filter whose plugin cache returns the given genres by ID
     *
     * @param Genre[] $genres
     */
    protected function getFilter(array $genres = []): DataciteXmlFilter
    {
        $cache = Mockery::mock(PubObjectCache::class);
        $cache->shouldReceive('get')->with('genres', Mockery::any())->andReturnUsing(fn (string $type, int $id) => $genres[$id]);
        $plugin = Mockery::mock(DataciteExportPlugin::class);
        $plugin->shouldReceive('getCache')->andReturn($cache);
        $deployment = Mockery::mock(DataciteExportDeployment::class);
        $deployment->shouldReceive('getPlugin')->andReturn($plugin);
        $deployment->shouldReceive('getNamespace')->andReturn('http://datacite.org/schema/kernel-4');

        $filter = $this->getMockBuilder(DataciteXmlFilter::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $filter->setDeployment($deployment);
        return $filter;
    }

    protected function getGalleyFile(int $genreId): SubmissionFile
    {
        $galleyFile = new SubmissionFile();
        $galleyFile->setData('genreId', $genreId);
        return $galleyFile;
    }

    protected function getGenre(int $category, bool $supplementary): Genre
    {
        $genre = new Genre();
        $genre->setCategory($category);
        $genre->setSupplementary($supplementary);
        $genre->setDependent(false);
        return $genre;
    }
}
