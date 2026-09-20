<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Authorization\Model\Acl\Role\Group;
use Magento\Authorization\Model\RoleFactory;
use Magento\Authorization\Model\RulesFactory;
use Magento\Authorization\Model\UserContextInterface;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\UserFactory;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Admin roles and users from extras.admin, so the system grids have rows and role-scoped admin
 * behaviour is testable. Every seeded role gets the TFA resource on top of its own list: a role
 * without it cannot reach the 2FA setup screen and its users cannot sign in at all, which reads as
 * a broken login rather than a missing resource. Passwords are written on every run (idempotent is
 * not convergent; an account that exists with another password would silently keep it).
 */
class AdminAccessGenerator implements GeneratorInterface
{
    private const ALWAYS_RESOURCES = ['Magento_Backend::admin', 'Magento_TwoFactorAuth::tfa'];

    public function __construct(
        private readonly RoleFactory $roleFactory,
        private readonly RulesFactory $rulesFactory,
        private readonly UserFactory $userFactory,
        private readonly UserResource $userResource,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'admin-access';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = (array) ($context->profile->get('extras', [])['admin'] ?? []);
        if ($config === []) {
            $output->writeln('  <comment>No admin config; skipping.</comment>');
            return;
        }

        $profileCode = $context->profile->getCode();
        $roleIds = [];
        foreach ((array) ($config['roles'] ?? []) as $roleData) {
            $roleData = (array) $roleData;
            $name = (string) ($roleData['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $roleIds[$name] = $this->ensureRole($context, $name, (array) ($roleData['resources'] ?? []));
        }

        $users = 0;
        foreach ((array) ($config['users'] ?? []) as $userData) {
            $userData = (array) $userData;
            $users += $this->ensureUser(
                $context,
                (string) ($userData['username'] ?? ''),
                (string) ($userData['password'] ?? 'SeedQA123!'),
                (string) ($userData['role'] ?? ''),
                $roleIds,
                $output
            ) ? 1 : 0;
        }

        $output->writeln(sprintf('  <info>%d admin role(s), %d admin user(s).</info>', count($roleIds), $users));
    }

    /** @param string[] $resources */
    private function ensureRole(RunContext $context, string $name, array $resources): int
    {
        $profileCode = $context->profile->getCode();
        $existing = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_ADMIN_ROLE, $name);
        if ($existing !== null) {
            return (int) $existing;
        }

        $role = $this->roleFactory->create();
        $role->setRoleName($name)
            ->setParentId(0)
            ->setRoleType(Group::ROLE_TYPE)
            ->setUserType((string) UserContextInterface::USER_TYPE_ADMIN);
        $role->save();

        $this->rulesFactory->create()
            ->setRoleId((int) $role->getId())
            ->setResources(array_values(array_unique(array_merge(self::ALWAYS_RESOURCES, $resources))))
            ->saveRel();

        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_ADMIN_ROLE, (string) $role->getId(), $name);

        return (int) $role->getId();
    }

    /** @param array<string, int> $roleIds seeded roles by name */
    private function ensureUser(
        RunContext $context,
        string $username,
        string $password,
        string $roleName,
        array $roleIds,
        OutputInterface $output
    ): bool {
        if ($username === '') {
            return false;
        }
        $profileCode = $context->profile->getCode();
        $isNew = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_ADMIN_USER, $username) === null;

        $user = $this->userFactory->create();
        $user->loadByUsername($username);
        if (!$user->getId()) {
            $user->setData([
                'username' => $username,
                'firstname' => 'Seed',
                'lastname' => ucfirst(str_replace('qa_', '', $username)),
                'email' => $username . '@example.com',
                'password' => $password,
                'is_active' => 1,
            ]);
        } else {
            $user->setPassword($password);
            $user->setIsActive(1);
        }
        $user->save();

        $roleId = $roleIds[$roleName] ?? $this->administratorsRoleId();
        if ($roleId === null) {
            $output->writeln(sprintf('  <comment>No role for admin user %s; left without one.</comment>', $username));
        } else {
            $assignee = $this->userFactory->create();
            $assignee->load((int) $user->getId());
            $assignee->setRoleId($roleId);
            $this->userResource->save($assignee);
        }

        if ($isNew) {
            $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_ADMIN_USER, (string) $user->getId(), $username);
        }

        return $isNew;
    }

    private function administratorsRoleId(): ?int
    {
        $role = $this->roleFactory->create()->load('Administrators', 'role_name');

        return $role->getId() ? (int) $role->getId() : null;
    }
}
