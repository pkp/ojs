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
use APP\core\Request;
use APP\journal\Journal;
use APP\plugins\importexport\pubmed\filter\ArticlePubMedXmlFilter;
use APP\plugins\importexport\pubmed\PubMedExportPlugin;
use APP\publication\Publication;
use APP\submission\Submission;
use DOMDocument;
use DOMElement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PKP\author\contributorRole\ContributorType;
use PKP\core\Registry;
use PKP\filter\FilterGroup;
use PKP\funder\Funder;
use PKP\site\Site;
use PKP\tests\PKPTestCase;

#[CoversClass(ArticlePubMedXmlFilter::class)]
class ArticlePubMedXmlFilterTest extends PKPTestCase
{
    private const JOURNAL_ID = 1;
    private const JOURNAL_NAME = 'Journal of Public Knowledge';
    private const NLM_TITLE = 'J Pub Knowl';
    private const STAMPED_JOURNAL_NAME = 'Journal of Public Knowledge (former title)';

    /**
     * @see PKPTestCase::getMockedRegistryKeys()
     */
    protected function getMockedRegistryKeys(): array
    {
        return [...parent::getMockedRegistryKeys(), 'request'];
    }

    /**
     * Provide the stored NLM title abbreviation setting, the journal name stamped on the publication
     * and the journal title expected in the export.
     */
    public static function nlmTitleProvider(): array
    {
        return [
            'setting never saved' => [null, null, self::JOURNAL_NAME],
            'setting saved empty' => ['', null, self::JOURNAL_NAME],
            'setting saved with an abbreviation' => [self::NLM_TITLE, null, self::NLM_TITLE],
            'setting saved empty, journal name stamped' => ['', self::STAMPED_JOURNAL_NAME, self::STAMPED_JOURNAL_NAME],
            'setting saved with an abbreviation, journal name stamped' => [self::NLM_TITLE, self::STAMPED_JOURNAL_NAME, self::NLM_TITLE],
        ];
    }

    /**
     * Test that the JournalTitle element uses the NLM title abbreviation when one is set. Otherwise it
     * uses the journal name stamped on the publication in the journal's primary locale, or the
     * journal's current name when no name has been stamped.
     */
    #[DataProvider('nlmTitleProvider')]
    public function testJournalTitle(?string $nlmTitle, ?string $stampedJournalName, string $expectedTitle): void
    {
        $journal = $this->createJournal();
        $this->mockJournalRequest($journal);

        $publication = new Publication();
        $publication->setData('contextName', $stampedJournalName, 'en');

        $doc = new DOMDocument();
        $journalNode = $this->createFilter()->createJournalNode(
            $doc,
            $this->createPluginMock($nlmTitle),
            $journal,
            null,
            $this->createSubmissionMock($publication)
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
     * Test that each grant number gets a grant Object with its funder's name, that a funder with no grant
     * numbers gets one Object with only its name, and that funders without a name are left out.
     */
    public function testGrantObjects(): void
    {
        $this->mockJournalRequest($this->createJournal());
        $submission = new Submission();
        $submission->setData('funders', collect([
            $this->createFunder('National Institutes of Health', [
                ['grantNumber' => 'R01 GM123456'],
                ['grantNumber' => 'R01 GM654321', 'grantDoi' => '10.1234/grant'],
            ]),
            $this->createFunder('Wellcome Trust', [['grantDoi' => '10.1234/wellcome', 'grantNumber' => '']]),
            $this->createFunder('', [['grantNumber' => 'X-1']]),
        ]));

        $objectNodes = $this->createFilter()->createGrantObjectNodes(new DOMDocument(), $submission, 'en');

        self::assertSame([
            ['grant', ['id' => 'R01 GM123456', 'grantor' => 'National Institutes of Health']],
            ['grant', ['id' => 'R01 GM654321', 'grantor' => 'National Institutes of Health']],
            ['grant', ['grantor' => 'Wellcome Trust']],
        ], array_map(fn (DOMElement $objectNode): array => [
            $objectNode->getAttribute('Type'),
            array_column(array_map(
                fn (DOMElement $paramNode): array => [$paramNode->getAttribute('Name'), $paramNode->textContent],
                iterator_to_array($objectNode->getElementsByTagName('Param'))
            ), 1, 0),
        ], $objectNodes));

        $submission->setData('funders', collect());
        self::assertSame([], $this->createFilter()->createGrantObjectNodes(new DOMDocument(), $submission, 'en'));
    }

    /**
     * Create a funder with a name in English and the given grants.
     */
    private function createFunder(string $name, array $grants): Funder
    {
        $funder = new Funder();
        $funder->name = ['en' => $name];
        $funder->grants = $grants;

        return $funder;
    }

    /**
     * Register a request for the given journal. Localized data reads the request's journal and
     * site to decide which locales to fall back to.
     */
    private function mockJournalRequest(Journal $journal): Request
    {
        $site = new Site();
        $site->setPrimaryLocale('en');

        /** @var Request|MockObject $request */
        $request = $this->getMockBuilder(Request::class)
            ->onlyMethods(['getContext', 'getSite'])
            ->getMock();
        $request->method('getContext')->willReturn($journal);
        $request->method('getSite')->willReturn($site);
        Registry::set('request', $request);

        return $request;
    }

    /**
     * Create an author with a name and competing interests statement in English.
     */
    private function createAuthor(string $givenName, string $familyName, ?string $competingInterests): Author
    {
        $author = new Author();
        $author->setData('contributorType', ContributorType::PERSON->getName());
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
