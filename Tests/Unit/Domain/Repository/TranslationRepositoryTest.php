<?php

/**
 * This file is part of the package netresearch/nr-textdb.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Netresearch\NrTextdb\Tests\Unit\Domain\Repository;

use Netresearch\NrTextdb\Domain\Repository\TranslationRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use TYPO3\CMS\Extbase\Persistence\Generic\Qom\AndInterface;
use TYPO3\CMS\Extbase\Persistence\Generic\Qom\ComparisonInterface;
use TYPO3\CMS\Extbase\Persistence\Generic\QuerySettingsInterface;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;
use TYPO3\CMS\Extbase\Persistence\QueryInterface;
use TYPO3\CMS\Extbase\Persistence\QueryResultInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * The page restriction of the list and the export is what keeps a non-admin
 * from reading the translations that lie on other pages than the storage page.
 */
#[CoversClass(TranslationRepository::class)]
final class TranslationRepositoryTest extends UnitTestCase
{
    /**
     * @var list<array{string, mixed}>
     */
    private array $equalsCalls = [];

    /**
     * The constraints the query was finally matched with, in order.
     *
     * @var list<object>
     */
    private array $matchedConstraints = [];

    #[Test]
    public function findByTranslationsAndLanguageRestrictsTheQueryToThePageItIsGiven(): void
    {
        $this->repository()->findByTranslationsAndLanguage([4, 5], 2, 7);

        self::assertSame(
            [['sys_language_uid', 2], ['pid', 7]],
            $this->equalsCalls,
        );
        self::assertCount(
            3,
            $this->matchedConstraints,
            'The language, the originals and the page all reach the query.',
        );
    }

    #[Test]
    public function findByTranslationsAndLanguageDoesNotRestrictTheQueryWithoutAPage(): void
    {
        $this->repository()->findByTranslationsAndLanguage([4, 5], 2);

        self::assertSame(
            [['sys_language_uid', 2]],
            $this->equalsCalls,
        );
        self::assertCount(2, $this->matchedConstraints);
    }

    #[Test]
    public function findAllByComponentTypePlaceholderValueAndLanguageRestrictsTheQueryToThePageItIsGiven(): void
    {
        $this->repository()->findAllByComponentTypePlaceholderValueAndLanguage(3, 0, null, null, 0, 7);

        self::assertSame(
            [['component', 3], ['pid', 7]],
            $this->equalsCalls,
        );
        self::assertCount(
            2,
            $this->matchedConstraints,
            'The component and the page both reach the query.',
        );
    }

    #[Test]
    public function findAllByComponentTypePlaceholderValueAndLanguageDoesNotRestrictTheQueryWithoutAPage(): void
    {
        $this->repository()->findAllByComponentTypePlaceholderValueAndLanguage(3);

        self::assertSame(
            [['component', 3]],
            $this->equalsCalls,
        );
        self::assertCount(1, $this->matchedConstraints);
    }

    /**
     * A repository whose query records every equals() constraint it is asked
     * to build, in order.
     */
    private function repository(): TranslationRepository
    {
        $this->equalsCalls        = [];
        $this->matchedConstraints = [];

        $settings = self::createStub(QuerySettingsInterface::class);
        $settings->method('setIgnoreEnableFields')->willReturnSelf();
        $settings->method('setRespectStoragePage')->willReturnSelf();
        $settings->method('setRespectSysLanguage')->willReturnSelf();

        $query = $this->createMock(QueryInterface::class);
        $query->method('getQuerySettings')->willReturn($settings);
        $query->method('equals')->willReturnCallback(
            function (string $propertyName, mixed $operand): ComparisonInterface {
                $this->equalsCalls[] = [$propertyName, $operand];

                return self::createStub(ComparisonInterface::class);
            },
        );
        $query->method('in')->willReturn(self::createStub(ComparisonInterface::class));
        $query->method('like')->willReturn(self::createStub(ComparisonInterface::class));
        $query->method('logicalAnd')->willReturnCallback(
            function (array|object ...$constraints): AndInterface {
                $this->matchedConstraints = array_values(
                    is_array($constraints[0] ?? null) ? $constraints[0] : $constraints
                );

                return self::createStub(AndInterface::class);
            },
        );
        $query->method('matching')->willReturnSelf();
        $query->method('execute')->willReturn(self::createStub(QueryResultInterface::class));

        $persistenceManager = self::createStub(PersistenceManagerInterface::class);
        $persistenceManager->method('createQueryForType')->willReturn($query);

        $repository = (new ReflectionClass(TranslationRepository::class))->newInstanceWithoutConstructor();
        $repository->injectPersistenceManager($persistenceManager);

        return $repository;
    }
}
