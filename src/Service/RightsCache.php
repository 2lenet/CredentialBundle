<?php

namespace Lle\CredentialBundle\Service;

use Psr\Cache\CacheItemPoolInterface;

/**
 * Owner of the cache entries read by the CredentialVoter. Every writer of the rights
 * (admin page, load, init, warmup, group renaming or removal) must call reset() once its
 * change is committed.
 */
class RightsCache
{
    public const string KEY_GROUP_RIGHTS = 'group_credentials';
    public const string KEY_ROLES = 'all_credentials';
    public const string KEY_VERSION = 'credentials_version';

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * Drops the cached rights and bumps the version, so that long-lived workers holding the rights
     * in memory reload them on their next request.
     */
    public function reset(): void
    {
        $this->cache->deleteItems([self::KEY_GROUP_RIGHTS, self::KEY_ROLES]);

        $version = $this->cache->getItem(self::KEY_VERSION);
        $version->set(bin2hex(random_bytes(8)));
        $this->cache->save($version);
    }
}
