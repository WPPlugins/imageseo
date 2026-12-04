<?php

namespace ImageSeoWP\Services;

if (!defined('ABSPATH')) {
    exit;
}

class UserInfo
{
    protected  $limitExcedeed = null;

    public function hasLimitExcedeed()
    {
        if (null !== $this->limitExcedeed) {
            return $this->limitExcedeed;
        }

        $data = imageseo_get_service('ClientApi')->getOwnerByApiKey();

        // Distinguish "API call failed / no user data" from "user is over
        // the limit." Returning true here (the old behaviour) caused
        // BulkOptimizer to stop with the misleading message "You have
        // reached the limit of images to optimize" whenever the call to
        // /projects/owner failed for any reason — network glitch, expired
        // API key, transient 5xx, missing user record. Customers paid for
        // credits, saw "limit exceeded", thought they were getting nothing
        // for their money, and asked for refunds / threatened chargebacks.
        //
        // Returning false here lets the bulk optimizer continue, and the
        // real downstream API call will fail with the actual error
        // (invalid API key, network error, etc.) which BulkOptimizer
        // already logs properly via logApiError(). Result: user sees the
        // truth instead of a misleading exhausted-credits message.
        if (!isset($data['user']) || !$data['user']) {
            return false;
        }

        $user      = $data['user'];
        $plan      = isset($user['plan']) && is_array($user['plan']) ? $user['plan'] : array();
        $planLimit = isset($plan['limitImages']) ? (int) $plan['limitImages'] : 0;
        $bonus     = isset($user['bonusStockImages']) ? (int) $user['bonusStockImages'] : 0;
        $used      = isset($user['currentRequestImages']) ? (int) $user['currentRequestImages'] : 0;

        $imageLeft = ($bonus + $planLimit) - $used;

        $this->limitExcedeed = $imageLeft <= 0;

        return $this->limitExcedeed;
    }

}
