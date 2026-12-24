<?php

declare(strict_types=1);

namespace Netgen\Bundle\OpenApiIbexaBundle\EventSubscriber;

use Ibexa\Contracts\Core\Persistence\Content\Handler as ContentHandler;
use Ibexa\Contracts\Core\Persistence\Content\Location\Handler as LocationHandler;
use Ibexa\Contracts\Core\Repository\Events\Content\CopyContentEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\PublishVersionEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\RevealContentEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\CopySubtreeEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\CreateLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\MoveSubtreeEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\UnhideLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Trash\RecoverEvent;
use Ibexa\Contracts\Core\Repository\Values\Content\Relation;
use Ibexa\Contracts\HttpCache\PurgeClient\PurgeClientInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

use function array_keys;
use function array_map;
use function array_unique;

use const PHP_INT_MAX;

/**
 * Purges reverse relations responses of all Content to which the newly available Content relates.
 *
 * Content that is no longer available does not need this, as the response is tagged with all Content listed in it.
 */
final class ReverseRelationsCacheSubscriber implements EventSubscriberInterface
{
    public const TAG_PREFIX = 'rr';

    public function __construct(
        private PurgeClientInterface $purgeClient,
        private ContentHandler $contentHandler,
        private LocationHandler $locationHandler,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            PublishVersionEvent::class => 'onContentAvailable',
            CopyContentEvent::class => 'onContentAvailable',
            RevealContentEvent::class => 'onRevealContent',
            CreateLocationEvent::class => 'onSubtreeAvailable',
            UnhideLocationEvent::class => 'onSubtreeAvailable',
            MoveSubtreeEvent::class => 'onSubtreeAvailable',
            CopySubtreeEvent::class => 'onSubtreeAvailable',
            RecoverEvent::class => 'onSubtreeAvailable',
        ];
    }

    public function onContentAvailable(PublishVersionEvent|CopyContentEvent $event): void
    {
        $this->purge([$event->getContent()->id]);
    }

    public function onRevealContent(RevealContentEvent $event): void
    {
        $contentIds = [];

        // Revealing Content also makes everything below its Locations visible.
        foreach ($this->locationHandler->loadLocationsByContent($event->getContentInfo()->id) as $location) {
            $contentIds = [...$contentIds, ...$this->locationHandler->loadSubtreeIds($location->id)];
        }

        $this->purge($contentIds);
    }

    public function onSubtreeAvailable(CreateLocationEvent|UnhideLocationEvent|MoveSubtreeEvent|CopySubtreeEvent|RecoverEvent $event): void
    {
        $this->purge($this->locationHandler->loadSubtreeIds($event->getLocation()->id));
    }

    /**
     * @param array<int|string> $contentIds IDs of a subtree can be numeric strings, depending on the database driver
     */
    private function purge(array $contentIds): void
    {
        $relatedContentIds = [];

        foreach (array_unique($contentIds) as $contentId) {
            foreach ($this->contentHandler->loadRelationList((int) $contentId, PHP_INT_MAX, 0, null, Relation::FIELD) as $relation) {
                $relatedContentIds[$relation->destinationContentId] = true;
            }
        }

        if ($relatedContentIds === []) {
            return;
        }

        $this->purgeClient->purge(
            array_map(
                static fn (int $contentId): string => self::TAG_PREFIX . $contentId,
                array_keys($relatedContentIds),
            ),
        );
    }
}
