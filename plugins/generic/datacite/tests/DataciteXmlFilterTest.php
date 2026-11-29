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

use APP\issue\Issue;
use APP\plugins\generic\datacite\DataciteExportDeployment;
use APP\plugins\generic\datacite\filter\DataciteXmlFilter;
use DOMDocument;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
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
     * A two-locale issue: an empty translation gets no description element, the alternative title
     * is labelled with the locale it was taken from, and the TOC which can mix languages gets no xml:lang.
     */
    public function testTwoLocaleIssueTitlesAndDescriptions(): void
    {
        // getIssueInformation() and getIssueToc() access the context and the database.
        $filter = $this->getMockBuilder(DataciteXmlFilter::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getIssueInformation', 'getIssueToc'])
            ->getMock();
        $filter->method('getIssueInformation')->willReturn(['en' => 'Journal, Vol 1', 'fi' => 'Lehti, Vol 1']);
        $filter->method('getIssueToc')->willReturn('First article<br />Toinen artikkeli<br />');
        $deployment = Mockery::mock(DataciteExportDeployment::class);
        $deployment->shouldReceive('getNamespace')->andReturn(DATACITE_XMLNS);
        $deployment->shouldReceive('getPlugin')->andReturn(null);
        $filter->setDeployment($deployment);

        $issue = new Issue();
        $issue->setData('title', ['en' => '', 'fi' => 'Numeron otsikko']);
        $issue->setData('description', ['en' => 'English description', 'fi' => '<p></p>']);

        $doc = new DOMDocument();
        $titlesXml = $doc->saveXML($filter->createTitlesNode($doc, $issue, null, null, ['en']));
        $descriptionsXml = $doc->saveXML($filter->createDescriptionsNode($doc, $issue, null, null, null, null, ['en']));

        $this->assertStringContainsString('<title xml:lang="fi" titleType="' . DATACITE_TITLETYPE_ALTERNATIVE . '">Numeron otsikko</title>', $titlesXml);
        $this->assertStringNotContainsString('xml:lang="en" titleType="' . DATACITE_TITLETYPE_ALTERNATIVE . '"', $titlesXml);
        $this->assertStringContainsString('descriptionType="' . DATACITE_DESCTYPE_OTHER . '" xml:lang="en"', $descriptionsXml);
        $this->assertStringNotContainsString('xml:lang="fi"', $descriptionsXml);
        $this->assertStringContainsString('<description descriptionType="' . DATACITE_DESCTYPE_TOC . '">', $descriptionsXml);
    }
}
