<?php

declare(strict_types=1);

namespace Fluxx\User;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Fluxx's three access levels, granted from Fluxx's own roles and from the Switchyard suite's:
 * - FLUXX_VIEW: every screen in read mode;
 * - FLUXX_OPERATE: relaunch, cancel, rebuild a report;
 * - FLUXX_ADMIN: runtime, health, users and configuration.
 *
 * ROLE_ADMIN keeps granting everything until Fluxx 2.0; ROLE_SWITCHYARD_ADMIN does too, without a role
 * hierarchy that would make a suite admin an admin of the whole host application.
 *
 * @extends Voter<string, mixed>
 */
final class FluxxAccessVoter extends Voter
{
    public const string VIEW = 'FLUXX_VIEW';
    public const string OPERATE = 'FLUXX_OPERATE';
    public const string ADMIN = 'FLUXX_ADMIN';

    private const array ROLES = [
        self::VIEW => ['ROLE_FLUXX_USER', 'ROLE_FLUXX_VIEWER', 'ROLE_FLUXX_OPERATOR', 'ROLE_ADMIN', 'ROLE_SWITCHYARD_ADMIN'],
        self::OPERATE => ['ROLE_FLUXX_OPERATOR', 'ROLE_ADMIN', 'ROLE_SWITCHYARD_ADMIN'],
        self::ADMIN => ['ROLE_ADMIN', 'ROLE_SWITCHYARD_ADMIN'],
    ];

    public function __construct(private readonly AccessDecisionManagerInterface $decisions)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return isset(self::ROLES[$attribute]);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        foreach (self::ROLES[$attribute] as $role) {
            if ($this->decisions->decide($token, [$role])) {
                return true;
            }
        }

        return false;
    }
}
