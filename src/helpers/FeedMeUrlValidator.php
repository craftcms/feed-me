<?php

namespace craft\feedme\helpers;

use CraftCms\UrlValidator\UrlValidator;

/**
 * URL validator used by Feed Me.
 *
 * @since 6.21.0
 */
class FeedMeUrlValidator extends UrlValidator
{
    /**
     * @inheritdoc
     */
    protected function resolveHostIps(string $host): array
    {
        $ips = parent::resolveHostIps($host);

        if (empty($ips)) {
            // dns_get_record() ignores the hosts file (e.g. /etc/hosts), but gethostbynamel() doesn’t
            $ips = gethostbynamel($host) ?: [];
        }

        return $ips;
    }
}
