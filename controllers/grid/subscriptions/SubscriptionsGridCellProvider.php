<?php

/**
 * @file controllers/grid/subscriptions/SubscriptionsGridCellProvider.php
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2000-2021 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SubscriptionsGridCellProvider
 *
 * @ingroup controllers_grid_subscriptions
 *
 * @brief Class for a cell provider to display information about subscriptions
 */

namespace APP\controllers\grid\subscriptions;

use APP\facades\Repo;
use APP\subscription\IndividualSubscription;
use APP\subscription\InstitutionalSubscription;
use Carbon\Carbon;
use PKP\controllers\grid\GridCellProvider;
use PKP\controllers\grid\GridColumn;

class SubscriptionsGridCellProvider extends GridCellProvider
{
    //
    // Template methods from GridCellProvider
    //

    /**
     * Extracts variables for a given column from a data element
     * so that they may be assigned to template before rendering.
     *
     * @param \PKP\controllers\grid\GridRow $row
     * @param GridColumn $column
     *
     * @return array
     */
    public function getTemplateVarsFromRowColumn($row, $column)
    {
        $subscription = $row->getData();

        switch ($column->getId()) {
            case 'name':
                switch (true) {
                    case $subscription instanceof IndividualSubscription:
                        return ['label' => $subscription->getUserFullName()];
                    case $subscription instanceof InstitutionalSubscription:
                        $institution = Repo::institution()->get($subscription->getInstitutionId());
                        return ['label' => $institution->getLocalizedName()];
                }
                throw new \Exception('Invalid column name!');
            case 'email':
                assert($subscription instanceof IndividualSubscription);
                return ['label' => $subscription->getUserEmail()];
            case 'subscriptionType':
                return ['label' => $subscription->getSubscriptionTypeName()];
            case 'status':
                return ['label' => $subscription->getStatusString()];
            case 'dateStart':
                $dateStart = $subscription->getDateStart();
                return ['label' => Carbon::pkpParse($dateStart)?->pkpFormat() ?? ''];
            case 'dateEnd':
                $dateEnd = $subscription->getDateEnd();
                return ['label' => Carbon::pkpParse($dateEnd)?->pkpFormat() ?? ''];
            case 'referenceNumber':
                return ['label' => $subscription->getReferenceNumber()];
        }
        assert(false);
    }
}
