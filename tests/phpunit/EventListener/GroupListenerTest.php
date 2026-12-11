<?php

namespace Lle\CredentialBundle\Tests\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\EventListener\GroupListener;
use Lle\CredentialBundle\Exception\ConfigurationClientUrlNotDefinedException;
use Lle\CredentialBundle\Exception\RemoteApiException;
use Lle\CredentialBundle\Service\ClientService;
use Lle\CredentialBundle\Service\RightsCache;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class GroupListenerTest extends TestCase
{
    private ClientService&MockObject $client;

    private ArrayAdapter $pool;

    private Session $session;

    private RequestStack $requestStack;

    private GroupListener $listener;

    protected function setUp(): void
    {
        $this->client = $this->createMock(ClientService::class);
        $this->pool = new ArrayAdapter();
        $version = $this->pool->getItem(RightsCache::KEY_VERSION);
        $version->set('v1');
        $this->pool->save($version);

        $this->session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($this->session);
        $this->requestStack = new RequestStack();
        $this->requestStack->push($request);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            fn(string $key, array $parameters): string => $key . ($parameters ? ' ' . json_encode($parameters) : '')
        );

        $this->listener = new GroupListener(
            $this->client,
            $this->requestStack,
            $translator,
            new RightsCache($this->pool),
        );
    }

    private function group(string $name = 'COMMERCIAL'): Group
    {
        return (new Group())->setName($name);
    }

    private function em(): EntityManagerInterface
    {
        return $this->createMock(EntityManagerInterface::class);
    }

    private function commitFlashes(): void
    {
        $this->listener->onKernelResponse(new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            $this->requestStack->getCurrentRequest() ?? new Request(),
            HttpKernelInterface::MAIN_REQUEST,
            new Response(),
        ));
    }

    private function versionWasReset(): bool
    {
        return $this->pool->getItem(RightsCache::KEY_VERSION)->get() !== 'v1';
    }

    public function testCreatingAGroupIsRelayedToTheRemote(): void
    {
        $group = $this->group();
        $this->client->expects($this->once())->method('createGroup')->with($group);

        $this->listener->postPersist($group, new PostPersistEventArgs($group, $this->em()));
    }

    public function testRenamingAGroupSendsTheOldNameAndResetsTheCache(): void
    {
        $group = $this->group('OLD');
        $changeSet = ['name' => ['OLD', 'NEW']];
        $this->listener->preUpdate($group, new PreUpdateEventArgs($group, $this->em(), $changeSet));
        $group->setName('NEW');
        $this->client->expects($this->once())->method('editGroup')->with('OLD', $group);

        $this->listener->postUpdate($group, new PostUpdateEventArgs($group, $this->em()));

        $this->assertTrue($this->versionWasReset());
    }

    public function testUpdateWithoutRenameUsesTheCurrentName(): void
    {
        $group = $this->group('SAME');
        $this->client->expects($this->once())->method('editGroup')->with('SAME', $group);

        $this->listener->postUpdate($group, new PostUpdateEventArgs($group, $this->em()));
    }

    public function testRemovingAGroupIsRelayedAndResetsTheCache(): void
    {
        $group = $this->group();
        $this->client->expects($this->once())->method('deleteGroup')->with($group);

        $this->listener->postRemove($group, new PostRemoveEventArgs($group, $this->em()));

        $this->assertTrue($this->versionWasReset());
    }

    public function testDisabledListenerDoesNotCallTheRemoteButStillResetsTheCache(): void
    {
        $group = $this->group();
        $this->client->expects($this->never())->method($this->anything());
        $this->listener->disable();

        $this->listener->postPersist($group, new PostPersistEventArgs($group, $this->em()));
        $this->listener->postUpdate($group, new PostUpdateEventArgs($group, $this->em()));
        $this->listener->postRemove($group, new PostRemoveEventArgs($group, $this->em()));

        $this->assertTrue($this->versionWasReset());

        $this->listener->enable();
    }

    public function testRemoteFailureBecomesAWarningFlashAddedOnResponse(): void
    {
        $group = $this->group();
        $this->client->method('createGroup')->willThrowException(new RemoteApiException('boom'));

        $this->listener->postPersist($group, new PostPersistEventArgs($group, $this->em()));

        // deferred: nothing in the session until the response is built
        $this->assertSame([], $this->session->getFlashBag()->peekAll());
        $this->commitFlashes();
        $flashes = $this->session->getFlashBag()->all();
        $this->assertArrayHasKey('warning', $flashes);
        $this->assertStringContainsString('flash.group.created.remote_sync_failed', $flashes['warning'][0]);
        $this->assertStringContainsString('boom', $flashes['warning'][0]);
    }

    public function testMisconfigurationBecomesADangerFlash(): void
    {
        $group = $this->group();
        $this->client->method('deleteGroup')->willThrowException(new ConfigurationClientUrlNotDefinedException());

        $this->listener->postRemove($group, new PostRemoveEventArgs($group, $this->em()));
        $this->commitFlashes();

        $flashes = $this->session->getFlashBag()->all();
        $this->assertArrayHasKey('danger', $flashes);
        $this->assertStringContainsString('flash.group.deleted.misconfigured', $flashes['danger'][0]);
    }

    public function testNoFlashOutsideOfARequest(): void
    {
        $this->requestStack->pop();
        $this->client->method('createGroup')->willThrowException(new RemoteApiException('boom'));
        $group = $this->group();

        $this->listener->postPersist($group, new PostPersistEventArgs($group, $this->em()));
        $this->commitFlashes();

        $this->assertSame([], $this->session->getFlashBag()->peekAll());
    }
}
