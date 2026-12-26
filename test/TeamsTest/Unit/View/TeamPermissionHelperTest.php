<?php

namespace TeamsTest\Unit\View;

use Doctrine\DBAL\Connection;
use Laminas\View\Renderer\RendererInterface;
use Laminas\View\Resolver\ResolverInterface;
use Omeka\Entity\User;
use Omeka\Test\TestCase;
use Teams\Service\TeamPermissionChecker;
use Teams\View\Helper\TeamPermission;

/**
 * Unit tests for the thin teamPermission() view helper.
 *
 * The helper holds no rules: it reads the view identity and delegates to
 * TeamPermissionChecker. The checker is final, so it runs for real over a
 * mocked connection: the queries pin that the identity, action, domain
 * and team id reach the checker, and the returned answers pin that the
 * helper passes the checker's bool through unchanged.
 */
class TeamPermissionHelperTest extends TestCase
{
    /**
     * Builds a helper whose view reports the given identity.
     *
     * @param User|null $identity
     * @return TeamPermission
     */
    private function helper($identity, Connection $connection): TeamPermission
    {
        $view = new class($identity) implements RendererInterface {
            /**
             * @var User|null
             */
            private $identity;

            /**
             * @param User|null $identity
             */
            public function __construct($identity)
            {
                $this->identity = $identity;
            }

            public function getEngine()
            {
                return null;
            }

            public function setResolver(ResolverInterface $resolver)
            {
                return $this;
            }

            public function render($nameOrModel, $values = null)
            {
                return '';
            }

            /**
             * @return User|null
             */
            public function identity()
            {
                return $this->identity;
            }
        };
        $helper = new TeamPermission(new TeamPermissionChecker($connection));
        $helper->setView($view);
        return $helper;
    }

    /**
     * Builds a user mock with a fixed id and role.
     *
     * @param int $id
     * @param string $role
     * @return User&\PHPUnit\Framework\MockObject\MockObject
     */
    private function user(int $id = 7, string $role = 'user'): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getRole')->willReturn($role);
        return $user;
    }

    /**
     * Without a logged-in identity the helper answers false and never
     * reaches the checker's data access.
     */
    public function testIsAllowedIsFalseWithoutIdentity(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->never())->method('fetchAssociative');

        $this->assertFalse($this->helper(null, $connection)->isAllowed('add', 'resource'));
    }

    /**
     * The view identity is passed to the checker: a global-admin identity
     * satisfies the checker's bypass without any membership lookup, and
     * the helper returns the checker's true.
     */
    public function testIdentityReachesTheChecker(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->never())->method('fetchAssociative');

        $this->assertTrue(
            $this->helper($this->user(7, 'global_admin'), $connection)->isAllowed('update', 'site', 5)
        );
    }

    /**
     * The explicit team id reaches the checker's membership lookup, and
     * the helper returns the checker's answer unchanged: true when the
     * rule's flag is on, false (never null) when it is off.
     */
    public function testTeamIdAndAnswerPassThroughTheHelper(): void
    {
        $user = $this->user();

        $allowed = $this->createMock(Connection::class);
        $allowed->expects($this->once())
            ->method('fetchAssociative')
            ->with($this->anything(), [$user->getId(), 5])
            ->willReturn(['can_administer_sites' => 1]);
        $this->assertTrue(
            $this->helper($user, $allowed)->isAllowed('update', 'site', 5)
        );

        $denied = $this->createMock(Connection::class);
        $denied->expects($this->once())
            ->method('fetchAssociative')
            ->with($this->anything(), [$user->getId(), 5])
            ->willReturn(['can_administer_sites' => 0]);
        $this->assertFalse(
            $this->helper($user, $denied)->isAllowed('update', 'site', 5)
        );
    }
}
