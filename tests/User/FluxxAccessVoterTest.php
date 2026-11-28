<?php

declare(strict_types=1);

namespace Fluxx\Tests\User;

use Fluxx\User\FluxxAccessVoter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleVoter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class FluxxAccessVoterTest extends TestCase
{
    #[Test]
    public function eachLevelIsGrantedByFluxxRolesAndBySuiteRoles(): void
    {
        $expected = [
            'ROLE_FLUXX_USER' => [true, false, false],
            'ROLE_FLUXX_VIEWER' => [true, false, false],
            'ROLE_FLUXX_OPERATOR' => [true, true, false],
            'ROLE_ADMIN' => [true, true, true],
            'ROLE_SWITCHYARD_ADMIN' => [true, true, true],
            'ROLE_TOLLBOOTH_OPERATOR' => [false, false, false],
        ];

        foreach ($expected as $role => [$view, $operate, $admin]) {
            self::assertSame([$view, $operate, $admin], [
                $this->granted($role, FluxxAccessVoter::VIEW),
                $this->granted($role, FluxxAccessVoter::OPERATE),
                $this->granted($role, FluxxAccessVoter::ADMIN),
            ], $role);
        }
    }

    #[Test]
    public function otherAttributesAreLeftToOtherVoters(): void
    {
        $voter = new FluxxAccessVoter(new AccessDecisionManager([new RoleVoter()]));
        $token = new UsernamePasswordToken(new InMemoryUser('a', null, ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']);

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, ['ROLE_ADMIN']));
    }

    private function granted(string $role, string $attribute): bool
    {
        $voter = new FluxxAccessVoter(new AccessDecisionManager([new RoleVoter()]));
        $token = new UsernamePasswordToken(new InMemoryUser('a', null, [$role]), 'main', [$role]);

        return VoterInterface::ACCESS_GRANTED === $voter->vote($token, null, [$attribute]);
    }
}
