<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Admin;

use KramKit\RequestQuote\Model\Access;
use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\ResourceModel\Requests;
use Magento\Authorization\Model\Acl\Role\Group as RoleGroup;
use Magento\Authorization\Model\Acl\Role\User as RoleUser;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Authorization\PolicyInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;

class Handoff
{
    private const TABLE = 'kramkit_rfq_handoff';

    public function __construct(
        private readonly Requests $requests,
        private readonly Access $access,
        private readonly Config $config,
        private readonly PolicyInterface $policy
    ) {
    }

    public function load(array $request): ?array
    {
        try {
            $this->access->seller(true);
        } catch (AuthorizationException) {
            return null;
        }

        $db = $this->requests->connection();
        $userTable = $this->requests->table('admin_user');
        $row = $db->fetchRow(
            $this->select($db, (int)$request['request_id'])
                ->joinLeft(['owner_account' => $userTable], 'owner_account.user_id = h.owner_id', [
                    'owner_username' => 'username',
                ])
                ->joinLeft(['editor_account' => $userTable], 'editor_account.user_id = h.admin_id', [
                    'editor_username' => 'username',
                ])
        );
        $editable = $this->config->isEnabled((int)$request['store_id']);

        return [
            'revision' => (int)($row['revision'] ?? 0),
            'owner_id' => isset($row['owner_id']) ? (int)$row['owner_id'] : null,
            'owner_username' => $row['owner_username'] ?? null,
            'note' => $row['note'] ?? '',
            'editor_id' => isset($row['admin_id']) ? (int)$row['admin_id'] : null,
            'editor_username' => $row['editor_username'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
            'editable' => $editable,
            'assignees' => $editable ? $this->eligibleOwners($db) : [],
        ];
    }

    public function save(int $id, int $version, int $revision, ?int $ownerId, mixed $note): void
    {
        $adminId = $this->access->seller(true);
        $note = ProposalFields::message($note);
        if ($note === null) {
            throw new LocalizedException(__('Enter a plain-text internal note of up to 2,000 characters.'));
        }
        $note = str_replace(["\r\n", "\r"], "\n", $note);

        $this->requests->transaction(function (AdapterInterface $db) use (
            $id,
            $version,
            $revision,
            $ownerId,
            $note,
            $adminId
        ): void {
            $request = $this->requests->get($this->requests->select(null)->forUpdate(true), $id);
            $this->access->requireEnabled((int)$request['store_id']);
            if ((int)$request['version'] !== $version) {
                throw new LocalizedException(__('This request has changed. Review the latest version and try again.'));
            }

            $handoff = $db->fetchRow($this->select($db, $id)->forUpdate(true));
            if ((int)($handoff['revision'] ?? 0) !== $revision) {
                throw new LocalizedException(__('The sales handoff has changed. Review the latest changes and try again.'));
            }

            $currentOwner = isset($handoff['owner_id']) ? (int)$handoff['owner_id'] : null;
            if ($ownerId === $currentOwner && $note === ($handoff['note'] ?? '')) {
                return;
            }
            if ($ownerId !== null && $ownerId !== $currentOwner
                && !isset($this->eligibleOwners($db, $ownerId)[$ownerId])
            ) {
                throw new LocalizedException(__('Choose an active administrator who can manage quote requests.'));
            }

            $db->insertOnDuplicate($this->requests->table(self::TABLE), [
                'request_id' => $id,
                'revision' => $revision + 1,
                'owner_id' => $ownerId,
                'admin_id' => $adminId,
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'note' => $note,
            ], ['revision', 'owner_id', 'admin_id', 'updated_at', 'note']);
        });
    }

    private function select(AdapterInterface $db, int $id): Select
    {
        return $db->select()->from(
            ['h' => $this->requests->table(self::TABLE)],
            ['revision', 'owner_id', 'admin_id', 'updated_at', 'note']
        )->where('h.request_id = ?', $id);
    }

    /** @return array<int, string> Active administrators keyed by user ID. */
    private function eligibleOwners(AdapterInterface $db, ?int $onlyOwner = null): array
    {
        $roles = $this->requests->table('authorization_role');
        // Magento's Admin role locator uses the parent group of the administrator's user role.
        $select = $db->select()
            ->from(['u' => $this->requests->table('admin_user')], ['user_id', 'username'])
            ->joinInner(['ur' => $roles], 'ur.user_id = u.user_id', [])
            ->joinInner(['g' => $roles], 'g.role_id = ur.parent_id', ['acl_role_id' => 'role_id'])
            ->where('u.is_active = ?', 1)
            ->where('ur.user_type = ?', UserContextInterface::USER_TYPE_ADMIN)
            ->where('ur.role_type = ?', RoleUser::ROLE_TYPE)
            ->where('g.role_type = ?', RoleGroup::ROLE_TYPE)
            ->order('u.username ASC');
        if ($onlyOwner !== null) {
            $select->where('u.user_id = ?', $onlyOwner)->forUpdate(true);
        }

        $owners = [];
        $permissions = [];
        foreach ($db->fetchAll($select) as $candidate) {
            $role = (string)$candidate['acl_role_id'];
            $permissions[$role] ??= $this->policy->isAllowed($role, 'KramKit_RequestQuote::view')
                && $this->policy->isAllowed($role, 'KramKit_RequestQuote::manage');
            if ($permissions[$role]) {
                $id = (int)$candidate['user_id'];
                $owners[$id] = $candidate['username'] ?? (string)__('Administrator #%1', $id);
            }
        }
        return $owners;
    }
}
