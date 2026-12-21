<?php

/**
 * @file plugins/importexport/pubmed/tests/ArticlePubMedXmlFilterTest.php
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArticlePubMedXmlFilterTest
 *
 * @brief Tests for the PubMed XML export filter.
 */

namespace APP\plugins\importexport\pubmed\tests;

use APP\author\Author;
use APP\journal\Journal;
use APP\plugins\importexport\pubmed\filter\ArticlePubMedXmlFilter;
use APP\plugins\importexport\pubmed\PubMedExportPlugin;
use APP\publication\Publication;
use APP\submission\Submission;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PKP\filter\FilterGroup;
use PKP\tests\PKPTestCase;

#[CoversClass(ArticlePubMedXmlFilter::class)]
class ArticlePubMedXmlFilterTest extends PKPTestCase
{
    private const JOURNAL_ID = 1;
    private const JOURNAL_NAME = 'Journal of Public Knowledge';
    private const NLM_TITLE = 'J Pub Knowl';

    /**
     * Provide the stored NLM title abbreviation setting and the journal title expected in the export.
     */
    public static function nlmTitleProvider(): array
    {
        return [
            'setting never saved' => [null, self::JOURNAL_NAME],
            'setting saved empty' => ['', self::JOURNAL_NAME],
            'setting saved with an abbreviation' => [self::NLM_TITLE, self::NLM_TITLE],
        ];
    }

    /**
     * Test that the JournalTitle element uses the NLM title abbreviation when one is set, and the
     * journal's name in its primary locale otherwise.
     */
    #[DataProvider('nlmTitleProvider')]
    public function testJournalTitle(?string $nlmTitle, string $expectedTitle): void
    {
        $doc = new DOMDocument();
        $journalNode = $this->createFilter()->createJournalNode(
            $doc,
            $this->createPluginMock($nlmTitle),
            $this->createJournal(),
            null,
            $this->createSubmissionMock(new Publication())
        );

        $journalTitleNodes = $journalNode->getElementsByTagName('JournalTitle');
        self::assertSame(1, $journalTitleNodes->length);
        self::assertSame($expectedTitle, $journalTitleNodes->item(0)->textContent);
    }

    /**
     * Provide a copyright holder and year, and the CopyrightInformation text expected in the export.
     */
    public static function copyrightProvider(): array
    {
        return [
            'holder and year' => ['Jane Doe', 2024, 'Copyright (c) 2024 Jane Doe'],
            'no holder' => [null, 2024, null],
            'no year' => ['Jane Doe', null, null],
        ];
    }

    /**
     * Test that the CopyrightInformation element is written only when the publication has a copyright
     * holder and year.
     */
    #[DataProvider('copyrightProvider')]
    public function testCopyrightInformation(?string $copyrightHolder, ?int $copyrightYear, ?string $expected): void
    {
        $publication = new Publication();
        $publication->setData('locale', 'en');
        $publication->setData('copyrightHolder', $copyrightHolder, 'en');
        $publication->setData('copyrightYear', $copyrightYear);

        $node = $this->createFilter()->createCopyrightInformationNode(new DOMDocument(), $publication);

        self::assertSame($expected, $node?->textContent);
    }

    /**
     * Test that the CoiStatement element combines the competing interests of each author who declared
     * them, and is left out when no author did.
     */
    public function testCoiStatement(): void
    {
        $publication = new Publication();
        $publication->setData('locale', 'en');
        $publication->setData('authors', [
            $this->createAuthor('Jane', 'Doe', '<p>Jane has received funding from Acme.</p>'),
            $this->createAuthor('John', 'Smith', null),
            $this->createAuthor('Ana', 'Silva', 'None.'),
        ]);

        $node = $this->createFilter()->createCoiStatementNode(new DOMDocument(), $publication);

        self::assertSame("Jane Doe: Jane has received funding from Acme.\nAna Silva: None.", $node?->textContent);

        $publication->setData('authors', [$this->createAuthor('John', 'Smith', null)]);
        self::assertNull($this->createFilter()->createCoiStatementNode(new DOMDocument(), $publication));
    }

    /**
     * Test that each award number gets a grant Object with its funder's name, that a funder with no award
     * numbers gets one Object with only its name, and that funders without a name are left out.
     */
    public function testGrantObjects(): void
    {
        $filter = $this->createFilterWithFundingData(collect([
            1 => collect([
                (object) ['funder_id' => 1, 'funder_name' => 'National Institutes of Health', 'funder_award_number' => 'R01 GM123456'],
                (object) ['funder_id' => 1, 'funder_name' => 'National Institutes of Health', 'funder_award_number' => 'R01 GM654321'],
            ]),
            2 => collect([(object) ['funder_id' => 2, 'funder_name' => 'Wellcome Trust', 'funder_award_number' => null]]),
            3 => collect([(object) ['funder_id' => 3, 'funder_name' => null, 'funder_award_number' => 'X-1']]),
        ]));

        $objectNodes = $filter->createGrantObjectNodes(new DOMDocument(), $this->createFundedSubmission());

        self::assertSame([
            ['grant', ['id' => 'R01 GM123456', 'grantor' => 'National Institutes of Health']],
            ['grant', ['id' => 'R01 GM654321', 'grantor' => 'National Institutes of Health']],
            ['grant', ['grantor' => 'Wellcome Trust']],
        ], array_map(fn (DOMElement $objectNode) => [
            $objectNode->getAttribute('Type'),
            array_column(array_map(
                fn (DOMElement $paramNode) => [$paramNode->getAttribute('Name'), $paramNode->textContent],
                iterator_to_array($objectNode->getElementsByTagName('Param'))
            ), 1, 0),
        ], $objectNodes));
    }

    /**
     * Test that no grant Objects are written when the funding plugin's tables don't exist.
     */
    public function testNoGrantObjectsWithoutFundingTables(): void
    {
        $schema = Schema::getFacadeRoot();
        Schema::shouldReceive('hasTable')->with('funders')->andReturn(false);
        try {
            $filter = $this->createFilter();

            self::assertNull($filter->getFundingData(self::JOURNAL_ID, 1));
            self::assertSame([], $filter->createGrantObjectNodes(new DOMDocument(), $this->createFundedSubmission()));
        } finally {
            Schema::swap($schema);
        }
    }

    /**
     * Create the filter under test, returning the given funding data in place of the funding plugin's.
     */
    private function createFilterWithFundingData(Collection $fundingData): ArticlePubMedXmlFilter
    {
        /** @var ArticlePubMedXmlFilter|MockObject $filter */
        $filter = $this->getMockBuilder(ArticlePubMedXmlFilter::class)
            ->setConstructorArgs([$this->createFilter()->getFilterGroup()])
            ->onlyMethods(['getFundingData'])
            ->getMock();
        $filter->method('getFundingData')->with(self::JOURNAL_ID, 1)->willReturn($fundingData);

        return $filter;
    }

    /**
     * Create a submission in the test journal.
     */
    private function createFundedSubmission(): Submission
    {
        $submission = new Submission();
        $submission->setId(1);
        $submission->setData('contextId', self::JOURNAL_ID);

        return $submission;
    }

    /**
     * Create an author with a name and competing interests statement in English.
     */
    private function createAuthor(string $givenName, string $familyName, ?string $competingInterests): Author
    {
        $author = new Author();
        $author->setGivenName($givenName, 'en');
        $author->setFamilyName($familyName, 'en');
        $author->setData('competingInterests', $competingInterests, 'en');

        return $author;
    }

    /**
     * Create the filter under test, in the filter group declared in the plugin's filterConfig.xml.
     */
    private function createFilter(): ArticlePubMedXmlFilter
    {
        $filterGroup = new FilterGroup();
        $filterGroup->setSymbolic('article=>pubmed-xml');
        $filterGroup->setInputType('class::classes.submission.Submission[]');
        $filterGroup->setOutputType('xml::dtd');

        return new ArticlePubMedXmlFilter($filterGroup);
    }

    /**
     * Create a PubMed export plugin that returns the given value for the journal's nlmTitle setting.
     */
    private function createPluginMock(?string $nlmTitle): PubMedExportPlugin
    {
        /** @var PubMedExportPlugin|MockObject $plugin */
        $plugin = $this->getMockBuilder(PubMedExportPlugin::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getSetting'])
            ->getMock();
        $plugin->expects($this->once())
            ->method('getSetting')
            ->with(self::JOURNAL_ID, 'nlmTitle')
            ->willReturn($nlmTitle);

        return $plugin;
    }

    /**
     * Create a journal with a name in its primary locale and another locale.
     */
    private function createJournal(): Journal
    {
        $journal = new Journal();
        $journal->setId(self::JOURNAL_ID);
        $journal->setPrimaryLocale('en');
        $journal->setName(self::JOURNAL_NAME, 'en');
        $journal->setName('Revue de la connaissance publique', 'fr_CA');
        $journal->setData('publisherInstitution', 'Public Knowledge Project');

        return $journal;
    }

    /**
     * Create a submission whose current publication is the given publication.
     */
    private function createSubmissionMock(Publication $publication): Submission
    {
        /** @var Submission|MockObject $submission */
        $submission = $this->getMockBuilder(Submission::class)
            ->onlyMethods(['getCurrentPublication'])
            ->getMock();
        $submission->method('getCurrentPublication')->willReturn($publication);

        return $submission;
    }
}
