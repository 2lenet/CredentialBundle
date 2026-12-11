<?php

namespace Lle\CredentialBundle\Service;

use Lle\CredentialBundle\Security\CredentialVoter;

/**
 * Invalidates the rights cache read by the CredentialVoter.
 * The using class must provide a `$cache` property (CacheItemPoolInterface).
 */
trait ResetRightsCacheTrait
{
    public function resetCache(): void
    {
        $this->cache->deleteItems([
            CredentialVoter::CACHE_KEY_GROUP_RIGHTS,
            CredentialVoter::CACHE_KEY_ROLES,
        ]);

        $version = $this->cache->getItem(CredentialVoter::CACHE_KEY_VERSION);
        $version->set(bin2hex(random_bytes(8)));
        $this->cache->save($version);
    }
}
