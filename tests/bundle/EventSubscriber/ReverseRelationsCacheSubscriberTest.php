<?php

declare(strict_types=1);

namespace Netgen\Bundle\OpenApiIbexaBundle\Tests\EventSubscriber;

use Ibexa\Contracts\Core\Persistence\Content\Handler as ContentHandler;
use Ibexa\Contracts\Core\Persistence\Content\Location as PersistenceLocation;
use Ibexa\Contracts\Core\Persistence\Content\Location\Handler as LocationHandler;
use Ibexa\Contracts\Core\Persistence\Content\Relation as PersistenceRelation;
use Ibexa\Contracts\Core\Repository\Events\Content\CopyContentEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\PublishVersionEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\RevealContentEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\CopySubtreeEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\CreateLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\MoveSubtreeEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\UnhideLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Trash\RecoverEvent;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\Contracts\Core\Repository\Values\Content\LocationCreateStruct;
use Ibexa\Contracts\Core\Repository\Values\Content\Relation;
use Ibexa\Contracts\Core\Repository\Values\Content\TrashItem;
use Ibexa\Contracts\Core\Repository\Values\Content\VersionInfo;
use Ibexa\Contracts\HttpCache\PurgeClient\PurgeClientInterface;
use Netgen\Bundle\OpenApiIbexaBundle\EventSubscriber\ReverseRelationsCacheSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function array_map;

final class ReverseRelationsCacheSubscriberTest extends TestCase
{
    private const LOCATION_ID = 20;

    /**
     * Content 10 is at Location 20 and has Content 11 below it. Both relate to Content 897, and 11 also to 898.
     */
    private const RELATIONS = [10 => [897], 11 => [897, 898], 12 => []];

    /**
     * @param string[] $expectedTags
     */
    #[DataProvider('provideEvents')]
    public function testPurgesResponsesOfRelatedContent(string $eventClass, array $expectedTags): void
    {
        $purgeClient = $this->createMock(PurgeClientInterface::class);
        $purgeClient->expects(self::once())->method('purge')->with($expectedTags);

        $this->dispatch($this->createEvent($eventClass, 10), $purgeClient);
    }

    /**
     * @return iterable<string, array{string, string[]}>
     */
    public static function provideEvents(): iterable
    {
        yield 'publish' => [PublishVersionEvent::class, ['rr897']];

        yield 'copy content' => [CopyContentEvent::class, ['rr897']];

        yield 'reveal content' => [RevealContentEvent::class, ['rr897', 'rr898']];

        yield 'create location' => [CreateLocationEvent::class, ['rr897', 'rr898']];

        yield 'unhide location' => [UnhideLocationEvent::class, ['rr897', 'rr898']];

        yield 'move subtree' => [MoveSubtreeEvent::class, ['rr897', 'rr898']];

        yield 'copy subtree' => [CopySubtreeEvent::class, ['rr897', 'rr898']];

        yield 'recover from trash' => [RecoverEvent::class, ['rr897', 'rr898']];
    }

    public function testDoesNotPurgeWithoutRelations(): void
    {
        $purgeClient = $this->createMock(PurgeClientInterface::class);
        $purgeClient->expects(self::never())->method('purge');

        $this->dispatch($this->createEvent(PublishVersionEvent::class, 12), $purgeClient);
    }

    private function dispatch(object $event, PurgeClientInterface $purgeClient): void
    {
        $contentHandler = self::createStub(ContentHandler::class);
        $contentHandler->method('loadRelationList')->willReturnCallback(
            static function (int $contentId, int $limit, int $offset, ?int $versionNo, ?int $type): array {
                self::assertNull($versionNo);
                self::assertSame(Relation::FIELD, $type);

                return array_map(
                    static fn (int $id): PersistenceRelation => new PersistenceRelation(['destinationContentId' => $id]),
                    self::RELATIONS[$contentId],
                );
            },
        );

        $locationHandler = self::createStub(LocationHandler::class);
        $locationHandler->method('loadLocationsByContent')->willReturnMap([
            [10, null, [new PersistenceLocation(['id' => self::LOCATION_ID])]],
        ]);
        $locationHandler->method('loadSubtreeIds')->willReturnMap([
            [self::LOCATION_ID, [self::LOCATION_ID => 10, 21 => 11]],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ReverseRelationsCacheSubscriber($purgeClient, $contentHandler, $locationHandler));
        $dispatcher->dispatch($event);
    }

    private function createEvent(string $eventClass, int $contentId): object
    {
        $contentInfo = new ContentInfo(['id' => $contentId]);

        $content = self::createStub(Content::class);
        $content->method('__get')->willReturnMap([['id', $contentId]]);

        $versionInfo = self::createStub(VersionInfo::class);

        $location = self::createStub(Location::class);
        $location->method('__get')->willReturnMap([['id', self::LOCATION_ID]]);

        $otherLocation = self::createStub(Location::class);
        $locationCreateStruct = new LocationCreateStruct();

        return match ($eventClass) {
            PublishVersionEvent::class => new PublishVersionEvent($content, $versionInfo, []),
            CopyContentEvent::class => new CopyContentEvent($content, new ContentInfo(['id' => 1]), $locationCreateStruct),
            RevealContentEvent::class => new RevealContentEvent($contentInfo),
            CreateLocationEvent::class => new CreateLocationEvent($location, $contentInfo, $locationCreateStruct),
            UnhideLocationEvent::class => new UnhideLocationEvent($location, $location),
            MoveSubtreeEvent::class => new MoveSubtreeEvent($location, $otherLocation),
            CopySubtreeEvent::class => new CopySubtreeEvent($location, $otherLocation, $otherLocation),
            RecoverEvent::class => new RecoverEvent($location, self::createStub(TrashItem::class), $otherLocation),
        };
    }
}
