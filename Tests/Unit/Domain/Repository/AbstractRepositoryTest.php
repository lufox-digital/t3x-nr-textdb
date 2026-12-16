<?php

/**
 * This file is part of the package netresearch/nr-textdb.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Netresearch\NrTextdb\Tests\Unit\Domain\Repository;

use ArrayIterator;
use Netresearch\NrTextdb\Domain\Model\Translation;
use Netresearch\NrTextdb\Domain\Repository\AbstractRepository;
use Netresearch\NrTextdb\Domain\Repository\TypeRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionClass;
use stdClass;
use TYPO3\CMS\Extbase\Persistence\Generic\QuerySettingsInterface;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;
use TYPO3\CMS\Extbase\Persistence\QueryInterface;
use TYPO3\CMS\Extbase\Persistence\QueryResultInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * findAllOnPage() is what keeps a non-admin from seeing the components and
 * types that lie on other pages than the storage page.
 */
#[CoversClass(AbstractRepository::class)]
#[UsesClass(Translation::class)]
#[UsesClass(TypeRepository::class)]
final class AbstractRepositoryTest extends UnitTestCase
{
    #[Test]
    public function findAllOnPageRestrictsTheQueryToThePageItIsGiven(): void
    {
        $settings = $this->createMock(QuerySettingsInterface::class);
        $settings->expects(self::once())
            ->method('setRespectStoragePage')
            ->with(true)
            ->willReturnSelf();
        $settings->expects(self::once())
            ->method('setStoragePageIds')
            ->with([7])
            ->willReturnSelf();

        $first  = new Translation();
        $second = new Translation();
        $query  = $this->queryReturning([$first, new stdClass(), $second], $settings);

        self::assertSame(
            [$first, $second],
            $this->repositoryFor($query)->findAllOnPage(7),
            'Only the domain objects of the result are returned.',
        );
    }

    #[Test]
    public function findAllOnPageLeavesTheQueryUnrestrictedWithoutAPage(): void
    {
        $settings = $this->createMock(QuerySettingsInterface::class);
        $settings->expects(self::never())->method('setRespectStoragePage');
        $settings->expects(self::never())->method('setStoragePageIds');

        $query = $this->queryReturning([], $settings);

        self::assertSame([], $this->repositoryFor($query)->findAllOnPage(null));
    }

    /**
     * @param list<object> $records
     *
     * @return QueryInterface<Translation>&MockObject
     */
    private function queryReturning(array $records, QuerySettingsInterface $settings): QueryInterface&MockObject
    {
        $iterator = new ArrayIterator($records);
        $result   = $this->createMock(QueryResultInterface::class);
        $result->method('rewind')->willReturnCallback(static fn () => $iterator->rewind());
        $result->method('valid')->willReturnCallback(static fn (): bool => $iterator->valid());
        $result->method('current')->willReturnCallback(static fn (): mixed => $iterator->current());
        $result->method('key')->willReturnCallback(static fn (): mixed => $iterator->key());
        $result->method('next')->willReturnCallback(static fn () => $iterator->next());

        $query = $this->createMock(QueryInterface::class);
        $query->method('getQuerySettings')->willReturn($settings);
        $query->method('execute')->willReturn($result);

        return $query;
    }

    /**
     * @param QueryInterface<Translation> $query
     *
     * @return TypeRepository
     */
    private function repositoryFor(QueryInterface $query): TypeRepository
    {
        $persistenceManager = self::createStub(PersistenceManagerInterface::class);
        $persistenceManager->method('createQueryForType')->willReturn($query);

        // The constructor only wires the deprecated object manager.
        $repository = (new ReflectionClass(TypeRepository::class))->newInstanceWithoutConstructor();
        $repository->injectPersistenceManager($persistenceManager);

        return $repository;
    }
}
