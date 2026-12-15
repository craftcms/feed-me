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
     * @var bool Whether hosts in `allowedPrivateHosts` can also resolve to loopback addresses (e.g. `127.0.0.1`).
     */
    public bool $allowLoopback = false;

    /**
     * @inheritdoc
     */
    public function validateIp(string $ip, bool $allowPrivate = false): bool
    {
        if ($allowPrivate && $this->allowLoopback && $this->isLoopback($ip)) {
            return true;
        }

        return parent::validateIp($ip, $allowPrivate);
    }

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

    /**
     * Returns whether an IP address is a loopback address (`127.0.0.0/8` or `::1`).
     */
    private function isLoopback(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        return (strlen($packed) === 4 && ord($packed[0]) === 127) || $packed === inet_pton('::1');
    }
}
