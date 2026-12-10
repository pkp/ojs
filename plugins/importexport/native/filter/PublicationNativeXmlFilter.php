<?php

/**
 * @file plugins/importexport/native/filter/PublicationNativeXmlFilter.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2000-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PublicationNativeXmlFilter
 *
 * @ingroup plugins_importexport_native
 *
 * @brief Class that converts a Publication to a Native XML document.
 */

namespace APP\plugins\importexport\native\filter;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\importexport\native\NativeImportExportDeployment;
use APP\publication\Publication;

class PublicationNativeXmlFilter extends \PKP\plugins\importexport\native\filter\PKPPublicationNativeXmlFilter
{
    //
    // Implement abstract methods from SubmissionNativeXmlFilter
    //
    /**
     * Get the representation export filter group name
     *
     * @return string
     */
    public function getRepresentationExportFilterGroupName()
    {
        return 'article-galley=>native-xml';
    }

    //
    // Publication conversion functions
    //
    /**
     * Create and return a publication node.
     *
     * @param \DOMDocument $doc
     * @param Publication $entity
     *
     * @return \DOMElement
     */
    public function createEntityNode($doc, $entity)
    {
        /** @var NativeImportExportDeployment */
        $deployment = $this->getDeployment();
        $entityNode = parent::createEntityNode($doc, $entity);

        // Add the series, if one is designated.
        if ($sectionId = $entity->getData('sectionId')) {
            $section = Repo::section()->get($sectionId);
            assert(isset($section));
            $sectionAbbrev = $section->getLocalizedAbbrev();
            if ($sectionAbbrev === null) {
                $deployment->addWarning(Application::ASSOC_TYPE_PUBLICATION, $entity->getId(), __('plugins.importexport.native.export.error.sectionAbbrevMissing', [
                    'articleTitle' => $entity->getLocalizedFullTitle(),
                    'sectionTitle' => $section->getLocalizedData('title') ?? '',
                ]));
            }
            $entityNode->setAttribute('section_ref', $sectionAbbrev ?? '');
        }

        // if this is a published submission and not part/subelement of an issue element
        // add issue identification element
        if ($entity->getData('issueId') && !$deployment->getIssue()) {
            $issue = Repo::issue()->get($entity->getData('issueId'));
            $nativeFilterHelper = new NativeFilterHelper();
            $entityNode->appendChild($nativeFilterHelper->createIssueIdentificationNode($this, $doc, $issue));
        }

        $pages = $entity->getData('pages');
        if (!empty($pages)) {
            $entityNode->appendChild($node = $doc->createElementNS($deployment->getNamespace(), 'pages', htmlspecialchars($pages, ENT_COMPAT, 'UTF-8')));
        }

        // cover images
        $nativeFilterHelper = new NativeFilterHelper();
        $coversNode = $nativeFilterHelper->createPublicationCoversNode($this, $doc, $entity);
        if ($coversNode) {
            $entityNode->appendChild($coversNode);
        }

        if ($onlineIssn = $entity->getData('onlineIssn')) {
            $entityNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'onlineIssn', htmlspecialchars($onlineIssn, ENT_COMPAT, 'UTF-8')));
        }
        if ($printIssn = $entity->getData('printIssn')) {
            $entityNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'printIssn', htmlspecialchars($printIssn, ENT_COMPAT, 'UTF-8')));
        }
        if ($publisher = $entity->getData('publisher')) {
            $entityNode->appendChild($doc->createElementNS($deployment->getNamespace(), 'publisher', htmlspecialchars($publisher, ENT_COMPAT, 'UTF-8')));
        }

        return $entityNode;
    }
}
