<?php

/**
 * @file pages/article/ArticleHandler.php
 *
 * Copyright (c) 2014-2025 Simon Fraser University
 * Copyright (c) 2003-2025 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ArticleHandler
 *
 * @ingroup pages_article
 *
 * @brief Handle requests for article functions.
 *
 */

namespace APP\pages\article;

use APP\core\Application;
use APP\facades\Repo;
use APP\handler\Handler;
use APP\issue\Issue;
use APP\issue\IssueAction;
use APP\journal\Journal;
use APP\observers\events\UsageEvent;
use APP\payment\ojs\OJSCompletedPaymentDAO;
use APP\payment\ojs\OJSPaymentManager;
use APP\publication\Publication;
use APP\security\authorization\OjsJournalMustPublishPolicy;
use APP\submission\Submission;
use APP\template\TemplateManager;
use Firebase\JWT\Key;
use PKP\components\OpenReviewComponent;
use PKP\components\UserCommentComponent;
use PKP\config\Config;
use PKP\context\Context;
use PKP\core\Core;
use PKP\core\PKPApplication;
use PKP\core\PKPJwt as JWT;
use PKP\db\DAORegistry;
use PKP\galley\Galley;
use PKP\orcid\OrcidManager;
use PKP\plugins\Hook;
use PKP\plugins\PluginRegistry;
use PKP\publication\PKPPublication;
use PKP\security\authorization\ContextRequiredPolicy;
use PKP\security\Validation;
use PKP\services\PKPStatsPublicationService;
use PKP\submission\Genre;
use PKP\submission\GenreDAO;
use PKP\submissionFile\SubmissionFile;
use stdClass;

class ArticleHandler extends Handler
{
    public Journal $context;
    public ?Issue $issue = null;
    public Submission $article;
    public $categories;
    public ?Publication $publication = null;
    public ?Galley $galley = null;
    public ?int $submissionFileId = null;

    /**
     * @copydoc PKPHandler::authorize()
     */
    public function authorize($request, &$args, $roleAssignments)
    {
        // Permit the use of the Authorization header and an API key for access to unpublished/subscription content
        if ($header = array_search('Authorization', array_flip(getallheaders()))) {
            [$bearer, $jwt] = explode(' ', $header);
            if (strcasecmp($bearer, 'Bearer') == 0 && !empty($jwt)) {
                $secret = Config::getVar('security', 'api_key_secret', '');
                if (!$secret) {
                    $templateMgr = TemplateManager::getManager($request);
                    return $templateMgr->displaySystemMessage(
                        title: __('common.error'),
                        message: __('api.500.apiSecretKeyMissing'),
                    );
                }
                try {
                    $headers = new stdClass();
                    $apiToken = ((array)JWT::decode($jwt, new Key($secret, 'HS256'), $headers))[0]; /** @var string $apiToken */
                    // Compatibility with old API keys
                    // https://github.com/pkp/pkp-lib/issues/6462
                    if (substr($apiToken, 0, 2) === '""') {
                        $apiToken = json_decode($apiToken);
                    }
                    $this->setApiToken($apiToken);
                } catch (\Exception $e) {
                    $templateMgr = TemplateManager::getManager($request);
                    return $templateMgr->displaySystemMessage(
                        title: __('common.error'),
                        message: __('api.500.invalidApiToken'),
                    );
                }
            }
        }

        $this->addPolicy(new ContextRequiredPolicy($request));

        $this->addPolicy(new OjsJournalMustPublishPolicy($request));

        return parent::authorize($request, $args, $roleAssignments);
    }

    /**
     * @see PKPHandler::initialize()
     *
     * @param \APP\core\Request $request
     * @param array $args Arguments list
     */
    public function initialize($request, $args = [])
    {
        $urlPath = empty($args) ? 0 : array_shift($args);

        // Get the submission that matches the requested urlPath
        $submission = ctype_digit((string) $urlPath)
            ? Repo::submission()->get((int) $urlPath, $request->getContext()->getId())
            : Repo::submission()->getByUrlPath($urlPath, $request->getContext()->getId());

        $user = $request->getUser();

        // Serve 404 if no submission available
        if (!$submission) {
            throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
        }

        // If the urlPath does not match the urlPath of the current
        // publication, redirect to the current URL
        $currentUrlPath = $submission->getBestId();
        if ($currentUrlPath != $urlPath) {
            $request->redirect(null, $request->getRequestedPage(), $request->getRequestedOp(), [$currentUrlPath, ...$args]);
        }

        $this->article = $submission;
        // Get the requested publication or if none requested get the current publication
        $subPath = empty($args) ? 0 : array_shift($args);
        if ($subPath === 'version') {
            $publicationId = (string) array_shift($args);
            if (!ctype_digit($publicationId)) {
                throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
            }
            $publicationId = (int) $publicationId;
            $galleyId = empty($args) ? 0 : array_shift($args);
            foreach ($this->article->getData('publications') as $publication) {
                if ($publication->getId() === $publicationId) {
                    $this->publication = $publication;
                }
            }
            if (!$this->publication) {
                throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
            }
        } else {
            $this->publication = $this->article->getCurrentPublication();
            $galleyId = $subPath;
        }

        // Serve 404 if publication is unpublished and no user is logged in OR publication is unpublished and we have a user logged in but the user does not have access to preview
        if ($this->publication->getData('status') !== PKPPublication::STATUS_PUBLISHED && (!$user || !Repo::submission()->canPreview($user, $submission))) {
            throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
        }

        if ($galleyId && in_array($request->getRequestedOp(), ['view', 'download'])) {
            $galleys = $this->publication->getData('galleys');
            foreach ($galleys as $galley) {
                if ($galley->getBestGalleyId() == $galleyId) {
                    $this->galley = $galley;
                    break;

                    // In some cases, a URL to a galley may use the ID when it should use
                    // the urlPath. Redirect to the galley's correct URL.
                } elseif (ctype_digit($galleyId) && $galley->getId() == $galleyId) {
                    $request->redirect(null, $request->getRequestedPage(), $request->getRequestedOp(), [$submission->getBestId(), $galley->getBestGalleyId()]);
                }
            }
            // Redirect to the most recent version of the submission if the request
            // points to an outdated galley but doesn't use the specific versioned
            // URL. This can happen when a galley's urlPath is changed between versions.
            if (!$this->galley) {
                $publications = $submission->getPublishedPublications();
                foreach ($publications as $publication) {
                    foreach ($publication->getData('galleys') as $galley) {
                        if ($galley->getBestGalleyId() == $galleyId) {
                            $request->redirect(null, $request->getRequestedPage(), $request->getRequestedOp(), [$submission->getBestId()]);
                        }
                    }
                }
                throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
            }

            // Store the file id if it exists
            if (!empty($args)) {
                $this->submissionFileId = (int) array_shift($args);
            }
        }

        if ($this->publication->getData('issueId')) {
            // TODO: Previously fetched issue from cache. Reimplement when caching added.
            $issue = Repo::issue()->get($this->publication->getData('issueId'));
            $issue = $issue->getJournalId() == $submission->getData('contextId') ? $issue : null;
            $this->issue = $issue;
        }
    }

    /**
     * View Article. (Either article landing page or galley view.)
     *
     * @param array $args
     * @param \APP\core\Request $request
     *
     * @hook ArticleHandler::view [[&$request, &$issue, &$article, $publication]]
     * @hook ArticleHandler::view::galley [[&$request, &$issue, &$this->galley, &$article, $publication]]
     */
    public function view($args, $request)
    {
        $context = $request->getContext();
        $user = $request->getUser();
        $issue = $this->issue;
        $article = $this->article;
        $publication = $this->publication;
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->requiresVueRuntime();

        $enablePublicComments = $context->getData('enablePublicComments');

        if ($enablePublicComments) {
            $userCommentComponent = new UserCommentComponent($article, $request);
            $templateMgr->setLocaleKeys($userCommentComponent->getLocaleKeys());
            $templateMgr->addSvgIcons($userCommentComponent->getSvgIcons());
            $templateMgr->assign('userCommentsInitConfig', $userCommentComponent->getConfig());
        }

        $statsService = app()->get('publicationStats'); /** @var PKPStatsPublicationService $statsService */
        $metricsByType = $statsService->getTotalsByType($article->getId(), $context->getId(), null, null);

        $templateMgr->assign([
            'issue' => $issue,
            'article' => $article,
            'submission' => $article,
            'publication' => $publication,
            'currentPublication' => $article->getCurrentPublication(),
            'galley' => $this->galley,
            'fileId' => $this->submissionFileId, // DEPRECATED in 3.4.0: https://github.com/pkp/pkp-lib/issues/6545
            'submissionFileId' => $this->submissionFileId,
            'enablePublicComments' => $enablePublicComments,
            'metricsByType' => $metricsByType,
        ]);

        $openReviewComponent = new OpenReviewComponent($article, $context);
        $templateMgr->setLocaleKeys($openReviewComponent->getLocaleKeys());
        $templateMgr->addSvgIcons($openReviewComponent->getSvgIcons());
        $templateMgr->assign('openReviewConfig', $openReviewComponent->getConfig());
        $templateMgr->setConstants($openReviewComponent->getConstants());


        $this->setupTemplate($request);

        $doiObject = $publication->getData('doiObject');
        if (!$doiObject) {
            if ($context->getData(Context::SETTING_DOI_VERSIONING)) {
                // get DOI from a sibling minor version
                $doiObject = Repo::publication()->getMinorVersionsDoi($publication);
            } else {
                if ($publication->getId() != $article->getData('currentPublicationId')) {
                    $doiObject = $article->getCurrentPublication()->getData('doiObject');
                }
            }
        }
        $templateMgr->assign([
            'doiObject' => $doiObject,
        ]);

        // Get the earliest published publication
        $firstPublication = $article->getData('publications')->reduce(function ($a, $b) {
            return empty($a) || strtotime((string) $b->getData('datePublished')) < strtotime((string) $a->getData('datePublished')) ? $b : $a;
        }, 0);
        $templateMgr->assign([
            'firstPublication' => $firstPublication,
        ]);

        $templateMgr->assign([
            'ccLicenseBadge' => Application::get()->getCCLicenseBadge($publication->getData('licenseUrl')),
            'publication' => $publication,
            'section' => Repo::section()->get($publication->getData('sectionId')),
        ]);

        if ($this->galley && !$this->userCanViewGalley($request, $article->getId(), $this->galley->getId())) {
            throw new \Exception('Cannot view galley.');
        }

        $templateMgr->assign([
            'categories' => Repo::category()->getCollector()
                ->filterByPublicationIds([$publication->getId()])
                ->getMany()
                ->toArray()
        ]);

        // Get galleys sorted into primary and supplementary groups
        $galleys = $publication->getData('galleys');

        $primaryGalleys = [];
        $supplementaryGalleys = [];
        $primaryFileGenreIds = [];
        $supplementaryFileGenreIds = [];
        if ($galleys) {
            $genreDao = DAORegistry::getDAO('GenreDAO'); /** @var GenreDAO $genreDao */
            $primaryFileGenreIds = $genreDao->getIdsBy(
                contextIds: [$context->getId()],
                supplementary: false,
                dependent: false,
            )->toArray();
            $supplementaryFileGenreIds = $genreDao->getIdsBy(
                contextIds: [$context->getId()],
                supplementary: true,
            )->toArray();
            foreach ($galleys as $galley) {
                $remoteUrl = $galley->getData('urlRemote');
                $file = Repo::submissionFile()->get((int) $galley->getData('submissionFileId'));
                if (!$remoteUrl && !$file) {
                    continue;
                }
                if ($remoteUrl || in_array($file->getGenreId(), $primaryFileGenreIds)) {
                    $primaryGalleys[] = $galley;
                } elseif (in_array($file->getGenreId(), $supplementaryFileGenreIds)) {
                    $supplementaryGalleys[] = $galley;
                }
            }
        }
        $templateMgr->assign([
            'primaryGalleys' => $primaryGalleys,
            'supplementaryGalleys' => $supplementaryGalleys,
            'primaryFileGenreIds' => $primaryFileGenreIds,
            'supplementaryFileGenreIds' => $supplementaryFileGenreIds,
        ]);

        // Check if JATS is publicly available for this publication
        $templateMgr->assign([
            'jatsDownloadUrl' => $publication->getData('jatsPublicVisibility')
                ? $request->getDispatcher()->url(
                    $request,
                    PKPApplication::ROUTE_API,
                    $context->getPath(),
                    "submissions/{$article->getId()}/publications/{$publication->getId()}/jats/download"
                )
                : null
        ]);

        // Citations
        $templateMgr->assign([
            'parsedCitations' => $publication->getData('citations'),
        ]);

        $rorIconPath = Core::getBaseDir() . '/' . PKP_LIB_PATH . '/templates/images/ror.svg';
        $rorIdIcon = file_exists($rorIconPath) ? file_get_contents($rorIconPath) : '';

        // Credit Role Terms
        $templateMgr->assign([
            'creditRoleTerms' => Repo::CreditRole()->getTerms(),
        ]);

        // Assign deprecated values to the template manager for
        // compatibility with older themes
        $templateMgr->assign([
            'licenseTerms' => $context->getLocalizedData('licenseTerms'),
            'licenseUrl' => $publication->getData('licenseUrl'),
            'copyrightHolder' => $publication->getLocalizedData('copyrightHolder'),
            'copyrightYear' => $publication->getData('copyrightYear'),
            'pubIdPlugins' => PluginRegistry::loadCategory('pubIds', true),
            'keywords' => $publication->getData('keywords'),
            'orcidIcon' => OrcidManager::getIcon(),
            'orcidUnauthenticatedIcon' => OrcidManager::getUnauthenticatedIcon(),
            'rorIdIcon' => $rorIdIcon
        ]);

        // Fetch and assign the galley to the template
        if ($this->galley && $this->galley->getData('urlRemote')) {
            $request->redirectUrl($this->galley->getData('urlRemote'));
        }

        if (empty($this->galley)) {
            // No galley: Prepare the article landing page.

            // Ask robots not to index outdated versions and point to the canonical url for the latest version
            if ($publication->getId() != $article->getData('currentPublicationId')) {
                $templateMgr->addHeader('noindex', '<meta name="robots" content="noindex">');
                $url = $request->getDispatcher()->url($request, PKPApplication::ROUTE_PAGE, null, 'article', 'view', [$article->getBestId()]);
                $templateMgr->addHeader('canonical', '<link rel="canonical" href="' . $url . '">');
            }

            // Get the subscription status if displaying the abstract;
            // if access is open, we can display links to the full text.

            // The issue may not exist, if this is an editorial user
            // and scheduling hasn't been completed yet for the article.
            $issueAction = new IssueAction();
            $subscriptionRequired = $issueAction->subscriptionRequired($issue, $context);

            $subscribedUser = $issueAction->subscribedUser($user, $context, isset($issue) ? $issue->getId() : null, $article);
            $subscribedDomain = $issueAction->subscribedDomain($request, $context, isset($issue) ? $issue->getId() : null, $article);

            $completedPaymentDao = DAORegistry::getDAO('OJSCompletedPaymentDAO'); /** @var OJSCompletedPaymentDAO $completedPaymentDao */
            $templateMgr->assign(
                'hasAccess',
                !$subscriptionRequired ||
                $publication->getData('accessStatus') == Submission::ARTICLE_ACCESS_OPEN ||
                $subscribedUser || $subscribedDomain ||
                ($user && $issue && $completedPaymentDao->hasPaidPurchaseIssue($user->getId(), $issue->getId())) ||
                ($user && $completedPaymentDao->hasPaidPurchaseArticle($user->getId(), $article->getId()))
            );

            $paymentManager = Application::get()->getPaymentManager($context);
            $templateMgr->assign('restrictOnlyPdf', (bool) $paymentManager->onlyPdfEnabled());
            $templateMgr->assign('purchaseArticleEnabled', (bool) $paymentManager->purchaseArticleEnabled());

            // Load metadata blocks late so that they can re-use
            // data already passed to the template
            $metadataBlocks = $templateMgr->metadataBlocks->load($publication, $article);
            $templateMgr->assign([
                'metadataBlocks' => $metadataBlocks,
            ]);

            if (!Hook::call('ArticleHandler::view', [&$request, &$issue, &$article, $publication])) {
                $templateMgr->display('frontend/pages/article.tpl');
                event(new UsageEvent(
                    assocType: Application::ASSOC_TYPE_SUBMISSION,
                    context: $context,
                    submission: $article,
                    issue: $this->issue,
                    publication: $publication,
                ));
                return;
            }
        } else {
            // Ask robots not to index outdated versions
            if ($publication->getId() != $article->getData('currentPublicationId')) {
                $templateMgr->addHeader('noindex', '<meta name="robots" content="noindex">');
            }

            // Galley: Prepare the galley file download.
            if (!Hook::call('ArticleHandler::view::galley', [&$request, &$issue, &$this->galley, &$article, $publication])) {
                if ($this->publication->getId() != $this->article->getData('currentPublicationId')) {
                    $redirectPath = [
                        $article->getBestId(),
                        'version',
                        $publication->getId(),
                        $this->galley->getBestGalleyId()
                    ];
                } else {
                    $redirectPath = [
                        $article->getBestId(),
                        $this->galley->getBestGalleyId()
                    ];
                }
                $request->redirect(null, null, 'download', $redirectPath);
            }
        }
    }

    /**
     * Download an article file
     * For deprecated OJS 2.x URLs; see https://github.com/pkp/pkp-lib/issues/1541
     *
     * @param array $args
     * @param \APP\core\Request $request
     */
    public function viewFile($args, $request)
    {
        $articleId = $args[0] ?? 0;
        $galleyId = $args[1] ?? 0;
        $submissionFileId = isset($args[2]) ? (int) $args[2] : 0;
        header('HTTP/1.1 301 Moved Permanently');
        $request->redirect(null, null, 'download', [$articleId, $galleyId, $submissionFileId]);
    }

    /**
     * Download a supplementary file.
     * For deprecated OJS 2.x URLs; see https://github.com/pkp/pkp-lib/issues/1541
     *
     * @param array $args
     * @param \APP\core\Request $request
     */
    public function downloadSuppFile($args, $request)
    {
        $articleId = $args[0] ?? 0;
        $article = Repo::submission()->get($articleId);
        if (!$article) {
            throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
        }
        $suppId = $args[1] ?? 0;

        $submissionFiles = Repo::submissionFile()
            ->getCollector()
            ->filterBySubmissionIds([$article->getId()])
            ->getMany();

        foreach ($submissionFiles as $submissionFile) {
            if ($submissionFile->getData('old-supp-id') == $suppId) {
                $articleGalleys = Repo::galley()->getCollector()
                    ->filterByPublicationIds([$article->getData('currentPublicationId')])
                    ->getMany();

                foreach ($articleGalleys as $articleGalley) {
                    $galleyFile = Repo::submissionFile()->get($articleGalley->getData('submissionFileId'));
                    if ($galleyFile && $galleyFile->getData('submissionFileId') == $submissionFile->getId()) {
                        header('HTTP/1.1 301 Moved Permanently');
                        $request->redirect(null, null, 'download', [$articleId, $articleGalley->getId(), $submissionFile->getId()]);
                    }
                }
            }
        }
        throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
    }

    /**
     * Download an article file
     *
     * @param array $args
     * @param \APP\core\Request $request
     *
     * @hook ArticleHandler::download [[$this->article, &$this->galley, &$this->submissionFileId]]
     * @hook FileManager::downloadFileFinished [[&$returner]]
     */
    public function download($args, $request)
    {
        if (!isset($this->galley)) {
            throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
        }
        if ($this->galley->getData('urlRemote')) {
            $request->redirectUrl($this->galley->getData('urlRemote'));
        } elseif ($this->userCanViewGalley($request, $this->article->getId(), $this->galley->getId())) {
            if (!$this->submissionFileId) {
                $this->submissionFileId = $this->galley->getData('submissionFileId');
            }

            // If no file ID could be determined, treat it as a 404.
            if (!$this->submissionFileId) {
                throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
            }

            // If the file ID is not the galley's file ID, ensure it is a dependent file
            // of the galley file or a media file attached to the galley's publication, or else 404.
            if ($this->submissionFileId != $this->galley->getData('submissionFileId')) {
                $dependentFileIds = Repo::submissionFile()
                    ->getCollector()
                    ->filterByAssoc(
                        Application::ASSOC_TYPE_SUBMISSION_FILE,
                        [$this->galley->getData('submissionFileId')]
                    )
                    ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
                    ->includeDependentFiles()
                    ->getIds()
                    ->toArray();

                $mediaFileIds = Repo::submissionFile()
                    ->getCollector()
                    ->filterByAssoc(
                        Application::ASSOC_TYPE_PUBLICATION,
                        [$this->galley->getData('publicationId')]
                    )
                    ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_MEDIA])
                    ->getIds()
                    ->toArray();

                if (!in_array($this->submissionFileId, [...$dependentFileIds, ...$mediaFileIds])) {
                    throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
                }
            }

            if (!Hook::call('ArticleHandler::download', [$this->article, &$this->galley, &$this->submissionFileId])) {
                $submissionFile = Repo::submissionFile()->get($this->submissionFileId);

                if (!app()->get('file')->fs->has($submissionFile->getData('path'))) {
                    throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
                }

                $filename = app()->get('file')->formatFilename($submissionFile->getData('path'), $submissionFile->getLocalizedData('name'));

                // if the file is a galley file (i.e. not a dependent file e.g. CSS or images), fire an usage event.
                if ($this->galley->getData('submissionFileId') == $this->submissionFileId) {
                    $assocType = Application::ASSOC_TYPE_SUBMISSION_FILE;
                    /** @var GenreDAO */
                    $genreDao = DAORegistry::getDAO('GenreDAO');
                    $genre = $genreDao->getById($submissionFile->getData('genreId'));
                    // TO-DO: is this correct ?
                    if ($genre->getCategory() != Genre::GENRE_CATEGORY_DOCUMENT || $genre->getSupplementary() || $genre->getDependent()) {
                        $assocType = Application::ASSOC_TYPE_SUBMISSION_FILE_COUNTER_OTHER;
                    }
                    event(new UsageEvent(
                        assocType: $assocType,
                        context: $request->getContext(),
                        submission: $this->article,
                        galley: $this->galley,
                        submissionFile: $submissionFile,
                        issue: $this->issue,
                        publication: $this->publication,
                    ));
                }
                $returner = true;
                Hook::call('FileManager::downloadFileFinished', [&$returner]);
                app()->get('file')->download($submissionFile->getData('fileId'), $filename);
            }
        } else {
            header('HTTP/1.0 403 Forbidden');
            echo '403 Forbidden<br>';
        }
    }

    /**
     * Determines whether a user can view this article galley or not.
     *
     * @param \APP\core\Request $request
     * @param string $articleId
     * @param int|string $galleyId
     */
    public function userCanViewGalley($request, $articleId, $galleyId = null)
    {
        $issueAction = new IssueAction();

        $context = $request->getContext();
        $submission = $this->article;
        $issue = $this->issue;
        $contextId = $context->getId();
        $user = $request->getUser();
        $userId = $user ? $user->getId() : 0;

        // If this is an editorial user who can view unpublished/unscheduled
        // articles, bypass further validation. Likewise for its author.
        if ($submission && $user && Repo::submission()->canPreview($user, $submission)) {
            return true;
        }

        // Make sure the reader has rights to view the article/issue.
        if ($this->publication->getData('status') == PKPPublication::STATUS_PUBLISHED) {
            // An article published without an issue has $issue null: the same checks apply.
            $subscriptionRequired = $issueAction->subscriptionRequired($issue, $context);
            $isSubscribedDomain = $issueAction->subscribedDomain($request, $context, $issue?->getId(), $submission);

            // Check if login is required for viewing.
            if (!$isSubscribedDomain && !Validation::isLoggedIn() && $context->getData('restrictArticleAccess') && isset($galleyId) && $galleyId) {
                Validation::redirectLogin();
            }

            // bypass all validation if subscription based on domain or ip is valid
            // or if the user is just requesting the abstract
            if ((!$isSubscribedDomain && $subscriptionRequired) && (isset($galleyId) && $galleyId)) {
                // Subscription Access
                $subscribedUser = $issueAction->subscribedUser($user, $context, $issue?->getId(), $submission);

                $paymentManager = Application::get()->getPaymentManager($context);

                $purchasedIssue = false;
                if (!$subscribedUser && $issue && $paymentManager->purchaseIssueEnabled()) {
                    $completedPaymentDao = DAORegistry::getDAO('OJSCompletedPaymentDAO'); /** @var OJSCompletedPaymentDAO $completedPaymentDao */
                    $purchasedIssue = $completedPaymentDao->hasPaidPurchaseIssue($userId, $issue->getId());
                }

                if (!(!$subscriptionRequired || $this->publication->getData('accessStatus') == Submission::ARTICLE_ACCESS_OPEN || $subscribedUser || $purchasedIssue)) {
                    if ($paymentManager->purchaseArticleEnabled() || $paymentManager->membershipEnabled()) {
                        /* if only pdf files are being restricted, then approve all non-pdf galleys
                         * and continue checking if it is a pdf galley */
                        if ($paymentManager->onlyPdfEnabled()) {
                            if ($this->galley && !$this->galley->isPdfGalley()) {
                                $this->issue = $issue;
                                $this->article = $submission;
                                return true;
                            }
                        }

                        if (!Validation::isLoggedIn()) {
                            Validation::redirectLogin('payment.loginRequired.forArticle');
                        }

                        /* if the article has been paid for then forget about everything else
                         * and just let them access the article */
                        $completedPaymentDao = DAORegistry::getDAO('OJSCompletedPaymentDAO'); /** @var OJSCompletedPaymentDAO $completedPaymentDao */
                        $dateEndMembership = $user->getData('dateEndMembership', 0);
                        if ($completedPaymentDao->hasPaidPurchaseArticle($userId, $submission->getId())
                            || (!is_null($dateEndMembership) && $dateEndMembership > time())) {
                            $this->issue = $issue;
                            $this->article = $submission;
                            return true;
                        } elseif ($paymentManager->purchaseArticleEnabled()) {
                            $queuedPayment = $paymentManager->createQueuedPayment($request, OJSPaymentManager::PAYMENT_TYPE_PURCHASE_ARTICLE, $user->getId(), $submission->getId(), $context->getData('purchaseArticleFee'));
                            $paymentManager->queuePayment($queuedPayment);

                            $paymentForm = $paymentManager->getPaymentForm($queuedPayment);
                            $paymentForm->display($request);
                            exit;
                        }
                    }

                    if (!isset($galleyId) || $galleyId) {
                        if (!Validation::isLoggedIn()) {
                            Validation::redirectLogin('reader.subscriptionRequiredLoginText');
                        }
                        $request->redirect(null, 'about', 'subscriptions');
                    }
                }
            }
        } else {
            $request->redirect(null, 'search');
        }

        return true;
    }
}
