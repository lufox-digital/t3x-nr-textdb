<?php

/**
 * This file is part of the package netresearch/nr-textdb.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Netresearch\NrTextdb\Tests\Unit\Fixtures;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

use function in_array;

/**
 * A backend user whose rights are plain data, so a unit test can take away a
 * single right without a database or a session. "denied" holds "right:value"
 * pairs, which are refused whoever asks, an admin included.
 */
final class RightsBackendUser extends BackendUserAuthentication
{
    /**
     * @var list<int>
     */
    private array $requestedPagePermissions = [];

    /**
     * @param list<string> $denied
     * @param list<string> $noLiveEditingIn
     * @param list<int>    $deniedLanguages
     */
    public function __construct(
        private bool $admin = true,
        private readonly array $denied = [],
        private readonly array $noLiveEditingIn = [],
        private readonly array $deniedLanguages = [],
        private readonly bool $dropAdminWhenModuleDataIsRead = false,
        private readonly ?string $moduleData = null,
        private ?int $adminChecks = null,
    ) {
        parent::__construct();
    }

    /**
     * Gives up the admin rights, which a test uses to let a check that needs
     * the database fail after the earlier ones passed as an admin.
     */
    public function stopBeingAdmin(): void
    {
        $this->admin = false;
    }

    /**
     * The page permissions a check asked for, in the order of the asks. Only
     * a non-admin asks, because an admin passes before the clause is built.
     *
     * @return list<int>
     */
    public function requestedPagePermissions(): array
    {
        return $this->requestedPagePermissions;
    }

    public function getPagePermsClause($perms): string
    {
        $this->requestedPagePermissions[] = (int) $perms;

        return '1=1';
    }

    /**
     * With a number of admin checks, the user is an admin for that many calls
     * and a non-admin afterwards, which lets the first permission check of an
     * action pass and the next one fail without a database.
     */
    public function isAdmin(): bool
    {
        if ($this->adminChecks !== null) {
            if ($this->adminChecks > 0) {
                --$this->adminChecks;

                return true;
            }

            return false;
        }

        return $this->admin;
    }

    public function check($type, $value): bool
    {
        return !in_array($type . ':' . $value, $this->denied, true);
    }

    public function checkLanguageAccess($langValue): bool
    {
        return !in_array((int) $langValue, $this->deniedLanguages, true);
    }

    public function workspaceAllowsLiveEditingInTable(string $table): bool
    {
        return !in_array($table, $this->noLiveEditingIn, true);
    }

    /**
     * An action reads its stored module data right after its permission
     * checks, so a user who gives up the admin rights here is a non-admin for
     * everything the action does afterwards.
     */
    /**
     * @param string $module
     * @param string $type
     *
     * @return string|null
     */
    public function getModuleData($module, $type = '')
    {
        if ($this->dropAdminWhenModuleDataIsRead) {
            $this->admin = false;
        }

        return $this->moduleData;
    }

    /**
     * Storing the module data needs a user session, which a unit test has not.
     */
    /**
     * @param string   $module
     * @param mixed    $data
     * @param bool|int $noSave
     */
    public function pushModuleData($module, $data, $noSave = false): void
    {
    }
}
