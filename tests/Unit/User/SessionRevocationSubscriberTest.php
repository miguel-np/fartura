<?php

declare(strict_types=1);

namespace App\Tests\Unit\User;

use App\Shared\Infrastructure\Session\SessionRegistry;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use App\User\UI\Http\SessionRevocationSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Uid\Uuid;

final class SessionRevocationSubscriberTest extends TestCase
{
    public function testRevokedSessionIsReplacedWithLoginRedirect(): void
    {
        $user = new UserRecord(
            Uuid::v7()->toRfc4122(),
            'session-test@example.test',
            'placeholder',
        );
        $user->revokeSessions();

        $session = new Session(new MockArraySessionStorage());
        $session->set('_fartura_session_version', 1);
        $request = Request::create('/admin');
        $request->setSession($session);

        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($user);

        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturn($token);
        $tokenStorage->expects(self::once())->method('setToken')->with(null);

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())->method('find')->with($user->getUserId())->willReturn($user);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('getRepository')->with(UserRecord::class)->willReturn($repository);

        $sessionRegistry = $this->createMock(SessionRegistry::class);
        $sessionRegistry->expects(self::once())
            ->method('register')
            ->with($session->getId(), $user->getUserId(), 'Symfony')
            ->willReturn(bin2hex(random_bytes(18)));

        $sessionRegistry->expects(self::once())
            ->method('revoke')
            ->with($user->getUserId(), self::isString());

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects(self::once())->method('generate')->with('app_login')->willReturn('/login');

        $subscriber = new SessionRevocationSubscriber(
            $entityManager,
            $tokenStorage,
            $urlGenerator,
            $this->createStub(\Psr\Log\LoggerInterface::class),
            $sessionRegistry,
        );
        $event = new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response(),
        );

        $subscriber->onResponse($event);

        self::assertTrue($event->getResponse()->isRedirect('/login'));
        self::assertSame(302, $event->getResponse()->getStatusCode());
        self::assertNull($session->get('_fartura_session_version'));
    }
}
