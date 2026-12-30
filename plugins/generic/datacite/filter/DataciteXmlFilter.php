<?php

/**
 * @file plugins/generic/datacite/filter/DataciteXmlFilter.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2000-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DataciteXmlFilter
 *
 * @brief Class that converts an Issue to a DataCite XML document.
 */

namespace APP\plugins\generic\datacite\filter;

use APP\author\Author;
use APP\core\Application;
use APP\decision\Decision;
use APP\facades\Repo;
use APP\issue\Issue;
use APP\issue\IssueGalleyDAO;
use APP\plugins\generic\datacite\DataciteExportDeployment;
use APP\plugins\generic\datacite\DataciteExportPlugin;
use APP\publication\enums\VersionStage;
use APP\publication\Publication;
use APP\submission\Submission;
use DOMDocument;
use DOMNode;
use Exception;
use PKP\author\contributorRole\ContributorRoleIdentifier;
use PKP\author\contributorRole\ContributorType;
use PKP\context\Context;
use PKP\core\PKPString;
use PKP\dataCitation\DataCitation;
use PKP\db\DAORegistry;
use PKP\facades\Locale;
use PKP\galley\Galley;
use PKP\i18n\LocaleConversion;
use PKP\publication\enums\UpdateType;
use PKP\submission\Genre;
use PKP\submission\GenreDAO;
use PKP\submissionFile\SubmissionFile;

// Title types
define('DATACITE_TITLETYPE_TRANSLATED', 'TranslatedTitle');
define('DATACITE_TITLETYPE_ALTERNATIVE', 'AlternativeTitle');

// Date types
define('DATACITE_DATE_AVAILABLE', 'Available');
define('DATACITE_DATE_ISSUED', 'Issued');
define('DATACITE_DATE_SUBMITTED', 'Submitted');
define('DATACITE_DATE_ACCEPTED', 'Accepted');
define('DATACITE_DATE_CREATED', 'Created');
define('DATACITE_DATE_UPDATED', 'Updated');

// Identifier types
define('DATACITE_IDTYPE_PROPRIETARY', 'publisherId');
define('DATACITE_IDTYPE_EISSN', 'EISSN');
define('DATACITE_IDTYPE_ISSN', 'ISSN');
define('DATACITE_IDTYPE_DOI', 'DOI');
define('DATACITE_IDTYPE_URL', 'URL');

// Relation types
define('DATACITE_RELTYPE_ISVARIANTFORMOF', 'IsVariantFormOf');
define('DATACITE_RELTYPE_HASPART', 'HasPart');
define('DATACITE_RELTYPE_ISPARTOF', 'IsPartOf');
define('DATACITE_RELTYPE_ISPREVIOUSVERSIONOF', 'IsPreviousVersionOf');
define('DATACITE_RELTYPE_ISNEWVERSIONOF', 'IsNewVersionOf');
define('DATACITE_RELTYPE_ISVERSIONOF', 'IsVersionOf');
define('DATACITE_RELTYPE_HASVERSION', 'HasVersion');
define('DATACITE_RELTYPE_OTHER', 'Other');
define('DATACITE_RELTYPE_ISPUBLISHEDIN', 'IsPublishedIn');
define('DATACITE_RELTYPE_ISSUPPLEMENTEDBY', 'IsSupplementedBy');
define('DATACITE_RELTYPE_REFERENCES', 'References');

// Description types
define('DATACITE_DESCTYPE_ABSTRACT', 'Abstract');
define('DATACITE_DESCTYPE_SERIESINFO', 'SeriesInformation');
define('DATACITE_DESCTYPE_TOC', 'TableOfContents');
define('DATACITE_DESCTYPE_OTHER', 'Other');

class DataciteXmlFilter extends \PKP\plugins\importexport\native\filter\NativeExportFilter
{
    /**
     * Constructor
     *
     * @param \PKP\filter\FilterGroup $filterGroup
     */
    public function __construct($filterGroup)
    {
        $this->setDisplayName('DataCite XML export');
        parent::__construct($filterGroup);
    }

    //
    // Implement template methods from Filter
    //
    /**
     * @see Filter::process()
     *
     * @param Issue|Publication|Galley $pubObject
     *
     */
    public function &process(&$pubObject): DOMDocument
    {
        // Create the XML document
        $doc = new \DOMDocument('1.0', 'utf-8');
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = true;
        /** @var DataciteExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        /** @var DataciteExportPlugin $plugin */
        $plugin = $deployment->getPlugin();
        $cache = $plugin->getCache();

        // Get all objects
        $issue = $article = $publication = $galley = $galleyFile = $doi = null;

        if ($pubObject instanceof Issue) {
            $issue = $pubObject;
            if (!$cache->isCached('issues', $issue->getId())) {
                $cache->add($issue, null);
            }
            $doi = $issue->getDoi();
        } elseif ($pubObject instanceof Publication) {
            $publication = $pubObject;
            if ($cache->isCached('articles', $publication->getData('submissionId'))) {
                $article = $cache->get('articles', $publication->getData('submissionId'));
            } else {
                $article = Repo::submission()->get($publication->getData('submissionId'));
                if ($article) {
                    $cache->add($article, null);
                }
            }
            $doi = $publication->getDoi();
        } elseif ($pubObject instanceof Galley) {
            $galley = $pubObject;
            $galleyFile = Repo::submissionFile()->get($galley->getData('submissionFileId'));
            $publication = Repo::publication()->get($galley->getData('publicationId'));
            if ($cache->isCached('articles', $publication->getData('submissionId'))) {
                $article = $cache->get('articles', $publication->getData('submissionId'));
            } else {
                $article = Repo::submission()->get($publication->getData('submissionId'));
                if ($article) {
                    $cache->add($article, null);
                }
            }
            if (isset($galleyFile)) {
                if ($cache->isCached('genres', $galleyFile->getData('genreId'))) {
                    $genre = $cache->get('genres', $galleyFile->getData('genreId'));
                } else {
                    /** @var GenreDAO */
                    $genreDao = DAORegistry::getDAO('GenreDAO');
                    $genre = $genreDao->getById($galleyFile->getData('genreId'));
                    if ($genre) {
                        $cache->add($genre, null);
                    }
                }
            }
            $doi = $galley->getDoi();
        }

        if (!$issue) {
            $issueId = $publication->getData('issueId');
            if ($issueId) {
                if ($cache->isCached('issues', $issueId)) {
                    $issue = $cache->get('issues', $issueId);
                } else {
                    $issue = Repo::issue()->get($issueId, $context->getId());
                    if ($issue) {
                        $cache->add($issue, null);
                    }
                }
            }
        }

        // Identify the object locale.
        $objectLocalePrecedence = $this->getObjectLocalePrecedence($context, $article, $publication, $galley);
        // The publisher is required.
        // Use the journal title as DataCite recommends for now.
        // Same identity as the ISSNs: the publication's for article deposits, the issue's for issue deposits
        $identityObject = $publication ?? $issue;
        $publisher = $this->getPrimaryTranslation(
            $identityObject?->hasContextIdentity() ? $identityObject->getData('contextName') : $context->getName(null),
            $objectLocalePrecedence
        );
        // The publication date is required.
        if ($publication) {
            $publicationDate = $publication->getData('datePublished');
        }
        if (empty($publicationDate)) {
            $publicationDate = $issue?->getDatePublished();
        }
        if (empty($publicationDate)) {
            throw new Exception('DataCite export: publication date is required but is missing.');
        }

        // Create the root node
        $rootNode = $this->createRootNode($doc);
        $doc->appendChild($rootNode);
        // DOI (mandatory)
        if ($plugin->isTestMode($context)) {
            $testDOIPrefix = $plugin->getSetting($context->getId(), 'testDOIPrefix');
            $doi = preg_replace('#^[^/]+/#', $testDOIPrefix . '/', $doi);
        }
        $rootNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'identifier', htmlspecialchars($doi, ENT_COMPAT, 'UTF-8')));
        $node->setAttribute('identifierType', DATACITE_IDTYPE_DOI);
        // Creators (mandatory)
        $rootNode->appendChild($this->createCreatorsNode($doc, $issue, $publication, $galleyFile, $publisher, $objectLocalePrecedence));
        // Title (mandatory)
        $rootNode->appendChild($this->createTitlesNode($doc, $issue, $publication, $galleyFile, $objectLocalePrecedence));
        // Publisher (mandatory)
        $rootNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'publisher', htmlspecialchars($publisher, ENT_COMPAT, 'UTF-8')));
        // Publication Year (mandatory)
        $rootNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'publicationYear', date('Y', strtotime($publicationDate))));
        // Subjects
        $subjects = [];
        if (!empty($galleyFile) && !empty($genre) && $genre->getSupplementary()) {
            $subjects = (array) $this->getPrimaryTranslation($galleyFile->getData('subject'), $objectLocalePrecedence);
        } elseif (!empty($article) && !empty($publication)) {
            $subjects = array_merge(
                (array) $this->getPrimaryTranslation($publication->getData('keywords'), $objectLocalePrecedence),
                (array) $this->getPrimaryTranslation($publication->getData('subjects'), $objectLocalePrecedence)
            );
        }
        if (!empty($subjects)) {
            $subjects = array_map(static fn ($s) => $s['name'], $subjects);

            $subjectsNode = $doc->createElementNS($deployment->getNamespace(), 'subjects');
            foreach ($subjects as $subject) {
                $subjectsNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'subject', htmlspecialchars($subject, ENT_COMPAT, 'UTF-8')));
            }
            $rootNode->appendChild($subjectsNode);
        }
        // Contributors
        $contributorsNode = $this->createContributorsNode($doc, $publication);
        if ($contributorsNode) {
            $rootNode->appendChild($contributorsNode);
        }
        // Dates
        $rootNode->appendChild($this->createDatesNode($doc, $issue, $article, $publication, $galleyFile, $publicationDate));
        // Language
        $rootNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'language', LocaleConversion::toBcp47($objectLocalePrecedence[0])));
        // Resource Type
        $resourceTypeNode = $this->createResourceTypeNode($doc, $issue, $article, $publication, $galley, $galleyFile);
        if ($resourceTypeNode) {
            $rootNode->appendChild($resourceTypeNode);
        }
        // Alternate Identifiers
        $rootNode->appendChild($this->createAlternateIdentifiersNode($doc, $issue, $article, $publication, $galley));
        // Related Identifiers
        $relatedIdentifiersNode = $this->createRelatedIdentifiersNode($doc, $issue, $article, $publication, $galley);
        if ($relatedIdentifiersNode) {
            $rootNode->appendChild($relatedIdentifiersNode);
        }
        // Sizes
        $sizesNode = $this->createSizesNode($doc, $issue, $galley, $galleyFile);
        if ($sizesNode) {
            $rootNode->appendChild($sizesNode);
        }
        // Formats
        if (!empty($galleyFile)) {
            $format = $galleyFile->getData('mimetype');
            if (!empty($format)) {
                $formatsNode = $doc->createElementNS($deployment->getNamespace(), 'formats');
                $formatsNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'format', htmlspecialchars($format, ENT_COMPAT, 'UTF-8')));
                $rootNode->appendChild($formatsNode);
            }
        }
        // Version
        if ($pubObject instanceof Publication && $publication->getData('versionStage')) {
            $rootNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'version', $publication->getData('versionMajor') . '.' . ($publication->getData('versionMinor') ?? 0)));
        }
        // Rights
        $rightsURL = $publication ? $publication->getData('licenseUrl') : $context->getData('licenseUrl');
        if (!empty($rightsURL)) {
            $rightsNode = $doc->createElementNS($deployment->getNamespace(), 'rightsList');
            $rightsNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'rights', htmlspecialchars(strip_tags(Application::get()->getCCLicenseBadge($rightsURL)), ENT_COMPAT, 'UTF-8')));
            $node->setAttribute('rightsURI', $rightsURL);
            $rootNode->appendChild($rightsNode);
        }
        // Descriptions
        $descriptionsNode = $this->createDescriptionsNode($doc, $issue, $article, $publication, $galley, $galleyFile, $objectLocalePrecedence);
        if ($descriptionsNode) {
            $rootNode->appendChild($descriptionsNode);
        }
        // relatedItems
        $relatedItemsNode = $this->createRelatedItemsNode($doc, $issue, $article, $publication, $publisher, $objectLocalePrecedence);
        if ($relatedItemsNode) {
            $rootNode->appendChild($relatedItemsNode);
        }
        // Funding references
        $fundingReferencesNode = $this->createFundingReferencesNode($doc, $publication, $article);
        if ($fundingReferencesNode) {
            $rootNode->appendChild($fundingReferencesNode);
        }

        return $doc;
    }

    //
    // Conversion functions
    //
    /**
     * Create and return the root node.
     */
    public function createRootNode(DOMDocument $doc): DOMNode
    {
        /** @var DataciteExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $rootNode = $doc->createElementNS($deployment->getNamespace(), $deployment->getRootElementName());
        $rootNode->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', $deployment->getXmlSchemaInstance());
        $rootNode->setAttribute('xsi:schemaLocation', $deployment->getNamespace() . ' ' . $deployment->getSchemaFilename());
        return $rootNode;
    }

    /**
     * Create creators node.
     */
    public function createCreatorsNode(DOMDocument $doc, ?Issue $issue, ?Publication $publication, ?SubmissionFile $galleyFile, string $publisher, array $objectLocalePrecedence): DOMNode
    {
        /** @var DataciteExportDeployment $deployment */
        $deployment = $this->getDeployment();
        /** @var DataciteExportPlugin $plugin */
        $plugin = $deployment->getPlugin();
        $creators = [];
        switch (true) {
            case (isset($galleyFile) && ($genre = $plugin->getCache()->get('genres', $galleyFile->getData('genreId'))) && $genre->getSupplementary()):
                // Check whether we have a supp file creator set...
                $creator = $this->getPrimaryTranslation($galleyFile->getData('creator'), $objectLocalePrecedence);
                if (!empty($creator)) {
                    $creators[] = [
                        'name' => $creator,
                    ];
                    break;
                }
                // ...if not then go on by retrieving the publication authors.
                // no break
            case isset($publication):
                // Retrieve the publication authors.
                $authors = $publication->getData('authors');
                foreach ($authors as $author) { /** @var Author $author */

                    // DataCite's creators list is reserved for authors
                    if (!in_array(ContributorRoleIdentifier::AUTHOR->getName(), $author->getContributorRoleIdentifiers())) {
                        continue;
                    }

                    $contributorType = $author->getData('contributorType');

                    // DataCite has no concept of an anonymous creator; use its
                    // controlled value for "known to be unknown" instead.
                    // https://datacite-metadata-schema.readthedocs.io/en/4.6/appendices/appendix-3/
                    if ($contributorType === ContributorType::ANONYMOUS->getName()) {
                        $creators[] = [
                            'name' => ':unkn',
                        ];
                    } elseif ($contributorType === ContributorType::ORGANIZATION->getName()) {
                        $creators[] = [
                            'name' => $author->getLocalizedOrganizationName($publication->getData('locale')),
                            'nameType' => 'Organizational',
                            'ror' => $author->getData('rorId'),
                            'affiliations' => $author->getAffiliations()
                        ];
                    } else {
                        $creators[] = [
                            'name' => $author->getFullName(false, true, $publication->getData('locale')),
                            'nameType' => 'Personal',
                            'orcid' => $author->getData('orcidIsVerified') ? $author->getData('orcid') : null,
                            'affiliations' => $author->getAffiliations()
                        ];
                    }
                }

                if (empty($creators)) {
                    // DataCite requires at least one creator; if no contributor carries the Author role,
                    // fall back to its controlled value for "value unavailable, unknown, or not applicable".
                    // https://datacite-metadata-schema.readthedocs.io/en/4.6/appendices/appendix-3/
                    $creators[] = [
                        'name' => ':unav',
                    ];
                }
                break;
            case isset($issue):
                $creators[] = [
                    'name' => $publisher,
                ];
                break;
        }

        $creatorsNode = $doc->createElementNS($deployment->getNamespace(), 'creators');
        foreach ($creators as $creator) {

            $creatorNode = $doc->createElementNS($deployment->getNamespace(), 'creator');
            $creatorNameNode = $doc->createElementNS($deployment->getNamespace(), 'creatorName', htmlspecialchars($creator['name'], ENT_COMPAT, 'UTF-8'));
            if (!empty($creator['nameType'])) {
                $creatorNameNode->setAttribute('nameType', $creator['nameType']);
            }
            $creatorNode->appendChild($creatorNameNode);

            if (!empty($creator['orcid'])) {
                $node = $doc->createElementNS($deployment->getNamespace(), 'nameIdentifier');
                $node->appendChild($doc->createTextNode($creator['orcid']));
                $node->setAttribute('schemeURI', 'https://orcid.org/');
                $node->setAttribute('nameIdentifierScheme', 'ORCID');
                $creatorNode->appendChild($node);
            }
            if (!empty($creator['ror'])) {
                $node = $doc->createElementNS($deployment->getNamespace(), 'nameIdentifier');
                $node->appendChild($doc->createTextNode($creator['ror']));
                $node->setAttribute('schemeURI', 'https://ror.org/');
                $node->setAttribute('nameIdentifierScheme', 'ROR');
                $creatorNode->appendChild($node);
            }
            if (!empty($creator['affiliations'])) {
                // Currently affiliations are only there for Publication objects
                foreach ($creator['affiliations'] as $affiliation) {
                    $institutionName = $affiliation->getLocalizedName($publication->getData('locale'));
                    if (trim($institutionName ?? '') === '') {
                        continue;
                    }
                    $node = $doc->createElementNS($deployment->getNamespace(), 'affiliation');
                    $ror = $affiliation->getRor();
                    if ($ror) {
                        $node->setAttribute('affiliationIdentifier', $ror);
                        $node->setAttribute('affiliationIdentifierScheme', 'ROR');
                        $node->setAttribute('schemeURI', 'https://ror.org');
                    }
                    $node->appendChild($doc->createTextNode($institutionName));
                    $creatorNode->appendChild($node);
                }
            }
            $creatorsNode->appendChild($creatorNode);
        }
        return $creatorsNode;
    }

    /**
     * Create contributors node
     */
    public function createContributorsNode(DOMDocument $doc, ?Publication $publication): ?DOMNode
    {
        /** @var DataciteExportDeployment $deployment */
        $deployment = $this->getDeployment();

        if (!$publication) {
            return null;
        }

        $contributors = [];
        foreach ($publication->getData('authors') as $author) { /** @var Author $author */
            $contribRoleIds = $author->getContributorRoleIdentifiers();

            // Authors already appear in <creators>; only non-author roles belong here.
            $contribRoleIds = array_diff($contribRoleIds, [ContributorRoleIdentifier::AUTHOR->getName()]);
            if (empty($contribRoleIds)) {
                continue;
            }

            $contributorType = $author->getData('contributorType');

            // Map OJS contributor roles onto DataCite's contributorType
            // Only 'Editor' and 'Translator' have a direct equivalent,
            // other roles fall back to 'Other'.
            $dataciteContributorTypes = array_unique(array_map(
                fn (string $roleId): string => match ($roleId) {
                    ContributorRoleIdentifier::EDITOR->getName() => 'Editor',
                    ContributorRoleIdentifier::TRANSLATOR->getName() => 'Translator',
                    default => 'Other',
                },
                $contribRoleIds
            ));

            foreach ($dataciteContributorTypes as $dataciteContributorType) {
                // DataCite has no concept of an anonymous contributor; use its
                // controlled value for "known to be unknown" instead.
                // https://datacite-metadata-schema.readthedocs.io/en/4.6/appendices/appendix-3/
                if ($contributorType === ContributorType::ANONYMOUS->getName()) {
                    $contributors[] = [
                        'name' => ':unkn',
                        'contributorType' => $dataciteContributorType,
                    ];
                } elseif ($contributorType === ContributorType::ORGANIZATION->getName()) {
                    $contributors[] = [
                        'name' => $author->getLocalizedOrganizationName($publication->getData('locale')),
                        'nameType' => 'Organizational',
                        'contributorType' => $dataciteContributorType,
                        'ror' => $author->getData('rorId'),
                    ];
                } else {
                    $contributors[] = [
                        'name' => $author->getFullName(false, true, $publication->getData('locale')),
                        'nameType' => 'Personal',
                        'contributorType' => $dataciteContributorType,
                        'orcid' => $author->getData('orcidIsVerified') ? $author->getData('orcid') : null,
                        'affiliations' => $author->getAffiliations()
                    ];
                }
            }
        }

        if (empty($contributors)) {
            return null;
        }

        $contributorsNode = $doc->createElementNS($deployment->getNamespace(), 'contributors');
        foreach ($contributors as $contributor) {
            $contributorNode = $doc->createElementNS($deployment->getNamespace(), 'contributor');
            $contributorNode->setAttribute('contributorType', $contributor['contributorType']);
            $contributorNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'contributorName', htmlspecialchars($contributor['name'], ENT_COMPAT, 'UTF-8')));
            if (!empty($contributor['nameType'])) {
                $node->setAttribute('nameType', $contributor['nameType']);
            }
            if (!empty($contributor['orcid'])) {
                $node = $doc->createElementNS($deployment->getNamespace(), 'nameIdentifier');
                $node->appendChild($doc->createTextNode($contributor['orcid']));
                $node->setAttribute('schemeURI', 'https://orcid.org/');
                $node->setAttribute('nameIdentifierScheme', 'ORCID');
                $contributorNode->appendChild($node);
            }
            if (!empty($contributor['ror'])) {
                $node = $doc->createElementNS($deployment->getNamespace(), 'nameIdentifier');
                $node->appendChild($doc->createTextNode($contributor['ror']));
                $node->setAttribute('schemeURI', 'https://ror.org/');
                $node->setAttribute('nameIdentifierScheme', 'ROR');
                $contributorNode->appendChild($node);
            }
            if (!empty($contributor['affiliations'])) {
                foreach ($contributor['affiliations'] as $affiliation) {
                    $institutionName = $affiliation->getLocalizedName($publication->getData('locale'));
                    if (trim($institutionName ?? '') === '') {
                        continue;
                    }
                    $node = $doc->createElementNS($deployment->getNamespace(), 'affiliation');
                    $ror = $affiliation->getRor();
                    if ($ror) {
                        $node->setAttribute('affiliationIdentifier', $ror);
                        $node->setAttribute('affiliationIdentifierScheme', 'ROR');
                        $node->setAttribute('schemeURI', 'https://ror.org');
                    }
                    $node->appendChild($doc->createTextNode($institutionName));
                    $contributorNode->appendChild($node);
                }
            }
            $contributorsNode->appendChild($contributorNode);
        }
        return $contributorsNode;
    }

    /**
     * Create titles node.
     */
    public function createTitlesNode(
        DOMDocument $doc,
        ?Issue $issue,
        ?Publication $publication,
        ?SubmissionFile $galleyFile,
        array $objectLocalePrecedence
    ): DOMNode {
        /** @var DataciteExportDeployment $deployment */
        $deployment = $this->getDeployment();
        /** @var DataciteExportPlugin $plugin */
        $plugin = $deployment->getPlugin();
        // Get an array of localized titles.
        $alternativeTitle = null;
        switch (true) {
            case (
                isset($galleyFile) &&
                ($genre = $plugin->getCache()->get('genres', $galleyFile->getData('genreId'))) &&
                $genre->getSupplementary()
            ):
                $titles = $galleyFile->getData('name');
                break;
            case isset($publication):
                $titles = $publication->getTitles();
                break;
            case isset($issue):
                $titles = $this->getIssueInformation($issue);
                $alternativeTitle = $this->getPrimaryTranslation($issue->getTitle(null), $objectLocalePrecedence);
                break;
        }
        // Order titles by locale precedence.
        $titles = $this->getTranslationsByPrecedence($titles, $objectLocalePrecedence);
        if (empty($titles)) {
            throw new Exception('DataCite export: titles are required but none were found.');
        }
        $titlesNode = $doc->createElementNS($deployment->getNamespace(), 'titles');
        // Start with the primary object locale.
        $primaryTitle = array_shift($titles);
        $titlesNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'title', htmlspecialchars($primaryTitle, ENT_COMPAT, 'UTF-8')));
        // Then let the translated titles follow.
        foreach ($titles as $locale => $title) {
            $titlesNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'title', htmlspecialchars($title, ENT_COMPAT, 'UTF-8')));
            $node->setAttribute('titleType', DATACITE_TITLETYPE_TRANSLATED);
        }
        // And finally the alternative title.
        if (!empty($alternativeTitle)) {
            $titlesNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'title', htmlspecialchars($alternativeTitle, ENT_COMPAT, 'UTF-8')));
            $node->setAttribute('titleType', DATACITE_TITLETYPE_ALTERNATIVE);
        }
        return $titlesNode;
    }

    /**
     * Create a date node list.
     */
    public function createDatesNode(DOMDocument $doc, ?Issue $issue, ?Submission $article, ?Publication $publication, ?SubmissionFile $galleyFile, string $publicationDate): DOMNode
    {
        /** @var DataciteExportDeployment $deployment */
        $deployment = $this->getDeployment();
        /** @var DataciteExportPlugin $plugin */
        $plugin = $deployment->getPlugin();
        $dates = [];
        switch (true) {
            case isset($galleyFile):
                $genre = $plugin->getCache()->get('genres', $galleyFile->getData('genreId'));
                if ($genre->getSupplementary()) {
                    // Created date (for supp files only): supp file date created.
                    $createdDate = $galleyFile->getData('dateCreated');
                    if (!empty($createdDate)) {
                        $dates[DATACITE_DATE_CREATED] = $createdDate;
                    }
                }
                // Accepted date: the same as the galley's version, only for the Version of Record.
                if ($article && !$this->isPreprint($publication)) {
                    $acceptedDate = $this->getAcceptedDate($article);
                    if (!empty($acceptedDate)) {
                        $dates[DATACITE_DATE_ACCEPTED] = $acceptedDate;
                    }
                }
                // Last modified date (for galley files): file modified date.
                $lastModified = $galleyFile->getData('updatedAt');
                if (!empty($lastModified)) {
                    $dates[DATACITE_DATE_UPDATED] = $lastModified;
                }
                break;
            case isset($article):
                // Submitted date (for articles): article date submitted.
                $submittedDate = $article->getData('dateSubmitted');
                if (!empty($submittedDate)) {
                    $dates[DATACITE_DATE_SUBMITTED] = $submittedDate;
                }
                // Created date: when the version was created.
                $createdDate = $publication->getData('createdAt');
                if (!empty($createdDate)) {
                    $dates[DATACITE_DATE_CREATED] = $createdDate;
                }
                // Accepted date: the last editor accept decision date.
                // Only for the Version of Record, preprints have not been accepted.
                if (!$this->isPreprint($publication)) {
                    $acceptedDate = $this->getAcceptedDate($article);
                    if (!empty($acceptedDate)) {
                        $dates[DATACITE_DATE_ACCEPTED] = $acceptedDate;
                    }
                }
                // Last modified date (for articles): last modified date.
                $lastModified = $publication->getData('lastModified');
                if (!empty($lastModified)) {
                    $dates[DATACITE_DATE_UPDATED] = $lastModified;
                }
                break;
            case isset($issue):
                // Last modified date (for issues): last modified date.
                $lastModified = $issue->getLastModified();
                if (!empty($lastModified)) {
                    $dates[DATACITE_DATE_UPDATED] = $issue->getLastModified();
                }
                break;
        }
        $datesNode = $doc->createElementNS($deployment->getNamespace(), 'dates');
        // Issued date: publication date.
        $dates[DATACITE_DATE_ISSUED] = $publicationDate;
        // Available date: issue open access date.
        if ($issue) {
            $availableDate = $issue->getOpenAccessDate();
            if (!empty($availableDate)) {
                // A version published after the issue became open access
                // is available only from its own publication date.
                if ($publication && strtotime($publicationDate) > strtotime($availableDate)) {
                    $availableDate = $publicationDate;
                }
                $dates[DATACITE_DATE_AVAILABLE] = $availableDate;
            }
        }
        // Create the date elements for all dates.
        foreach ($dates as $dateType => $date) {
            // Format the date.
            $date = date('Y-m-d', strtotime($date));
            $datesNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'date', $date));
            $node->setAttribute('dateType', $dateType);
        }
        return $datesNode;
    }

    /**
     * Create a resource type node.
     */
    public function createResourceTypeNode(DOMDocument $doc, ?Issue $issue, ?Submission $article, ?Publication $publication, ?Galley $galley, ?SubmissionFile $galleyFile): DOMNode
    {
        /** @var DataciteExportDeployment $deployment */
        $deployment = $this->getDeployment();
        /** @var DataciteExportPlugin $plugin */
        $plugin = $deployment->getPlugin();
        $resourceTypeNode = null;
        $resourceType = null;
        switch (true) {
            case isset($galley):
                if (!$galley->getData('urlRemote')) {
                    $genre = $plugin->getCache()->get('genres', $galleyFile->getData('genreId'));
                    if ($genre->getCategory() == Genre::GENRE_CATEGORY_DOCUMENT && !$genre->getSupplementary() && !$genre->getDependent()) {
                        $resourceType = 'Article';
                    }
                } else {
                    $resourceType = 'Article';
                }
                break;
            case isset($article):
                $resourceType = 'Article';
                break;
            case isset($issue):
                $resourceType = 'Journal Issue';
                break;
            default:
                throw new Exception('DataCite export: unable to determine resource type; none of issue, article or galley is set.');
        }
        if ($resourceType == 'Article') {
            // Create the resourceType element for Article and Galley.
            // The version stage distinguishes preprints from journal articles
            $resourceTypeNode = $doc->createElementNS($deployment->getNamespace(), 'resourceType');
            $resourceTypeNode->setAttribute('resourceTypeGeneral', $this->isPreprint($publication) ? 'Preprint' : 'JournalArticle');
            $stage = VersionStage::tryFrom((string) $publication->getData('versionStage'));
            if ($stage) {
                $resourceTypeNode->appendChild($doc->createTextNode($stage->label('en')));
            }
        } elseif ($resourceType == 'Journal Issue') {
            $resourceTypeNode = $doc->createElementNS($deployment->getNamespace(), 'resourceType', $resourceType);
            $resourceTypeNode->setAttribute('resourceTypeGeneral', 'Text');
        } else {
            // It is a supplementary file
            $resourceTypeNode = $doc->createElementNS($deployment->getNamespace(), 'resourceType');
            $resourceTypeNode->setAttribute('resourceTypeGeneral', 'Dataset');
        }
        return $resourceTypeNode;
    }

    /**
     * Generate alternate identifiers node list.
     */
    public function createAlternateIdentifiersNode(DOMDocument $doc, ?Issue $issue, ?Submission $article, ?Publication $publication, ?Galley $galley): DOMNode
    {
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $alternateIdentifiersNode = $doc->createElementNS($deployment->getNamespace(), 'alternateIdentifiers');
        // Proprietary ID
        $proprietaryId = $context->getId();
        if ($issue) {
            $proprietaryId .= '-' . $issue->getId();
        }
        if ($article) {
            $proprietaryId .= '-' . $article->getId();
        }
        if ($publication && $context->getData(Context::SETTING_DOI_VERSIONING)) {
            $proprietaryId .= '-p' . $publication->getId();
        }
        if ($galley) {
            $proprietaryId .= '-g' . $galley->getId();
        }
        $alternateIdentifiersNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'alternateIdentifier', $proprietaryId));
        $node->setAttribute('alternateIdentifierType', DATACITE_IDTYPE_PROPRIETARY);
        // ISSN - for issues only.
        if (!isset($article) && !isset($galley)) {
            $onlineIssn = $issue->getOnlineIssn($context);
            if (!empty($onlineIssn)) {
                $alternateIdentifiersNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'alternateIdentifier', $onlineIssn));
                $node->setAttribute('alternateIdentifierType', DATACITE_IDTYPE_EISSN);
            }
            $printIssn = $issue->getPrintIssn($context);
            if (!empty($printIssn)) {
                $alternateIdentifiersNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'alternateIdentifier', $printIssn));
                $node->setAttribute('alternateIdentifierType', DATACITE_IDTYPE_ISSN);
            }
        }
        return $alternateIdentifiersNode;
    }

    /**
     * Generate related identifiers node list.
     */
    public function createRelatedIdentifiersNode(DOMDocument $doc, ?Issue $issue, ?Submission $article, ?Publication $publication, ?Galley $galley): ?DOMNode
    {
        $deployment = $this->getDeployment();
        $relatedIdentifiersNode = $doc->createElementNS($deployment->getNamespace(), 'relatedIdentifiers');
        switch (true) {
            case isset($galley):
                // Part of: article.
                $doi = $publication->getStoredPubId('doi');
                if (!empty($doi)) {
                    $relatedIdentifiersNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'relatedIdentifier', htmlspecialchars($doi, ENT_COMPAT, 'UTF-8')));
                    $node->setAttribute('relatedIdentifierType', DATACITE_IDTYPE_DOI);
                    $node->setAttribute('relationType', DATACITE_RELTYPE_ISPARTOF);
                }
                break;
            case isset($article):
                // Part of: issue (if the publication has been assigned to one and is not a preprint).
                if (isset($issue) && !$this->isPreprint($publication)) {
                    $doi = $issue->getDoi();
                    if (!empty($doi)) {
                        $relatedIdentifiersNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'relatedIdentifier', htmlspecialchars($doi, ENT_COMPAT, 'UTF-8')));
                        $node->setAttribute('relatedIdentifierType', DATACITE_IDTYPE_DOI);
                        $node->setAttribute('relationType', DATACITE_RELTYPE_ISPARTOF);
                    }
                    unset($doi);
                }
                // Parts: galleys.
                $galleysByArticle = $publication->getData('galleys');
                foreach ($galleysByArticle as $relatedGalley) {
                    $doi = $relatedGalley->getDoi();
                    if (!empty($doi)) {
                        $relatedIdentifiersNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'relatedIdentifier', htmlspecialchars($doi, ENT_COMPAT, 'UTF-8')));
                        $node->setAttribute('relatedIdentifierType', DATACITE_IDTYPE_DOI);
                        $node->setAttribute('relationType', DATACITE_RELTYPE_HASPART);
                    }
                    unset($relatedGalley, $doi);
                }
                // Versions: links to the other versions of the article, if DOI versioning is enabled.
                $context = $deployment->getContext();
                if ($context->getData(Context::SETTING_DOI_VERSIONING)) {
                    foreach ($this->getVersionRelations($publication, $article, $context) as $versionRelation) {
                        $relatedIdentifiersNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'relatedIdentifier', htmlspecialchars($versionRelation['doi'], ENT_COMPAT, 'UTF-8')));
                        $node->setAttribute('relatedIdentifierType', DATACITE_IDTYPE_DOI);
                        $node->setAttribute('relationType', $versionRelation['relationType']);
                        if (isset($versionRelation['relationTypeInformation'])) {
                            $node->setAttribute('relationTypeInformation', $versionRelation['relationTypeInformation']);
                        }
                    }
                }
                // Data citations.
                foreach ($publication->getData('dataCitations') ?? [] as $dataCitation) {
                    $relatedIdentifier = $this->getDataCitationRelatedIdentifier($dataCitation);
                    if ($relatedIdentifier) {
                        $relatedIdentifiersNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'relatedIdentifier', htmlspecialchars($relatedIdentifier['identifier'], ENT_COMPAT, 'UTF-8')));
                        $node->setAttribute('relatedIdentifierType', $relatedIdentifier['relatedIdentifierType']);
                        $node->setAttribute('relationType', $relatedIdentifier['relationType']);
                    }
                    unset($dataCitation, $relatedIdentifier);
                }
                break;
            case isset($issue):
                // Parts: articles in this issue, the reverse of their IsPartOf relation.
                $submissions = Repo::submission()
                    ->getCollector()
                    ->filterByContextIds([$issue->getJournalId()])
                    ->filterByIssueIds([$issue->getId()])
                    ->getMany();

                $doiVersioning = $deployment->getContext()->getData(Context::SETTING_DOI_VERSIONING);
                $partDois = [];
                foreach ($submissions as $relatedArticle) {
                    if ($doiVersioning) {
                        // Each version with its own DOI that is assigned to this issue
                        $relatedPublications = [];
                        foreach (Repo::doi()->getLatestMinorPublicationsForDoiDeposit($relatedArticle->getData('publications')) as $majorPublications) {
                            foreach ($majorPublications as $relatedPublication) {
                                if ($relatedPublication->getData('issueId') == $issue->getId()) {
                                    $relatedPublications[] = $relatedPublication;
                                }
                            }
                        }
                    } else {
                        $relatedPublications = array_filter([$relatedArticle->getCurrentPublication()]);
                    }
                    foreach ($relatedPublications as $relatedPublication) {
                        // Preprints are not part of the issue
                        $doi = $relatedPublication->getDoi();
                        if (!empty($doi) && !$this->isPreprint($relatedPublication)) {
                            $partDois[$doi] = $doi;
                        }
                    }
                    unset($relatedArticle, $relatedPublications, $relatedPublication, $doi);
                }
                foreach ($partDois as $doi) {
                    $relatedIdentifiersNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'relatedIdentifier', htmlspecialchars($doi, ENT_COMPAT, 'UTF-8')));
                    $node->setAttribute('relatedIdentifierType', DATACITE_IDTYPE_DOI);
                    $node->setAttribute('relationType', DATACITE_RELTYPE_HASPART);
                }
                break;
        }
        if ($relatedIdentifiersNode->hasChildNodes()) {
            return $relatedIdentifiersNode;
        } else {
            return null;
        }
    }

    /**
     * Create funding references node.
     */
    public function createFundingReferencesNode(DOMDocument $doc, ?Publication $publication, ?Submission $submission): ?DOMNode
    {
        /** @var DataciteExportDeployment $deployment */
        $deployment = $this->getDeployment();

        if (!$publication || !$submission) {
            return null;
        }

        $funders = $submission->getData('funders');
        if ($funders->isEmpty()) {
            return null;
        }

        $locale = $publication->getData('locale');
        $fundingReferencesNode = $doc->createElementNS($deployment->getNamespace(), 'fundingReferences');

        foreach ($funders as $funder) {
            $funderName = $funder->getLocalizedData('name', $locale);

            // fundingReference requires a funderName
            if (empty($funderName)) {
                continue;
            }

            $grants = $funder->grants ?? [];

            // Even with no grants we still want an entry for the funder
            $grantEntries = !empty($grants) ? $grants : [null];

            foreach ($grantEntries as $grant) {
                $fundingReferenceNode = $doc->createElementNS(
                    $deployment->getNamespace(),
                    'fundingReference'
                );

                $fundingReferenceNode->appendChild(
                    $doc->createElementNS(
                        $deployment->getNamespace(),
                        'funderName',
                        htmlspecialchars($funderName, ENT_COMPAT, 'UTF-8')
                    )
                );

                if (!empty($funder->ror)) {
                    $funderIdentifierNode = $doc->createElementNS(
                        $deployment->getNamespace(),
                        'funderIdentifier',
                        $funder->ror
                    );
                    $funderIdentifierNode->setAttribute('funderIdentifierType', 'ROR');
                    $fundingReferenceNode->appendChild($funderIdentifierNode);
                }

                if (!empty($grant)) {

                    // Create awardNumber when either a grant number or grant DOI exists.
                    // This allows an empty awardNumber with just an awardURI
                    // to support cases where only grantDOI is given.
                    if (!empty($grant['grantNumber']) || !empty($grant['grantDoi'])) {

                        $awardNumberNode = $doc->createElementNS(
                            $deployment->getNamespace(),
                            'awardNumber',
                            htmlspecialchars($grant['grantNumber'] ?? '', ENT_COMPAT, 'UTF-8')
                        );

                        if (!empty($grant['grantDoi'])) {
                            $awardNumberNode->setAttribute(
                                'awardURI',
                                htmlspecialchars($grant['grantDoi'], ENT_COMPAT, 'UTF-8')
                            );
                        }

                        $fundingReferenceNode->appendChild($awardNumberNode);
                    }

                    if (!empty($grant['grantName'])) {
                        $fundingReferenceNode->appendChild(
                            $doc->createElementNS(
                                $deployment->getNamespace(),
                                'awardTitle',
                                htmlspecialchars($grant['grantName'], ENT_COMPAT, 'UTF-8')
                            )
                        );
                    }
                }

                $fundingReferencesNode->appendChild($fundingReferenceNode);
            }
        }

        return $fundingReferencesNode->hasChildNodes() ? $fundingReferencesNode : null;
    }

    /*
     * Resolve the relatedIdentifier/relationType attributes for a data citation
     */
    public function getDataCitationRelatedIdentifier(DataCitation $dataCitation): ?array
    {
        // Mapping based on DataCite relatedIdentifierType https://datacite-metadata-schema.readthedocs.io/en/4.5/appendices/appendix-1/relatedIdentifierType/
        $identifierTypeMapping = [
            'DOI' => 'DOI',
            'PURL' => 'PURL',
            'ARK' => 'ARK',
            'ARXIV' => 'arXiv',
            'Handle' => 'Handle',
            'ISSN' => 'ISSN',
            'ISBN' => 'ISBN',
            'PMID' => 'PMID',
            'URI' => 'URL',
        ];

        $identifier = $dataCitation->getAttribute('identifier');
        $identifierType = $identifierTypeMapping[$dataCitation->getAttribute('identifierType')] ?? null;
        if (!$identifier || !$identifierType) {
            if (!$identifier = $dataCitation->getAttribute('url')) {
                return null;
            }
            $identifierType = 'URL';
        }

        // Mapping based on JATS4R recommendation (https://jats4r.niso.org/data-citations)
        $relationshipTypeMapping = [
            'supporting' => DATACITE_RELTYPE_REFERENCES,
            'generated' => DATACITE_RELTYPE_ISSUPPLEMENTEDBY,
            'analyzed' => DATACITE_RELTYPE_REFERENCES,
            'non-analyzed' => DATACITE_RELTYPE_REFERENCES,
        ];
        $relationType = $relationshipTypeMapping[$dataCitation->getAttribute('relationshipType')] ?? DATACITE_RELTYPE_REFERENCES;

        return [
            'identifier' => $identifier,
            'relatedIdentifierType' => $identifierType,
            'relationType' => $relationType,
        ];
    }

    /**
     * Create a sizes node list.
     */
    public function createSizesNode(DOMDocument $doc, ?Issue $issue, ?Galley $galley, ?SubmissionFile $galleyFile): ?DOMNode
    {
        $deployment = $this->getDeployment();
        $sizes = [];
        switch (true) {
            case isset($galley):
                // The galley represents the article.
                if (isset($galleyFile)) {
                    $path = $galleyFile->getData('path');
                    $size = app()->get('file')->fs->fileSize($path);
                    $sizes[] = app()->get('file')->getNiceFileSize($size);
                }
                break;
            case isset($issue):
                $issueGalleyDao = DAORegistry::getDAO('IssueGalleyDAO'); /** @var IssueGalleyDAO $issueGalleyDao */
                $issueGalleyFiles = $issueGalleyDao->getByIssueId($issue->getId());
                foreach ($issueGalleyFiles as $issueGalleyFile) {
                    if ($issueGalleyFile) {
                        $sizes[] = $issueGalleyFile->getNiceFileSize();
                    }
                }
                break;
        }
        $sizesNode = null;
        if (!empty($sizes)) {
            $sizesNode = $doc->createElementNS($deployment->getNamespace(), 'sizes');
            foreach ($sizes as $size) {
                $sizesNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'size', htmlspecialchars($size, ENT_COMPAT, 'UTF-8')));
            }
        }
        return $sizesNode;
    }

    /**
     * Create descriptions node list.
     */
    public function createDescriptionsNode(DOMDocument $doc, ?Issue $issue, ?Submission $article, ?Publication $publication, ?Galley $galley, ?SubmissionFile $galleyFile, array $objectLocalePrecedence): ?DOMNode
    {
        /** @var DataciteExportDeployment $deployment */
        $deployment = $this->getDeployment();
        /** @var DataciteExportPlugin $plugin */
        $plugin = $deployment->getPlugin();
        $descriptions = [];
        switch (true) {
            case isset($galley):
                if (!$galley->getData('urlRemote')) {
                    $genre = $plugin->getCache()->get('genres', $galleyFile->getData('genreId'));
                    if ($genre->getSupplementary()) {
                        $suppFileDesc = $this->getPrimaryTranslation($galleyFile->getData('description'), $objectLocalePrecedence);
                        if (!empty($suppFileDesc)) {
                            $descriptions[DATACITE_DESCTYPE_OTHER] = $suppFileDesc;
                        }
                    }
                }
                break;
            case isset($article):
                $articleAbstract = $this->getPrimaryTranslation($publication->getData('abstract'), $objectLocalePrecedence);
                if (!empty($articleAbstract)) {
                    $descriptions[DATACITE_DESCTYPE_ABSTRACT] = $articleAbstract;
                }
                break;
            case isset($issue):
                $issueDesc = $this->getPrimaryTranslation($issue->getDescription(null), $objectLocalePrecedence);
                if (!empty($issueDesc)) {
                    $descriptions[DATACITE_DESCTYPE_OTHER] = $issueDesc;
                }
                $descriptions[DATACITE_DESCTYPE_TOC] = $this->getIssueToc($issue, $objectLocalePrecedence);
                break;
            default:
                throw new Exception('DataCite export: unable to determine descriptions; none of issue, article or galley is set.');
        }
        $descriptionsNode = null;
        if (!empty($descriptions)) {
            $descriptionsNode = $doc->createElementNS($deployment->getNamespace(), 'descriptions');
            foreach ($descriptions as $descType => $description) {
                $descriptionsNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'description', htmlspecialchars(PKPString::html2text($description), ENT_COMPAT, 'UTF-8')));
                $node->setAttribute('descriptionType', $descType);
            }
        }
        return $descriptionsNode;
    }

    /**
     * Create related items node.
     */
    public function createRelatedItemsNode(DOMDocument $doc, ?Issue $issue, ?Submission $article, ?Publication $publication, string $publisher, array $objectLocalePrecedence): ?DOMNode
    {
        /** @var DataciteExportDeployment $deployment */
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $request = Application::get()->getRequest();

        $relatedItemsNode = null;
        if (isset($article)) {
            $relatedItemsNode = $doc->createElementNS($deployment->getNamespace(), 'relatedItems');

            $relatedItemNode = $doc->createElementNS($deployment->getNamespace(), 'relatedItem');
            $relatedItemNode->setAttribute('relationType', DATACITE_RELTYPE_ISPUBLISHEDIN);
            $relatedItemNode->setAttribute('relatedItemType', 'Journal');

            if (null !== ($onlineIssn = $publication->getOnlineIssn($context))) {
                $relatedItemIdentifierNode = $doc->createElementNS($deployment->getNamespace(), 'relatedItemIdentifier', $onlineIssn);
                $relatedItemIdentifierNode->setAttribute('relatedItemIdentifierType', DATACITE_IDTYPE_EISSN);
            } elseif (null !== ($printIssn = $publication->getPrintIssn($context))) {
                $relatedItemIdentifierNode = $doc->createElementNS($deployment->getNamespace(), 'relatedItemIdentifier', $printIssn);
                $relatedItemIdentifierNode->setAttribute('relatedItemIdentifierType', DATACITE_IDTYPE_ISSN);
            } else {
                $contextUrl = $request->getDispatcher()->url(
                    $request,
                    Application::ROUTE_PAGE,
                    $context->getPath(),
                    urlLocaleForPage: ''
                );
                $relatedItemIdentifierNode = $doc->createElementNS($deployment->getNamespace(), 'relatedItemIdentifier', $contextUrl);
                $relatedItemIdentifierNode->setAttribute('relatedItemIdentifierType', DATACITE_IDTYPE_URL);
            }
            $relatedItemNode->appendChild($relatedItemIdentifierNode);

            $titlesNode = $doc->createElementNS($deployment->getNamespace(), 'titles');
            $titleNode = $doc->createElementNS($deployment->getNamespace(), 'title');
            $titleNode->appendChild($doc->createTextNode($publisher));
            $titlesNode->appendChild($titleNode);
            $relatedItemNode->appendChild($titlesNode);

            // A preprint is published in the journal but not in an issue,
            // so it has no volume, issue, article number or pages
            if ($this->isPreprint($publication)) {
                $relatedItemsNode->appendChild($relatedItemNode);
                return $relatedItemsNode;
            }

            if ($issue) {
                if ($issue->getVolume()) {
                    $relatedItemNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'volume', $issue->getVolume()));
                }

                $issueNode = $doc->createElementNS($deployment->getNamespace(), 'issue');
                if ($issue->getNumber()) {
                    $issueNode->appendChild($doc->createTextNode($issue->getNumber()));
                } else {
                    $issueNode->appendChild($doc->createTextNode($this->getIssueInformation($issue, $objectLocalePrecedence)));
                }
                $relatedItemNode->appendChild($issueNode);
            }

            if ($articleNumber = $publication->getData('articleNumber')) {
                $numberNode = $doc->createElementNS($deployment->getNamespace(), 'number');
                $numberNode->appendChild($doc->createTextNode($articleNumber));
                $numberNode->setAttribute('numberType', 'Article');
                $relatedItemNode->appendChild($numberNode);
            }

            $pages = $publication->getPageArray();
            if (!empty($pages)) {
                $firstRange = array_shift($pages);
                $firstPage = array_shift($firstRange);
                if (count($firstRange)) {
                    // There is a first page and last page for the first range
                    $lastPage = array_shift($firstRange);
                } else {
                    // There is not a range in the first segment
                    $lastPage = '';
                }
                // No punctuation in first_page or last_page
                if ((!empty($firstPage) || $firstPage === '0') && !preg_match('/[^[:alnum:]]/', $firstPage) && !preg_match('/[^[:alnum:]]/', $lastPage)) {
                    $relatedItemNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'firstPage', $firstPage));
                    if ($lastPage != '') {
                        $relatedItemNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'lastPage', $lastPage));
                    }
                }
            }

            $relatedItemsNode->appendChild($relatedItemNode);
        }
        return $relatedItemsNode;
    }


    //
    // Helper functions
    //
    /**
     * Check if a publication is a preprint
     *
     * @param Publication|null $publication The publication to check
     *
     * @return bool True if the publication is a preprint, false otherwise
     */
    public function isPreprint(?Publication $publication): bool
    {
        return in_array(
            VersionStage::tryFrom((string) $publication?->getData('versionStage')),
            [VersionStage::AUTHOR_ORIGINAL, VersionStage::PUBLISHED_MANUSCRIPT_UNDER_REVIEW],
            true
        );
    }

    /**
     * Get the relations between a version and the other versions of the article that have their own DOI.
     *
     * - Major versions within a stage form a chain: IsNewVersionOf / IsPreviousVersionOf.
     * - Stages are connected through the first Version of Record: each AO and PMUR IsVersionOf it,
     *   and it HasVersion each of them. The first PMUR takes that role when there is no Version of Record.
     * - The update type is given in addition, with the relation type Other.
     *
     * See https://support.datacite.org/docs/connecting-versions-with-related-identifiers
     *
     * @return array<array{doi: string, relationType: string, relationTypeInformation?: string}>
     */
    public function getVersionRelations(Publication $publication, Submission $article, Context $context): array
    {
        $stage = $publication->getData('versionStage');
        $major = (int) $publication->getData('versionMajor');
        if (!$stage) {
            return [];
        }

        // DOIs by version stage and major version
        $dois = [];
        foreach (Repo::doi()->getLatestMinorPublicationsForDoiDeposit($article->getData('publications')) as $versionStage => $majorPublications) {
            ksort($majorPublications);
            $dois[$versionStage] = array_map(fn (Publication $version): string => $version->getDoi(), $majorPublications);
        }

        $relations = [];

        // Within the stage: the closest earlier and later major version
        $majors = array_keys($dois[$stage] ?? []);
        $earlierMajors = array_filter($majors, fn (int $other): bool => $other < $major);
        $laterMajors = array_filter($majors, fn (int $other): bool => $other > $major);
        if ($earlierMajors) {
            $relations[] = ['doi' => $dois[$stage][max($earlierMajors)], 'relationType' => DATACITE_RELTYPE_ISNEWVERSIONOF];
        }
        if ($laterMajors) {
            $relations[] = ['doi' => $dois[$stage][min($laterMajors)], 'relationType' => DATACITE_RELTYPE_ISPREVIOUSVERSIONOF];
        }

        // Between the stages
        $mainStage = null;
        foreach ([VersionStage::VERSION_OF_RECORD, VersionStage::PUBLISHED_MANUSCRIPT_UNDER_REVIEW] as $candidate) {
            if (!empty($dois[$candidate->value])) {
                $mainStage = $candidate->value;
                break;
            }
        }
        if ($mainStage && $stage !== $mainStage) {
            $relations[] = ['doi' => reset($dois[$mainStage]), 'relationType' => DATACITE_RELTYPE_ISVERSIONOF];
        } elseif ($mainStage && $major === array_key_first($dois[$mainStage])) {
            foreach ($dois as $versionStage => $stageDois) {
                if ($versionStage === $mainStage) {
                    continue;
                }
                foreach ($stageDois as $doi) {
                    $relations[] = ['doi' => $doi, 'relationType' => DATACITE_RELTYPE_HASVERSION];
                }
            }
        }

        // Update type: how this major version changes the version before it.
        // The update types of its later minor versions concern this same DOI, so they are not a relation.
        $updateType = UpdateType::tryFrom((string) $this->getFirstMinorVersion($publication, $article)->getData('updateType'));
        if ($updateType && $updateType !== UpdateType::NEW_VERSION) {
            $previousVersion = Repo::publication()->getVersionRelation($publication, $article, $context);
            if ($previousVersion?->doi) {
                $relations[] = [
                    'doi' => $previousVersion->doi,
                    'relationType' => DATACITE_RELTYPE_OTHER,
                    'relationTypeInformation' => $updateType->label('en'),
                ];
            }
        }

        // A DOI shared by several versions must not be related to itself
        return array_values(array_filter($relations, fn (array $relation): bool => $relation['doi'] !== $publication->getDoi()));
    }

    /**
     * Get the date of the last editor accept decision of an article, or null if there is none.
     */
    public function getAcceptedDate(Submission $article): ?string
    {
        $editDecisions = Repo::decision()->getCollector()
            ->filterBySubmissionIds([$article->getId()])
            ->getMany();

        // Decisions are ordered by date: the first accept from the end is the last one
        foreach ($editDecisions->reverse() as $editDecision) {
            if ($editDecision->getData('decision') == Decision::ACCEPT) {
                return $editDecision->getData('dateDecided');
            }
        }
        return null;
    }

    /**
     * Get the first published minor version of the major version the publication belongs to.
     */
    protected function getFirstMinorVersion(Publication $publication, Submission $article): Publication
    {
        foreach ($this->getPublishedVersions($article) as $version) {
            if (
                $version->getData('versionStage') === $publication->getData('versionStage') &&
                $version->getData('versionMajor') === $publication->getData('versionMajor')
            ) {
                return $version;
            }
        }
        return $publication;
    }

    /**
     * Get the published versions of an article ordered by version stage, major and minor version.
     *
     * @return Publication[]
     */
    protected function getPublishedVersions(Submission $article): array
    {
        $sortKey = fn (Publication $version): array => [
            VersionStage::tryFrom((string) $version->getData('versionStage'))?->order() ?? 0,
            (int) $version->getData('versionMajor'),
            (int) $version->getData('versionMinor'),
        ];
        $versions = $article->getPublishedPublications();
        usort($versions, fn (Publication $a, Publication $b): int => $sortKey($a) <=> $sortKey($b));
        return $versions;
    }

    /**
     * Identify the locale precedence for this export.
     *
     * @return array A list of valid PKP locales ordered by priority.
     */
    public function getObjectLocalePrecedence(Context $context, ?Submission $article, ?Publication $publication, ?Galley $galley): array
    {
        $locales = [];
        if ($galley instanceof Galley && Locale::isLocaleValid($galley->getLocale())) {
            $locales[] = $galley->getLocale();
        }
        if ($article instanceof Submission) {
            if (!is_null($publication->getData('locale'))) {
                $locales[] = $publication->getData('locale');
            }
        }
        // Use the journal locale as fallback.
        $locales[] = $context->getPrimaryLocale();
        // Use form locales as fallback.
        $formLocales = $context->getSupportedFormLocales();
        // Sort form locales alphabetically so that
        // we get a well-defined order.
        sort($formLocales);
        foreach ($formLocales as $formLocale) {
            if (!in_array($formLocale, $locales)) {
                $locales[] = $formLocale;
            }
        }
        return $locales;
    }

    /**
     * Try to translate an ISO language code to an OJS locale.
     *
     * @param string $language 2- or 3-letter ISO language code
     *
     * @return string|null An OJS locale or null if no matching
     *  locale could be found.
     *
     * @deprecated 3.5
     */
    public function translateLanguageToLocale($language)
    {
        $locale = null;
        if (strlen($language) == 2) {
            $language = LocaleConversion::get3LetterFrom2LetterIsoLanguage($language);
        }
        if (strlen($language) == 3) {
            $language = LocaleConversion::getLocaleFrom3LetterIso($language);
        }
        if (Locale::isLocaleValid($language)) {
            $locale = $language;
        }
        return $locale;
    }

    /**
     * Identify the primary translation from an array of
     * localized data.
     *
     * @param array $localizedData An array of localized
     *  data (key: locale, value: localized data).
     * @param array $localePrecedence An array of locales
     *  by descending priority.
     *
     * @return mixed The value of the primary locale
     *  or null if no primary translation could be found.
     */
    public function getPrimaryTranslation(?array $localizedData, array $localePrecedence): mixed
    {
        // Check whether we have localized data at all.
        if (!is_array($localizedData) || empty($localizedData)) {
            return null;
        }
        // Try all locales from the precedence list first.
        foreach ($localePrecedence as $locale) {
            if (isset($localizedData[$locale]) && !empty($localizedData[$locale])) {
                return $localizedData[$locale];
            }
        }
        // As a fallback: use any translation by alphabetical
        // order of locales.
        ksort($localizedData);
        foreach ($localizedData as $locale => $value) {
            if (!empty($value)) {
                return $value;
            }
        }
        // If we found nothing (how that?) return null.
        return null;
    }

    /**
     * Re-order localized data by locale precedence.
     *
     * @param array $localizedData An array of localized
     *  data (key: locale, value: localized data).
     * @param array $localePrecedence An array of locales
     *  by descending priority.
     *
     * @return array Re-ordered localized data.
     */
    public function getTranslationsByPrecedence(array $localizedData, array $localePrecedence): array
    {
        $reorderedLocalizedData = [];

        // Check whether we have localized data at all.
        if (!is_array($localizedData) || empty($localizedData)) {
            return $reorderedLocalizedData;
        }

        // Order by explicit locale precedence first.
        foreach ($localePrecedence as $locale) {
            if (isset($localizedData[$locale]) && !empty($localizedData[$locale])) {
                $reorderedLocalizedData[$locale] = $localizedData[$locale];
            }
            unset($localizedData[$locale]);
        }

        // Order any remaining values alphabetically by locale
        // and amend the re-ordered array.
        ksort($localizedData);
        $reorderedLocalizedData = array_merge($reorderedLocalizedData, $localizedData);

        return $reorderedLocalizedData;
    }

    /**
     * Construct an issue title from the journal title
     * and the issue identification.
     *
     * @return array|string An array of localized issue titles
     *  or a string if a locale has been given.
     */
    public function getIssueInformation(Issue $issue, array $objectLocalePrecedence = null): array|string
    {
        $deployment = $this->getDeployment();
        $context = $deployment->getContext();
        $issueIdentification = $issue->getIssueIdentification();
        $contextNameData = $issue->getData('contextName', null) ?: $context->getName(null);
        if (is_null($objectLocalePrecedence)) {
            $issueInfo = [];
            foreach ($contextNameData as $locale => $contextName) {
                $issueInfo[$locale] = "{$contextName}, {$issueIdentification}";
            }
        } else {
            $issueInfo = $this->getPrimaryTranslation($contextNameData, $objectLocalePrecedence);
            if (!empty($issueInfo)) {
                $issueInfo .= ', ';
            }
            $issueInfo .= $issueIdentification;
        }
        return $issueInfo;
    }

    /**
     * Construct a table of content for an issue.
     */
    public function getIssueToc(Issue $issue, array $objectLocalePrecedence): string
    {
        $submissions = Repo::submission()
            ->getCollector()
            ->filterByContextIds([$issue->getJournalId()])
            ->filterByIssueIds([$issue->getId()])
            ->getMany();

        $toc = '';
        foreach ($submissions as $submissionInIssue) { /** @var Submission $submissionInIssue */
            $currentEntry = $this->getPrimaryTranslation(
                // get html format because later PKPString::html2text will be applied
                $submissionInIssue->getCurrentPublication()?->getTitles('html') ?? [],
                $objectLocalePrecedence
            );
            $pages = $submissionInIssue?->getCurrentPublication()?->getData('pages') ?? '';
            if (!empty($pages)) {
                $currentEntry .= '...' . $pages;
            }
            $toc .= $currentEntry . '<br />';
            unset($submissionInIssue);
        }
        return $toc;
    }
}
