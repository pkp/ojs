<?php

/**
 * @file plugins/importexport/pubmed/filter/ArticlePubMedXmlFilter.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2000-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ArticlePubMedXmlFilter
 *
 * @brief Class that converts an Article to a PubMed XML document.
 */

namespace APP\plugins\importexport\pubmed\filter;

use APP\author\Author;
use APP\decision\Decision;
use APP\facades\Repo;
use APP\issue\Issue;
use APP\journal\Journal;
use APP\journal\JournalDAO;
use APP\publication\Publication;
use APP\submission\Submission;
use DOMDocument;
use DOMElement;
use DOMException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PKP\citation\Citation;
use PKP\core\PKPString;
use PKP\db\DAORegistry;
use PKP\filter\PersistableFilter;
use PKP\i18n\interfaces\LocaleInterface;
use PKP\i18n\LocaleConversion;
use PKP\plugins\Plugin;
use PKP\plugins\PluginRegistry;

class ArticlePubMedXmlFilter extends PersistableFilter
{
    public const DTD_URL = 'https://dtd.nlm.nih.gov/ncbi/pubmed/in/';

    //
    // Implement abstract methods from SubmissionPubMedXmlFilter
    //
    /**
     * Get the representation export filter group name
     */
    public function getRepresentationExportFilterGroupName(): string
    {
        return 'article-galley=>pubmed-xml';
    }

    //
    // Implement template methods from Filter
    //
    /**
     * @param array $submissions Array of submissions
     *
     * @throws DOMException
     *
     * @see Filter::process()
     *
     */
    public function &process(&$submissions): DOMDocument
    {
        // Create the XML document
        $implementation = new \DOMImplementation();
        $dtd = $implementation->createDocumentType('ArticleSet', '-//NLM//DTD PubMed 2.8//EN', self::DTD_URL . 'PubMed.dtd');
        $doc = $implementation->createDocument('', '', $dtd);
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = true;

        PluginRegistry::loadCategory('importexport');
        $plugin = PluginRegistry::getPlugin('importexport', 'PubMedExportPlugin');

        $journalDao = DAORegistry::getDAO('JournalDAO'); /** @var JournalDAO $journalDao */
        $journal = null;

        $rootNode = $doc->createElement('ArticleSet');
        foreach ($submissions as $submission) {
            // Fetch associated objects
            if ($journal?->getId() !== $submission->getData('contextId')) {
                $journal = $journalDao->getById($submission->getData('contextId'));
            }
            $issue = Repo::issue()->getBySubmissionId($submission->getId());
            $issue = $issue?->getJournalId() === $journal->getId() ? $issue : null;

            $articleNode = $doc->createElement('Article');
            $articleNode->appendChild($this->createJournalNode($doc, $plugin, $journal, $issue, $submission));

            $publication = $submission->getCurrentPublication();

            $publicationLocale = $publication->getData('locale');
            if ($publicationLocale == LocaleInterface::DEFAULT_LOCALE) {
                $articleNode->appendChild($doc->createElement('ArticleTitle'))->appendChild($doc->createTextNode($publication->getLocalizedTitle($publicationLocale, 'html')));
            } else {
                $articleNode->appendChild($doc->createElement('VernacularTitle'))->appendChild($doc->createTextNode($publication->getLocalizedTitle($publicationLocale, 'html')));
            }

            $startPage = $publication->getStartingPage();
            $endPage = $publication->getEndingPage();
            if (isset($startPage) && $startPage !== '') {
                // We have a page range or e-location id
                $articleNode->appendChild($doc->createElement('FirstPage'))->appendChild($doc->createTextNode($startPage));
                $articleNode->appendChild($doc->createElement('LastPage'))->appendChild($doc->createTextNode($endPage));
            }

            if ($doi = $publication->getStoredPubId('doi')) {
                $doiNode = $doc->createElement('ELocationID');
                $doiNode->appendChild($doc->createTextNode($doi));
                $doiNode->setAttribute('EIdType', 'doi');
                $articleNode->appendChild($doiNode);
            }

            $articleNode->appendChild($doc->createElement('Language'))->appendChild($doc->createTextNode(LocaleConversion::get3LetterIsoFromLocale($publicationLocale)));

            $authorListNode = $doc->createElement('AuthorList');
            foreach ($publication->getData('authors') ?? [] as $author) {
                $authorListNode->appendChild($this->generateAuthorNode($doc, $journal, $issue, $submission, $author));
            }
            $articleNode->appendChild($authorListNode);

            if ($publication->getStoredPubId('publisher-id')) {
                $articleIdListNode = $doc->createElement('ArticleIdList');
                $articleIdNode = $doc->createElement('ArticleId');
                $articleIdNode->appendChild($doc->createTextNode($publication->getStoredPubId('publisher-id')));
                $articleIdNode->setAttribute('IdType', 'pii');
                $articleIdListNode->appendChild($articleIdNode);
                $articleNode->appendChild($articleIdListNode);
            }

            // History
            $historyNode = $doc->createElement('History');
            $historyNode->appendChild($this->generatePubDateDom($doc, $submission->getData('dateSubmitted'), 'received'));

            $editorDecision = Repo::decision()->getCollector()
                ->filterBySubmissionIds([$submission->getId()])
                ->getMany()
                ->first(fn (Decision $decision, $key) => $decision->getData('decision') === Decision::ACCEPT);

            if ($editorDecision) {
                $historyNode->appendChild($this->generatePubDateDom($doc, $editorDecision->getData('dateDecided'), 'accepted'));
            }
            $articleNode->appendChild($historyNode);

            // FIXME: Revision dates

            if ($abstract = PKPString::html2text($publication->getLocalizedData('abstract', $publicationLocale))) {
                $articleNode->appendChild($doc->createElement('Abstract'))->appendChild($doc->createTextNode($abstract));
            }

            if ($copyrightInformationNode = $this->createCopyrightInformationNode($doc, $publication)) {
                $articleNode->appendChild($copyrightInformationNode);
            }

            if ($coiStatementNode = $this->createCoiStatementNode($doc, $publication)) {
                $articleNode->appendChild($coiStatementNode);
            }

            // Keywords and grants
            $objectNodes = [];
            foreach ($publication->getData('keywords', $publicationLocale) ?? [] as $keyword) {
                $objectNodes[] = $this->createObjectNode($doc, 'keyword', ['value' => $keyword['name']]);
            }
            array_push($objectNodes, ...$this->createGrantObjectNodes($doc, $submission));

            if (!empty($objectNodes)) {
                $objectListNode = $doc->createElement('ObjectList');
                foreach ($objectNodes as $objectNode) {
                    $objectListNode->appendChild($objectNode);
                }
                $articleNode->appendChild($objectListNode);
            }

            // References
            $rawCitations = $publication->getData('citations');
            if ($rawCitations?->isNotEmpty()) {
                $referenceListNode = $doc->createElement('ReferenceList');
                foreach ($rawCitations as $rawCitation) { /** @var Citation $rawCitation */
                    $referenceNode = $doc->createElement('Reference');
                    $citationNode = $doc->createElement('Citation');
                    $citationNode->appendChild($doc->createTextNode($rawCitation->getRawCitation()));
                    $referenceNode->appendChild($citationNode);
                    $referenceListNode->appendChild($referenceNode);
                }
                $articleNode->appendChild($referenceListNode);
            }

            $rootNode->appendChild($articleNode);
        }
        $doc->appendChild($rootNode);
        return $doc;
    }

    /**
     * Construct and return a Journal element.
     *
     * @param DOMDocument $doc
     * @param Plugin $plugin
     * @param Journal $journal
     * @param Issue $issue
     * @param Submission $submission
     *
     * @throws DOMException
     */
    public function createJournalNode($doc, $plugin, $journal, $issue, $submission): DOMElement
    {
        $nlmTitle = $plugin->getSetting($journal->getId(), 'nlmTitle');
        $journalNode = $doc->createElement('Journal');

        $publisherNameNode = $doc->createElement('PublisherName');
        $publisherNameNode->appendChild($doc->createTextNode($journal->getData('publisherInstitution')));
        $journalNode->appendChild($publisherNameNode);

        $journalTitle = $nlmTitle ?: $journal->getName($journal->getPrimaryLocale());

        $journalTitleNode = $doc->createElement('JournalTitle');
        $journalTitleNode->appendChild($doc->createTextNode($journalTitle));

        $journalNode->appendChild($journalTitleNode);

        // check various ISSN fields to create the ISSN tag
        if ($journal->getData('printIssn') != '') {
            $issn = $journal->getData('printIssn');
        } elseif ($journal->getData('issn') != '') {
            $issn = $journal->getData('issn');
        } elseif ($journal->getData('onlineIssn') != '') {
            $issn = $journal->getData('onlineIssn');
        } else {
            $issn = '';
        }
        if ($issn != '') {
            $journalNode->appendChild($doc->createElement('Issn', $issn));
        }

        if ($issue && $issue->getShowVolume()) {
            $journalNode->appendChild($doc->createElement('Volume'))->appendChild($doc->createTextNode($issue->getVolume()));
        }
        if ($issue && $issue->getShowNumber()) {
            $journalNode->appendChild($doc->createElement('Issue'))->appendChild($doc->createTextNode($issue->getNumber()));
        }

        $datePublished = $submission->getCurrentPublication()?->getData('datePublished')
            ?: $issue?->getDatePublished();
        if ($datePublished) {
            $journalNode->appendChild($this->generatePubDateDom($doc, $datePublished, 'epublish'));
        }

        return $journalNode;
    }

    /**
     * Construct and return a CopyrightInformation element, if the publication has a copyright holder and year.
     *
     * @throws DOMException
     */
    public function createCopyrightInformationNode(DOMDocument $doc, Publication $publication): ?DOMElement
    {
        $publicationLocale = $publication->getData('locale');
        $copyrightHolder = $publication->getData('copyrightHolder', $publicationLocale);
        $copyrightYear = $publication->getData('copyrightYear');
        if (!$copyrightHolder || !$copyrightYear) {
            return null;
        }

        $copyrightInformationNode = $doc->createElement('CopyrightInformation');
        $copyrightInformationNode->appendChild($doc->createTextNode(__('submission.copyrightStatement', ['copyrightHolder' => $copyrightHolder, 'copyrightYear' => $copyrightYear], $publicationLocale)));

        return $copyrightInformationNode;
    }

    /**
     * Construct and return a CoiStatement element from the authors' competing interests, if any author declared them.
     *
     * @throws DOMException
     */
    public function createCoiStatementNode(DOMDocument $doc, Publication $publication): ?DOMElement
    {
        $publicationLocale = $publication->getData('locale');
        $statements = [];
        foreach ($publication->getData('authors') ?? [] as $author) { /** @var Author $author */
            $competingInterests = trim(PKPString::html2text($author->getData('competingInterests', $publicationLocale) ?? ''));
            if ($competingInterests !== '') {
                $statements[] = $author->getFullName(false, false, $publicationLocale) . ': ' . $competingInterests;
            }
        }
        if (empty($statements)) {
            return null;
        }

        $coiStatementNode = $doc->createElement('CoiStatement');
        $coiStatementNode->appendChild($doc->createTextNode(implode("\n", $statements)));

        return $coiStatementNode;
    }

    /**
     * Construct and return a grant Object element for each of the submission's grants from the funding plugin.
     * A funder with no grant numbers gets one Object with only its name.
     *
     * @throws DOMException
     *
     * @return DOMElement[]
     */
    public function createGrantObjectNodes(DOMDocument $doc, Submission $submission): array
    {
        $objectNodes = [];
        foreach ($this->getFundingData($submission->getData('contextId'), $submission->getId()) ?? [] as $funder) {
            $grantor = trim((string) $funder->first()->funder_name);
            if ($grantor === '') {
                continue;
            }
            $grantNumbers = $funder
                ->map(fn (object $award) => trim((string) $award->funder_award_number))
                ->filter(fn (string $grantNumber) => $grantNumber !== '');

            if ($grantNumbers->isEmpty()) {
                $objectNodes[] = $this->createObjectNode($doc, 'grant', ['grantor' => $grantor]);
            }
            foreach ($grantNumbers as $grantNumber) {
                $objectNodes[] = $this->createObjectNode($doc, 'grant', ['id' => $grantNumber, 'grantor' => $grantor]);
            }
        }

        return $objectNodes;
    }

    /**
     * Get the submission's funders and their award numbers, one row per award, grouped by funder, when the
     * funding plugin's tables exist.
     */
    public function getFundingData(int $contextId, int $submissionId): ?Collection
    {
        if (!Schema::hasTable('funders')) {
            return null;
        }

        return DB::table('funders AS f')
            ->select('f.funder_id', 'fs.setting_value AS funder_name', 'fa.funder_award_number')
            ->where('f.submission_id', $submissionId)
            ->where('f.context_id', $contextId)
            ->leftJoin(
                'funder_settings AS fs',
                fn (JoinClause $j) => $j->on('f.funder_id', '=', 'fs.funder_id')
                    ->where('fs.setting_name', '=', 'funderName')
            )
            ->leftJoin('funder_awards AS fa', 'f.funder_id', '=', 'fa.funder_id')
            ->orderBy('f.funder_id')
            ->orderBy('fa.funder_award_id')
            ->get()
            ->groupBy('funder_id');
    }

    /**
     * Construct and return an Object element of the given type, with a Param element for each name and value.
     *
     * @throws DOMException
     */
    public function createObjectNode(DOMDocument $doc, string $type, array $params): DOMElement
    {
        $objectNode = $doc->createElement('Object');
        $objectNode->setAttribute('Type', $type);
        foreach ($params as $name => $value) {
            $paramNode = $doc->createElement('Param');
            $paramNode->setAttribute('Name', $name);
            $paramNode->appendChild($doc->createTextNode($value));
            $objectNode->appendChild($paramNode);
        }

        return $objectNode;
    }

    /**
     * Generate and return an author node representing the supplied author.
     *
     * @param DOMDocument $doc
     * @param Journal $journal
     * @param Issue $issue
     * @param Submission $submission
     * @param Author $author
     *
     * @throws DOMException
     *
     * @return DOMElement
     */
    public function generateAuthorNode($doc, $journal, $issue, $submission, $author)
    {
        $authorElement = $doc->createElement('Author');
        $publication = $submission->getCurrentPublication();
        $publicationLocale = $publication->getData('locale');

        if (empty($author->getFamilyName($publicationLocale))) {
            $authorElement->appendChild($node = $doc->createElement('FirstName'));
            $node->setAttribute('EmptyYN', 'Y');
            $authorElement->appendChild($doc->createElement('LastName'))->appendChild($doc->createTextNode(ucfirst($author->getGivenName($publicationLocale))));
        } else {
            $authorElement->appendChild($doc->createElement('FirstName'))->appendChild($doc->createTextNode(ucfirst($author->getGivenName($publicationLocale))));
            $authorElement->appendChild($doc->createElement('LastName'))->appendChild($doc->createTextNode(ucfirst($author->getFamilyName($publicationLocale))));
        }
        foreach ($author->getAffiliations() as $affiliation) {
            $affiliationName = $affiliation->getLocalizedName($publicationLocale);
            if (trim($affiliationName ?? '') === '') {
                continue;
            }
            $affiliationInfoElement = $doc->createElement('AffiliationInfo');
            $affiliationInfoElement->appendChild($doc->createElement('Affiliation'))->appendChild($doc->createTextNode($affiliationName));
            if ($affiliation->getRor()) {
                $affiliationInfoElement->appendChild($identifierNode = $doc->createElement('Identifier'))->appendChild($doc->createTextNode($affiliation->getRor()));
                $identifierNode->setAttribute('Source', 'ROR');
            }
            $authorElement->appendChild($affiliationInfoElement);
        }
        if ($author->getData('orcid') && $author->getData('orcidIsVerified')) {
            // We're storing the ORCID with a URL (http://orcid.org/{$ID}), but the XML expects just the ID
            $orcidId = explode('/', trim($author->getData('orcid') ?? '', '/'));
            $orcidId = array_pop($orcidId);
            if ($orcidId) {
                $orcidNode = $authorElement->appendChild($doc->createElement('Identifier'));
                $orcidNode->setAttribute('Source', 'ORCID');
                $orcidNode->appendChild($doc->createTextNode($orcidId));
            }
        }

        return $authorElement;
    }

    /**
     * Generate and return a date element per the PubMed standard.
     *
     * @param DOMDocument $doc
     * @param string $pubDate
     * @param string $pubStatus
     *
     * @throws DOMException
     */
    public function generatePubDateDom($doc, $pubDate, $pubStatus): DOMElement
    {
        $pubDateNode = $doc->createElement('PubDate');
        $pubDateNode->setAttribute('PubStatus', $pubStatus);

        $pubDateNode->appendChild($doc->createElement('Year', date('Y', strtotime($pubDate))));
        $pubDateNode->appendChild($doc->createElement('Month', date('m', strtotime($pubDate))));
        $pubDateNode->appendChild($doc->createElement('Day', date('d', strtotime($pubDate))));

        return $pubDateNode;
    }
}
