<?php

namespace Lle\CredentialBundle\Tests\Service;

use Lle\CredentialBundle\Service\RightsCache;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class RightsCacheTest extends TestCase
{
    public function testResetDropsTheRightsAndChangesTheVersionEachTime(): void
    {
        $pool = new ArrayAdapter();
        foreach ([RightsCache::KEY_GROUP_RIGHTS, RightsCache::KEY_ROLES] as $key) {
            $item = $pool->getItem($key);
            $item->set(['stale']);
            $pool->save($item);
        }
        $cache = new RightsCache($pool);

        $cache->reset();
        $first = $pool->getItem(RightsCache::KEY_VERSION)->get();
        $cache->reset();

        $this->assertFalse($pool->getItem(RightsCache::KEY_GROUP_RIGHTS)->isHit());
        $this->assertFalse($pool->getItem(RightsCache::KEY_ROLES)->isHit());
        $this->assertNotSame($first, $pool->getItem(RightsCache::KEY_VERSION)->get());
    }
}
