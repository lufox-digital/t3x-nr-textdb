<?php

/*
 * This file is part of the package netresearch/nr-textdb.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Netresearch\NrTextdb\Tests\Unit\Resources;

use function hash_file;
use function is_array;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Imaging\IconProvider\SvgIconProvider;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * The module group icon "extension-netresearch-module" is registered by
 * nr_textdb, nr_sync and, on 13.4, universal_messenger 2.x. The last
 * extension loaded wins, so nr_textdb and nr_sync ship the same bytes: the
 * white Lufox head on the blue Lufox tile (#2563EB), titled "Lufox Digital
 * GmbH". The same hash is pinned in nr_sync.
 */
#[CoversNothing]
final class ModuleGroupIconTest extends UnitTestCase
{
    private const MODULE_GROUP_SVG_SHA256 = '0b5601b2e8a8065561aa5fb408985b19361b5f3051016f10f4558db16df7e8db';

    private const MODULE_GROUP_SVG = <<<'SVG'
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">
            <title>Lufox Digital GmbH</title>
            <rect width="64" height="64" rx="8" fill="#2563EB"/>
            <g transform="translate(6.854 6.961) scale(0.11330)"><path fill="#FFFFFF" d="M163.4742,360.0033l32.4265,27.209c1.0806.9067,2.4461,1.4037,3.8567,1.4037h44.1891c1.4106,0,2.7761-.497,3.8567-1.4037l112.4702-94.3735c2.1456-1.8003.8725-5.2981-1.9284-5.2981h-111.8068c-1.4106,0-2.7761.497-3.8567,1.4037l-79.2073,66.4626c-1.4289,1.1989-1.4289,3.3973,0,4.5963h0Z"></path><path fill="#FFFFFF" d="M366.4276,56.3897c0-2.5488-2.9774-3.9365-4.9293-2.2974l-111.5565,93.6793c-1.0808.9077-2.4471,1.4052-3.8585,1.4052h-48.4146c-1.4114,0-2.7776-.4976-3.8585-1.4052L82.2537,54.0923c-1.9519-1.6391-4.9293-.2515-4.9293,2.2974v228.5812c0,1.7736.7847,3.4562,2.1433,4.5963l57.9059,48.5887c1.1152.9359,2.7415.9359,3.8567,0l194.6676-163.345h-.0319l28.486-23.9026c1.3425-1.1264,2.0772-2.89,2.0752-4.9809l-.0172-17.6837h.0172V56.3898h.0004Z"></path></g>
        </svg>

        SVG;

    private const EXTENSION_ROOT = __DIR__ . '/../../..';

    #[Test]
    public function moduleGroupIconIsRegisteredAsInlineCapableSvg(): void
    {
        // Only this test includes Icons.php; a second include would make
        // require_once return true and fail the next assertion.
        $icons = require_once self::EXTENSION_ROOT . '/Configuration/Icons.php';

        self::assertTrue(is_array($icons));
        self::assertSame(
            [
                'provider' => SvgIconProvider::class,
                'source'   => 'EXT:nr_textdb/Resources/Public/Icons/ModuleGroup.svg',
            ],
            $icons['extension-netresearch-module'] ?? null,
        );
    }

    #[Test]
    public function groupModuleUsesTheSharedGroupIcon(): void
    {
        // Modules.php asks whether nr_sync is loaded; answer no.
        $packageManager = self::createStub(PackageManager::class);
        $packageManager->method('isPackageActive')->willReturn(false);
        ExtensionManagementUtility::setPackageManager($packageManager);

        // Only this test includes Modules.php; a second include would make
        // require_once return true and fail the next assertion.
        $modules = require_once self::EXTENSION_ROOT . '/Configuration/Backend/Modules.php';

        self::assertTrue(is_array($modules));
        $group = $modules['netresearch_module'] ?? null;
        self::assertTrue(is_array($group));
        self::assertSame('extension-netresearch-module', $group['iconIdentifier'] ?? null);
    }

    #[Test]
    public function moduleGroupIconHasTheSharedBytes(): void
    {
        $file = self::EXTENSION_ROOT . '/Resources/Public/Icons/ModuleGroup.svg';

        self::assertStringEqualsFile($file, self::MODULE_GROUP_SVG);
        self::assertSame(self::MODULE_GROUP_SVG_SHA256, hash_file('sha256', $file));
    }
}
