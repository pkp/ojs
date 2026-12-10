{**
 * templates/frontend/objects/article_details.tpl
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2003-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @brief View of an Article which displays all details about the article.
 *  Expected to be primary object on the page.
 *
 * Many journals will want to add custom data to this object, either through
 * plugins which attach to hooks on the page or by editing the template
 * themselves. In order to facilitate this, a flexible layout markup pattern has
 * been implemented. If followed, plugins and other content can provide markup
 * in a way that will render consistently with other items on the page. This
 * pattern is used in the .main_entry column and the .entry_details column. It
 * consists of the following:
 *
 * <!-- Wrapper class which provides proper spacing between components -->
 * <div class="item">
 *     <!-- Title/value combination -->
 *     <div class="label">Abstract</div>
 *     <div class="value">Value</div>
 * </div>
 *
 * All styling should be applied by class name, so that titles may use heading
 * elements (eg, <h3>) or any element required.
 *
 * <!-- Example: component with multiple title/value combinations -->
 * <div class="item">
 *     <div class="sub_item">
 *         <div class="label">DOI</div>
 *         <div class="value">12345678</div>
 *     </div>
 *     <div class="sub_item">
 *         <div class="label">Published Date</div>
 *         <div class="value">2015-01-01</div>
 *     </div>
 * </div>
 *
 * <!-- Example: component with no title -->
 * <div class="item">
 *     <div class="value">Whatever you'd like</div>
 * </div>
 *
 * Core components are produced manually below, but can also be added via
 * plugins using the hooks provided:
 *
 * Templates::Article::Main
 * Templates::Article::Details
 *
 * @uses $article Submission This article
 * @uses $publication Publication The publication being displayed
 * @uses $firstPublication Publication The first published version of this article
 * @uses $currentPublication Publication The most recently published version of this article
 * @uses $issue Issue The issue this article is assigned to
 * @uses $section Section The journal section this article is assigned to
 * @uses $categories Category The category this article is assigned to
 * @uses $primaryGalleys array List of article galleys that are not supplementary or dependent
 * @uses $supplementaryGalleys array List of article galleys that are supplementary
 * @uses $keywords array List of keywords assigned to this article
 * @uses $pubIdPlugins Array of pubId plugins which this article may be assigned
 * @uses $licenseTerms string License terms.
 * @uses $licenseUrl string URL to license. Only assigned if license should be
 *   included with published submissions.
 * @uses $ccLicenseBadge string An image and text with details about the license
 * @uses $creditRoleTerms Array of translated credit role terms: roles and degrees
 *
 * @hook Templates::Article::Main []
 * @hook Templates::Article::Details::Reference []
 * @hook Templates::Article::Details []
 *}
 {if !$heading}
 	{assign var="heading" value="h3"}
 {/if}
<article class="obj_article_details">

	{* Indicate if this is only a preview *}
	{if $publication->getData('status') !== PKP\publication\PKPPublication::STATUS_PUBLISHED}
	<div class="cmp_notification notice">
		{capture assign="submissionUrl"}{url page="dashboard" op="editorial" workflowSubmissionId=$article->getId()}{/capture}
		{translate key="submission.viewingPreview" url=$submissionUrl}
	</div>
	{* Notification that this is an old version *}
	{elseif $currentPublication->getId() !== $publication->getId()}
		<div class="cmp_notification notice">
			{capture assign="latestVersionUrl"}{url page="article" op="view" path=$article->getBestId()}{/capture}
			{translate key="submission.outdatedVersion"
				datePublished=$publication->getData('datePublished')|date_format:$dateFormatShort
				urlRecentVersion=$latestVersionUrl|escape
			}
		</div>
	{/if}
	<h1 class="page_title">
		{$publication->getLocalizedTitle(null, 'html')|strip_unsafe_html}
	</h1>

	{if $publication->getLocalizedData('subtitle')}
		<h2 class="subtitle">
			{$publication->getLocalizedSubTitle(null, 'html')|strip_unsafe_html}
		</h2>
	{/if}

	<div class="row">
		<div class="main_entry">

			{if $publication->getData('authors')}
				<section class="item authors">
					<h2 class="pkp_screen_reader">{translate key="article.authors"}</h2>
					<ul class="authors">
					{foreach from=$publication->getData('authors') item=author}
						<li>
							<span class="name">
								{$author->getFullName()|escape}
							</span>
							{if count($author->getAffiliations()) > 0}
								<span class="affiliation">
									{assign var="renderedAffiliation" value=false}
									{foreach from=$author->getAffiliations() item="affiliation"}
										{if $affiliation->getLocalizedName() || $affiliation->getRor()}
											{if $renderedAffiliation}{translate key="common.commaListSeparator"}{/if}
											{if $affiliation->getLocalizedName()}<span>{$affiliation->getLocalizedName()|escape}</span>{/if}
											{if $affiliation->getRor()}<a href="{$affiliation->getRor()|escape}">{$rorIdIcon}</a>{/if}
											{assign var="renderedAffiliation" value=true}
										{/if}
									{/foreach}
								</span>
							{/if}
							<span class="contributor_roles">
								{foreach $author->getLocalizedContributorRoleNames() as $contributorRoleName}
									{strip}
									<span class="value">
										{$contributorRoleName|escape}
									</span>
									{if !$contributorRoleName@last}{translate key="common.commaListSeparator"}{/if}
									{/strip}
								{/foreach}
							</span>
							{if $author->getData('orcid')}
								<span class="orcid">
									{if $author->hasVerifiedOrcid()}
										{$orcidIcon}
									{else}
										{$orcidUnauthenticatedIcon}
									{/if}
									<a href="{$author->getData('orcid')|escape}" target="_blank">
										{$author->getOrcidDisplayValue()|escape}
									</a>
								</span>
							{/if}
							{if $author->getData('creditRoles')->isNotEmpty()}
								<span class="credit_roles">
								{strip}
								{foreach $author->getData('creditRoles') as $credit}
									<span class="value">
										{$creditRoleTerms.roles[$credit.role]|escape}
										{if $creditRoleTerms.degrees[$credit.degree]}
											&nbsp;({$creditRoleTerms.degrees[$credit.degree]|escape})
										{/if}
									</span>
									{if !$credit@last}{translate key="common.commaListSeparator"}{/if}
								{/foreach}
								{/strip}
								</span>
							{/if}
						</li>
					{/foreach}
					</ul>
				</section>
			{/if}

			{* DOI *}
			{if $doiObject}
				{assign var="doiUrl" value=$doiObject->getData('resolvingUrl')|escape}
				<section class="item doi">
					<h2 class="label">
						{capture assign=translatedDOI}{translate key="doi.readerDisplayName"}{/capture}
						{translate key="semicolon" label=$translatedDOI}
					</h2>
					<span class="value">
						<a href="{$doiUrl}">
							{$doiUrl}
						</a>
					</span>
				</section>
			{/if}

			{* Keywords *}
			{if !empty($publication->getLocalizedData('keywords'))}
			<section class="item keywords">
				<h2 class="label">
					{capture assign=translatedKeywords}{translate key="article.subject"}{/capture}
					{translate key="semicolon" label=$translatedKeywords}
				</h2>
				<span class="value">
					{foreach name="keywords" from=$publication->getLocalizedData('keywords') item="keyword"}
						{$keyword.name|escape}{if !$smarty.foreach.keywords.last}{translate key="common.commaListSeparator"}{/if}
					{/foreach}
				</span>
			</section>
			{/if}

			{* Abstract *}
			{if $publication->getLocalizedData('abstract')}
				<section class="item abstract">
					<h2 class="label">{translate key="article.abstract"}</h2>
					{$publication->getLocalizedData('abstract')|strip_unsafe_html}
				</section>
			{/if}

			{* Plain language summary *}
			{if $publication->getLocalizedData('plainLanguageSummary')}
				<section class="item abstract">
					<h2 class="label">{translate key="submission.plainLanguageSummary"}</h2>
					{$publication->getLocalizedData('plainLanguageSummary')|strip_unsafe_html}
				</section>
			{/if}

			{call_hook name="Templates::Article::Main"}

			{* Usage statistics chart *}
			{if $activeTheme && $activeTheme->getOption('displayStats') != 'none'}
				{$activeTheme->displayUsageStatsGraph($article->getId())}
				<section class="item downloads_chart">
					<h2 class="label">
						{translate key="plugins.themes.default.displayStats.downloads"}
					</h2>
					<div class="value">
						<canvas class="usageStatsGraph" data-object-type="Submission" data-object-id="{$article->getId()|escape}"></canvas>
						<div class="usageStatsUnavailable" data-object-type="Submission" data-object-id="{$article->getId()|escape}">
							{translate key="plugins.themes.default.displayStats.noStats"}
						</div>
					</div>
				</section>
			{/if}

			{* Author biographies *}
			{assign var="hasBiographies" value=0}
			{foreach from=$publication->getData('authors') item=author}
				{if $author->getLocalizedData('biography')}
					{assign var="hasBiographies" value=$hasBiographies+1}
				{/if}
			{/foreach}
			{if $hasBiographies}
				<section class="item author_bios">
					<h2 class="label">
						{if $hasBiographies > 1}
							{translate key="submission.authorBiographies"}
						{else}
							{translate key="submission.authorBiography"}
						{/if}
					</h2>
					<ul class="authors">
					{foreach from=$publication->getData('authors') item=author}
						{if $author->getLocalizedData('biography')}
							<li class="sub_item">
								<div class="label">
									{if $author->getLocalizedAffiliationNamesAsString()}
										{capture assign="authorName"}{$author->getFullName()|escape}{/capture}
										{capture assign="authorAffiliations"} {$author->getLocalizedAffiliationNamesAsString(null, ', ')|escape} {/capture}
										{translate key="submission.authorWithAffiliation" name=$authorName affiliation=$authorAffiliations}
									{else}
										{$author->getFullName()|escape}
									{/if}
								</div>
								<div class="value">
									{$author->getLocalizedData('biography')|strip_unsafe_html}
								</div>
							</li>
						{/if}
					{/foreach}
					</ul>
				</section>
			{/if}

			{* References *}
			{if count($parsedCitations) || (string) $publication->getData('citationsRaw')}
				<section class="item references">
					<h2 class="label">
						{translate key="submission.citations"}
					</h2>
					<div class="value">
						{if count($parsedCitations)}
							{foreach from=$parsedCitations item="parsedCitation"}
								<p>{$parsedCitation->getRawCitationWithLinks()|strip_unsafe_html} {call_hook name="Templates::Article::Details::Reference" citation=$parsedCitation}</p>
							{/foreach}
						{else}
							{$publication->getData('citationsRaw')|escape|nl2br}
						{/if}
					</div>
				</section>
			{/if}

			{* Data availability: statement and data citations *}
			{assign var="dataCitations" value=$publication->getData('dataCitations')}
			{if $publication->getLocalizedData('dataAvailability') || ($dataCitations && $dataCitations->isNotEmpty())}
				<section class="item data_availability" id="data-availability">
					<h2 class="label">{translate key="plugins.themes.default.dataAvailability"}</h2>
					{if $publication->getLocalizedData('dataAvailability')}
						<div class="value">
							{$publication->getLocalizedData('dataAvailability')|strip_unsafe_html}
						</div>
					{/if}
					{if $dataCitations && $dataCitations->isNotEmpty()}
						<h3>{translate key="submission.dataCitations"}</h3>
						<div class="value data_citations">
							{* Resolvers for identifier types that have one; others are shown as text *}
							{assign var="pidResolvers" value=['DOI' => 'https://doi.org/', 'Handle' => 'https://hdl.handle.net/', 'ARXIV' => 'https://arxiv.org/abs/', 'ARK' => 'https://n2t.net/', 'ECLI' => 'https://eur-lex.europa.eu/legal-content/redirect/?urn=', 'ISSN' => 'https://portal.issn.org/resource/ISSN/', 'PMID' => 'https://pubmed.ncbi.nlm.nih.gov/', 'PMCID' => 'https://www.ncbi.nlm.nih.gov/pmc/articles/']}
							{foreach from=$dataCitations item=dataCitation}
								{assign var="identifierUrl" value=null}
								{if $dataCitation->identifier}
									{if $dataCitation->identifier|regex_replace:"#^https?://.*#i":"" === ""}
										{assign var="identifierUrl" value=$dataCitation->identifier}
									{elseif isset($pidResolvers[$dataCitation->identifierType])}
										{assign var="identifierUrl" value=$pidResolvers[$dataCitation->identifierType]|cat:$dataCitation->identifier}
									{/if}
								{/if}
								<p class="data_citation">
									{if $dataCitation->relationshipType}
										{assign var="relationshipKey" value="plugins.themes.default.dataCitations.relationshipType."|cat:$dataCitation->relationshipType}
										<span class="relationship">{translate key=$relationshipKey}</span>
									{/if}
									{capture assign="creators"}{if $dataCitation->authors}{foreach from=$dataCitation->authors item=creator name=creators}{$creator.familyName|escape}{if $creator.givenName} {$creator.givenName|truncate:1:"":true|escape}{/if}{if !$smarty.foreach.creators.last}, {/if}{/foreach}{/if}{/capture}
									<span class="citation">
										{if $creators}{$creators}{if $dataCitation->year} ({$dataCitation->year|escape}){/if}. {$dataCitation->title|escape}.{else}{$dataCitation->title|escape}{if $dataCitation->year} ({$dataCitation->year|escape}){/if}.{/if}{if $dataCitation->repository} {$dataCitation->repository|escape}.{/if}
										{if $identifierUrl}
											<a href="{$identifierUrl|escape}">{$identifierUrl|escape}</a>
										{else}
											{if $dataCitation->identifier}{$dataCitation->identifierType|escape}: {$dataCitation->identifier|escape}.{/if}
											{if $dataCitation->url}<a href="{$dataCitation->url|escape}">{$dataCitation->url|escape}</a>{/if}
										{/if}
									</span>
								</p>
							{/foreach}
						</div>
					{/if}
				</section>
			{/if}

			{* Funding: statement and funders *}
			{assign var="funders" value=$article->getData('funders')}
			{if $publication->getLocalizedData('fundingStatement') || ($funders && $funders->isNotEmpty())}
				<section class="item funding" id="funding">
					<h2 class="label">{translate key="submission.funding"}</h2>
					{if $publication->getLocalizedData('fundingStatement')}
						<div class="value">
							{$publication->getLocalizedData('fundingStatement')|strip_unsafe_html}
						</div>
					{/if}
					{if $funders && $funders->isNotEmpty()}
						{capture assign="grantLabel"}{translate key="plugins.themes.default.funders.grant"}{/capture}
						<ul class="funders">
							{foreach from=$funders item=funder}
								<li class="funder">
									<span class="name">
										{if $funder->ror}
											<a href="{$funder->ror|escape}">{$funder->getLocalizedData('name')|default:$funder->ror|escape}</a>
										{else}
											{$funder->getLocalizedData('name')|escape}
										{/if}
									</span>
									{if $funder->grants}
										{foreach from=$funder->grants item=grant}
											{if $grant.grantName || $grant.grantNumber || $grant.grantDoi}
												<span class="grant">
													{translate key="semicolon" label=$grantLabel}
													{if $grant.grantName}{$grant.grantName|escape}{if $grant.grantNumber} ({$grant.grantNumber|escape}){/if}{elseif $grant.grantNumber}{$grant.grantNumber|escape}{/if}{if $grant.grantDoi}{if $grant.grantName || $grant.grantNumber}{translate key="common.commaListSeparator"}{/if}<a href="https://doi.org/{$grant.grantDoi|escape}">https://doi.org/{$grant.grantDoi|escape}</a>{/if}
												</span>
											{/if}
										{/foreach}
									{/if}
								</li>
							{/foreach}
						</ul>
					{/if}
				</section>
			{/if}

			{if $enablePublicComments}
				<section id="public-comments" class="item comments" data-vue-root>
					<h2 class="label">
						{translate key="userComment.commentsOnThisPublication"}
					</h2>
        			<pkp-comments v-bind='{$userCommentsInitConfig|json_encode}'></pkp-comments>
			    </section>
			{/if}


		</div><!-- .main_entry -->

		<div class="entry_details">

			{* Article/Issue cover image *}
			{if $publication->getLocalizedData('coverImage') || ($issue && $issue->getLocalizedCoverImage())}
				<div class="item cover_image">
					<div class="sub_item">
						{if $publication->getLocalizedData('coverImage')}
							{assign var="coverImage" value=$publication->getLocalizedData('coverImage')}
							<img
								src="{$publication->getLocalizedCoverImageUrl($article->getData('contextId'))|escape}"
								alt="{$coverImage.altText|escape|default:''}"
							>
						{else}
							<a href="{url page="issue" op="view" path=$issue->getBestIssueId()}">
								<img src="{$issue->getLocalizedCoverImageUrl()|escape}" alt="{$issue->getLocalizedCoverImageAltText()|escape|default:''}">
							</a>
						{/if}
					</div>
				</div>
			{/if}

			{* Article Galleys *}
			{if $primaryGalleys}
				<div class="item galleys">
					<h2 class="pkp_screen_reader">
						{translate key="submission.downloads"}
					</h2>
					<ul class="value galleys_links">
						{foreach from=$primaryGalleys item=galley}
							<li>
								{include file="frontend/objects/galley_link.tpl" parent=$article publication=$publication galley=$galley purchaseFee=$currentJournal->getData('purchaseArticleFee') purchaseCurrency=$currentJournal->getData('currency')}
							</li>
						{/foreach}
					</ul>
				</div>
			{/if}

			{* JATS XML Link *}
			{if $jatsDownloadUrl}
				<div class="item jats">
					<span class="value jats_link">
						<a class="obj_galley_link xml" href="{$jatsDownloadUrl|escape}">
							{translate key="publication.jats.download"}
						</a>
					</span>
				</div>
			{/if}

			{if $supplementaryGalleys}
				<div class="item galleys">
					<h3 class="pkp_screen_reader">
						{translate key="submission.additionalFiles"}
					</h3>
					<ul class="value supplementary_galleys_links">
						{foreach from=$supplementaryGalleys item=galley}
							<li>
								{include file="frontend/objects/galley_link.tpl" parent=$article publication=$publication galley=$galley isSupplementary="1"}
							</li>
						{/foreach}
					</ul>
				</div>
			{/if}

			{if $publication->getData('datePublished')}
			<div class="item published">
				<section class="sub_item">
					<h2 class="label">
						{translate key="submissions.published"}
					</h2>
					<div class="value">
						{* If this is the original version *}
						{if $firstPublication->getId() === $publication->getId()}
							<span>{$firstPublication->getData('datePublished')|date_format:$dateFormatShort}</span>
						{* If this is an updated version *}
						{else}
							<span>{translate key="submission.updatedOn" datePublished=$firstPublication->getData('datePublished')|date_format:$dateFormatShort dateUpdated=$publication->getData('datePublished')|date_format:$dateFormatShort}</span>
						{/if}
					</div>
				</section>
					<section class="sub_item versions">
						<h2 class="label">
							{translate key="submission.versions"}
						</h2>
						<ul class="value">
							{foreach from=array_reverse($article->getPublishedPublications()) item=iPublication}
								{capture assign="name"}{translate key="submission.versionIdentity" datePublished=$iPublication->getData('datePublished')|date_format:$dateFormatShort version=$iPublication->getData('versionString')}{/capture}
								<li>
									{if $iPublication->getId() === $publication->getId()}
										{$name}
									{elseif $iPublication->getId() === $currentPublication->getId()}
										<a href="{url page="article" op="view" path=$article->getBestId()}">{$name}</a>
									{else}
										<a href="{url page="article" op="view" path=$article->getBestId()|to_array:"version":$iPublication->getId()}">{$name}</a>
									{/if}
								</li>
							{/foreach}
						</ul>
					</section>
			</div>
			{/if}

			{* Issue article appears in *}
			{if $issue || $section || $categories || $publication->getData('articleNumber')}
				<div class="item issue">
					{if $issue}
						<section class="sub_item">
							<h2 class="label">
								{translate key="issue.issue"}
							</h2>
							<div class="value">
								<a class="title" href="{url page="issue" op="view" path=$issue->getBestIssueId()}">
									{$issue->getIssueIdentification()|escape}
								</a>
							</div>
						</section>
					{/if}

					{if $section}
						<section class="sub_item">
							<h2 class="label">
								{translate key="section.section"}
							</h2>
							<div class="value">
								{$section->getLocalizedTitle()|escape}
							</div>
						</section>
					{/if}

					{if $categories}
						<section class="sub_item">
							<h2 class="label">
								{translate key="category.category"}
							</h2>
							<div class="value">
								<ul class="categories">
									{foreach from=$categories item=category}
										<li><a href="{url router=PKP\core\PKPApplication::ROUTE_PAGE page="catalog" op="category" path=$category->getPath()|escape}">{$category->getLocalizedTitle()|escape}</a></li>
									{/foreach}
								</ul>
							</div>
						</section>
					{/if}

					{if $publication->getData('articleNumber')}
						<section class="sub_item">
							<h2 class="label">
								{translate key="submission.articleNumber"}
							</h2>
							<div class="value">
								{$publication->getData('articleNumber')|escape}
							</div>
						</section>
					{/if}
				</div>
			{/if}

			{if $enablePublicComments}
			    <div class="item comments">
				    <section class="sub_item" data-vue-root>
                        <h2 class="label"> {translate key="manager.userComment.comments"} </h2>
                        <pkp-scroll-to-comments></pkp-scroll-to-comments>
				    </section>
			    </div>
			{/if}

			{* AddThis sharing widget *}
			{* PubIds (requires plugins) *}
			{foreach from=$pubIdPlugins item=pubIdPlugin}
				{if $pubIdPlugin->getPubIdType() == 'doi'}
					{continue}
				{/if}
				{assign var=pubId value=$publication->getStoredPubId($pubIdPlugin->getPubIdType())}
				{if $pubId}
					<section class="item pubid">
						<h2 class="label">
							{$pubIdPlugin->getPubIdDisplayType()|escape}
						</h2>
						<div class="value">
							{if $pubIdPlugin->getResolvingURL($currentJournal->getId(), $pubId)|escape}
								<a id="pub-id::{$pubIdPlugin->getPubIdType()|escape}" href="{$pubIdPlugin->getResolvingURL($currentJournal->getId(), $pubId)|escape}">
									{$pubIdPlugin->getResolvingURL($currentJournal->getId(), $pubId)|escape}
								</a>
							{else}
								{$pubId|escape}
							{/if}
						</div>
					</section>
				{/if}
			{/foreach}

			{* Licensing info *}
			{if $currentContext->getLocalizedData('licenseTerms') || $publication->getData('licenseUrl')}
				<div class="item copyright">
					<h2 class="label">
						{translate key="submission.license"}
					</h2>
					{if $publication->getData('licenseUrl')}
						{if $ccLicenseBadge}
							{if $publication->getLocalizedData('copyrightHolder')}
								<p>{translate|escape key="submission.copyrightStatement" copyrightHolder=$publication->getLocalizedData('copyrightHolder') copyrightYear=$publication->getData('copyrightYear')}</p>
							{/if}
							{$ccLicenseBadge}
						{else}
							<a href="{$publication->getData('licenseUrl')|escape}" class="copyright">
								{if $publication->getLocalizedData('copyrightHolder')}
									{translate|escape key="submission.copyrightStatement" copyrightHolder=$publication->getLocalizedData('copyrightHolder') copyrightYear=$publication->getData('copyrightYear')}
								{else}
									{translate key="submission.license"}
								{/if}
							</a>
						{/if}
					{/if}
					{$currentContext->getLocalizedData('licenseTerms')}
				</div>
			{/if}

			{call_hook name="Templates::Article::Details"}

		</div><!-- .entry_details -->
	</div><!-- .row -->

</article>
