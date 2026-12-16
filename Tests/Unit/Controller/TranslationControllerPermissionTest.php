<?php

/**
 * This file is part of the package netresearch/nr-textdb.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Netresearch\NrTextdb\Tests\Unit\Controller;

use Netresearch\NrTextdb\Controller\TranslationController;
use Netresearch\NrTextdb\Domain\Model\Component;
use Netresearch\NrTextdb\Domain\Model\Translation;
use Netresearch\NrTextdb\Domain\Model\Type;
use Netresearch\NrTextdb\Domain\Repository\ComponentRepository;
use Netresearch\NrTextdb\Domain\Repository\TranslationRepository;
use Netresearch\NrTextdb\Domain\Repository\TypeRepository;
use Netresearch\NrTextdb\Service\ImportService;
use Netresearch\NrTextdb\Service\TranslationService;
use Netresearch\NrTextdb\Tests\Unit\Fixtures\RightsBackendUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use TYPO3\CMS\Core\Http\ResponseFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Http\UploadedFile;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Mvc\ExtbaseRequestParameters;
use TYPO3\CMS\Extbase\Mvc\Request as ExtbaseRequest;
use TYPO3\CMS\Extbase\Persistence\Generic\PersistenceManager;
use TYPO3\CMS\Extbase\Persistence\QueryResultInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use TYPO3Fluid\Fluid\View\ViewInterface;

use function file_put_contents;
use function glob;
use function preg_match;
use function rmdir;
use function serialize;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * The module stores records through Extbase persistence, which applies none of
 * the permission checks of DataHandler, so every action has to check the
 * permissions of the backend user itself. These tests pin that each action
 * refuses a user who lacks one of the rights it needs, before it reads or
 * writes a record, and that a user who holds them is not refused.
 *
 * There is no functional test infrastructure on this line, so the backend user
 * is a double with the rights as plain data. The one check that needs the
 * database, the permission on a page, is reached through the admin shortcut,
 * which the double can switch off while an action runs, and through the page
 * 0, which only an admin may access.
 */
#[CoversClass(TranslationController::class)]
#[UsesClass(Translation::class)]
#[UsesClass(Component::class)]
#[UsesClass(Type::class)]
final class TranslationControllerPermissionTest extends UnitTestCase
{
    private const TABLES = [
        'tx_nrtextdb_domain_model_translation',
        'tx_nrtextdb_domain_model_component',
        'tx_nrtextdb_domain_model_type',
        'tx_nrtextdb_domain_model_environment',
    ];

    private const IMPORT_FIELDS = [
        'tx_nrtextdb_domain_model_translation:sys_language_uid',
        'tx_nrtextdb_domain_model_translation:environment',
        'tx_nrtextdb_domain_model_translation:component',
        'tx_nrtextdb_domain_model_translation:type',
        'tx_nrtextdb_domain_model_translation:placeholder',
        'tx_nrtextdb_domain_model_translation:value',
        'tx_nrtextdb_domain_model_component:name',
        'tx_nrtextdb_domain_model_type:name',
        'tx_nrtextdb_domain_model_environment:name',
    ];

    private TranslationController $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetSingletonInstances = true;

        $this->controller = (new ReflectionClass(TranslationController::class))
            ->newInstanceWithoutConstructor();

        $this->setControllerProperty('responseFactory', new ResponseFactory());
        $this->setControllerProperty('streamFactory', new StreamFactory());
        $this->setControllerProperty('pid', 7);

        $languageService = self::createStub(LanguageService::class);
        $languageService->method('sL')->willReturnArgument(0);

        $GLOBALS['LANG'] = $languageService;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tableProvider(): array
    {
        $cases = [];

        foreach (self::TABLES as $table) {
            $cases[$table] = [$table];
        }

        return $cases;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function importFieldProvider(): array
    {
        $cases = [];

        foreach (self::IMPORT_FIELDS as $field) {
            $cases[$field] = [$field];
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('tableProvider')]
    public function listActionRefusesAUserWithoutReadAccessToATextDbTable(string $table): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(denied: ['tables_select:' . $table]);

        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->expects(self::never())
            ->method('findAllByComponentTypePlaceholderValueAndLanguage');
        $this->setControllerProperty('translationRepository', $translationRepository);

        $response = $this->controller->listAction();

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function listActionRefusesANonAdminWithoutAccessToTheStoragePage(): void
    {
        // Page 0 is accessible to an admin only, which is the page check
        // without a database.
        $this->setControllerProperty('pid', 0);
        $GLOBALS['BE_USER'] = $this->backendUser(admin: false);

        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->expects(self::never())
            ->method('findAllByComponentTypePlaceholderValueAndLanguage');
        $this->setControllerProperty('translationRepository', $translationRepository);

        self::assertSame(403, $this->controller->listAction()->getStatusCode());
    }

    #[Test]
    public function listActionOnlyListsTheStoragePageToANonAdmin(): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(admin: false);

        self::assertSame(
            7,
            $this->invokePrivate('getVisiblePageId'),
        );
    }

    #[Test]
    public function listActionListsEveryPageToAnAdmin(): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser();

        self::assertNull($this->invokePrivate('getVisiblePageId'));
    }

    #[Test]
    public function listActionPassesThePageRestrictionToTheQueries(): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser();
        $this->wireControllerRequest([]);

        $componentRepository = $this->createMock(ComponentRepository::class);
        $componentRepository->expects(self::once())
            ->method('findAllOnPage')
            ->with(null)
            ->willReturn([]);
        $typeRepository = $this->createMock(TypeRepository::class);
        $typeRepository->expects(self::once())
            ->method('findAllOnPage')
            ->with(null)
            ->willReturn([]);
        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->expects(self::once())
            ->method('findAllByComponentTypePlaceholderValueAndLanguage')
            ->with(0, 0, null, null, 0, null)
            ->willThrowException(new RuntimeException('reached the query'));

        $this->setControllerProperty('componentRepository', $componentRepository);
        $this->setControllerProperty('typeRepository', $typeRepository);
        $this->setControllerProperty('translationRepository', $translationRepository);

        try {
            $this->controller->listAction();

            self::fail('listAction() should have reached the query.');
        } catch (RuntimeException $exception) {
            self::assertSame('reached the query', $exception->getMessage());
        }
    }

    #[Test]
    public function listActionRestrictsTheQueriesOfANonAdminToTheStoragePage(): void
    {
        $GLOBALS['BE_USER'] = new RightsBackendUser(dropAdminWhenModuleDataIsRead: true);
        $this->wireControllerRequest([]);

        $componentRepository = $this->createMock(ComponentRepository::class);
        $componentRepository->expects(self::once())
            ->method('findAllOnPage')
            ->with(7)
            ->willReturn([]);
        $typeRepository = $this->createMock(TypeRepository::class);
        $typeRepository->expects(self::once())
            ->method('findAllOnPage')
            ->with(7)
            ->willReturn([]);
        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->expects(self::once())
            ->method('findAllByComponentTypePlaceholderValueAndLanguage')
            ->with(0, 0, null, null, 0, 7)
            ->willThrowException(new RuntimeException('reached the query'));

        $this->setControllerProperty('componentRepository', $componentRepository);
        $this->setControllerProperty('typeRepository', $typeRepository);
        $this->setControllerProperty('translationRepository', $translationRepository);

        try {
            $this->controller->listAction();

            self::fail('listAction() should have reached the query.');
        } catch (RuntimeException $exception) {
            self::assertSame('reached the query', $exception->getMessage());
        }
    }

    #[Test]
    public function listActionOffersANonAdminOnlyTheComponentAndTypeOfTheStoragePageAsDefault(): void
    {
        $GLOBALS['BE_USER'] = new RightsBackendUser(dropAdminWhenModuleDataIsRead: true);
        $this->wireControllerRequest(['component' => '99', 'type' => '88']);

        $componentRepository = self::createStub(ComponentRepository::class);
        $componentRepository->method('findAllOnPage')->willReturn([]);
        $componentRepository->method('findByUid')->willReturn(new Component());
        $typeRepository = self::createStub(TypeRepository::class);
        $typeRepository->method('findAllOnPage')->willReturn([]);
        $typeRepository->method('findByUid')->willReturn(new Type());
        $translationRepository = self::createStub(TranslationRepository::class);
        $translationRepository->method('findAllByComponentTypePlaceholderValueAndLanguage')
            ->willReturn(self::createStub(QueryResultInterface::class));

        $this->setControllerProperty('componentRepository', $componentRepository);
        $this->setControllerProperty('typeRepository', $typeRepository);
        $this->setControllerProperty('translationRepository', $translationRepository);

        $assigned = [];
        $view     = self::createStub(ViewInterface::class);
        $view->method('assignMultiple')->willReturnCallback(
            static function (array $values) use (&$assigned, $view): ViewInterface {
                $assigned = $values;

                return $view;
            },
        );
        $this->setControllerProperty('view', $view);

        try {
            $this->controller->listAction();
        } catch (Throwable) {
            // The module template is never set up outside processRequest(),
            // so the action ends with an Error after the view assignment.
        }

        self::assertArrayHasKey('defaultComponent', $assigned);
        self::assertNull($assigned['defaultComponent']);
        self::assertNull($assigned['defaultType']);
    }

    #[Test]
    public function exportActionRestrictsTheQueriesOfANonAdminToTheStoragePage(): void
    {
        $GLOBALS['BE_USER'] = new RightsBackendUser(
            dropAdminWhenModuleDataIsRead: true,
            moduleData: serialize(['component' => 9, 'type' => 4, 'placeholder' => 'stored', 'value' => 'value']),
        );

        $translationService = self::createStub(TranslationService::class);
        $translationService->method('getAllLanguages')->willReturn([
            $this->siteLanguage(0, 'en'),
            $this->siteLanguage(2, 'de'),
        ]);

        $emptyResult = self::createStub(QueryResultInterface::class);
        $emptyResult->method('count')->willReturn(0);

        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->expects(self::once())
            ->method('findAllByComponentTypePlaceholderValueAndLanguage')
            ->with(9, 4, 'stored', 'value', 0, 7)
            ->willReturn($emptyResult);
        $translationRepository->expects(self::once())
            ->method('findByTranslationsAndLanguage')
            ->with([], 2, 7)
            ->willThrowException(new RuntimeException('reached the second query'));

        $this->setControllerProperty('translationService', $translationService);
        $this->setControllerProperty('translationRepository', $translationRepository);

        try {
            $this->controller->exportAction();

            self::fail('exportAction() should have reached the second query.');
        } catch (RuntimeException $exception) {
            self::assertSame('reached the second query', $exception->getMessage());
        } finally {
            foreach (glob('/tmp/*-textdb-export') === false ? [] : glob('/tmp/*-textdb-export') as $leftoverDirectory) {
                if (preg_match('/^\/tmp\/[0-9a-f]{32}-textdb-export$/', $leftoverDirectory) === 1) {
                    rmdir($leftoverDirectory);
                }
            }
        }
    }

    #[Test]
    public function readActionsAskForTheShowPermissionOfThePage(): void
    {
        $this->setControllerProperty('pid', 0);
        $backendUser        = $this->backendUser(admin: false);
        $GLOBALS['BE_USER'] = $backendUser;

        $this->controller->listAction();
        $this->controller->exportAction();
        $this->controller->translatedAction(5);

        self::assertSame(
            [Permission::PAGE_SHOW, Permission::PAGE_SHOW, Permission::PAGE_SHOW],
            $backendUser->requestedPagePermissions(),
        );
    }

    #[Test]
    public function writeActionsAskForTheEditPermissionOfThePage(): void
    {
        $this->setControllerProperty('pid', 0);
        $backendUser        = $this->backendUser(admin: false);
        $GLOBALS['BE_USER'] = $backendUser;

        $this->controller->importAction();
        $this->controller->translateRecordAction(5);

        self::assertSame(
            [Permission::CONTENT_EDIT, Permission::PAGE_SHOW],
            $backendUser->requestedPagePermissions(),
        );
    }

    #[Test]
    public function translatedActionAsksForTheShowPermissionOfThePageOfTheRecord(): void
    {
        $backendUser        = $this->backendUser();
        $GLOBALS['BE_USER'] = $backendUser;

        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->method('findRecordByUid')
            ->willReturnCallback(function () use ($backendUser): Translation {
                $backendUser->stopBeingAdmin();

                return $this->translation(pid: 0, language: 0);
            });
        $this->setControllerProperty('translationRepository', $translationRepository);

        $this->controller->translatedAction(5);

        self::assertSame([Permission::PAGE_SHOW], $backendUser->requestedPagePermissions());
    }

    #[Test]
    public function translateRecordActionRefusesAUserWhoMayNotEditTheStoragePage(): void
    {
        $this->setControllerProperty('pid', 0);
        $backendUser        = new RightsBackendUser(adminChecks: 1);
        $GLOBALS['BE_USER'] = $backendUser;

        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->expects(self::never())->method('findByUid');
        $this->setControllerProperty('translationRepository', $translationRepository);

        $response = $this->controller->translateRecordAction(5, [], [9 => 'geändert']);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(
            [Permission::CONTENT_EDIT],
            $backendUser->requestedPagePermissions(),
            'The read check passes, the write check asks for the edit permission and fails.',
        );
    }

    #[Test]
    public function translateRecordActionAsksForTheShowPermissionOfTheParentAndTheEditPermissionOfTheRecord(): void
    {
        $backendUser        = $this->backendUser();
        $GLOBALS['BE_USER'] = $backendUser;

        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->method('findByUid')
            ->willReturnCallback(function () use ($backendUser): Translation {
                $backendUser->stopBeingAdmin();

                return $this->translation(pid: 0, language: 1);
            });
        $translationRepository->method('findRecordByUid')
            ->willReturn($this->translation(pid: 0, language: 1));
        $this->wireTranslateRecord($translationRepository);

        $this->controller->translateRecordAction(5, [], [9 => 'geändert']);

        self::assertSame(
            [Permission::PAGE_SHOW, Permission::CONTENT_EDIT],
            $backendUser->requestedPagePermissions(),
        );
    }

    #[Test]
    #[DataProvider('tableProvider')]
    public function exportActionRefusesAUserWithoutReadAccessToATextDbTable(string $table): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(denied: ['tables_select:' . $table]);

        $translationService = $this->createMock(TranslationService::class);
        $translationService->expects(self::never())->method('getAllLanguages');
        $this->setControllerProperty('translationService', $translationService);

        self::assertSame(403, $this->controller->exportAction()->getStatusCode());
    }

    #[Test]
    #[DataProvider('tableProvider')]
    public function translatedActionRefusesAUserWithoutReadAccessToATextDbTable(string $table): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(denied: ['tables_select:' . $table]);

        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->expects(self::never())->method('findRecordByUid');
        $this->setControllerProperty('translationRepository', $translationRepository);

        self::assertSame(403, $this->controller->translatedAction(5)->getStatusCode());
    }

    #[Test]
    public function translatedActionRefusesARecordOnAPageTheUserMayNotSee(): void
    {
        $backendUser        = $this->backendUser();
        $GLOBALS['BE_USER'] = $backendUser;

        // The record lies on page 0, which a non-admin may not access. The
        // user passes the check of the storage page as an admin and stops
        // being one when the record is loaded.
        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->method('findRecordByUid')
            ->willReturnCallback(function () use ($backendUser): Translation {
                $backendUser->stopBeingAdmin();

                return $this->translation(pid: 0, language: 0);
            });
        $translationRepository->expects(self::never())->method('findByPidAndLanguage');
        $this->setControllerProperty('translationRepository', $translationRepository);

        self::assertSame(403, $this->controller->translatedAction(5)->getStatusCode());
    }

    #[Test]
    #[DataProvider('tableProvider')]
    public function importActionRefusesAUserWithoutWriteAccessToATextDbTable(string $table): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(denied: ['tables_modify:' . $table]);

        self::assertSame(403, $this->controller->importAction()->getStatusCode());
    }

    #[Test]
    #[DataProvider('importFieldProvider')]
    public function importActionRefusesAUserWithoutAnExcludedFieldTheImportWrites(string $field): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(denied: ['non_exclude_fields:' . $field]);

        self::assertSame(403, $this->controller->importAction()->getStatusCode());
    }

    #[Test]
    #[DataProvider('tableProvider')]
    public function importActionRefusesAUserWhoseWorkspaceDoesNotAllowLiveEditing(string $table): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(noLiveEditingIn: [$table]);

        self::assertSame(403, $this->controller->importAction()->getStatusCode());
    }

    #[Test]
    public function importActionDoesNotImportTheEntriesOfALanguageTheUserMayNotEdit(): void
    {
        $importService = $this->createMock(ImportService::class);
        $importService->expects(self::never())->method('importEntry');

        $this->runImportOfGermanFile(
            $this->backendUser(deniedLanguages: [3]),
            $importService,
        );
    }

    #[Test]
    public function importActionImportsTheEntriesOfALanguageTheUserMayEdit(): void
    {
        $importService = $this->createMock(ImportService::class);
        $importService->expects(self::once())
            ->method('importEntry')
            ->with(3, 'component', 'type', 'placeholder', 'Wert');

        $this->runImportOfGermanFile(
            $this->backendUser(),
            $importService,
        );
    }

    #[Test]
    #[DataProvider('translateRecordTableProvider')]
    public function translateRecordActionRefusesAUserWithoutTheTableRights(string $denied): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(denied: [$denied]);

        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->expects(self::never())->method('findByUid');
        $translationRepository->expects(self::never())->method('add');
        $translationRepository->expects(self::never())->method('update');
        $this->setControllerProperty('translationRepository', $translationRepository);

        $response = $this->controller->translateRecordAction(5, [1 => 'neu'], [9 => 'geändert']);

        self::assertSame(403, $response->getStatusCode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function translateRecordTableProvider(): array
    {
        return [
            'translation table read'  => ['tables_select:tx_nrtextdb_domain_model_translation'],
            'component table read'    => ['tables_select:tx_nrtextdb_domain_model_component'],
            'type table read'         => ['tables_select:tx_nrtextdb_domain_model_type'],
            'environment table read'  => ['tables_select:tx_nrtextdb_domain_model_environment'],
            'translation table write' => ['tables_modify:tx_nrtextdb_domain_model_translation'],
            'the value field'         => ['non_exclude_fields:tx_nrtextdb_domain_model_translation:value'],
        ];
    }

    #[Test]
    public function translateRecordActionRefusesAUserWhoseWorkspaceDoesNotAllowLiveEditing(): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(
            noLiveEditingIn: ['tx_nrtextdb_domain_model_translation'],
        );

        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->expects(self::never())->method('update');
        $this->setControllerProperty('translationRepository', $translationRepository);

        self::assertSame(
            403,
            $this->controller->translateRecordAction(5, [], [9 => 'geändert'])->getStatusCode(),
        );
    }

    #[Test]
    public function translateRecordActionAddsATranslationInAnAllowedLanguage(): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(deniedLanguages: [2]);

        $translationRepository = $this->translationRepositoryReturning(
            $this->translation(pid: 7, language: 0),
        );
        $translationRepository->expects(self::once())->method('add');
        $this->wireTranslateRecord($translationRepository);

        $this->controller->translateRecordAction(5, [1 => 'neu'], []);
    }

    #[Test]
    public function translateRecordActionSkipsALanguageTheUserMayNotEdit(): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(deniedLanguages: [2]);

        $translationRepository = $this->translationRepositoryReturning(
            $this->translation(pid: 7, language: 0),
        );
        $translationRepository->expects(self::never())->method('add');
        $this->wireTranslateRecord($translationRepository);

        $this->controller->translateRecordAction(5, [2 => 'neu'], []);
    }

    #[Test]
    #[DataProvider('createFieldProvider')]
    public function translateRecordActionAddsNothingWithoutEditRightsOnTheFieldsOfANewRecord(string $field): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(denied: ['non_exclude_fields:' . $field]);

        $translationRepository = $this->translationRepositoryReturning(
            $this->translation(pid: 7, language: 0),
        );
        $translationRepository->expects(self::never())->method('add');
        $this->wireTranslateRecord($translationRepository);

        $this->controller->translateRecordAction(5, [1 => 'neu'], []);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function createFieldProvider(): array
    {
        return [
            'language'    => ['tx_nrtextdb_domain_model_translation:sys_language_uid'],
            'environment' => ['tx_nrtextdb_domain_model_translation:environment'],
            'component'   => ['tx_nrtextdb_domain_model_translation:component'],
            'type'        => ['tx_nrtextdb_domain_model_translation:type'],
            'placeholder' => ['tx_nrtextdb_domain_model_translation:placeholder'],
        ];
    }

    #[Test]
    public function translateRecordActionStillUpdatesAValueWithoutEditRightsOnTheFieldsOfANewRecord(): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(
            denied: ['non_exclude_fields:tx_nrtextdb_domain_model_translation:placeholder'],
        );

        $translationRepository = $this->translationRepositoryReturning(
            $this->translation(pid: 7, language: 1),
        );
        $translationRepository->expects(self::once())->method('update');
        $this->wireTranslateRecord($translationRepository);

        $this->controller->translateRecordAction(5, [], [9 => 'geändert']);
    }

    #[Test]
    public function translateRecordActionAddsNothingToAParentOnAPageTheUserMayNotSee(): void
    {
        $backendUser        = $this->backendUser();
        $GLOBALS['BE_USER'] = $backendUser;

        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->method('findByUid')
            ->willReturnCallback(function () use ($backendUser): Translation {
                $backendUser->stopBeingAdmin();

                return $this->translation(pid: 0, language: 0);
            });
        $translationRepository->expects(self::never())->method('add');
        $this->wireTranslateRecord($translationRepository);

        $this->controller->translateRecordAction(5, [1 => 'neu'], []);
    }

    #[Test]
    public function translateRecordActionUpdatesAValueInAnAllowedLanguage(): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(deniedLanguages: [2]);

        $translationRepository = $this->translationRepositoryReturning(
            $this->translation(pid: 7, language: 1),
        );
        $translationRepository->expects(self::once())->method('update');
        $this->wireTranslateRecord($translationRepository);

        $this->controller->translateRecordAction(5, [], [9 => 'geändert']);
    }

    #[Test]
    public function translateRecordActionDoesNotUpdateAValueInALanguageTheUserMayNotEdit(): void
    {
        $GLOBALS['BE_USER'] = $this->backendUser(deniedLanguages: [2]);

        $translationRepository = $this->translationRepositoryReturning(
            $this->translation(pid: 7, language: 2),
        );
        $translationRepository->expects(self::never())->method('update');
        $this->wireTranslateRecord($translationRepository);

        $this->controller->translateRecordAction(5, [], [9 => 'geändert']);
    }

    #[Test]
    public function translateRecordActionDoesNotUpdateARecordOnAPageTheUserMayNotEdit(): void
    {
        $backendUser        = $this->backendUser();
        $GLOBALS['BE_USER'] = $backendUser;

        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->method('findByUid')
            ->willReturn($this->translation(pid: 0, language: 0));
        // The record to update is loaded after the parent, so the user stops
        // being an admin only for the check of the record's own page.
        $translationRepository->method('findRecordByUid')
            ->willReturnCallback(function () use ($backendUser): Translation {
                $backendUser->stopBeingAdmin();

                return $this->translation(pid: 0, language: 1);
            });
        $translationRepository->expects(self::never())->method('update');
        $this->wireTranslateRecord($translationRepository);

        $this->controller->translateRecordAction(5, [], [9 => 'geändert']);
    }

    #[Test]
    public function findByUidInReturnsTheRecordWithTheUid(): void
    {
        $first  = $this->translation(pid: 7, language: 0, uid: 4);
        $second = $this->translation(pid: 7, language: 0, uid: 6);

        self::assertSame(
            $second,
            $this->invokePrivate('findByUidIn', [$first, $second], 6),
        );
    }

    #[Test]
    public function findByUidInReturnsNothingForAUidOutsideTheList(): void
    {
        self::assertNull(
            $this->invokePrivate('findByUidIn', [$this->translation(pid: 7, language: 0, uid: 4)], 9),
        );
    }

    /**
     * @param list<string> $denied
     * @param list<string> $noLiveEditingIn
     * @param list<int>    $deniedLanguages
     */
    private function backendUser(
        bool $admin = true,
        array $denied = [],
        array $noLiveEditingIn = [],
        array $deniedLanguages = [],
    ): RightsBackendUser {
        return new RightsBackendUser($admin, $denied, $noLiveEditingIn, $deniedLanguages);
    }

    private function siteLanguage(int $languageId, string $code): SiteLanguage
    {
        $language = self::createStub(SiteLanguage::class);
        $language->method('getLanguageId')->willReturn($languageId);
        $language->method('getTwoLetterIsoCode')->willReturn($code);

        return $language;
    }

    private function translation(int $pid, int $language, int $uid = 9): Translation
    {
        $translation = new Translation();
        $translation->setPid($pid);
        $translation->setSysLanguageUid($language);
        $translation->_setProperty('uid', $uid);

        return $translation;
    }

    /**
     * A repository double that finds the given translation for every uid and
     * leaves the expectations on add() and update() to the caller.
     */
    private function translationRepositoryReturning(Translation $translation): TranslationRepository&\PHPUnit\Framework\MockObject\MockObject
    {
        $translationRepository = $this->createMock(TranslationRepository::class);
        $translationRepository->method('findByUid')->willReturn($translation);
        $translationRepository->method('findRecordByUid')->willReturn($translation);

        return $translationRepository;
    }

    private function wireTranslateRecord(TranslationRepository $translationRepository): void
    {
        $translationService = self::createStub(TranslationService::class);
        $translationService->method('createTranslationFromParent')
            ->willReturnCallback(fn (): Translation => $this->translation(pid: 7, language: 1));

        $this->setControllerProperty('translationRepository', $translationRepository);
        $this->setControllerProperty('translationService', $translationService);
        $this->setControllerProperty('persistenceManager', self::createStub(PersistenceManager::class));
    }

    private function runImportOfGermanFile(RightsBackendUser $backendUser, ImportService $importService): void
    {
        $GLOBALS['BE_USER'] = $backendUser;

        $file = tempnam(sys_get_temp_dir(), 'textdb-import');
        file_put_contents(
            $file,
            '<?xml version="1.0" encoding="UTF-8"?><xliff version="1.2"><file><body>'
            . '<trans-unit id="component|type|placeholder"><source>Wert</source></trans-unit>'
            . '</body></file></xliff>',
        );

        $language = self::createStub(SiteLanguage::class);
        $language->method('getLanguageId')->willReturn(3);
        $language->method('getTwoLetterIsoCode')->willReturn('de');
        $language->method('getTitle')->willReturn('Deutsch');

        $translationService = self::createStub(TranslationService::class);
        $translationService->method('getAllLanguages')->willReturn([$language]);

        $_FILES['tx_nrtextdb_netresearchmodule_nrtextdbtextdb']['tmp_name']['translationFile'] = $file;

        $request = (new ServerRequest())
            ->withAttribute('extbase', new ExtbaseRequestParameters())
            ->withUploadedFiles([
                'tx_nrtextdb_netresearchmodule_nrtextdbtextdb' => [
                    'translationFile' => new UploadedFile($file, 100, UPLOAD_ERR_OK, 'de.textdb_import.xlf'),
                ],
            ]);

        $this->setControllerProperty('request', new ExtbaseRequest($request));
        $this->setControllerProperty('translationService', $translationService);
        $this->setControllerProperty('translationRepository', self::createStub(TranslationRepository::class));
        $this->setControllerProperty('importService', $importService);

        // importAction() creates its own persistence manager.
        GeneralUtility::setSingletonInstance(PersistenceManager::class, self::createStub(PersistenceManager::class));
        $this->setControllerProperty('view', self::createStub(ViewInterface::class));

        try {
            // The module template is never set up outside processRequest(), so
            // the action ends with an Error once it has imported, after the
            // part under test.
            $this->controller->importAction();
        } catch (Throwable) {
        } finally {
            unlink($file);
            unset($_FILES['tx_nrtextdb_netresearchmodule_nrtextdbtextdb']);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function wireControllerRequest(array $arguments): void
    {
        $serverRequest = (new ServerRequest())->withAttribute(
            'extbase',
            (new ExtbaseRequestParameters())->setArguments($arguments),
        );

        $this->setControllerProperty('request', new ExtbaseRequest($serverRequest));
    }

    private function setControllerProperty(string $name, mixed $value): void
    {
        (new ReflectionProperty(TranslationController::class, $name))
            ->setValue($this->controller, $value);
    }

    private function invokePrivate(string $method, mixed ...$arguments): mixed
    {
        return (new ReflectionMethod(TranslationController::class, $method))
            ->invoke($this->controller, ...$arguments);
    }
}
